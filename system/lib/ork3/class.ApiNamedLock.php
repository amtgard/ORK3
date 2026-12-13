<?php

/**
 * MariaDB named locks (GET_LOCK / RELEASE_LOCK) for API v2 write wrappers (wave 3A review minor 2): the one helper
 * `ApiDataAwards` (one lock per honor) and `ApiDataDues` (one lock per dues row) share, instead of two private copies.
 *
 * Named locks are server-wide, not per database, so every name carries the database: `ork` and `ork_test` (or a
 * staging copy) on one server never block each other. `lock_name()` builds `ork:<database>:<scope>`, the same shape as
 * `PopulationExplorer::RunLockName`; a database name outside `[A-Za-z0-9_$]`, or a name over MariaDB's 64-character
 * limit, falls back to sha1.
 *
 * Locks belong to the connection (the shared `$DB`, so the domain writes run on the same one). The connection is per
 * request today; if it ever became persistent, a lock leaked by a crash before the caller's `finally` would survive the
 * request and, being re-entrant for its holder, be held by that FPM worker until it died. Callers therefore always
 * release in `finally`.
 */
class ApiNamedLock extends Ork3
{
    /** MariaDB's limit on a lock name. */
    public const MAX_NAME = 64;

    public function __construct()
    {
        parent::__construct();
    }

    /** The database-scoped lock name for `$scope` (a short ASCII key such as `grant:12:34:2`). */
    public static function lock_name(string $scope, string $database = DB_DATABASE): string
    {
        $db = preg_match('/^[A-Za-z0-9_$]+$/', $database) === 1 ? $database : sha1($database);
        $name = 'ork:' . $db . ':' . $scope;
        return strlen($name) <= self::MAX_NAME ? $name : 'ork:' . sha1($database . ':' . $scope);
    }

    /** GET_LOCK with `$wait` seconds; false when not granted in time. Throws on a SQL error. */
    public function acquire_lock(string $name, int $wait): bool
    {
        $this->db->Clear();
        $this->db->lname = $name;
        $rs = $this->db->DataSet('SELECT GET_LOCK(:lname, ' . (int)$wait . ') AS got');
        $this->check($rs, 'acquire_lock');
        return $rs && $rs->Next() && (int)$rs->CurrentFieldSet()['got'] === 1;
    }

    /** RELEASE_LOCK. Throws on a SQL error. */
    public function release_lock(string $name): void
    {
        $this->db->Clear();
        $this->db->lname = $name;
        $rs = $this->db->DataSet('SELECT RELEASE_LOCK(:lname) AS released');
        $this->check($rs, 'release_lock');
        if ($rs) {
            $rs->Next();
        }
    }

    /** Releases every lock, newest first; never throws (it runs in `finally`, after a write may already be durable). */
    public function release_all(array $names): void
    {
        foreach (array_reverse($names) as $name) {
            try {
                $this->release_lock((string)$name);
            } catch (\Throwable $e) {
                error_log('ApiNamedLock: RELEASE_LOCK(' . $name . ') failed: ' . $e->getMessage());
            }
        }
    }

    private function check(mixed $rs, string $what): void
    {
        $err = is_object($rs) && isset($rs->__ERROR[0]) ? $rs->__ERROR[0] : null;
        if (is_array($err) && ($err[1] ?? '00000') !== '00000') {
            throw new \RuntimeException('ApiNamedLock::' . $what . ' failed: SQLSTATE ' . $err[1]);
        }
    }
}

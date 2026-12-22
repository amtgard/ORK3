<?php

/**
 * BattleGameDb: the transaction-aware database helpers the Battle Game classes share (fetchAll, fetchRow, exec, execAll, abort,
 * lastInsertId, esc, ok, fail, denied). One copy, the BattleGame variant: 'START TRANSACTION', 'COMMIT' and 'ROLLBACK' go through
 * YapoMysql BeginTrans / CommitTrans / RollbackTrans, which track depth and nesting, and a failed COMMIT is reported.
 *
 * NOTE: this file is named BattleGameDb.php (not class.* or trait.*) on purpose. startup.php require_once's every .php file in
 * system/lib/ork3 and then instantiates `new X()` for every file named class.X.php; a second dot-segment of "php" is skipped, so a
 * trait is never instantiated. A class that uses the trait require_once's this file itself.
 *
 * The using class has a `$db` property holding the shared handle.
 */
trait BattleGameDb
{
    /** @return list<array<string, mixed>> */
    private function fetchAll(string $sql): array
    {
        $this->db->Clear();
        $rs  = $this->db->DataSet($sql);
        $out = [];
        if ($rs) {
            while ($rs->Next()) {
                $out[] = $rs->CurrentFieldSet();
            }
        }
        return $out;
    }

    /** @return array<string, mixed>|null */
    private function fetchRow(string $sql): ?array
    {
        $this->db->Clear();
        $rs = $this->db->DataSet($sql);
        if ($rs && $rs->Next()) {
            return $rs->CurrentFieldSet();
        }
        return null;
    }

    /**
     * Run one write. Returns false when the statement really failed, so a transactional block can ROLLBACK instead of committing a
     * half-mutation (Execute() alone reports nothing: PDO runs in ERRMODE_WARNING).
     */
    private function exec(string $sql): bool
    {
        $this->db->Clear();
        if (method_exists($this->db, 'BeginTrans')) {
            switch ($sql) {
                case 'START TRANSACTION':
                    if ($this->db->BeginTrans() && $this->db->InTrans()) {
                        return true;
                    }
                    $this->db->RollbackTrans();
                    return false;
                case 'COMMIT':
                    return (bool) $this->db->CommitTrans();
                case 'ROLLBACK':
                    return $this->db->RollbackTrans() || !$this->db->InTrans() || (bool) $this->db->ExecuteChecked('ROLLBACK');
            }
        }
        if (method_exists($this->db, 'ExecuteChecked')) {
            return (bool) $this->db->ExecuteChecked($sql);
        }
        $this->db->Execute($sql);
        return true;
    }

    /** @param list<string> $statements */
    private function execAll(array $statements): bool
    {
        foreach ($statements as $sql) {
            if (!$this->exec($sql)) {
                return false;
            }
        }
        return true;
    }

    /** ROLLBACK the open transaction and report $error. */
    private function abort(string $error): array
    {
        $this->exec('ROLLBACK');
        return $this->fail($error);
    }

    private function lastInsertId(): int
    {
        $r = $this->fetchRow('SELECT LAST_INSERT_ID() AS new_id');
        return $r === null ? 0 : (int) $r['new_id'];
    }

    /** @param array<string, mixed> $payload */
    private function ok(array $payload = []): array
    {
        return ['Status' => 0, 'Error' => ''] + $payload;
    }

    private function fail(string $error): array
    {
        return ['Status' => 1, 'Error' => $error];
    }

    private function denied(string $error): array
    {
        return ['Status' => 3, 'Error' => $error];
    }

    private function esc($v)
    {
        return str_replace(["'", '\\'], ["''", '\\\\'], (string) $v);
    }
}

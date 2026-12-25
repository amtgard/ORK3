<?php

/**
 * Shared DB helpers and result envelopes for the IMP (Integrated Marketing
 * Platform) domain classes. Named without a second dot on purpose: startup.php
 * instantiates `class.X.php` files by name, and a trait cannot be instantiated.
 *
 * Using classes require this file and set `global $DB; $this->db = $DB;` in a
 * no-arg constructor.
 *
 * Every helper starts from a cleared bind list. Bound values go in $bind as
 * name => value (a leading ':' on the key is accepted) and are referenced in
 * SQL as :name (never assign null; use ''
 * or 0).
 */
trait ImpDb
{
    private $db;

    private int $actor = 0;

    /** The acting user for permission checks and the audit trail. */
    public function setActor(int $uid): void
    {
        $this->actor = $uid;
    }

    /** The acting user setActor() last named (0 for none), so a caller can restore it. */
    public function actor(): int
    {
        return $this->actor;
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql, array $bind = []): array
    {
        $this->db->Clear(); // bind() clears too; spelled out here for DataSetClearLintTest
        $this->bind($bind);
        $rs = $this->db->DataSet($sql);
        $out = [];
        if ($rs) {
            while ($rs->Next()) {
                $out[] = $rs->CurrentFieldSet();
            }
        }
        $this->db->Clear();
        return $out;
    }

    /** @return array<string, mixed>|null */
    private function row(string $sql, array $bind = []): ?array
    {
        $this->db->Clear(); // bind() clears too; spelled out here for DataSetClearLintTest
        $this->bind($bind);
        $rs = $this->db->DataSet($sql);
        $out = ($rs && $rs->Next()) ? $rs->CurrentFieldSet() : null;
        $this->db->Clear();
        return $out;
    }

    /** One write; false when the statement really failed. */
    private function exec(string $sql, array $bind = []): bool
    {
        $this->bind($bind);
        $ok = (bool) $this->db->ExecuteChecked($sql);
        $this->db->Clear();
        return $ok;
    }

    private function lastId(): int
    {
        $r = $this->row('SELECT LAST_INSERT_ID() AS new_id');
        return $r === null ? 0 : (int) $r['new_id'];
    }

    private function bind(array $bind): void
    {
        $this->db->Clear();
        foreach ($bind as $name => $value) {
            // YapoMysql::__set adds the ':' itself; accept 'name' and ':name' alike.
            $this->db->{ltrim((string) $name, ':')} = $value ?? '';
        }
    }

    /** @param array<string, mixed> $p */
    private function ok(array $p = []): array
    {
        return ['Status' => 0, 'Error' => ''] + $p;
    }

    private function fail(string $e): array
    {
        return ['Status' => 1, 'Error' => $e];
    }

    private function denied(string $e = 'Not permitted.'): array
    {
        return ['Status' => 3, 'Error' => $e];
    }

    private function audit(string $action, array $params, string $entity, int $id, $prior = null, $post = null): void
    {
        Ork3::$Lib->dangeraudit->audit('Imp::' . $action, $params + ['by_whom_id' => $this->actor], $entity, $id, $prior, $post);
    }
}

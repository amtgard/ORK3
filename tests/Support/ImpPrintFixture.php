<?php

declare(strict_types=1);

/**
 * Print Studio fixture: the IMP org fixture plus removal of every
 * ork_imp_design* row tied to the fixture's kingdoms, parks and players.
 * Call printCleanup() from tearDown before tearDownFixture(); it ends with
 * impCleanup(). Print tasks add their own helpers here.
 */
trait ImpPrintFixture
{
    use ImpOrgFixture;

    private function printCleanup(): void
    {
        if (!isset($this->pdo)) {
            return;
        }
        $p = DB_PREFIX;
        // -1 for an empty list: 0 is Amtgard and every kingdom-level park_id.
        $ids = static fn (array $list): string => implode(',', array_map('intval', $list ?: [-1]));
        $k = $ids($this->fx['kingdom']);
        $pk = $ids($this->fx['park']);
        $m = $ids($this->fx['mundane']);

        $designs = $this->pdo->query(
            "SELECT imp_design_id FROM {$p}imp_design
              WHERE kingdom_id IN ({$k}) OR park_id IN ({$pk}) OR created_by IN ({$m}) OR updated_by IN ({$m})"
        )->fetchAll(PDO::FETCH_COLUMN);
        $d = $ids($designs);
        $this->pdo->exec("DELETE FROM {$p}imp_design_photo WHERE imp_design_id IN ({$d})");
        $this->pdo->exec("DELETE FROM {$p}imp_design WHERE imp_design_id IN ({$d})");

        $this->impCleanup();
    }
}

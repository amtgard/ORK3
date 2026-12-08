<?php

declare(strict_types=1);

/**
 * Brand Guidelines fixture: the IMP org fixture plus removal of every
 * ork_imp_brand* row tied to the fixture's kingdoms, parks and players.
 * Call impBrandCleanup() from tearDown before tearDownFixture(); it ends with
 * impCleanup(). Brand tasks add their own helpers here.
 */
trait ImpBrandFixture
{
    use ImpOrgFixture;

    private function impBrandCleanup(): void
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

        $marks = $this->pdo->query(
            "SELECT imp_brand_mark_id FROM {$p}imp_brand_mark
              WHERE kingdom_id IN ({$k}) OR park_id IN ({$pk}) OR created_by IN ({$m})"
        )->fetchAll(PDO::FETCH_COLUMN);
        $mk = $ids($marks);
        $this->pdo->exec("DELETE FROM {$p}imp_brand_mark_file WHERE imp_brand_mark_id IN ({$mk}) OR created_by IN ({$m})");
        $this->pdo->exec("DELETE FROM {$p}imp_brand_mark WHERE imp_brand_mark_id IN ({$mk})");
        $this->pdo->exec("DELETE FROM {$p}imp_brand_log WHERE kingdom_id IN ({$k}) OR park_id IN ({$pk}) OR actor_id IN ({$m})");
        $this->pdo->exec(
            "DELETE FROM {$p}imp_brand
              WHERE kingdom_id IN ({$k}) OR park_id IN ({$pk}) OR updated_by IN ({$m}) OR public_by IN ({$m})"
        );

        $this->impCleanup();
    }
}

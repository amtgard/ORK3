<?php

declare(strict_types=1);

/**
 * Marketing Planner fixture: the IMP org fixture plus removal of every
 * ork_imp_plan_* row tied to the fixture's kingdoms, parks and players.
 * Call planCleanup() from tearDown before tearDownFixture(); it ends with
 * impCleanup(). Planner tasks add their own helpers here.
 */
trait ImpPlanFixture
{
    use ImpOrgFixture;

    private function planCleanup(): void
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
        $scope = "kingdom_id IN ({$k}) OR park_id IN ({$pk})";
        $col = fn (string $sql): string => $ids($this->pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN));

        // Items and their children.
        $items = $col("SELECT imp_plan_item_id FROM {$p}imp_plan_item
                        WHERE {$scope} OR created_by IN ({$m}) OR assignee_id IN ({$m})");
        $assets = $col("SELECT imp_plan_asset_id FROM {$p}imp_plan_asset
                         WHERE imp_plan_item_id IN ({$items}) OR created_by IN ({$m})");
        $this->pdo->exec("DELETE FROM {$p}imp_plan_asset_photo WHERE imp_plan_asset_id IN ({$assets})");
        $this->pdo->exec("DELETE FROM {$p}imp_plan_asset WHERE imp_plan_asset_id IN ({$assets})");
        $this->pdo->exec("DELETE FROM {$p}imp_plan_item_channel WHERE imp_plan_item_id IN ({$items})");
        $this->pdo->exec("DELETE FROM {$p}imp_plan_item_kit WHERE imp_plan_item_id IN ({$items}) OR added_by IN ({$m})");
        $this->pdo->exec("DELETE FROM {$p}imp_plan_notice WHERE imp_plan_item_id IN ({$items}) OR mundane_id IN ({$m})");

        // Series and their occurrences.
        $series = $col("SELECT imp_plan_series_id FROM {$p}imp_plan_series WHERE {$scope} OR created_by IN ({$m})");
        $this->pdo->exec(
            "DELETE FROM {$p}imp_plan_series_occurrence WHERE imp_plan_series_id IN ({$series}) OR imp_plan_item_id IN ({$items})"
        );
        $this->pdo->exec("DELETE FROM {$p}imp_plan_series WHERE imp_plan_series_id IN ({$series})");
        $this->pdo->exec("DELETE FROM {$p}imp_plan_item WHERE imp_plan_item_id IN ({$items})");

        // Campaigns and their events.
        $campaigns = $col("SELECT imp_plan_campaign_id FROM {$p}imp_plan_campaign WHERE {$scope} OR created_by IN ({$m})");
        $this->pdo->exec("DELETE FROM {$p}imp_plan_campaign_event WHERE imp_plan_campaign_id IN ({$campaigns})");
        $this->pdo->exec("DELETE FROM {$p}imp_plan_campaign WHERE imp_plan_campaign_id IN ({$campaigns})");

        // Scope-level rows.
        $this->pdo->exec("DELETE FROM {$p}imp_plan_channel WHERE {$scope} OR created_by IN ({$m})");
        $this->pdo->exec("DELETE FROM {$p}imp_plan_setting WHERE {$scope}");
        $this->pdo->exec("DELETE FROM {$p}imp_plan_log WHERE {$scope} OR actor_id IN ({$m})");
        $this->pdo->exec("DELETE FROM {$p}imp_plan_dismissal WHERE {$scope} OR dismissed_by IN ({$m})");
        $this->pdo->exec("DELETE FROM {$p}imp_plan_feed WHERE {$scope} OR mundane_id IN ({$m})");

        $this->impCleanup();
    }
}

<?php

declare(strict_types=1);

/**
 * Press Kit fixture: the IMP org fixture plus removal of every ork_imp_press*
 * row (and Press Use consent on the fixture's photos) tied to the fixture's
 * kingdoms, parks and players. Call pressCleanup() from tearDown before
 * tearDownFixture(); it ends with impCleanup(). Press tasks add their own
 * helpers here.
 */
trait ImpPressFixture
{
    use ImpOrgFixture;

    private function pressCleanup(): void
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

        $items = $ids($this->pdo->query(
            "SELECT imp_press_item_id FROM {$p}imp_press_item
              WHERE kingdom_id IN ({$k}) OR park_id IN ({$pk}) OR created_by IN ({$m})"
        )->fetchAll(PDO::FETCH_COLUMN));
        $versions = $ids($this->pdo->query(
            "SELECT imp_press_version_id FROM {$p}imp_press_version
              WHERE imp_press_item_id IN ({$items}) OR uploaded_by IN ({$m})"
        )->fetchAll(PDO::FETCH_COLUMN));
        $this->pdo->exec("DELETE FROM {$p}imp_press_version_photo WHERE imp_press_version_id IN ({$versions})");
        $this->pdo->exec("DELETE FROM {$p}imp_press_version WHERE imp_press_version_id IN ({$versions})");
        $this->pdo->exec("DELETE FROM {$p}imp_press_download WHERE imp_press_item_id IN ({$items})");
        $this->pdo->exec(
            "DELETE FROM {$p}imp_press_hide
              WHERE kingdom_id IN ({$k}) OR park_id IN ({$pk}) OR imp_press_item_id IN ({$items}) OR hidden_by IN ({$m})"
        );
        $this->pdo->exec("DELETE FROM {$p}imp_press_item WHERE imp_press_item_id IN ({$items})");
        $this->pdo->exec("DELETE FROM {$p}imp_press_kit WHERE kingdom_id IN ({$k}) OR park_id IN ({$pk})");

        // Consent rows on the fixture's photos, before impCleanup() removes the photos.
        $this->pdo->exec(
            "DELETE FROM {$p}imp_photo_press
              WHERE changed_by IN ({$m})
                 OR imp_photo_id IN (SELECT imp_photo_id FROM {$p}imp_photo
                                      WHERE owner_kingdom_id IN ({$k}) OR owner_park_id IN ({$pk}) OR uploader_id IN ({$m}))"
        );

        $this->impCleanup();
    }
}

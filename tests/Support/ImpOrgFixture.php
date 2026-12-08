<?php

declare(strict_types=1);

/**
 * Org fixture for the IMP integration tests: the survey org fixture plus
 * removal of every ork_imp_* row tied to the fixture's kingdoms, parks and
 * players. Call impCleanup() from tearDown before tearDownFixture().
 */
trait ImpOrgFixture
{
    use SurveyOrgFixture;

    private function impCleanup(): void
    {
        if (!isset($this->pdo)) {
            return;
        }
        $p = DB_PREFIX;
        // -1 for an empty list: no row has a negative id, while 0 is Amtgard
        // and every kingdom-level park_id, so IN (0) would sweep other tests' rows.
        $ids = static fn (array $list): string => implode(',', array_map('intval', $list ?: [-1]));
        $k = $ids($this->fx['kingdom']);
        $pk = $ids($this->fx['park']);
        $m = $ids($this->fx['mundane']);

        $photos = "SELECT imp_photo_id FROM {$p}imp_photo
                    WHERE owner_kingdom_id IN ({$k}) OR owner_park_id IN ({$pk}) OR uploader_id IN ({$m})";
        $photoIds = $this->pdo->query($photos)->fetchAll(PDO::FETCH_COLUMN);
        if ($photoIds) {
            $ph = $ids($photoIds);
            $this->pdo->exec("DELETE FROM {$p}imp_photo_tag WHERE imp_photo_id IN ({$ph})");
            $this->pdo->exec("DELETE FROM {$p}imp_share WHERE imp_photo_id IN ({$ph})");
            $this->pdo->exec("DELETE FROM {$p}imp_takedown WHERE imp_photo_id IN ({$ph})");
            $this->pdo->exec("DELETE FROM {$p}imp_photo WHERE imp_photo_id IN ({$ph})");
        }
        $this->pdo->exec("DELETE FROM {$p}imp_share WHERE target_kingdom_id IN ({$k}) OR requested_by IN ({$m})");
        $this->pdo->exec("DELETE FROM {$p}imp_takedown WHERE filed_by IN ({$m})");
        $this->pdo->exec("DELETE FROM {$p}imp_tag WHERE created_by IN ({$m})");
        $this->pdo->exec(
            "DELETE FROM {$p}imp_member
              WHERE kingdom_id IN ({$k}) OR park_id IN ({$pk}) OR mundane_id IN ({$m}) OR granted_by IN ({$m})"
        );
        $this->pdo->exec("DELETE FROM {$p}imp_enabled WHERE kingdom_id IN ({$k})");
        $this->pdo->exec("DELETE FROM {$p}imp_user_mark WHERE mundane_id IN ({$m})");
        $this->pdo->exec(
            "DELETE FROM {$p}imp_scope_mark WHERE kingdom_id IN ({$k}) OR park_id IN ({$pk}) OR mundane_id IN ({$m})"
        );
    }

    /** Turn IMP on for a kingdom/principality directly (test setup only). */
    private function impEnable(int $kingdomId): void
    {
        $st = $this->pdo->prepare('INSERT IGNORE INTO ' . DB_PREFIX . 'imp_enabled (kingdom_id, enabled_by, enabled_at) VALUES (?, 0, NOW())');
        $st->execute([$kingdomId]);
    }
}

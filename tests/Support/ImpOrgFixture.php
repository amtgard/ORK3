<?php

declare(strict_types=1);

/**
 * Org fixture for the IMP integration tests: the survey org fixture plus
 * removal of every ork_imp_* row tied to the fixture's kingdoms, parks and
 * players. Call impCleanup() from tearDown before tearDownFixture().
 *
 * impMember() grants a Marketing role; impJpeg() makes a temp JPEG and
 * impPhoto() a real library photo through ImpPhoto::create.
 *
 * impCleanup() also unlinks the temp JPEGs and the stored files of the rows
 * it removes: the library files of the photos (ImpMedia::delete), and, as a
 * backstop behind the module fixtures' own cleanups, the brand mark, planner
 * attachment and press version files still tied to the fixture (ImpBrandMedia,
 * ImpPlanFile, ImpPressMedia) with those file rows.
 */
trait ImpOrgFixture
{
    use SurveyOrgFixture;

    /** Temp files made by impJpeg(). @var list<string> */
    private array $impTmp = [];

    private function impCleanup(): void
    {
        foreach ($this->impTmp as $f) {
            @unlink($f);
        }
        $this->impTmp = [];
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

        $col = fn (string $sql): array => $this->pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN);

        $albums = $ids($col("SELECT imp_album_id FROM {$p}imp_album
                              WHERE kingdom_id IN ({$k}) OR park_id IN ({$pk}) OR created_by IN ({$m})"));
        $this->pdo->exec("DELETE FROM {$p}imp_album_photo WHERE imp_album_id IN ({$albums}) OR added_by IN ({$m})");
        $this->pdo->exec("DELETE FROM {$p}imp_album WHERE imp_album_id IN ({$albums})");

        // Module file rows a module fixture's own cleanup did not reach (a test
        // that skipped it, or rows the lib wrote under another fixture player):
        // their stored files first, then the rows. DIR_IMP . 'brand/', 'plan/'
        // and 'press/' each belong to one media class.
        $marks = $ids($col("SELECT imp_brand_mark_id FROM {$p}imp_brand_mark
                             WHERE kingdom_id IN ({$k}) OR park_id IN ({$pk}) OR created_by IN ({$m})"));
        $brandWhere = "imp_brand_mark_id IN ({$marks}) OR created_by IN ({$m})";
        $brandMedia = new ImpBrandMedia();
        foreach (array_unique($col("SELECT file_key FROM {$p}imp_brand_mark_file WHERE ({$brandWhere}) AND file_key <> ''")) as $key) {
            $brandMedia->delete((string) $key);
        }
        $this->pdo->exec("DELETE FROM {$p}imp_brand_mark_file WHERE {$brandWhere}");

        $items = $ids($col("SELECT imp_plan_item_id FROM {$p}imp_plan_item
                             WHERE kingdom_id IN ({$k}) OR park_id IN ({$pk}) OR created_by IN ({$m})"));
        $assets = $ids($col("SELECT imp_plan_asset_id FROM {$p}imp_plan_asset
                              WHERE imp_plan_item_id IN ({$items}) OR created_by IN ({$m})"));
        $planFiles = new ImpPlanFile();
        foreach (array_unique($col("SELECT file_key FROM {$p}imp_plan_asset WHERE imp_plan_asset_id IN ({$assets}) AND file_key <> ''")) as $key) {
            $planFiles->delete((string) $key);
        }
        $this->pdo->exec("DELETE FROM {$p}imp_plan_asset_photo WHERE imp_plan_asset_id IN ({$assets})");
        $this->pdo->exec("DELETE FROM {$p}imp_plan_asset WHERE imp_plan_asset_id IN ({$assets})");

        $pressItems = $ids($col("SELECT imp_press_item_id FROM {$p}imp_press_item
                                  WHERE kingdom_id IN ({$k}) OR park_id IN ({$pk}) OR created_by IN ({$m})"));
        $versions = $ids($col("SELECT imp_press_version_id FROM {$p}imp_press_version
                                WHERE imp_press_item_id IN ({$pressItems}) OR uploaded_by IN ({$m})"));
        $pressMedia = new ImpPressMedia();
        foreach (array_unique($col("SELECT file_key FROM {$p}imp_press_version WHERE imp_press_version_id IN ({$versions}) AND file_key <> ''")) as $key) {
            $pressMedia->delete((string) $key);
        }
        $this->pdo->exec("DELETE FROM {$p}imp_press_version_photo WHERE imp_press_version_id IN ({$versions})");
        $this->pdo->exec("DELETE FROM {$p}imp_press_version WHERE imp_press_version_id IN ({$versions})");

        $photos = "SELECT imp_photo_id, file_key FROM {$p}imp_photo
                    WHERE owner_kingdom_id IN ({$k}) OR owner_park_id IN ({$pk}) OR uploader_id IN ({$m})";
        $photoKeys = $this->pdo->query($photos)->fetchAll(PDO::FETCH_KEY_PAIR);
        $photoIds = array_keys($photoKeys);
        if ($photoIds) {
            // The library files of every photo whose row goes (ImpMedia::delete
            // takes the master and all renditions of a key).
            $media = new ImpMedia();
            foreach ($photoKeys as $photoId => $key) {
                if ((string) $key !== '') {
                    $media->delete((string) $key, (int) $photoId);
                }
            }
            $ph = $ids($photoIds);
            foreach (['imp_photo_tag', 'imp_photo_player', 'imp_donation'] as $t) {
                $this->pdo->exec("DELETE FROM {$p}{$t} WHERE imp_photo_id IN ({$ph})");
            }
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

    /** Give $uid a Marketing role at [k,p] directly (test setup only). */
    private function impMember(int $k, int $p, int $uid, string $role = 'member'): void
    {
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'imp_member (kingdom_id, park_id, mundane_id, role, granted_by, granted_at) VALUES (?, ?, ?, ?, 0, NOW())'
        )->execute([$k, $p, $uid, $role]);
    }

    /** A 24x16 temp JPEG (removed by impCleanup); returns its path. */
    private function impJpeg(): string
    {
        $gd = imagecreatetruecolor(24, 16);
        imagefill($gd, 0, 0, imagecolorallocate($gd, 40, 90, 160));
        $f = tempnam(sys_get_temp_dir(), 'imp');
        imagejpeg($gd, $f, 85);
        imagedestroy($gd);
        $this->impTmp[] = $f;
        return $f;
    }

    /**
     * A real library photo at [k,p] uploaded by $uploader through
     * ImpPhoto::create. The uploader needs a role there and IMP must be on.
     */
    private function impPhoto(int $k, int $p, int $uploader, string $title = 'Fixture photo'): int
    {
        $photos = new ImpPhoto();
        $photos->setActor($uploader);
        $r = $photos->create($k, $p, [
            'Title' => $title,
            'Description' => '',
            'CreditRequired' => false,
            'PhotographerIsUploader' => false,
            'PhotographerCredit' => 'Fixture Lens',
            'Attest' => ['permission' => true, 'consent' => true, 'no_minors' => true, 'release' => true],
            'Tags' => [],
        ], $this->impJpeg(), 'image/jpeg');
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        return (int) $r['PhotoId'];
    }
}

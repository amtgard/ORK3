<?php

declare(strict_types=1);

/**
 * Marketing Planner fixture: the IMP org fixture plus removal of every
 * ork_imp_plan_* row tied to the fixture's kingdoms, parks and players.
 * Call planCleanup() from tearDown before tearDownFixture(); it ends with
 * impCleanup(). Planner tasks add their own helpers here.
 *
 * Fill helpers (direct SQL, except planPhoto): planEvent() makes an ork_event
 * row and its occurrence, planChannel() a channel, planItem() a raw item row,
 * planJpeg() a temp JPEG, planPhoto() a real library photo through
 * ImpPhoto::create. planCleanup() also unlinks the stored attachment files of
 * the fixture's assets (ImpPlanFile::delete), the library files of
 * planPhoto() photos and the temp JPEGs, and deletes the fixture players'
 * ork_notification rows of type imp_plan.
 */
trait ImpPlanFixture
{
    use ImpOrgFixture;

    /** Rows and files the plan helpers made. @var array{event: list<int>, photo: array<int, string>, tmp: list<string>, files: list<string>} */
    private array $planFx = ['event' => [], 'photo' => [], 'tmp' => [], 'files' => []];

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
        // Stored attachment files: DIR_IMP . 'plan/{yyyymm}/{file_key}*'.
        $planFiles = new ImpPlanFile();
        $fileKeys = $this->pdo->query(
            "SELECT file_key FROM {$p}imp_plan_asset WHERE imp_plan_asset_id IN ({$assets}) AND file_key <> ''"
        )->fetchAll(PDO::FETCH_COLUMN);
        foreach (array_unique(array_merge($fileKeys, $this->planFx['files'])) as $key) {
            $planFiles->delete((string) $key);
        }
        $this->pdo->exec("DELETE FROM {$p}imp_plan_asset_photo WHERE imp_plan_asset_id IN ({$assets})");
        $this->pdo->exec("DELETE FROM {$p}imp_plan_asset WHERE imp_plan_asset_id IN ({$assets})");
        $this->pdo->exec("DELETE FROM {$p}imp_plan_send WHERE imp_plan_item_id IN ({$items}) OR sent_by IN ({$m})");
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
        $channels = $col("SELECT imp_plan_channel_id FROM {$p}imp_plan_channel WHERE {$scope} OR created_by IN ({$m})");
        $this->pdo->exec("DELETE FROM {$p}imp_plan_connection WHERE imp_plan_channel_id IN ({$channels})");
        $this->pdo->exec("DELETE FROM {$p}imp_plan_channel WHERE {$scope} OR created_by IN ({$m})");
        $this->pdo->exec("DELETE FROM {$p}imp_plan_setting WHERE {$scope}");
        $this->pdo->exec("DELETE FROM {$p}imp_plan_log WHERE {$scope} OR actor_id IN ({$m})");
        $this->pdo->exec("DELETE FROM {$p}imp_plan_dismissal WHERE {$scope} OR dismissed_by IN ({$m})");
        $this->pdo->exec("DELETE FROM {$p}imp_plan_feed WHERE {$scope} OR mundane_id IN ({$m})");

        // Planner bell notices to the fixture's players.
        $this->pdo->exec("DELETE FROM {$p}notification WHERE mundane_id IN ({$m}) AND type = 'imp_plan'");

        // planEvent() rows.
        $ev = $ids($this->planFx['event']);
        $this->pdo->exec("DELETE FROM {$p}event_calendardetail WHERE event_id IN ({$ev})");
        $this->pdo->exec("DELETE FROM {$p}event WHERE event_id IN ({$ev})");

        // Library files of planPhoto() photos, by the key noted at upload, so
        // they go even if the row is already gone.
        if ($this->planFx['photo']) {
            $media = new ImpMedia();
            foreach ($this->planFx['photo'] as $photoId => $key) {
                $media->delete($key, (int) $photoId);
            }
            $this->pdo->exec("DELETE FROM {$p}danger_audit WHERE method_call LIKE 'Imp::%' AND by_whom_id IN ({$m})");
        }
        foreach ($this->planFx['tmp'] as $f) {
            @unlink($f);
        }
        $this->planFx = ['event' => [], 'photo' => [], 'tmp' => [], 'files' => []];

        $this->impCleanup();
    }

    /**
     * An ork_event row at [k,p] and one occurrence. $start / $end: 'Y-m-d' or
     * 'Y-m-d H:i:s' (a bare date is midnight). $type fills
     * ork_event_calendardetail.event_type (null leaves it NULL).
     *
     * @return array{0:int, 1:int} [eventId, detailId]
     */
    private function planEvent(int $k, int $p, string $name, string $start, string $end, string $status = 'published', ?string $type = null): array
    {
        $at = static fn (string $d): string => strlen($d) === 10 ? $d . ' 00:00:00' : $d;
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'event (kingdom_id, park_id, mundane_id, unit_id, name, has_heraldry, status)
             VALUES (?, ?, 0, 0, ?, 0, ?)'
        )->execute([$k, $p, $name, $status]);
        $eventId = $this->planFx['event'][] = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . "event_calendardetail
             (event_id, at_park_id, current, price, event_start, event_end, description, url, url_name, address,
              province, postal_code, city, country, map_url, map_url_name, google_geocode, location, latitude, longitude, event_type)
             VALUES (?, ?, 1, 0, ?, ?, '', '', '', '', '', '', '', '', '', '', '', '', 0, 0, ?)"
        )->execute([$eventId, $p, $at($start), $at($end), $type]);
        return [$eventId, (int) $this->pdo->lastInsertId()];
    }

    /** An active ork_imp_plan_channel row at [k,p]; $platform is an ImpPlanChannel::PLATFORMS key. */
    private function planChannel(int $k, int $p, string $platform, string $name): int
    {
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'imp_plan_channel
             (kingdom_id, park_id, name, platform, created_by, created_at, updated_at)
             VALUES (?, ?, ?, ?, 0, UTC_TIMESTAMP(), UTC_TIMESTAMP())'
        )->execute([$k, $p, $name, $platform]);
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * A raw ork_imp_plan_item row at [k,p] made by $actor (no item rules).
     * $cols overrides any column by name. Defaults: a social draft a week out,
     * untimed; due_utc / overdue_utc follow plan_date (and plan_time when
     * has_time) unless given.
     */
    private function planItem(int $k, int $p, int $actor, array $cols): int
    {
        $date = (string) ($cols['plan_date'] ?? gmdate('Y-m-d', time() + 7 * 86400));
        $time = (string) ($cols['plan_time'] ?? '00:00:00');
        $due = $date . ' ' . (!empty($cols['has_time']) ? (strlen($time) === 5 ? $time . ':00' : $time) : '00:00:00');
        $now = gmdate('Y-m-d H:i:s');
        $row = $cols + [
            'kingdom_id' => $k,
            'park_id' => $p,
            'type' => 'social',
            'title' => 'Plan fixture item',
            'status' => 'draft',
            'plan_date' => $date,
            'due_utc' => $due,
            'overdue_utc' => $due,
            'caption' => '',
            'notes' => '',
            'details' => '{}',
            'created_by' => $actor,
            'created_at' => $now,
            'updated_by' => $actor,
            'updated_at' => $now,
        ];
        foreach (array_keys($row) as $c) {
            if (preg_match('/^[a-z_]+$/', (string) $c) !== 1) {
                throw new InvalidArgumentException('planItem: bad column ' . $c);
            }
        }
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'imp_plan_item (' . implode(', ', array_keys($row)) . ')
             VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')'
        )->execute(array_values($row));
        return (int) $this->pdo->lastInsertId();
    }

    /** A temp JPEG of $w x $h (removed by planCleanup); returns its path. */
    private function planJpeg(int $w = 1080, int $h = 1350): string
    {
        $gd = imagecreatetruecolor($w, $h);
        imagefill($gd, 0, 0, imagecolorallocate($gd, 20, 40, 90));
        imagefilledrectangle($gd, 0, 0, intdiv($w, 2), intdiv($h, 2), imagecolorallocate($gd, 230, 180, 40));
        $f = tempnam(sys_get_temp_dir(), 'impplan');
        imagejpeg($gd, $f, 85);
        imagedestroy($gd);
        $this->planFx['tmp'][] = $f;
        return $f;
    }

    /**
     * A real library photo at [k,p] uploaded by $uploader through
     * ImpPhoto::create. The uploader needs an IMP role there and IMP must be
     * on (impEnable).
     */
    private function planPhoto(int $k, int $p, int $uploader, bool $creditRequired): int
    {
        $n = count($this->planFx['photo']) + 1;
        $photos = new ImpPhoto();
        $photos->setActor($uploader);
        $r = $photos->create($k, $p, [
            'Title' => 'Plan fixture photo ' . $n,
            'Description' => '',
            'CreditRequired' => $creditRequired,
            'PhotographerIsUploader' => false,
            'PhotographerCredit' => 'Plan Lens ' . $n,
            'Attest' => ['permission' => true, 'consent' => true, 'no_minors' => true, 'release' => true],
            'Tags' => [],
        ], $this->planJpeg(240, 160), 'image/jpeg');
        $this->assertSame(0, (int) $r['Status'], 'planPhoto: ' . (string) ($r['Error'] ?? ''));
        $id = (int) $r['PhotoId'];
        $st = $this->pdo->prepare('SELECT file_key FROM ' . DB_PREFIX . 'imp_photo WHERE imp_photo_id = ?');
        $st->execute([$id]);
        $this->planFx['photo'][$id] = (string) $st->fetchColumn();
        return $id;
    }
}

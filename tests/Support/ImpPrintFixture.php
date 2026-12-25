<?php

declare(strict_types=1);

/**
 * Print Studio fixture: the IMP org fixture plus removal of every
 * ork_imp_design* and ork_imp_link* row tied to the fixture's kingdoms, parks and players.
 * Call printCleanup() from tearDown before tearDownFixture(); it ends with
 * impCleanup(). Print tasks add their own helpers here.
 *
 * Fill helpers: printEvent() / printOccurrence() make ork_event and
 * ork_event_calendardetail rows, printParkDay() an ork_parkday row,
 * printMember() an IMP membership, printDesign() a raw ork_imp_design row,
 * printEnableAmtgard() the Amtgard switch for this test only. printCleanup()
 * removes all of them.
 */
trait ImpPrintFixture
{
    use ImpOrgFixture;

    /** Rows the print helpers made. @var array{event: list<int>, parkday: list<int>, amtgard: bool} */
    private array $printFx = ['event' => [], 'parkday' => [], 'amtgard' => false];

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

        $links = "SELECT imp_link_id FROM {$p}imp_link WHERE kingdom_id IN ({$k}) OR park_id IN ({$pk}) OR created_by IN ({$m})";
        $this->pdo->exec("DELETE FROM {$p}imp_link_day WHERE imp_link_id IN ({$links})");
        $this->pdo->exec("DELETE FROM {$p}imp_link WHERE kingdom_id IN ({$k}) OR park_id IN ({$pk}) OR created_by IN ({$m})");

        $ev = $ids($this->printFx['event']);
        $this->pdo->exec("DELETE FROM {$p}event_calendardetail WHERE event_id IN ({$ev})");
        $this->pdo->exec("DELETE FROM {$p}event WHERE event_id IN ({$ev})");
        $pd = $ids($this->printFx['parkday']);
        $this->pdo->exec("DELETE FROM {$p}parkday WHERE parkday_id IN ({$pd})");
        if ($this->printFx['amtgard']) {
            $this->pdo->exec("DELETE FROM {$p}imp_enabled WHERE kingdom_id = 0");
        }
        $this->printFx = ['event' => [], 'parkday' => [], 'amtgard' => false];

        $this->impCleanup();
    }

    /** A date (or datetime) $rel from today: '+10 days' -> 'Y-m-d'; with $time, 'Y-m-d H:i:s'. */
    private static function printDay(string $rel, string $time = ''): string
    {
        $d = date('Y-m-d', (int) strtotime($rel));
        return $time === '' ? $d : $d . ' ' . $time;
    }

    /**
     * An ork_event row and its first occurrence. $o: kingdom, park, name,
     * status ('published'|'draft'), has_heraldry, plus every
     * printOccurrence() key. Returns [eventId, detailId].
     *
     * @return array{0:int, 1:int}
     */
    private function printEvent(array $o): array
    {
        $st = $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'event (kingdom_id, park_id, mundane_id, unit_id, name, has_heraldry, status)
             VALUES (?, ?, 0, 0, ?, ?, ?)'
        );
        $st->execute([
            (int) ($o['kingdom'] ?? 0),
            (int) ($o['park'] ?? 0),
            (string) ($o['name'] ?? 'Print test event ' . bin2hex(random_bytes(3))),
            (int) ($o['has_heraldry'] ?? 0),
            (string) ($o['status'] ?? 'published'),
        ]);
        $eventId = $this->printFx['event'][] = (int) $this->pdo->lastInsertId();
        return [$eventId, $this->printOccurrence($eventId, $o)];
    }

    /**
     * One ork_event_calendardetail row. $o: start / end (relative day like
     * '+10 days', or 'Y-m-d'), start_time / end_time ('HH:MM:SS', default
     * '00:00:00'), price, at_park, address, city, province, description.
     * end defaults to start.
     */
    private function printOccurrence(int $eventId, array $o): int
    {
        $start = self::printDay((string) ($o['start'] ?? '+10 days'), (string) ($o['start_time'] ?? '00:00:00'));
        $end = self::printDay((string) ($o['end'] ?? ($o['start'] ?? '+10 days')), (string) ($o['end_time'] ?? '00:00:00'));
        $st = $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . "event_calendardetail
             (event_id, at_park_id, current, price, event_start, event_end, description, url, url_name, address,
              province, postal_code, city, country, map_url, map_url_name, google_geocode, location, latitude, longitude)
             VALUES (?, ?, 1, ?, ?, ?, ?, '', '', ?, ?, '', ?, '', '', '', '', '', 0, 0)"
        );
        $st->execute([
            $eventId,
            (int) ($o['at_park'] ?? 0),
            (float) ($o['price'] ?? 0),
            $start,
            $end,
            (string) ($o['description'] ?? 'Secret description'),
            (string) ($o['address'] ?? ''),
            (string) ($o['province'] ?? ''),
            (string) ($o['city'] ?? ''),
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * One ork_parkday row. $o: recurrence, week_day, week_of_month,
     * month_day, week_interval, time ('HH:MM:SS'), purpose, description,
     * online, alternate, address, city. The description defaults to a
     * unique text: ork_parkday is unique on (park, week day, month day,
     * purpose, description).
     */
    private function printParkDay(int $parkId, array $o): int
    {
        $st = $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . "parkday
             (park_id, recurrence, week_of_month, week_day, month_day, time, purpose, description,
              alternate_location, online, address, city, province, postal_code, google_geocode,
              latitude, longitude, location, map_url, location_url, start_date, week_interval)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, '', '', '', 0, 0, '', '', '', '2026-01-01', ?)"
        );
        $st->execute([
            $parkId,
            (string) ($o['recurrence'] ?? 'weekly'),
            (int) ($o['week_of_month'] ?? 0),
            (string) ($o['week_day'] ?? 'Saturday'),
            (int) ($o['month_day'] ?? 0),
            (string) ($o['time'] ?? '13:00:00'),
            (string) ($o['purpose'] ?? 'park-day'),
            (string) ($o['description'] ?? 'Day ' . bin2hex(random_bytes(3))),
            (int) ($o['alternate'] ?? 0),
            (int) ($o['online'] ?? 0),
            (string) ($o['address'] ?? ''),
            (string) ($o['city'] ?? ''),
            (int) ($o['week_interval'] ?? 0),
        ]);
        return $this->printFx['parkday'][] = (int) $this->pdo->lastInsertId();
    }

    /** An IMP membership at [k,p]. */
    private function printMember(int $k, int $p, int $uid): void
    {
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . "imp_member (kingdom_id, park_id, mundane_id, role, granted_by, granted_at) VALUES (?, ?, ?, 'member', 0, NOW())"
        )->execute([$k, $p, $uid]);
    }

    /**
     * A raw ork_imp_design row (no doc rules). $o: name, module, status,
     * updated_at ('Y-m-d H:i:s'). Returns the design id.
     */
    private function printDesign(int $k, int $p, int $uid, array $o = []): int
    {
        $at = (string) ($o['updated_at'] ?? date('Y-m-d H:i:s'));
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . "imp_design
             (module, kingdom_id, park_id, name, job, product, layout, doc, status, created_by, created_at, updated_by, updated_at)
             VALUES (?, ?, ?, ?, 'custom', 'letter', 'photo_hero', '{}', ?, ?, ?, ?, ?)"
        )->execute([
            (string) ($o['module'] ?? 'print'), $k, $p, (string) ($o['name'] ?? 'Test design'),
            (string) ($o['status'] ?? 'active'), $uid, $at, $uid, $at,
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    /** Turn IMP on for Amtgard for this test only (cleanup removes the row if this added it). */
    private function printEnableAmtgard(): void
    {
        if ($this->pdo->query('SELECT 1 FROM ' . DB_PREFIX . 'imp_enabled WHERE kingdom_id = 0')->fetchColumn() === false) {
            $this->impEnable(0);
            $this->printFx['amtgard'] = true;
        }
    }
}

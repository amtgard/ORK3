<?php

require_once __DIR__ . '/imp_db.php';

/**
 * Print Studio (IMP suite): the server side of making a flyer. This class
 * answers the fill questions (an ORK event's facts, a park's park days) and
 * the suite hooks (recent designs, park transfer). Layout, painting and PDF
 * writing happen in the browser (imp-print-*.js); saved designs live in
 * ork_imp_design (ImpDesign).
 *
 * Facts are never guessed: a price of 0 is "not entered" (Fee null), a time
 * of 00:00 is "no time" (''), a same-day end is no end (''), and an event's
 * description is never returned. A draft event fills a flyer only for a
 * manager of the event's own scope (Ruling P16).
 */
class ImpPrint
{
    use ImpDb;

    /** Print Studio is live in the suite (ImpSuite::shipped('print')): the studio ('make') and the saved designs ('designs'). */
    public const SUITE_MODULE = 'print';
    public const SUITE_PAGES = [
        'make' => ['label' => 'Make', 'icon' => 'fa-print', 'route' => 'ImpPrint/index'],
        'designs' => ['label' => 'Designs', 'icon' => 'fa-folder-open', 'route' => 'ImpPrint/designs'],
    ];

    public const JOBS = ['recruit', 'event_poster', 'event_handbill', 'table_sign', 'site_sign', 'custom'];

    public const PRODUCTS = ['letter', 'a4', 'tabloid', 'a3', 'half_letter', 'quarter_letter', 'a5', 'a6', 'card_us', 'card_iso'];

    public const LAYOUTS = ['poster', 'photo_hero', 'photo_shape', 'photo_plaque', 'event_card', 'poster_row', 'photo_grid', 'photo_strip', 'photo_ends', 'photo_banners', 'photo_board', 'photo_wall', 'photo_table', 'type_only', 'table_sign', 'site_sign'];

    public const EVENT_LIST_LIMIT = 25;

    public const PARKDAY_LIMIT = 12;

    private const RECENT_MAX = 50;

    private const E_EVENT = 'That event could not be found.';
    private const E_DRAFT = 'This event is still a draft. An officer can publish it, or start the flyer for you.';
    private const E_PARK = 'Park days belong to a park. Switch to your park to use them.';

    private const PURPOSE_ORDER = ['park-day', 'fighter-practice', 'arts-day', 'other'];
    private const WEEKDAY_ORDER = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

    public function __construct()
    {
        global $DB;
        $this->db = $DB;
    }

    // -----------------------------------------------------------------------
    // Fill: events
    // -----------------------------------------------------------------------

    /**
     * Upcoming events for the picker, soonest first: one row per event, its
     * next occurrence starting today or later. Park scope: the park's events;
     * kingdom scope: every event with that kingdom_id; Amtgard: none. Drafts
     * only for managers of [k,p].
     *
     * Payload Events: list of [EventId, DetailId, Name, Start 'Y-m-d',
     * End 'Y-m-d' or '', IsDraft, Place (at-park name, else "city, province")].
     */
    public function events(int $k, int $p, int $limit = self::EVENT_LIST_LIMIT): array
    {
        $gate = $this->gate($k, $p);
        if ($gate !== null) {
            return $gate;
        }
        if ($k === 0 && $p === 0) {
            return $this->ok(['Events' => []]);
        }
        $limit = max(1, min($limit, self::EVENT_LIST_LIMIT));
        $px = DB_PREFIX;
        $where = $p > 0 ? 'e.park_id = :scope' : 'e.kingdom_id = :scope';
        // A lead's role stops at their own group: a kingdom's lead doesn't see its parks' drafts.
        $access = Ork3::$Lib->impaccess;
        $drafts = match (true) {
            $access->isOfficer($this->actor, $k, $p) => '',
            $access->isLead($this->actor, $k, $p) => " AND (e.status <> 'draft' OR e.park_id = {$p})",
            default => " AND e.status <> 'draft'",
        };
        $rows = $this->rows(
            "SELECT e.event_id, e.name, e.status, cd.event_calendardetail_id, cd.event_start, cd.event_end,
                    cd.at_park_id, cd.city, cd.province, ap.name AS at_park_name
               FROM {$px}event e
               JOIN {$px}event_calendardetail cd ON cd.event_id = e.event_id
               LEFT JOIN {$px}park ap ON ap.park_id = cd.at_park_id AND cd.at_park_id > 0
              WHERE {$where}{$drafts}
                AND cd.event_calendardetail_id = (
                    SELECT c2.event_calendardetail_id FROM {$px}event_calendardetail c2
                     WHERE c2.event_id = e.event_id AND c2.event_start >= CURDATE()
                     ORDER BY c2.event_start, c2.event_calendardetail_id LIMIT 1)
              ORDER BY cd.event_start, e.event_id
              LIMIT {$limit}",
            ['scope' => $p > 0 ? $p : $k]
        );
        $out = [];
        foreach ($rows as $r) {
            $start = self::ymd((string) $r['event_start']);
            $place = trim((string) ($r['at_park_name'] ?? ''));
            if ($place === '') {
                $place = implode(', ', array_filter([trim((string) $r['city']), trim((string) $r['province'])], 'strlen'));
            }
            $out[] = [
                'EventId' => (int) $r['event_id'],
                'DetailId' => (int) $r['event_calendardetail_id'],
                'Name' => (string) $r['name'],
                'Start' => $start,
                'End' => self::endDay($start, (string) $r['event_end']),
                'IsDraft' => (string) $r['status'] === 'draft',
                'Place' => $place,
            ];
        }
        return $this->ok(['Events' => $out]);
    }

    /**
     * One event's facts for a flyer (payload Event, print-design §5.1). The
     * occurrence is $detailId when it belongs to the event, else the next
     * one from today, else the latest past one (DetailId 0 when the event
     * has none). Any published event fills; a draft needs a manager of the
     * event's own scope (its park, else [kingdom, 0]). A park event's host
     * kingdom is the park's own kingdom (a transferred park's events still
     * carry the old e.kingdom_id); e.kingdom_id only when the park row is gone.
     */
    public function event(int $k, int $p, int $eventId, int $detailId = 0): array
    {
        $gate = $this->gate($k, $p);
        if ($gate !== null) {
            return $gate;
        }
        $px = DB_PREFIX;
        if ($eventId <= 0 && $detailId > 0) {
            // A link that names only an occurrence.
            $eventId = (int) ($this->row(
                "SELECT event_id FROM {$px}event_calendardetail WHERE event_calendardetail_id = :id",
                ['id' => $detailId]
            )['event_id'] ?? 0);
        }
        $e = $eventId > 0 ? $this->row(
            "SELECT e.event_id, e.kingdom_id, e.park_id, e.name, e.status, e.has_heraldry,
                    pk.name AS park_name, COALESCE(pk.kingdom_id, e.kingdom_id) AS host_kingdom_id, kd.name AS kingdom_name
               FROM {$px}event e
               LEFT JOIN {$px}park pk ON pk.park_id = e.park_id AND e.park_id > 0
               LEFT JOIN {$px}kingdom kd ON kd.kingdom_id = COALESCE(pk.kingdom_id, e.kingdom_id)
                                        AND COALESCE(pk.kingdom_id, e.kingdom_id) > 0
              WHERE e.event_id = :event_id",
            ['event_id' => $eventId]
        ) : null;
        if ($e === null) {
            return $this->fail(self::E_EVENT);
        }
        $isDraft = (string) $e['status'] === 'draft';
        if ($isDraft) {
            $ep = (int) $e['park_id'];
            $ek = (int) $e['host_kingdom_id'];
            if (!Ork3::$Lib->impaccess->isManager($this->actor, $ek, $ep)) {
                return $this->denied(self::E_DRAFT);
            }
        }

        $occ = $this->occurrence($eventId, $detailId);
        $start = $occ === null ? '' : self::ymd((string) $occ['event_start']);
        $end = $occ === null ? '' : self::endDay($start, (string) $occ['event_end']);
        $startTime = $occ === null ? '' : self::hm((string) $occ['event_start']);
        $endTime = $occ === null || self::ymd((string) $occ['event_end']) === '' ? '' : self::hm((string) $occ['event_end']);
        $lastDay = $end !== '' ? $end : $start;
        $price = $occ === null ? 0.0 : (float) $occ['price'];
        $fee = $price > 0 ? round($price, 2) : null;
        $place = [
            'Name' => $occ === null ? '' : trim((string) ($occ['at_park_name'] ?? '')),
            'Address' => $occ === null ? '' : trim((string) $occ['address']),
            'City' => $occ === null ? '' : trim((string) $occ['city']),
            'Province' => $occ === null ? '' : trim((string) $occ['province']),
        ];
        $parkName = (int) $e['park_id'] > 0 ? trim((string) ($e['park_name'] ?? '')) : '';
        $kingdomName = trim((string) ($e['kingdom_name'] ?? ''));
        $hostNames = array_values(array_filter([$parkName, $kingdomName], 'strlen'));
        $next = null;
        if ($occ !== null) {
            $n = $this->row(
                "SELECT event_calendardetail_id, event_start FROM {$px}event_calendardetail
                  WHERE event_id = :event_id
                    AND (event_start > :start OR (event_start = :start2 AND event_calendardetail_id > :id))
                  ORDER BY event_start, event_calendardetail_id LIMIT 1",
                ['event_id' => $eventId, 'start' => $occ['event_start'], 'start2' => $occ['event_start'], 'id' => (int) $occ['event_calendardetail_id']]
            );
            if ($n !== null) {
                $next = ['DetailId' => (int) $n['event_calendardetail_id'], 'Start' => self::ymd((string) $n['event_start'])];
            }
        }

        return $this->ok(['Event' => [
            'EventId' => (int) $e['event_id'],
            'DetailId' => $occ === null ? 0 : (int) $occ['event_calendardetail_id'],
            'Name' => (string) $e['name'],
            'IsDraft' => $isDraft,
            'IsPast' => $lastDay !== '' && $lastDay < date('Y-m-d'),
            'Start' => $start,
            'End' => $end,
            'StartTime' => $startTime,
            'EndTime' => $endTime,
            'Place' => $place,
            'Fee' => $fee,
            'Host' => [
                'Park' => $parkName,
                'Kingdom' => $kingdomName,
                'Line' => $hostNames === [] ? '' : 'Hosted by ' . implode(', ', $hostNames),
            ],
            'QrUrl' => ImpPrintQr::eventUrl($eventId),
            'Heraldry' => (int) $e['has_heraldry'] === 1 ? self::eventHeraldry($eventId) : '',
            'Next' => $next,
            'Snapshot' => [
                'name' => (string) $e['name'],
                'start' => $start,
                'end' => $end,
                'startTime' => $startTime,
                'endTime' => $endTime,
                'place' => implode(', ', array_filter(array_values($place), 'strlen')),
                'fee' => $fee === null ? '' : number_format($fee, 2, '.', ''),
            ],
        ]]);
    }

    // -----------------------------------------------------------------------
    // Fill: park days
    // -----------------------------------------------------------------------

    /**
     * A park's facts and park days (payload Park, print-design §5.1). Park
     * scope only. Days: in-person before online; park-day, fighter-practice,
     * arts-day, other; Monday to Sunday; at most PARKDAY_LIMIT.
     */
    public function park(int $k, int $p): array
    {
        if ($p <= 0) {
            return $this->fail(self::E_PARK);
        }
        $gate = $this->gate($k, $p);
        if ($gate !== null) {
            return $gate;
        }
        $px = DB_PREFIX;
        $park = $this->row("SELECT park_id, name, address, city, province FROM {$px}park WHERE park_id = :p", ['p' => $p]);
        if ($park === null) {
            return $this->fail("That group's Marketing tools could not be found.");
        }
        $purpose = "'" . implode("','", self::PURPOSE_ORDER) . "'";
        $weekday = "'" . implode("','", self::WEEKDAY_ORDER) . "'";
        $limit = self::PARKDAY_LIMIT;
        $rows = $this->rows(
            "SELECT parkday_id, recurrence, week_day, week_of_month, month_day, week_interval, time, purpose,
                    description, online, alternate_location, address, city
               FROM {$px}parkday
              WHERE park_id = :p
              ORDER BY online > 0,
                       FIELD(purpose, {$purpose}) = 0, FIELD(purpose, {$purpose}),
                       FIELD(week_day, {$weekday}) = 0, FIELD(week_day, {$weekday}),
                       parkday_id
              LIMIT {$limit}",
            ['p' => $p]
        );
        $days = [];
        foreach ($rows as $r) {
            $alt = (int) $r['alternate_location'] === 1;
            $days[] = [
                'ParkDayId' => (int) $r['parkday_id'],
                'Recurrence' => (string) $r['recurrence'],
                'WeekDay' => (string) $r['week_day'],
                'WeekOfMonth' => (int) $r['week_of_month'],
                'MonthDay' => (int) $r['month_day'],
                'WeekInterval' => (int) $r['week_interval'],
                'Time' => self::hm('2000-01-01 ' . (string) $r['time']),
                'Purpose' => (string) $r['purpose'],
                'Description' => (string) $r['description'],
                'Online' => (int) $r['online'] === 1,
                'Alternate' => $alt,
                'Place' => $alt ? implode(', ', array_filter([trim((string) $r['address']), trim((string) $r['city'])], 'strlen')) : '',
            ];
        }
        return $this->ok(['Park' => [
            'ParkId' => (int) $park['park_id'],
            'Name' => (string) $park['name'],
            'Address' => (string) $park['address'],
            'City' => (string) $park['city'],
            'Province' => (string) $park['province'],
            'Website' => Ork3::$Lib->impprintqr->parkWebsite($p),
            'OrkUrl' => ImpPrintQr::scopeUrl($k, $p),
            'Days' => $days,
        ]]);
    }

    // -----------------------------------------------------------------------
    // Suite hooks
    // -----------------------------------------------------------------------

    /**
     * The actor's latest saved designs in [k,p], newest first:
     * [Title, UpdatedAt, Route 'ImpPrint/index/<token>&design=<id>'] (no
     * UIR). Empty for anyone who cannot use the scope.
     */
    public function suiteRecent(int $k, int $p, int $limit): array
    {
        if ($this->actor <= 0 || $this->gate($k, $p) !== null) {
            return [];
        }
        $limit = max(1, min($limit, self::RECENT_MAX));
        $px = DB_PREFIX;
        $scope = $p > 0 ? 'd.park_id = :p' : 'd.kingdom_id = :k AND d.park_id = 0';
        $rows = $this->rows(
            "SELECT d.imp_design_id, d.name, d.updated_at
               FROM {$px}imp_design d
              WHERE {$scope} AND d.module = 'print' AND d.status = 'active' AND d.updated_by = :uid
              ORDER BY d.updated_at DESC, d.imp_design_id DESC
              LIMIT {$limit}",
            ($p > 0 ? ['p' => $p] : ['k' => $k]) + ['uid' => $this->actor]
        );
        $token = ImpAccess::scopeToken($k, $p);
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'Title' => (string) $r['name'],
                'UpdatedAt' => (string) $r['updated_at'],
                'Route' => 'ImpPrint/index/' . $token . '&design=' . (int) $r['imp_design_id'],
            ];
        }
        return $out;
    }

    /** How many of the park's design rows still name another kingdom than $newKingdomId. */
    public function suiteParkRows(int $parkId, int $newKingdomId): int
    {
        if ($parkId <= 0) {
            return 0;
        }
        $r = $this->row(
            'SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'imp_design WHERE park_id = :p AND kingdom_id <> :k',
            ['p' => $parkId, 'k' => $newKingdomId]
        );
        return $r === null ? 0 : (int) $r['n'];
    }

    /**
     * Re-home the park's designs (every status) under the new kingdom. Runs
     * inside ImpAccess::onParkTransferred()'s transaction and opens none of
     * its own.
     */
    public function suiteParkTransferred(int $parkId, int $newKingdomId): bool
    {
        if ($parkId <= 0 || $newKingdomId <= 0) {
            return false;
        }
        return $this->exec(
            'UPDATE ' . DB_PREFIX . 'imp_design SET kingdom_id = :k WHERE park_id = :p AND kingdom_id <> :k2',
            ['k' => $newKingdomId, 'p' => $parkId, 'k2' => $newKingdomId]
        );
    }

    // -----------------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------------

    /** null when the actor may use [k,p] (NEED_VIEW); else the refusal envelope. */
    private function gate(int $k, int $p): ?array
    {
        $g = Ork3::$Lib->impaccess->checkScopeAt($this->actor, $k, $p, ImpAccess::NEED_VIEW);
        if ((int) $g['Status'] === 0) {
            return null;
        }
        return ['Status' => (int) $g['Status'], 'Error' => (string) $g['Error']];
    }

    /** The chosen occurrence row (with at_park_name), or null when the event has none. */
    private function occurrence(int $eventId, int $detailId): ?array
    {
        $px = DB_PREFIX;
        $select = "SELECT cd.event_calendardetail_id, cd.event_start, cd.event_end, cd.price, cd.address, cd.city,
                          cd.province, ap.name AS at_park_name
                     FROM {$px}event_calendardetail cd
                     LEFT JOIN {$px}park ap ON ap.park_id = cd.at_park_id AND cd.at_park_id > 0
                    WHERE cd.event_id = :event_id";
        if ($detailId > 0) {
            $own = $this->row($select . ' AND cd.event_calendardetail_id = :id', ['event_id' => $eventId, 'id' => $detailId]);
            if ($own !== null) {
                return $own;
            }
        }
        return $this->row(
            $select . ' AND cd.event_start >= CURDATE() ORDER BY cd.event_start, cd.event_calendardetail_id LIMIT 1',
            ['event_id' => $eventId]
        ) ?? $this->row(
            $select . ' ORDER BY cd.event_start DESC, cd.event_calendardetail_id DESC LIMIT 1',
            ['event_id' => $eventId]
        );
    }

    /** 'Y-m-d' of a stored datetime; '' for an empty or zero date. */
    private static function ymd(string $dt): string
    {
        $d = substr(trim($dt), 0, 10);
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && $d !== '0000-00-00' ? $d : '';
    }

    /** 'H:i' of a stored datetime; '' for 00:00 or no time. */
    private static function hm(string $dt): string
    {
        if (!preg_match('/(\d{2}):(\d{2})(?::\d{2})?$/', trim($dt), $m)) {
            return '';
        }
        $t = $m[1] . ':' . $m[2];
        return $t === '00:00' ? '' : $t;
    }

    /** The end day, or '' when it is empty, the start day, or before it. */
    private static function endDay(string $start, string $endDt): string
    {
        $end = self::ymd($endDt);
        return ($end === '' || $start === '' || $end <= $start) ? '' : $end;
    }

    /** The event's heraldry as a root-relative URL with a cache buster; '' when no file exists. */
    private static function eventHeraldry(int $eventId): string
    {
        if (!defined('DIR_EVENT_HERALDRY') || !defined('HTTP_EVENT_HERALDRY')) {
            return '';
        }
        $name = sprintf('%05d', $eventId);
        $base = (string) parse_url(HTTP_EVENT_HERALDRY, PHP_URL_PATH);
        foreach (['png', 'jpg'] as $ext) {
            $file = DIR_EVENT_HERALDRY . $name . '.' . $ext;
            if (is_file($file)) {
                return $base . $name . '.' . $ext . '?v=' . (int) filemtime($file);
            }
        }
        return '';
    }
}

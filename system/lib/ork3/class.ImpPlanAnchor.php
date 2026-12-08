<?php

require_once __DIR__ . '/imp_plan_base.php';

/**
 * Marketing Planner anchors (planner-design §5.6, spec PL-M4 / PL-M5): the
 * ORK events and park days a scope's calendar is planned around, and the
 * drift a linked item sees when its event moves or is cancelled.
 *
 * Read-only: this class never writes. It reads ork_event,
 * ork_event_calendardetail, ork_park, ork_kingdom, ork_parkday (through
 * ImpPlanSeries) and the scope's own ork_imp_plan_item rows.
 *
 * In every payload EventId is ork_event.event_id and DetailId is the
 * occurrence, ork_event_calendardetail.event_calendardetail_id (Ruling R20).
 *
 * Which events are anchors (design Ruling A19): an event with park_id > 0
 * belongs to that park; with park_id = 0 and kingdom_id > 0 to that kingdom;
 * unit-only events are never anchors. Every calendardetail row is an
 * occurrence (`current` is ignored). Draft events (any status other than
 * 'published') are anchors only for managers of the event's own scope.
 *
 * Not here yet (later tasks): panel, suggest, suggestFromPrevious,
 * addSuggested, shift, skipRemaining, cancellationNotice, quietGroups.
 */
class ImpPlanAnchor
{
    use ImpPlanBase;

    /** Most promotion rows addSuggested() takes in one call. */
    public const MAX_SUGGESTED = 30;

    /** Most anchors one read returns, soonest first. */
    private const LIMIT = 300;

    /** Longest range anchors() reads, in days. */
    private const MAX_SPAN_DAYS = 366;

    /** Item statuses that are finished and never move with their event. */
    private const CLOSED = ['posted', 'done', 'skipped'];

    /** isManager() answers for the actor, keyed "k:p". @var array<string, bool> */
    private array $managerOf = [];

    public function __construct()
    {
        global $DB;
        $this->db = $DB;
    }

    public function setActor(int $uid): void
    {
        $this->actor = $uid;
        $this->managerOf = [];
    }

    // -----------------------------------------------------------------------
    // Public reads
    // -----------------------------------------------------------------------

    /**
     * The anchors on [k,p]'s calendar between $from and $to (Y-m-d, inclusive;
     * an occurrence counts when it overlaps the range).
     *
     * - park: its own events (Source 'own') and the kingdom-level events of
     *   every kingdom on its ladder (Source 'kingdom'; a principality park
     *   sees the principality's and the parent kingdom's);
     * - kingdom / principality: its own kingdom-level events; with $rollup
     *   the events of its parks and of its principalities where IMP is on,
     *   and of their parks (Source 'child');
     * - Amtgard: none; with $rollup the kingdom-level events of kingdoms
     *   where IMP is on (Source 'child').
     *
     * @return array{Status:int, Error:string, Events?:list<array>, ParkDays?:list<array>}
     */
    public function anchors(int $k, int $p, string $from, string $to, bool $rollup = false): array
    {
        $gate = $this->need($k, $p);
        if ($gate['Status'] !== 0) {
            return $gate;
        }
        if (!$this->validDate($from) || !$this->validDate($to) || $to < $from) {
            return $this->fail('Choose a valid date range.');
        }
        if ($this->daysBetween($from, $to) > self::MAX_SPAN_DAYS) {
            return $this->fail('Choose a range of a year or less.');
        }
        return $this->ok([
            'Events' => $this->eventRows($k, $p, $from, $to, $rollup),
            'ParkDays' => $p > 0 ? $this->parkDays($k, $p, $from, $to) : [],
        ]);
    }

    /**
     * For ImpPlanItem: the occurrence as an anchor visible to the actor from
     * [k,p] (no roll-up), in the anchors() Events shape plus Price; null when
     * it is not an anchor there, is gone, or the actor has no role at [k,p].
     */
    public function visibleEvent(int $detailId, int $k, int $p): ?array
    {
        if ($detailId <= 0 || $this->need($k, $p)['Status'] !== 0) {
            return null;
        }
        $rows = $this->eventRows($k, $p, '', '', false, $detailId);
        return $rows[0] ?? null;
    }

    /**
     * For ImpPlanItem::get: how one item row's linked occurrence has drifted
     * since the item was linked or last shifted. No access check: the caller
     * already holds the row.
     *
     * Cancelled: the occurrence or the event row is gone, or the event is a
     * draft now while this item saw it published (anchor_published = 1); a
     * never-published draft is not cancelled.
     * Moved: not cancelled and the occurrence's start date differs from the
     * item's anchor_date; Days = new - old; Old / New are the two dates.
     *
     * @return array{Moved:bool, Days:int, Cancelled:bool, Old:string, New:string}
     */
    public function drift(array $itemRow): array
    {
        $quiet = ['Moved' => false, 'Days' => 0, 'Cancelled' => false, 'Old' => '', 'New' => ''];
        $detailId = (int) ($itemRow['event_calendardetail_id'] ?? 0);
        if ($detailId <= 0) {
            return $quiet;
        }
        $r = $this->row(
            'SELECT d.event_start, e.event_id AS live_event_id, e.status
               FROM ' . DB_PREFIX . 'event_calendardetail d
               LEFT JOIN ' . DB_PREFIX . 'event e ON e.event_id = d.event_id
              WHERE d.event_calendardetail_id = :d',
            ['d' => $detailId]
        );
        $old = (string) ($itemRow['anchor_date'] ?? '');
        if ($r === null || (int) ($r['live_event_id'] ?? 0) <= 0) {
            return ['Cancelled' => true, 'Old' => $old] + $quiet;
        }
        if ((string) $r['status'] !== 'published' && (int) ($itemRow['anchor_published'] ?? 0) === 1) {
            return ['Cancelled' => true, 'Old' => $old] + $quiet;
        }
        $new = substr((string) $r['event_start'], 0, 10);
        if (!$this->validDate($old) || !$this->validDate($new) || $old === $new) {
            return ['Old' => $old, 'New' => $new] + $quiet;
        }
        return ['Moved' => true, 'Days' => $this->daysBetween($old, $new), 'Cancelled' => false, 'Old' => $old, 'New' => $new];
    }

    /**
     * Facts about one visible occurrence for the caption Insert menu:
     * Name, DateLabel ("Saturday, March 7"), Place, Price ('' when free,
     * else "$12.00"), Url and GroupName (the scope's name).
     *
     * @return array{Status:int, Error:string, Facts?:array{Name:string, DateLabel:string, Place:string, Price:string, Url:string, GroupName:string}}
     */
    public function eventFacts(int $detailId, int $k, int $p): array
    {
        $gate = $this->need($k, $p);
        if ($gate['Status'] !== 0) {
            return $gate;
        }
        $e = $this->visibleEvent($detailId, $k, $p);
        if ($e === null) {
            return $this->fail('That event could not be found.');
        }
        $ts = strtotime($e['Start']);
        return $this->ok(['Facts' => [
            'Name' => $e['Name'],
            'DateLabel' => $ts === false ? '' : date('l, F j', $ts),
            'Place' => $e['Place'],
            'Price' => $e['Price'] > 0 ? '$' . number_format($e['Price'], 2) : '',
            'Url' => $e['Url'],
            'GroupName' => $this->scopeName($k, $p),
        ]]);
    }

    /**
     * The scope's own events starting within $days of today (UTC) that no
     * item of this scope is linked to yet (empty month, getting started, hub).
     *
     * @return array{Status:int, Error:string, Events?:list<array{DetailId:int, EventId:int, Name:string, Start:string, Place:string}>}
     */
    public function unplanned(int $k, int $p, int $days = 30, ?string $nowUtc = null): array
    {
        $gate = $this->need($k, $p);
        if ($gate['Status'] !== 0) {
            return $gate;
        }
        $days = max(1, min(self::MAX_SPAN_DAYS, $days));
        $today = substr($this->nowUtc($nowUtc), 0, 10);
        $to = gmdate('Y-m-d', strtotime($today . ' 00:00:00 UTC') + $days * 86400);
        $out = [];
        foreach ($this->eventRows($k, $p, $today, $to, false, 0, true) as $e) {
            if ($e['Linked'] > 0 || substr($e['Start'], 0, 10) < $today) {
                continue;
            }
            $out[] = [
                'DetailId' => $e['DetailId'],
                'EventId' => $e['EventId'],
                'Name' => $e['Name'],
                'Start' => $e['Start'],
                'Place' => $e['Place'],
            ];
        }
        return $this->ok(['Events' => $out]);
    }

    /**
     * How many of [k,p]'s items are linked to each event (any occurrence, any
     * status): [eventId => n], every requested id present. [] when the actor
     * has no view access at [k,p].
     *
     * @param list<int> $eventIds
     * @return array<int, int>
     */
    public function plannedCounts(int $k, int $p, array $eventIds): array
    {
        if ($this->need($k, $p)['Status'] !== 0) {
            return [];
        }
        $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', $eventIds), static fn (int $id): bool => $id > 0))), 0, 500);
        if ($ids === []) {
            return [];
        }
        $out = array_fill_keys($ids, 0);
        $rows = $this->rows(
            'SELECT event_id, COUNT(*) AS n FROM ' . DB_PREFIX . 'imp_plan_item
              WHERE kingdom_id = :k AND park_id = :p AND event_id IN (' . implode(',', $ids) . ')
              GROUP BY event_id',
            ['k' => $k, 'p' => $p]
        );
        foreach ($rows as $r) {
            $out[(int) $r['event_id']] = (int) $r['n'];
        }
        return $out;
    }

    // -----------------------------------------------------------------------
    // Event rows
    // -----------------------------------------------------------------------

    /**
     * Anchor rows for [k,p]: within [$from,$to] when both are set, or the one
     * occurrence $detailId. $ownOnly keeps Source 'own'. Soonest first, at
     * most LIMIT, drafts only for managers of the event's scope, with Linked
     * and Moved for [k,p]'s items.
     *
     * @return list<array>
     */
    private function eventRows(int $k, int $p, string $from, string $to, bool $rollup, int $detailId = 0, bool $ownOnly = false): array
    {
        $sources = $this->sources($k, $p, $rollup && $p === 0);
        $where = [];
        $bind = [];
        if ($detailId > 0) {
            $where[] = 'd.event_calendardetail_id = :d';
            $bind['d'] = $detailId;
        } else {
            $where[] = 'd.event_start < DATE_ADD(:to, INTERVAL 1 DAY) AND d.event_end >= :from';
            $bind['from'] = $from;
            $bind['to'] = $to;
        }
        $byDetail = [];
        foreach ($sources as $source => $cond) {
            if ($ownOnly && $source !== 'own') {
                continue;
            }
            $rows = $this->rows(
                'SELECT d.event_calendardetail_id, d.event_id, d.event_start, d.event_end, d.price, d.city, d.province,
                        d.event_type, e.name, e.status, e.kingdom_id, e.park_id,
                        ep.kingdom_id AS park_kingdom_id, ep.name AS park_name,
                        ap.name AS host_name, ek.name AS kingdom_name
                   FROM ' . DB_PREFIX . 'event_calendardetail d
                   JOIN ' . DB_PREFIX . 'event e ON e.event_id = d.event_id
                   LEFT JOIN ' . DB_PREFIX . 'park ep ON ep.park_id = e.park_id AND e.park_id > 0
                   LEFT JOIN ' . DB_PREFIX . 'park ap ON ap.park_id = d.at_park_id AND d.at_park_id > 0
                   LEFT JOIN ' . DB_PREFIX . 'kingdom ek ON ek.kingdom_id = e.kingdom_id
                  WHERE ' . implode(' AND ', $where) . ' AND (' . $cond . ')
                  ORDER BY d.event_start, d.event_calendardetail_id
                  LIMIT ' . self::LIMIT,
                $bind
            );
            foreach ($rows as $r) {
                $id = (int) $r['event_calendardetail_id'];
                if (isset($byDetail[$id])) {
                    continue;
                }
                $draft = (string) $r['status'] !== 'published';
                if ($draft && !$this->managesEventScope($r)) {
                    continue;
                }
                $byDetail[$id] = $this->shape($r, $source, $draft);
            }
        }
        $events = array_values($byDetail);
        usort($events, static fn (array $a, array $b): int => [$a['Start'], $a['DetailId']] <=> [$b['Start'], $b['DetailId']]);
        $events = array_slice($events, 0, self::LIMIT);
        return $this->withLinks($k, $p, $events);
    }

    /**
     * SQL conditions on `e` / `ep` per Source for [k,p]. Every id is an int
     * the lib resolved, inlined as such.
     *
     * @return array<string, string> source => condition
     */
    private function sources(int $k, int $p, bool $rollup): array
    {
        $in = static fn (array $ids): string => implode(',', array_map('intval', $ids ?: [-1]));
        if ($p > 0) {
            $kingdoms = [];
            foreach (Ork3::$Lib->impaccess->ancestors($k, $p) as [$ak, $ap]) {
                if ((int) $ak > 0 && (int) $ap === 0) {
                    $kingdoms[] = (int) $ak;
                }
            }
            return [
                'own' => 'e.park_id = ' . $p,
                'kingdom' => 'e.park_id = 0 AND e.kingdom_id IN (' . $in(array_unique($kingdoms)) . ')',
            ];
        }
        if ($k > 0) {
            $out = ['own' => 'e.park_id = 0 AND e.kingdom_id = ' . $k];
            if ($rollup) {
                $children = $this->enabledPrincipalities($k);
                $out['child'] = '(e.park_id > 0 AND COALESCE(ep.kingdom_id, e.kingdom_id) IN (' . $in(array_merge([$k], $children)) . '))'
                    . ' OR (e.park_id = 0 AND e.kingdom_id IN (' . $in($children) . '))';
            }
            return $out;
        }
        if (!$rollup) {
            return [];
        }
        return [
            'child' => 'e.park_id = 0 AND e.kingdom_id > 0 AND e.kingdom_id IN (SELECT kingdom_id FROM ' . DB_PREFIX . 'imp_enabled)',
        ];
    }

    /** Principalities directly under kingdom $k where IMP is on. @return list<int> */
    private function enabledPrincipalities(int $k): array
    {
        $rows = $this->rows(
            'SELECT k.kingdom_id FROM ' . DB_PREFIX . 'kingdom k
               JOIN ' . DB_PREFIX . 'imp_enabled en ON en.kingdom_id = k.kingdom_id
              WHERE k.parent_kingdom_id = :k AND k.kingdom_id <> :k2',
            ['k' => $k, 'k2' => $k]
        );
        return array_map(static fn (array $r): int => (int) $r['kingdom_id'], $rows);
    }

    /** The actor manages the event's own scope (a park event with kingdom_id 0 uses the park's kingdom). */
    private function managesEventScope(array $r): bool
    {
        $ep = (int) $r['park_id'];
        $ek = $ep > 0 ? (int) ($r['park_kingdom_id'] ?? 0) : (int) $r['kingdom_id'];
        if ($ep > 0 && $ek <= 0) {
            $ek = (int) $r['kingdom_id'];
        }
        $key = $ek . ':' . $ep;
        if (!isset($this->managerOf[$key])) {
            $this->managerOf[$key] = $this->isManagerHere($ek, $ep);
        }
        return $this->managerOf[$key];
    }

    /** One anchor in the public shape (Linked / Moved filled by withLinks). */
    private function shape(array $r, string $source, bool $draft): array
    {
        $start = (string) $r['event_start'];
        $end = (string) $r['event_end'];
        $host = trim((string) ($r['host_name'] ?? ''));
        $place = $host !== ''
            ? $host
            : implode(', ', array_filter([trim((string) $r['city']), trim((string) $r['province'])], static fn (string $s): bool => $s !== ''));
        $sourceName = '';
        if ($source === 'kingdom') {
            $sourceName = (string) ($r['kingdom_name'] ?? '');
        } elseif ($source === 'child') {
            $sourceName = (int) $r['park_id'] > 0 ? (string) ($r['park_name'] ?? '') : (string) ($r['kingdom_name'] ?? '');
        }
        $eventId = (int) $r['event_id'];
        $detailId = (int) $r['event_calendardetail_id'];
        return [
            'DetailId' => $detailId,
            'EventId' => $eventId,
            'Name' => (string) $r['name'],
            'Start' => $start,
            'End' => $end,
            'MultiDay' => substr($start, 0, 10) !== substr($end, 0, 10) && $end > $start,
            'Place' => $place,
            'Url' => (defined('UIR') ? UIR : '') . 'Event/detail/' . $eventId . '/' . $detailId,
            'Type' => (string) ($r['event_type'] ?? ''),
            'Draft' => $draft,
            'Source' => $source,
            'SourceName' => $sourceName,
            'Linked' => 0,
            'Moved' => false,
            'Price' => (float) $r['price'],
        ];
    }

    /**
     * Fill Linked (items of [k,p] linked to the occurrence) and Moved (some
     * open linked item's anchor_date differs from the start date; never for
     * a draft some item saw published, which reads as cancelled).
     */
    private function withLinks(int $k, int $p, array $events): array
    {
        if ($events === []) {
            return [];
        }
        $ids = implode(',', array_map(static fn (array $e): int => (int) $e['DetailId'], $events));
        $closed = "'" . implode("','", self::CLOSED) . "'";
        $rows = $this->rows(
            'SELECT i.event_calendardetail_id AS did, COUNT(*) AS n,
                    MAX(CASE WHEN i.status NOT IN (' . $closed . ') AND i.anchor_date <> DATE(d.event_start) THEN 1 ELSE 0 END) AS moved,
                    MAX(i.anchor_published) AS seen
               FROM ' . DB_PREFIX . 'imp_plan_item i
               JOIN ' . DB_PREFIX . 'event_calendardetail d ON d.event_calendardetail_id = i.event_calendardetail_id
              WHERE i.kingdom_id = :k AND i.park_id = :p AND i.event_calendardetail_id IN (' . $ids . ')
              GROUP BY i.event_calendardetail_id',
            ['k' => $k, 'p' => $p]
        );
        $by = [];
        foreach ($rows as $r) {
            $by[(int) $r['did']] = $r;
        }
        foreach ($events as &$e) {
            $r = $by[$e['DetailId']] ?? null;
            if ($r === null) {
                continue;
            }
            $e['Linked'] = (int) $r['n'];
            $e['Moved'] = (int) $r['moved'] === 1 && !($e['Draft'] && (int) $r['seen'] === 1);
        }
        unset($e);
        return $events;
    }

    // -----------------------------------------------------------------------
    // Park days
    // -----------------------------------------------------------------------

    /**
     * The park's park days in range: [{ParkdayId, Date, Time, Purpose,
     * HasSeries}]. Dates come from ImpPlanSeries::parkDayDates, which owns
     * the ork_parkday recurrence rules; until that class is present the list
     * is empty.
     *
     * @return list<array{ParkdayId:int, Date:string, Time:string, Purpose:string, HasSeries:bool}>
     */
    private function parkDays(int $k, int $p, string $from, string $to): array
    {
        if (!class_exists('ImpPlanSeries') || !method_exists('ImpPlanSeries', 'parkDayDates')) {
            return [];
        }
        $series = new ImpPlanSeries();
        if (method_exists($series, 'setActor')) {
            $series->setActor($this->actor);
        }
        $dates = $series->parkDayDates($p, $from, $to);
        if (!is_array($dates)) {
            return [];
        }
        $withSeries = [];
        foreach ($this->rows(
            'SELECT DISTINCT parkday_id FROM ' . DB_PREFIX . 'imp_plan_series
              WHERE kingdom_id = :k AND park_id = :p AND parkday_id > 0 AND active = 1',
            ['k' => $k, 'p' => $p]
        ) as $r) {
            $withSeries[(int) $r['parkday_id']] = true;
        }
        $out = [];
        foreach ($dates as $d) {
            if (!is_array($d)) {
                continue;
            }
            $id = (int) ($d['ParkdayId'] ?? $d['parkday_id'] ?? 0);
            $date = (string) ($d['Date'] ?? $d['date'] ?? '');
            if ($id <= 0 || !$this->validDate($date)) {
                continue;
            }
            $out[] = [
                'ParkdayId' => $id,
                'Date' => $date,
                'Time' => (string) ($d['Time'] ?? $d['time'] ?? ''),
                'Purpose' => (string) ($d['Purpose'] ?? $d['purpose'] ?? ''),
                'HasSeries' => isset($withSeries[$id]),
            ];
        }
        return $out;
    }

    // -----------------------------------------------------------------------
    // Dates
    // -----------------------------------------------------------------------

    /** Whole days from $a to $b (both Y-m-d); negative when $b is earlier. */
    private function daysBetween(string $a, string $b): int
    {
        $da = new DateTimeImmutable($a . ' 00:00:00', new DateTimeZone('UTC'));
        $db = new DateTimeImmutable($b . ' 00:00:00', new DateTimeZone('UTC'));
        return (int) $da->diff($db)->format('%r%a');
    }
}

<?php

require_once __DIR__ . '/imp_plan_base.php';

/**
 * Marketing Planner anchors (planner-design §5.6, spec PL-M4 / PL-M5): the
 * ORK events and park days a scope's calendar is planned around, and the
 * drift a linked item sees when its event moves or is cancelled.
 *
 * Reads ork_event, ork_event_calendardetail, ork_park, ork_kingdom,
 * ork_parkday (through ImpPlanSeries), ork_attendance and the scope's own
 * ork_imp_plan_* rows. Promotion planning (panel, suggest, addSuggested,
 * shift, skipRemaining, cancellationNotice) writes only the scope's own
 * items: new ones through ImpPlanItem::create, status changes through
 * ImpPlanItem::setStatus, and the shift / anchor_published columns here.
 * Suggestions are never created automatically: nothing is written until
 * addSuggested() is called with the rows the user ticked.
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
 * Reuse (PL-S4): suggestFromPrevious() offers last occurrence's plan as
 * suggestions; quiet groups (PL-S8): quietGroups() names the child scopes
 * of a kingdom or of Amtgard that have gone quiet or have an event with no
 * plan.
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

    /** Days ahead quietGroups() looks for a child's planned items. */
    public const QUIET_DAYS = 14;

    /** Days ahead quietGroups() looks for a child's events without a plan. */
    public const EVENT_NO_PLAN_DAYS = 30;

    /** Most EventNoPlan rows quietGroups() returns. */
    private const EVENT_NO_PLAN_MAX = 100;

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
     * A draft event's date is not shown to an actor who does not manage the
     * event's own scope: Moved false, New ''.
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
        $r = $this->liveOccurrence($detailId);
        $old = (string) ($itemRow['anchor_date'] ?? '');
        if ($r === null || (int) ($r['live_event_id'] ?? 0) <= 0) {
            return ['Cancelled' => true, 'Old' => $old] + $quiet;
        }
        if ((string) $r['status'] !== 'published' && (int) ($itemRow['anchor_published'] ?? 0) === 1) {
            return ['Cancelled' => true, 'Old' => $old] + $quiet;
        }
        if ($this->hidesDraftDate($r)) {
            return ['Old' => $old] + $quiet;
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
     * "Start from an idea" for a post dated $date: the ideas ImpPlanIdea can
     * fill from the linked event ($detailId, 0 = none), this park's park day
     * ($parkdayId, 0 = the next one after $date), the group and its brand
     * hashtags. Need view. An event that is no longer visible counts as none.
     *
     * @return array{Status:int, Error:string, Ideas?:list<array<string, string>>}
     */
    public function ideas(int $k, int $p, string $date, int $detailId = 0, int $parkdayId = 0): array
    {
        $gate = $this->need($k, $p);
        if ($gate['Status'] !== 0) {
            return $gate;
        }
        if (!$this->validDate($date)) {
            $date = substr($this->nowUtc(), 0, 10);
        }
        $event = $detailId > 0 ? $this->visibleEvent($detailId, $k, $p) : null;
        $facts = $this->ideaFacts($event, $k, $p, $date, $parkdayId);
        return $this->ok(['Ideas' => ImpPlanIdea::listing($facts, $this->brandTags($k, $p))]);
    }

    /**
     * What a post about one park day starts with: its title, a caption that
     * changes from week to week, and the day it goes out (the park-day
     * template's lead time ahead, never before $today). Need view; null when
     * this park has no such park day on $day.
     *
     * @return array{Title:string, Caption:string, Date:string}|null
     */
    public function parkdayPost(int $k, int $p, int $parkdayId, string $day, string $today): ?array
    {
        if ($p <= 0 || $parkdayId <= 0 || !$this->validDate($day) || $this->need($k, $p)['Status'] !== 0) {
            return null;
        }
        $facts = $this->ideaFacts(null, $k, $p, $day, $parkdayId);
        if (($facts['meet_date'] ?? '') !== ImpPlanIdea::dayLabel($day)) {
            return null;
        }
        $row = ImpPlanTemplate::TEMPLATES['parkday'][0];
        return [
            'Title' => ImpPlanTemplate::title($row['title'], ['park' => $facts['group'], 'weekday' => $facts['meet_day']]),
            'Caption' => ImpPlanIdea::parkdayCaption(intdiv((int) strtotime($day . ' 00:00:00 UTC'), 7 * 86400), $facts, $this->brandTags($k, $p)),
            'Date' => max($today, $this->addDays($day, (int) $row['offset'])),
        ];
    }

    /** The ImpPlanIdea facts for a post at [k,p] dated $date. A draft event's page is not public, so its link is left out. @return array<string, string> */
    private function ideaFacts(?array $event, int $k, int $p, string $date, int $parkdayId = 0): array
    {
        $facts = ['group' => $this->scopeName($k, $p)];
        if ($event !== null) {
            $facts += ImpPlanIdea::eventFacts(
                (string) $event['Name'],
                (string) $event['Start'],
                (string) $event['End'],
                (string) $event['PlacePrep'],
                (string) $event['Place'],
                (float) $event['Price'],
                $event['Draft'] ? '' : (string) $event['Url']
            );
        }
        if ($p > 0) {
            $series = new ImpPlanSeries();
            $series->setActor($this->actor);
            $facts += $series->parkdayFacts($p, $date, $parkdayId);
        }
        return $facts;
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
    // Promotion planning (PL-M4 / PL-M5)
    // -----------------------------------------------------------------------

    /**
     * The anchor panel for one occurrence at [k,p]. Need view; the occurrence
     * must be an anchor here, or have items of this scope linked to it (so a
     * deleted or unpublished event still opens).
     *
     * Panel: Event (the anchor row plus Price, or null when it is not visible
     * any more), AnchorName, Items (chips of this scope's linked items),
     * Moved (null | {Old, New, Days, Count}), ShiftDays, ShiftCount,
     * Cancelled, OpenCount, Previous (null | {DetailId, Date, Items,
     * RetroNote}), Attendance (null | int, after the event's end) and
     * Templates ([{Key, Label}]).
     *
     * Viewing a published event marks this scope's linked items as having
     * seen it published (anchor_published = 1), so a later unpublish reads
     * as a cancellation.
     *
     * @return array{Status:int, Error:string, Panel?:array}
     */
    public function panel(int $detailId, int $k, int $p, ?string $nowUtc = null): array
    {
        $ctx = $this->context($detailId, $k, $p);
        if (isset($ctx['Status'])) {
            return $ctx;
        }
        $now = $this->nowUtc($nowUtc);
        $event = $ctx['Event'];
        $linked = $ctx['Linked'];

        if ($event !== null && !$event['Draft'] && $linked !== []) {
            $this->exec(
                'UPDATE ' . DB_PREFIX . 'imp_plan_item SET anchor_published = 1
                  WHERE kingdom_id = :k AND park_id = :p AND event_calendardetail_id = :d AND anchor_published = 0',
                ['k' => $k, 'p' => $p, 'd' => $detailId]
            );
        }

        $moved = $ctx['Cancelled'] ? null : $this->movedOf($linked, $ctx['NewDate']);
        $open = array_filter($linked, static fn (array $r): bool => !in_array((string) $r['status'], self::CLOSED, true));

        $attendance = $this->attendanceOf($detailId, $event, $now);
        return $this->ok(['Panel' => [
            'Event' => $event,
            'AnchorName' => $ctx['Name'],
            'Items' => $this->chipsOf($detailId, $k, $p, $linked, $now),
            'Moved' => $moved,
            'ShiftDays' => $moved === null ? 0 : $moved['Days'],
            'ShiftCount' => $moved === null ? 0 : $moved['Count'],
            'Cancelled' => $ctx['Cancelled'],
            'OpenCount' => count($open),
            'Previous' => $this->previousOf($detailId, $k, $p, $ctx),
            'Attendance' => $attendance,
            'FirstTimers' => $attendance === null ? null : $this->firstTimersOf($detailId),
            'LastTime' => $attendance === null ? null : $this->lastTimeOf((int) $ctx['EventId'], (string) $event['Start']),
            'Templates' => self::templateList(),
        ]]);
    }

    /**
     * A promotion timeline for one visible occurrence: suggestions only,
     * nothing is written. $templateKey '' picks one from the event's type and
     * length (ImpPlanTemplate::pick). Kingdom-only rows are dropped at a park.
     *
     * Rows, by date (ImpPlanTemplate::schedule: a plan that starts late has
     * its must-do rows moved up to today): Key, Offset (= OffsetDays, from
     * the event start), OffsetLabel, Date, Caption (the starter caption a
     * post begins with; '' for other work), Late (moved up), Crowded (a moved
     * post took this post's day), Time ('' = the scope's default post time), Type, Title,
     * SizeKey, ChannelIds (the hint resolved against the scope's active
     * channels), ChannelHint, AskShare, TooLate (Date before today in $tz —
     * the zone addSuggested checks dates against, so a row offered as not
     * too late is never refused as past; UTC when $tz is '' or unknown) and
     * Exists (this scope already has an item for the occurrence with that
     * key). The client pre-ticks rows that are none of TooLate, Exists and
     * Crowded, and passes addSuggested the same $tz.
     *
     * @return array{Status:int, Error:string, Template?:string, Templates?:list<array>, Rows?:list<array>}
     */
    public function suggest(int $detailId, int $k, int $p, string $templateKey = '', ?string $nowUtc = null, string $tz = ''): array
    {
        $gate = $this->need($k, $p);
        if ($gate['Status'] !== 0) {
            return $gate;
        }
        $event = $this->visibleEvent($detailId, $k, $p);
        if ($event === null) {
            return $this->fail('That event could not be found.');
        }
        $templateKey = trim($templateKey);
        if ($templateKey === '') {
            $templateKey = ImpPlanTemplate::pick((string) $event['Type'], (bool) $event['MultiDay']);
        } elseif (!isset(self::templateLabels()[$templateKey])) {
            return $this->fail('Choose a timeline.');
        }
        $today = $this->todayIn($this->nowUtc($nowUtc), $this->zone($tz));
        $start = substr((string) $event['Start'], 0, 10);
        $vars = $this->titleVars($event, $k, $p);
        $channels = $this->activeChannels($k, $p);
        $existing = $this->existingKeys($detailId, $k, $p);
        $tags = $this->brandTags($k, $p);

        $rows = [];
        foreach (ImpPlanTemplate::schedule(ImpPlanTemplate::rows($templateKey, $p > 0), $start, substr((string) $event['End'], 0, 10), $today) as $t) {
            $date = $t['date'];
            $offset = $this->daysBetween($start, $date);
            $rows[] = [
                'Key' => (string) $t['key'],
                'Offset' => $offset,
                'OffsetDays' => $offset,
                'OffsetLabel' => $date === $today ? 'Today' : ImpPlanTemplate::offsetLabel($offset > 0 ? (int) $t['offset'] : $offset),
                'Date' => $date,
                'Caption' => ImpPlanIdea::timelineCaption((string) $t['key'], $this->ideaFacts($event, $k, $p, $date), $tags),
                'Late' => $t['late'],
                'Crowded' => $t['crowded'],
                'Time' => (string) $t['time'],
                'Type' => (string) $t['type'],
                'Title' => ImpPlanTemplate::title(ImpPlanTemplate::titlePattern($t, $t['late']), $vars),
                'SizeKey' => (string) $t['size'],
                'ChannelIds' => ImpPlanTemplate::resolveChannels((string) $t['channels'], $channels),
                'ChannelHint' => (string) $t['channels'],
                'AskShare' => $p === 0 && (bool) $t['ask_share'],
                'TooLate' => $t['past'],
                'Exists' => isset($existing[(string) $t['key']]),
            ];
        }
        return $this->ok([
            'Template' => $templateKey,
            'Templates' => self::templateList(),
            'Rows' => $rows,
        ]);
    }

    /**
     * Create the promotion rows the user ticked, linked to the occurrence.
     * Need view; the occurrence must be visible from [k,p]. $rows (1 to
     * MAX_SUGGESTED): {Key, Date, Time, ChannelIds[], Title?}. The server
     * looks every Key up again — a template row this scope may use, or
     * 'prev.{itemId}', an item of this scope linked to another occurrence of
     * the same event — and takes the type, default title, size, hints,
     * details and AskShare from there; the client gives only the date, time,
     * channels and an edited title. A Date before today (in $tz) is refused:
     * the calendar never fills with items that are overdue on arrival.
     *
     * Every row is checked before anything is written, and the items are
     * created through ImpPlanItem::create (the same validation) in one
     * transaction: any refusal writes nothing. A key this scope already has
     * for the occurrence is skipped, not duplicated. Each item is a Draft
     * (To do for other work), assigned to the actor, starting from the
     * ImpPlanIdea caption or notes for its key, and timed (the row's time,
     * else the template's, else the scope's default post time; no time when
     * that has already gone by today), with template_key = Key.
     *
     * @return array{Status:int, Error:string, Created?:int, ItemIds?:list<int>}
     */
    public function addSuggested(int $detailId, int $k, int $p, array $rows, string $tz): array
    {
        $gate = $this->need($k, $p);
        if ($gate['Status'] !== 0) {
            return $gate;
        }
        $event = $this->visibleEvent($detailId, $k, $p);
        if ($event === null) {
            return $this->fail('That event could not be found.');
        }
        if ($rows === []) {
            return $this->fail('Tick at least one item to add.');
        }
        if (count($rows) > self::MAX_SUGGESTED) {
            return $this->fail('Add up to ' . self::MAX_SUGGESTED . ' items at a time.');
        }
        $zone = $this->zone($tz);
        $today = $this->todayIn($this->nowUtc(), $zone);
        $vars = $this->titleVars($event, $k, $p);
        $templates = $this->templateRowsFor($p);
        $activeIds = array_map(static fn (array $c): int => (int) $c['ChannelId'], $this->activeChannels($k, $p));
        $existing = $this->existingKeys($detailId, $k, $p);
        $defaultTime = $this->defaultTime($k, $p);
        $nowTime = (new DateTimeImmutable($this->nowUtc(), new DateTimeZone('UTC')))->setTimezone($zone)->format('H:i');
        $start = substr((string) $event['Start'], 0, 10);
        $owner = $this->ownerHere($k, $p);
        $tags = $this->brandTags($k, $p);

        $inputs = [];
        foreach (array_values($rows) as $i => $r) {
            $n = $i + 1;
            if (!is_array($r) || !is_string($r['Key'] ?? null)) {
                return $this->fail('Row ' . $n . ': choose an item from the timeline.');
            }
            $key = trim($r['Key']);
            $source = $templates[$key] ?? $this->previousItemRow($key, (int) $event['EventId'], $detailId, $k, $p);
            if ($source === null) {
                return $this->fail('Row ' . $n . ': that timeline item is not available here.');
            }
            $date = is_string($r['Date'] ?? null) ? trim($r['Date']) : '';
            if (!$this->validDate($date)) {
                return $this->fail('Row ' . $n . ': choose a date.');
            }
            if ($date < $today) {
                return $this->fail('Row ' . $n . ': that date has passed. Choose today or later.');
            }
            $time = is_string($r['Time'] ?? null) ? trim($r['Time']) : '';
            if ($time !== '' && !$this->validTime($time)) {
                return $this->fail('Row ' . $n . ': choose a valid time.');
            }
            $ids = $r['ChannelIds'] ?? [];
            if (!is_array($ids)) {
                return $this->fail('Row ' . $n . ': unknown channel.');
            }
            $channelIds = [];
            foreach ($ids as $id) {
                if (!is_numeric($id) || !in_array((int) $id, $activeIds, true)) {
                    return $this->fail('Row ' . $n . ': unknown channel.');
                }
                $channelIds[(int) $id] = true;
            }
            if (isset($existing[$key]) || isset($inputs[$key])) {
                continue;   // already planned for this occurrence: never a duplicate
            }
            $title = is_string($r['Title'] ?? null) ? $this->clip($r['Title'], ImpPlanTemplate::TITLE_MAX) : '';
            $in = $this->itemInput($key, $source, $vars, $detailId, $date, $time, $defaultTime, $zone->getName(), array_keys($channelIds), $title, $p, $this->addDays($start, (int) ($source['offset'] ?? 0)) < $today);
            if ($time === '' && $date === $today && $in['Time'] <= $nowTime) {
                $in['Time'] = '';   // any time today, not overdue on arrival
            }
            if ($source['kind'] === 'template') {
                $facts = $this->ideaFacts($event, $k, $p, $date);
                $in['Caption'] = ImpPlanIdea::timelineCaption($key, $facts, $tags);
                $in['Notes'] = ImpPlanIdea::timelineNotes($key, $facts);
            }
            $inputs[$key] = ['AssigneeId' => $owner] + $in;
        }

        $items = new ImpPlanItem();
        $items->setActor($this->actor);
        $created = [];
        $this->db->BeginTrans();
        try {
            foreach ($inputs as $in) {
                $res = $items->create($k, $p, $in);
                if ((int) $res['Status'] !== 0) {
                    $this->db->RollbackTrans();
                    return $res;
                }
                $created[] = (int) $res['ItemId'];
            }
            if (!$this->db->CommitTrans()) {
                $this->db->RollbackTrans();
                return $this->fail("The items couldn't be added. Please try again.");
            }
        } catch (Throwable $e) {
            $this->db->RollbackTrans();
            error_log('ImpPlanAnchor::addSuggested: ' . $e->getMessage());
            return $this->fail("The items couldn't be added. Please try again.");
        }
        return $this->ok(['Created' => count($created), 'ItemIds' => $created]);
    }

    /**
     * The event moved: every open item of [k,p] linked to the occurrence that
     * still sits at the old date moves with it, keeping its offset
     * (plan_date = new start date + anchor_offset_days), its UTC due columns
     * recomputed and its due reminders cleared, logged as 'shift'. Closed
     * items (posted, done, skipped) never move: they only take the new
     * anchor_date, with anchor_offset_days kept equal to plan_date -
     * anchor_date. Need view; refused when the event is gone, has not moved,
     * or is a draft the actor can't see (context Hidden).
     *
     * @return array{Status:int, Error:string, Shifted?:int, Days?:int}
     */
    public function shift(int $detailId, int $k, int $p): array
    {
        $ctx = $this->context($detailId, $k, $p);
        if (isset($ctx['Status'])) {
            return $ctx;
        }
        if ($ctx['Cancelled']) {
            return $this->fail('This event was cancelled, so there is nothing to shift.');
        }
        if ($ctx['Hidden']) {
            return $this->fail("This event isn't published yet, so its items can't be shifted.");
        }
        if ($ctx['NewDate'] === '') {
            return $this->fail('This event was cancelled, so there is nothing to shift.');
        }
        $moved = $this->movedOf($ctx['Linked'], $ctx['NewDate']);
        if ($moved === null) {
            return $this->fail("The event hasn't moved.");
        }
        $new = $ctx['NewDate'];
        $defaultTime = $this->defaultTime($k, $p);
        $shifted = [];

        $this->db->BeginTrans();
        try {
            foreach ($ctx['Linked'] as $r) {
                $id = (int) $r['imp_plan_item_id'];
                if ((string) $r['anchor_date'] === $new) {
                    continue;
                }
                if (in_array((string) $r['status'], self::CLOSED, true)) {
                    $ok = $this->exec(
                        'UPDATE ' . DB_PREFIX . 'imp_plan_item SET anchor_date = :a, anchor_offset_days = :o WHERE imp_plan_item_id = :id',
                        ['a' => $new, 'o' => $this->daysBetween($new, (string) $r['plan_date']), 'id' => $id]
                    );
                } else {
                    $date = $this->addDays($new, (int) $r['anchor_offset_days']);
                    $due = ImpPlanItem::dueUtc($date, (int) $r['has_time'] === 1, substr((string) $r['plan_time'], 0, 5), (string) $r['tz'], $defaultTime);
                    $ok = $this->exec(
                        'UPDATE ' . DB_PREFIX . 'imp_plan_item
                            SET plan_date = :d, due_utc = :due, overdue_utc = :over, tz = :tz, anchor_date = :a,
                                version = version + 1, updated_by = :u_by, updated_at = :u_at
                          WHERE imp_plan_item_id = :id',
                        [
                            'd' => $date, 'due' => $due['DueUtc'], 'over' => $due['OverdueUtc'], 'tz' => $due['Tz'], 'a' => $new,
                            'u_by' => $this->actor, 'u_at' => gmdate('Y-m-d H:i:s'), 'id' => $id,
                        ]
                    );
                    if ($ok) {
                        $this->planLog('item', $id, 'shift', [
                            'title' => (string) $r['title'], 'days' => $this->daysBetween((string) $r['plan_date'], $date),
                            'from' => (string) $r['plan_date'], 'to' => $date,
                        ], $k, $p);
                        $shifted[] = $id;
                    }
                }
                if (!$ok) {
                    $this->db->RollbackTrans();
                    return $this->fail("The items couldn't be shifted. Please try again.");
                }
            }
            if (!$this->db->CommitTrans()) {
                $this->db->RollbackTrans();
                return $this->fail("The items couldn't be shifted. Please try again.");
            }
        } catch (Throwable $e) {
            $this->db->RollbackTrans();
            error_log('ImpPlanAnchor::shift: ' . $e->getMessage());
            return $this->fail("The items couldn't be shifted. Please try again.");
        }
        $reminder = new ImpPlanReminder();
        $reminder->setActor($this->actor);
        foreach ($shifted as $id) {
            $reminder->clearDue($id);
        }
        return $this->ok(['Shifted' => count($shifted), 'Days' => (int) $moved['Days']]);
    }

    /**
     * Every open item of [k,p] linked to the occurrence becomes Skipped,
     * through ImpPlanItem::setStatus (log 'status', via 'chip'); a private
     * item the actor can't open is left alone. Need view; the occurrence must
     * be an anchor here or have linked items.
     *
     * @return array{Status:int, Error:string, Skipped?:int}
     */
    public function skipRemaining(int $detailId, int $k, int $p): array
    {
        $ctx = $this->context($detailId, $k, $p);
        if (isset($ctx['Status'])) {
            return $ctx;
        }
        $items = new ImpPlanItem();
        $items->setActor($this->actor);
        $skipped = 0;
        foreach ($ctx['Linked'] as $r) {
            if (in_array((string) $r['status'], self::CLOSED, true)) {
                continue;
            }
            $res = $items->setStatus((int) $r['imp_plan_item_id'], 'skipped', false, 'chip');
            if ((int) $res['Status'] === 0 && ($res['ItemStatus'] ?? '') === 'skipped') {
                $skipped++;
            }
        }
        return $this->ok(['Skipped' => $skipped]);
    }

    /**
     * A Draft social post telling people the event is cancelled: dated today
     * in $tz, no time, titled "Cancelled: {anchor name}", assigned to the
     * actor, with the caption starter "{anchor name} on {old date} is
     * cancelled. We're sorry for the change. Please pass it on to anyone who
     * was planning to come." and linked to nothing. Need view;
     * the occurrence must be an anchor here or have linked items.
     *
     * @return array{Status:int, Error:string, ItemId?:int}
     */
    public function cancellationNotice(int $detailId, int $k, int $p, string $tz): array
    {
        $ctx = $this->context($detailId, $k, $p);
        if (isset($ctx['Status'])) {
            return $ctx;
        }
        $zone = $this->zone($tz);
        $old = $this->commonAnchorDate($ctx['Linked']);
        if ($old === '') {
            $old = $ctx['NewDate'];
        }
        $name = $ctx['Name'] !== '' ? $ctx['Name'] : 'Our event';
        $when = $this->validDate($old) ? ' on ' . (new DateTimeImmutable($old . ' 00:00:00', new DateTimeZone('UTC')))->format('l, F j') : '';
        $items = new ImpPlanItem();
        $items->setActor($this->actor);
        $res = $items->create($k, $p, [
            'Type' => 'social',
            'Title' => ImpPlanTemplate::title('Cancelled: ' . $name, []),
            'Date' => (new DateTimeImmutable('now', $zone))->format('Y-m-d'),
            'Time' => '',
            'Tz' => $zone->getName(),
            'Caption' => $name . $when . " is cancelled. We're sorry for the change. Please pass it on to anyone who was planning to come.",
            'AssigneeId' => $this->ownerHere($k, $p),
        ]);
        if ((int) $res['Status'] !== 0) {
            return $res;
        }
        return $this->ok(['ItemId' => (int) $res['ItemId']]);
    }

    /**
     * Reuse last time's plan (PL-S4): the items of [k,p] linked to the latest
     * earlier occurrence of the same event (the panel's Previous) as
     * suggestions for this one, in the suggest() row shape. Nothing is
     * written; the user ticks rows and sends them to addSuggested() with
     * their Key ('prev.{itemId}').
     *
     * Each row keeps the old item's offset from its occurrence's start (the
     * occurrence's start date when it still exists, else the item's
     * anchor_date): Key, FromItemId, Offset (= OffsetDays), OffsetLabel,
     * Date (this occurrence's start + offset), Time (the old item's, '' when
     * it had none), Type, Title, SizeKey (details.size), ChannelIds (its
     * channels still active here), ChannelHint (''), AskShare, TooLate (Date
     * before today, UTC) and Exists (this occurrence already has an item made
     * from it, or one from the same timeline key). Skipped items are left
     * out (they were not done last time), and so is a private item the
     * actor can't open in full. At most MAX_SUGGESTED rows (Truncated says
     * when there were more), by date.
     *
     * RetroNote is the first retro note of this scope's campaigns linked to
     * the previous occurrence; FromDate is that occurrence's date. With no
     * previous occurrence: Rows [], RetroNote '', FromDate ''.
     *
     * @return array{Status:int, Error:string, Rows?:list<array>, RetroNote?:string, FromDate?:string, Truncated?:bool}
     */
    public function suggestFromPrevious(int $detailId, int $k, int $p, ?string $nowUtc = null): array
    {
        $ctx = $this->context($detailId, $k, $p);
        if (isset($ctx['Status'])) {
            return $ctx;
        }
        $event = $ctx['Event'];
        if ($event === null) {
            return $this->fail('That event could not be found.');
        }
        $empty = ['Rows' => [], 'RetroNote' => '', 'FromDate' => '', 'Truncated' => false];
        $prev = $this->previousOf($detailId, $k, $p, $ctx);
        if ($prev === null) {
            return $this->ok($empty);
        }
        $prevDetail = (int) $prev['DetailId'];
        $live = $this->row(
            'SELECT event_start FROM ' . DB_PREFIX . 'event_calendardetail WHERE event_calendardetail_id = :d',
            ['d' => $prevDetail]
        );
        $prevStart = $live === null ? '' : substr((string) $live['event_start'], 0, 10);
        $fromDate = $this->validDate($prevStart) ? $prevStart : (string) $prev['Date'];

        $today = substr($this->nowUtc($nowUtc), 0, 10);
        $start = substr((string) $event['Start'], 0, 10);
        $existing = $this->existingKeys($detailId, $k, $p);
        $activeIds = array_map(static fn (array $c): int => (int) $c['ChannelId'], $this->activeChannels($k, $p));
        $items = new ImpPlanItem();
        $items->setActor($this->actor);

        $sources = $this->rows(
            'SELECT * FROM ' . DB_PREFIX . "imp_plan_item
              WHERE kingdom_id = :k AND park_id = :p AND event_id = :e AND event_calendardetail_id = :d
                AND status <> 'skipped'
              ORDER BY plan_date, has_time, plan_time, imp_plan_item_id",
            ['k' => $k, 'p' => $p, 'e' => (int) $event['EventId'], 'd' => $prevDetail]
        );
        $rows = [];
        $truncated = false;
        foreach ($sources as $r) {
            $id = (int) $r['imp_plan_item_id'];
            if ((int) $r['is_private'] === 1 && $items->accessFor($id, $this->actor) !== 'edit') {
                continue;
            }
            if (count($rows) >= self::MAX_SUGGESTED) {
                $truncated = true;
                break;
            }
            $base = $this->validDate($prevStart) ? $prevStart : (string) $r['anchor_date'];
            $offset = $this->validDate($base) ? $this->daysBetween($base, (string) $r['plan_date']) : (int) $r['anchor_offset_days'];
            $date = $this->addDays($start, $offset);
            $details = json_decode((string) $r['details'], true);
            $key = 'prev.' . $id;
            $templateKey = (string) $r['template_key'];
            $rows[] = [
                'Key' => $key,
                'FromItemId' => $id,
                'Offset' => $offset,
                'OffsetDays' => $offset,
                'OffsetLabel' => ImpPlanTemplate::offsetLabel($offset),
                'Date' => $date,
                'Time' => (int) $r['has_time'] === 1 ? substr((string) $r['plan_time'], 0, 5) : '',
                'Type' => (string) $r['type'],
                'Title' => (string) $r['title'],
                'SizeKey' => is_array($details) && is_string($details['size'] ?? null) ? $details['size'] : '',
                'ChannelIds' => array_values(array_intersect($this->itemChannelIds($id), $activeIds)),
                'ChannelHint' => '',
                'AskShare' => $p === 0 && (int) $r['ask_share'] === 1,
                'TooLate' => $date < $today,
                'Exists' => isset($existing[$key]) || ($templateKey !== '' && isset($existing[$templateKey])),
            ];
        }
        return $this->ok([
            'Rows' => $rows,
            'RetroNote' => (string) $prev['RetroNote'],
            'FromDate' => $fromDate,
            'Truncated' => $truncated,
        ]);
    }

    /**
     * Quiet groups (PL-S8), for a kingdom, a principality or Amtgard; need
     * view. The children are the roll-up children with IMP on and active:
     * a kingdom's parks, its principalities and their parks; Amtgard's
     * kingdoms and principalities. A park has no children (all lists empty).
     *
     * Quiet: children that have used the Planner (a channel or an item, ever)
     * with no item, other than a skipped one, dated in the next QUIET_DAYS
     * days: [{Token, Name, LastItemDate}] by name; LastItemDate is the latest
     * date of any such item ('' when none). EventNoPlan: the children's own
     * published events starting in the next EVENT_NO_PLAN_DAYS days with no
     * item of that child linked to the occurrence: [{Token, Name, EventName,
     * DetailId, Start}], soonest first. NotUsing: how many children have
     * never used the Planner (design Ruling C2).
     *
     * @return array{Status:int, Error:string, Quiet?:list<array>, EventNoPlan?:list<array>, NotUsing?:int}
     */
    public function quietGroups(int $k, int $p, ?string $nowUtc = null): array
    {
        $gate = $this->need($k, $p);
        if ($gate['Status'] !== 0) {
            return $gate;
        }
        $children = $p > 0 ? [] : $this->childScopes($k);
        if ($children === []) {
            return $this->ok(['Quiet' => [], 'EventNoPlan' => [], 'NotUsing' => 0]);
        }
        $today = substr($this->nowUtc($nowUtc), 0, 10);
        $quietEnd = $this->addDays($today, self::QUIET_DAYS);
        $eventEnd = $this->addDays($today, self::EVENT_NO_PLAN_DAYS);
        $px = DB_PREFIX;
        $kingdomIds = implode(',', array_unique(array_map(static fn (array $c): int => $c['k'], $children)));

        $used = [];
        foreach ($this->rows(
            "SELECT kingdom_id, park_id FROM {$px}imp_plan_channel WHERE kingdom_id IN ({$kingdomIds}) GROUP BY kingdom_id, park_id"
        ) as $r) {
            $used[(int) $r['kingdom_id'] . ':' . (int) $r['park_id']] = true;
        }
        $stats = [];
        foreach ($this->rows(
            "SELECT kingdom_id, park_id,
                    MAX(CASE WHEN status <> 'skipped' THEN plan_date END) AS last_date,
                    SUM(CASE WHEN status <> 'skipped' AND plan_date >= :f AND plan_date < :t THEN 1 ELSE 0 END) AS upcoming
               FROM {$px}imp_plan_item
              WHERE kingdom_id IN ({$kingdomIds})
              GROUP BY kingdom_id, park_id",
            ['f' => $today, 't' => $quietEnd]
        ) as $r) {
            $key = (int) $r['kingdom_id'] . ':' . (int) $r['park_id'];
            $used[$key] = true;
            $stats[$key] = ['last' => (string) ($r['last_date'] ?? ''), 'upcoming' => (int) $r['upcoming']];
        }

        $quiet = [];
        $notUsing = 0;
        foreach ($children as $key => $c) {
            if (!isset($used[$key])) {
                $notUsing++;
                continue;
            }
            if (($stats[$key]['upcoming'] ?? 0) > 0) {
                continue;
            }
            $quiet[] = ['Token' => $c['token'], 'Name' => $c['name'], 'LastItemDate' => $stats[$key]['last'] ?? ''];
        }
        usort($quiet, static fn (array $a, array $b): int => strcasecmp($a['Name'], $b['Name']) ?: strcmp($a['Token'], $b['Token']));

        return $this->ok([
            'Quiet' => $quiet,
            'EventNoPlan' => $this->eventsWithoutPlan($children, $today, $eventEnd),
            'NotUsing' => $notUsing,
        ]);
    }

    /**
     * The roll-up children of [k,0] with IMP on, active, keyed "k:p":
     * {k, p, token, name}. Kingdom: its parks, its principalities and their
     * parks. Amtgard: kingdoms and principalities.
     *
     * @return array<string, array{k:int, p:int, token:string, name:string}>
     */
    private function childScopes(int $k): array
    {
        $px = DB_PREFIX;
        $out = [];
        $add = static function (int $ck, int $cp, string $name) use (&$out): void {
            $out[$ck . ':' . $cp] = ['k' => $ck, 'p' => $cp, 'token' => ImpAccess::scopeToken($ck, $cp), 'name' => $name];
        };
        if ($k === 0) {
            foreach ($this->rows(
                "SELECT k.kingdom_id, k.name FROM {$px}kingdom k
                   JOIN {$px}imp_enabled en ON en.kingdom_id = k.kingdom_id
                  WHERE k.kingdom_id > 0 AND k.active = 'Active'
                  ORDER BY k.name, k.kingdom_id"
            ) as $r) {
                $add((int) $r['kingdom_id'], 0, (string) $r['name']);
            }
            return $out;
        }
        $principalities = [];
        foreach ($this->rows(
            "SELECT k.kingdom_id, k.name FROM {$px}kingdom k
               JOIN {$px}imp_enabled en ON en.kingdom_id = k.kingdom_id
              WHERE k.parent_kingdom_id = :k AND k.kingdom_id <> :k2 AND k.active = 'Active'
              ORDER BY k.name, k.kingdom_id",
            ['k' => $k, 'k2' => $k]
        ) as $r) {
            $principalities[] = (int) $r['kingdom_id'];
            $add((int) $r['kingdom_id'], 0, (string) $r['name']);
        }
        $ks = implode(',', array_merge([$k], $principalities));
        foreach ($this->rows(
            "SELECT park_id, kingdom_id, name FROM {$px}park
              WHERE kingdom_id IN ({$ks}) AND active = 'Active'
              ORDER BY name, park_id"
        ) as $r) {
            $add((int) $r['kingdom_id'], (int) $r['park_id'], (string) $r['name']);
        }
        return $out;
    }

    /**
     * The children's own published events starting in [$from, $to) with no
     * item of that child linked to the occurrence, soonest first.
     *
     * @param array<string, array{k:int, p:int, token:string, name:string}> $children
     * @return list<array{Token:string, Name:string, EventName:string, DetailId:int, Start:string}>
     */
    private function eventsWithoutPlan(array $children, string $from, string $to): array
    {
        $parks = [];
        $kingdoms = [];
        foreach ($children as $c) {
            if ($c['p'] > 0) {
                $parks[] = $c['p'];
            } else {
                $kingdoms[] = $c['k'];
            }
        }
        $in = static fn (array $ids): string => implode(',', array_map('intval', $ids ?: [-1]));
        $px = DB_PREFIX;
        $rows = $this->rows(
            "SELECT d.event_calendardetail_id, d.event_start, e.name, e.kingdom_id, e.park_id, ep.kingdom_id AS park_kingdom_id
               FROM {$px}event_calendardetail d
               JOIN {$px}event e ON e.event_id = d.event_id
               LEFT JOIN {$px}park ep ON ep.park_id = e.park_id AND e.park_id > 0
              WHERE e.status = 'published' AND d.event_start >= :f AND d.event_start < :t
                AND ((e.park_id > 0 AND e.park_id IN (" . $in($parks) . "))
                     OR (e.park_id = 0 AND e.kingdom_id IN (" . $in($kingdoms) . ")))
              ORDER BY d.event_start, d.event_calendardetail_id
              LIMIT " . self::LIMIT,
            ['f' => $from, 't' => $to]
        );
        if ($rows === []) {
            return [];
        }
        $linked = [];
        $ids = $in(array_map(static fn (array $r): int => (int) $r['event_calendardetail_id'], $rows));
        foreach ($this->rows(
            "SELECT DISTINCT kingdom_id, park_id, event_calendardetail_id FROM {$px}imp_plan_item
              WHERE event_calendardetail_id IN ({$ids})"
        ) as $r) {
            $linked[(int) $r['kingdom_id'] . ':' . (int) $r['park_id'] . ':' . (int) $r['event_calendardetail_id']] = true;
        }
        $out = [];
        foreach ($rows as $r) {
            $ep = (int) $r['park_id'];
            $ek = $ep > 0 ? (int) ($r['park_kingdom_id'] ?? 0) : (int) $r['kingdom_id'];
            $key = $ek . ':' . $ep;
            $did = (int) $r['event_calendardetail_id'];
            if (!isset($children[$key]) || isset($linked[$key . ':' . $did])) {
                continue;
            }
            $out[] = [
                'Token' => $children[$key]['token'],
                'Name' => $children[$key]['name'],
                'EventName' => (string) $r['name'],
                'DetailId' => $did,
                'Start' => (string) $r['event_start'],
            ];
            if (count($out) >= self::EVENT_NO_PLAN_MAX) {
                break;
            }
        }
        return $out;
    }

    /** The channel ids an item is on. @return list<int> */
    private function itemChannelIds(int $itemId): array
    {
        return array_map(static fn (array $r): int => (int) $r['imp_plan_channel_id'], $this->rows(
            'SELECT imp_plan_channel_id FROM ' . DB_PREFIX . 'imp_plan_item_channel WHERE imp_plan_item_id = :id ORDER BY imp_plan_channel_id',
            ['id' => $itemId]
        ));
    }

    // -----------------------------------------------------------------------
    // Promotion planning helpers
    // -----------------------------------------------------------------------

    /**
     * What the planning calls share about one occurrence at [k,p]: Event (the
     * visible anchor or null), Linked (this scope's item rows linked to it,
     * soonest first), Name (the event's, else the newest snapshot on an
     * item), NewDate (the occurrence's start date; '' when gone or hidden),
     * Cancelled, Hidden. Hidden: the event is still there but is a draft the
     * actor can't see (Event null and the actor does not manage the event's
     * own scope) — its date is not read, so nothing shows it moved and
     * shift() refuses. A refusal envelope (with Status) when the actor has
     * no view access, or the occurrence is neither visible nor linked.
     */
    private function context(int $detailId, int $k, int $p): array
    {
        $gate = $this->need($k, $p);
        if ($gate['Status'] !== 0) {
            return $gate;
        }
        $event = $detailId > 0 ? $this->visibleEvent($detailId, $k, $p) : null;
        $linked = $detailId > 0 ? $this->rows(
            'SELECT * FROM ' . DB_PREFIX . 'imp_plan_item
              WHERE kingdom_id = :k AND park_id = :p AND event_calendardetail_id = :d
              ORDER BY plan_date, has_time, plan_time, imp_plan_item_id',
            ['k' => $k, 'p' => $p, 'd' => $detailId]
        ) : [];
        if ($event === null && $linked === []) {
            return $this->fail('That event could not be found.');
        }
        $live = $this->liveOccurrence($detailId);
        $gone = $live === null || (int) ($live['live_event_id'] ?? 0) <= 0;
        $hidden = !$gone && $event === null && $this->hidesDraftDate($live);
        $seen = false;
        foreach ($linked as $r) {
            $seen = $seen || (int) $r['anchor_published'] === 1;
        }
        $cancelled = $gone || ((string) $live['status'] !== 'published' && $seen);

        $name = $event !== null ? (string) $event['Name'] : '';
        if ($name === '') {
            $newest = null;
            foreach ($linked as $r) {
                if ((string) $r['anchor_name'] !== '' && ($newest === null || (string) $r['updated_at'] > (string) $newest['updated_at'])) {
                    $newest = $r;
                }
            }
            $name = $newest === null ? '' : (string) $newest['anchor_name'];
        }
        return [
            'Event' => $event,
            'Linked' => $linked,
            'Name' => $name,
            'NewDate' => $gone || $hidden ? '' : substr((string) $live['event_start'], 0, 10),
            'Cancelled' => $cancelled,
            'Hidden' => $hidden,
            'EventId' => $event !== null ? (int) $event['EventId'] : (int) ($linked[0]['event_id'] ?? 0),
        ];
    }

    /**
     * Moved for the linked rows against the occurrence's start date: null
     * when no open item sits at another date; else Old (the most common
     * stale anchor_date among them), New, Days (New - Old) and Count (the
     * open items that would move).
     *
     * @return array{Old:string, New:string, Days:int, Count:int}|null
     */
    private function movedOf(array $linked, string $new): ?array
    {
        if (!$this->validDate($new)) {
            return null;
        }
        $stale = [];
        foreach ($linked as $r) {
            $a = (string) $r['anchor_date'];
            if (!in_array((string) $r['status'], self::CLOSED, true) && $a !== $new && $this->validDate($a)) {
                $stale[] = $r;
            }
        }
        if ($stale === []) {
            return null;
        }
        $old = $this->commonAnchorDate($stale);
        return ['Old' => $old, 'New' => $new, 'Days' => $this->daysBetween($old, $new), 'Count' => count($stale)];
    }

    /** The most common valid anchor_date among the rows (the earliest on a tie); '' when none. */
    private function commonAnchorDate(array $rows): string
    {
        $counts = [];
        foreach ($rows as $r) {
            $a = (string) $r['anchor_date'];
            if ($this->validDate($a)) {
                $counts[$a] = ($counts[$a] ?? 0) + 1;
            }
        }
        if ($counts === []) {
            return '';
        }
        ksort($counts);
        arsort($counts);   // stable since PHP 8.0: the earliest date wins a tie
        return (string) array_key_first($counts);
    }

    /** Chips of the linked items, through ImpPlanItem::listing filtered to the occurrence. */
    private function chipsOf(int $detailId, int $k, int $p, array $linked, string $now): array
    {
        if ($linked === []) {
            return [];
        }
        $dates = array_map(static fn (array $r): string => (string) $r['plan_date'], $linked);
        $from = min($dates);
        $to = max($dates);
        if ($this->daysBetween($from, $to) > ImpPlanItem::RANGE_MAX_DAYS) {
            $to = $this->addDays($from, ImpPlanItem::RANGE_MAX_DAYS);
        }
        $items = new ImpPlanItem();
        $items->setActor($this->actor);
        $r = $items->listing($k, $p, ['from' => $from, 'to' => $to, 'event_detail_id' => $detailId, 'now' => $now]);
        return (int) $r['Status'] === 0 ? $r['Items'] : [];
    }

    /**
     * The latest earlier occurrence of the same event that has items in this
     * scope: {DetailId, Date, Items, RetroNote}; RetroNote is the first
     * non-empty retro note of this scope's campaigns linked to it.
     */
    private function previousOf(int $detailId, int $k, int $p, array $ctx): ?array
    {
        $eventId = (int) $ctx['EventId'];
        $before = $ctx['NewDate'] !== '' ? $ctx['NewDate'] : $this->commonAnchorDate($ctx['Linked']);
        if ($eventId <= 0 || !$this->validDate($before)) {
            return null;
        }
        $r = $this->row(
            'SELECT i.event_calendardetail_id AS did, MAX(i.anchor_date) AS anchor, COUNT(*) AS n
               FROM ' . DB_PREFIX . 'imp_plan_item i
              WHERE i.kingdom_id = :k AND i.park_id = :p AND i.event_id = :e
                AND i.event_calendardetail_id > 0 AND i.event_calendardetail_id <> :d AND i.anchor_date < :before
              GROUP BY i.event_calendardetail_id
              ORDER BY anchor DESC, did DESC
              LIMIT 1',
            ['k' => $k, 'p' => $p, 'e' => $eventId, 'd' => $detailId, 'before' => $before]
        );
        if ($r === null) {
            return null;
        }
        $note = $this->row(
            'SELECT c.retro_note FROM ' . DB_PREFIX . 'imp_plan_campaign c
               JOIN ' . DB_PREFIX . 'imp_plan_campaign_event ce ON ce.imp_plan_campaign_id = c.imp_plan_campaign_id
              WHERE c.kingdom_id = :k AND c.park_id = :p AND ce.event_calendardetail_id = :d AND TRIM(c.retro_note) <> \'\'
              ORDER BY c.imp_plan_campaign_id
              LIMIT 1',
            ['k' => $k, 'p' => $p, 'd' => (int) $r['did']]
        );
        return [
            'DetailId' => (int) $r['did'],
            'Date' => (string) $r['anchor'],
            'Items' => (int) $r['n'],
            'RetroNote' => $note === null ? '' : (string) $note['retro_note'],
        ];
    }

    /**
     * Players signed in at the occurrence, once its end day is over; null
     * before that or when it is not visible. The event's End is local wall
     * clock with no zone, so it is compared by date against today in UTC-12,
     * the zone furthest behind: the number never shows while the end day is
     * still running anywhere (at most a day late in zones far east of UTC).
     */
    private function attendanceOf(int $detailId, ?array $event, string $now): ?int
    {
        if ($event === null) {
            return null;
        }
        $latestToday = $this->todayIn($now, new DateTimeZone('-12:00'));
        if (substr((string) $event['End'], 0, 10) >= $latestToday) {
            return null;
        }
        $r = $this->row(
            'SELECT COUNT(DISTINCT mundane_id) AS n FROM ' . DB_PREFIX . 'attendance WHERE event_calendardetail_id = :d',
            ['d' => $detailId]
        );
        return $r === null ? 0 : (int) $r['n'];
    }

    /** Players signed in at the occurrence who have no earlier sign-in anywhere. */
    private function firstTimersOf(int $detailId): int
    {
        $px = DB_PREFIX;
        $r = $this->row(
            "SELECT COUNT(DISTINCT a.mundane_id) AS n
               FROM {$px}attendance a
              WHERE a.event_calendardetail_id = :d AND a.mundane_id > 0
                AND NOT EXISTS (SELECT 1 FROM {$px}attendance b WHERE b.mundane_id = a.mundane_id AND b.date < a.date)",
            ['d' => $detailId]
        );
        return $r === null ? 0 : (int) $r['n'];
    }

    /** The event's latest earlier occurrence anyone signed in at. @return array{Date:string, Attendance:int}|null */
    private function lastTimeOf(int $eventId, string $before): ?array
    {
        $px = DB_PREFIX;
        $r = $eventId <= 0 ? null : $this->row(
            "SELECT d.event_start AS start, COUNT(DISTINCT a.mundane_id) AS n
               FROM {$px}event_calendardetail d
               JOIN {$px}attendance a ON a.event_calendardetail_id = d.event_calendardetail_id
              WHERE d.event_id = :e AND d.event_start < :b
              GROUP BY d.event_calendardetail_id, d.event_start
              ORDER BY d.event_start DESC LIMIT 1",
            ['e' => $eventId, 'b' => $before]
        );
        return $r === null ? null : ['Date' => substr((string) $r['start'], 0, 10), 'Attendance' => (int) $r['n']];
    }

    /** Timeline choices a user may pick: every template but the park-day one (ImpPlanSeries uses it). @return array<string, string> */
    private static function templateLabels(): array
    {
        $out = ImpPlanTemplate::LABELS;
        unset($out['parkday']);
        return $out;
    }

    /** @return list<array{Key:string, Label:string}> */
    private static function templateList(): array
    {
        $out = [];
        foreach (self::templateLabels() as $key => $label) {
            $out[] = ['Key' => $key, 'Label' => $label];
        }
        return $out;
    }

    /** Every template row a scope may add, by key (kingdom-only rows dropped at a park). @return array<string, array> */
    private function templateRowsFor(int $p): array
    {
        $out = [];
        foreach (array_keys(self::templateLabels()) as $key) {
            foreach (ImpPlanTemplate::rows($key, $p > 0) as $row) {
                $out[(string) $row['key']] = ['kind' => 'template'] + $row;
            }
        }
        return $out;
    }

    /**
     * 'prev.{itemId}': an item of [k,p] linked to another occurrence of the
     * same event (planner-design §5.6, PL-S4), as a source row; else null.
     * A private item counts only when it opens in full for the actor
     * (ImpPlanItem::accessFor): its title, caption and details would
     * otherwise leak into a new, non-private copy.
     */
    private function previousItemRow(string $key, int $eventId, int $detailId, int $k, int $p): ?array
    {
        if ($eventId <= 0 || preg_match('/^prev\.(\d{1,10})$/', $key, $m) !== 1) {
            return null;
        }
        $r = $this->row(
            'SELECT * FROM ' . DB_PREFIX . 'imp_plan_item
              WHERE imp_plan_item_id = :id AND kingdom_id = :k AND park_id = :p AND event_id = :e
                AND event_calendardetail_id > 0 AND event_calendardetail_id <> :d',
            ['id' => (int) $m[1], 'k' => $k, 'p' => $p, 'e' => $eventId, 'd' => $detailId]
        );
        if ($r === null) {
            return null;
        }
        if ((int) $r['is_private'] === 1) {
            $items = new ImpPlanItem();
            $items->setActor($this->actor);
            if ($items->accessFor((int) $r['imp_plan_item_id'], $this->actor) !== 'edit') {
                return null;
            }
        }
        return ['kind' => 'previous'] + $r;
    }

    /** The ImpPlanItem::create input for one checked row. */
    private function itemInput(string $key, array $src, array $vars, int $detailId, string $date, string $time, string $defaultTime, string $tz, array $channelIds, string $title, int $p, bool $late): array
    {
        if ($src['kind'] === 'previous') {
            $details = json_decode((string) $src['details'], true);
            $srcTime = (int) $src['has_time'] === 1 ? substr((string) $src['plan_time'], 0, 5) : '';
            return [
                'Type' => (string) $src['type'],
                'Title' => $title !== '' ? $title : (string) $src['title'],
                'Date' => $date,
                'Time' => $time !== '' ? $time : ($srcTime !== '' ? $srcTime : $defaultTime),
                'Tz' => $tz,
                'ChannelIds' => $channelIds,
                'Caption' => (string) $src['caption'],
                'Details' => is_array($details) ? $details : [],
                'ImageElsewhere' => 0,
                'TemplateKey' => $key,
                'EventDetailId' => $detailId,
                'AskShare' => $p === 0 && (int) $src['ask_share'] === 1,
                'Private' => (int) $src['is_private'] === 1,   // a private item's copy stays private
            ];
        }
        $details = (array) $src['details'];
        foreach (['size' => 'size', 'hint' => 'hint', 'assign_hint' => 'assign_hint'] as $from => $to) {
            if ((string) $src[$from] !== '') {
                $details[$to] = (string) $src[$from];
            }
        }
        $rowTime = (string) $src['time'];
        return [
            'Type' => (string) $src['type'],
            'Title' => $title !== '' ? $title : ImpPlanTemplate::title(ImpPlanTemplate::titlePattern($src, $late), $vars),
            'Date' => $date,
            'Time' => $time !== '' ? $time : ($rowTime !== '' ? $rowTime : $defaultTime),
            'Tz' => $tz,
            'ChannelIds' => $channelIds,
            'Details' => $details,
            'TemplateKey' => $key,
            'EventDetailId' => $detailId,
            'AskShare' => $p === 0 && (bool) $src['ask_share'],
        ];
    }

    /** Title variables for an anchor: event, place, weekday (of its start), park (the park scope's name, else the place). */
    private function titleVars(array $event, int $k, int $p): array
    {
        $ts = strtotime((string) $event['Start']);
        return [
            'event' => (string) $event['Name'],
            'place' => (string) $event['Place'],
            'weekday' => $ts === false ? '' : date('l', $ts),
            'park' => $p > 0 ? $this->scopeName($k, $p) : (string) $event['Place'],
        ];
    }

    /** The scope's active channels (ChannelId, Platform, Active), for resolveChannels and row checks. */
    private function activeChannels(int $k, int $p): array
    {
        $ch = new ImpPlanChannel();
        $ch->setActor($this->actor);
        $r = $ch->listing($k, $p);
        return (int) $r['Status'] === 0 ? (array) $r['Channels'] : [];
    }

    /** template_key values this scope already has for the occurrence. @return array<string, true> */
    private function existingKeys(int $detailId, int $k, int $p): array
    {
        $out = [];
        foreach ($this->rows(
            'SELECT DISTINCT template_key FROM ' . DB_PREFIX . "imp_plan_item
              WHERE kingdom_id = :k AND park_id = :p AND event_calendardetail_id = :d AND template_key <> ''",
            ['k' => $k, 'p' => $p, 'd' => $detailId]
        ) as $r) {
            $out[(string) $r['template_key']] = true;
        }
        return $out;
    }

    /** The scope's default post time ('H:i'); '18:00' when unset. */
    private function defaultTime(int $k, int $p): string
    {
        $ch = new ImpPlanChannel();
        $ch->setActor($this->actor);
        $t = (string) ($ch->settings($k, $p)['Settings']['DefaultPostTime'] ?? '');
        return $this->validTime($t) ? $t : '18:00';
    }

    /** The calendar date ('Y-m-d') in $zone at the UTC instant $nowUtc ('Y-m-d H:i:s'). */
    private function todayIn(string $nowUtc, DateTimeZone $zone): string
    {
        return (new DateTimeImmutable($nowUtc, new DateTimeZone('UTC')))->setTimezone($zone)->format('Y-m-d');
    }

    /** A time zone by name; UTC when the name is empty or unknown. */
    private function zone(string $tz): DateTimeZone
    {
        $tz = trim($tz);
        if ($tz !== '') {
            try {
                return new DateTimeZone($tz);
            } catch (Throwable $e) {
                // fall through to UTC
            }
        }
        return new DateTimeZone('UTC');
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

    /**
     * The occurrence's live row with its event's status and scope (the
     * columns managesEventScope() reads); live_event_id is NULL when the
     * event row is gone; null when the occurrence is gone.
     */
    private function liveOccurrence(int $detailId): ?array
    {
        return $this->row(
            'SELECT d.event_start, e.event_id AS live_event_id, e.status, e.kingdom_id, e.park_id,
                    ep.kingdom_id AS park_kingdom_id
               FROM ' . DB_PREFIX . 'event_calendardetail d
               LEFT JOIN ' . DB_PREFIX . 'event e ON e.event_id = d.event_id
               LEFT JOIN ' . DB_PREFIX . 'park ep ON ep.park_id = e.park_id AND e.park_id > 0
              WHERE d.event_calendardetail_id = :d',
            ['d' => $detailId]
        );
    }

    /**
     * A live occurrence row whose date the actor may not see: its event is a
     * draft and the actor does not manage the event's own scope (the rule
     * that keeps drafts off their anchors, Ruling A19).
     */
    private function hidesDraftDate(array $live): bool
    {
        return (string) ($live['status'] ?? '') !== 'published' && !$this->managesEventScope($live);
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
            'PlacePrep' => $host !== '' ? 'at' : 'in',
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
              WHERE kingdom_id = :k AND park_id = :p AND parkday_id > 0 AND active = 1 AND until_date >= :today',
            ['k' => $k, 'p' => $p, 'today' => date('Y-m-d')]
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

    /** $date (Y-m-d) plus $days whole days. */
    private function addDays(string $date, int $days): string
    {
        return (new DateTimeImmutable($date . ' 00:00:00', new DateTimeZone('UTC')))->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d');
    }
}

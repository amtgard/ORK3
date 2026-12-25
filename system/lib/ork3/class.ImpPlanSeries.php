<?php

require_once __DIR__ . '/imp_plan_base.php';

/**
 * Marketing Planner recurring items (PL-S3, planner-design §5.8).
 *
 * A series is a repeat rule plus a template of item fields. Occurrences are
 * made lazily, on read (materialize(), called from the Planner page boot):
 * each occurrence date in the next HORIZON_DAYS days becomes its own item,
 * once. Every made occurrence leaves a row in ork_imp_plan_series_occurrence,
 * so an occurrence somebody deleted is never made again.
 *
 * A park-day series follows an ork_parkday row and re-reads its rule from
 * that row on every pass; a deleted park day switches the series off.
 *
 * Not for the JSON/SOAP service whitelist (every public method would be exposed).
 */
class ImpPlanSeries
{
    use ImpPlanBase;

    public const HORIZON_DAYS = 30;

    /** createFromItem rules (monthly_day is for park days only). */
    public const RULES = ['weekly', 'every_n_weeks', 'monthly_weekday'];

    /** The longest a series may run, from its first date. */
    public const MAX_SPAN_DAYS = 366;

    /** A park-day post goes out this many days before the park day. */
    public const PARKDAY_LEAD_DAYS = 2;

    /** How far ahead parkdayFacts() looks for the next park day. */
    private const PARKDAY_FACT_DAYS = 45;

    private const NO_DATE = '1000-01-01';

    private const WEEKDAYS = [
        'Monday' => 1, 'Tuesday' => 2, 'Wednesday' => 3, 'Thursday' => 4,
        'Friday' => 5, 'Saturday' => 6, 'Sunday' => 7,
    ];

    private const PURPOSES = [
        'park-day' => 'Park day',
        'fighter-practice' => 'Fighter practice',
        'arts-day' => 'Arts day',
        'other' => 'Other',
    ];

    public function __construct()
    {
        global $DB;
        $this->db = $DB;
    }

    // -----------------------------------------------------------------------
    // Writes
    // -----------------------------------------------------------------------

    /**
     * Make an item repeat. Needs edit access to the item. $rule: Rule
     * (weekly | every_n_weeks | monthly_weekday), IntervalWeeks (1-12,
     * every_n_weeks), Weekday (ISO 1-7; default the item's weekday),
     * WeekOfMonth (1-5, 5 = last; default the item's week), Until (Y-m-d, at
     * most 366 days after the item's date; default that limit). The item
     * becomes the first occurrence; its content is the template every later
     * occurrence starts with. → SeriesId, Created (items made now).
     */
    public function createFromItem(int $itemId, array $rule): array
    {
        $items = $this->items();
        if ($itemId <= 0 || ($access = $items->accessFor($itemId, $this->actor)) === '') {
            $row = $itemId > 0 ? $this->itemRow($itemId) : null;
            if ($row === null) {
                return $this->fail('That item could not be found.');
            }
            $gate = $this->need((int) $row['kingdom_id'], (int) $row['park_id']);
            return (int) $gate['Status'] !== 0 ? $gate : $this->denied();
        }
        $row = $this->itemRow($itemId);
        if ($row === null) {
            return $this->fail('That item could not be found.');
        }
        $k = (int) $row['kingdom_id'];
        $p = (int) $row['park_id'];
        if ($access !== 'edit') {
            $gate = $this->need($k, $p);
            return (int) $gate['Status'] !== 0 ? $gate : $this->denied();
        }
        if ((int) $row['imp_plan_series_id'] > 0) {
            return $this->fail('This item already repeats.');
        }

        $start = (string) $row['plan_date'];
        $clean = self::cleanRule($rule, $start);
        if (isset($clean['Error'])) {
            return $this->fail($clean['Error']);
        }

        $template = [
            'Type' => (string) $row['type'],
            'Title' => (string) $row['title'],
            'Caption' => (string) $row['caption'],
            'Notes' => (string) $row['notes'],
            'Details' => self::decodeJson((string) $row['details']),
            'ChannelIds' => $this->channelIdsOf($itemId),
            'AssigneeId' => (int) $row['assignee_id'],
            'CampaignId' => (int) $row['imp_plan_campaign_id'],
            'HasTime' => (int) $row['has_time'] === 1,
            'Time' => (int) $row['has_time'] === 1 ? substr((string) $row['plan_time'], 0, 5) : '',
            'Tz' => (string) $row['tz'],
            'Private' => (int) $row['is_private'] === 1,
        ];

        $this->db->BeginTrans();
        try {
            $locked = $this->row(
                'SELECT imp_plan_series_id FROM ' . DB_PREFIX . 'imp_plan_item WHERE imp_plan_item_id = :id FOR UPDATE',
                ['id' => $itemId]
            );
            if ($locked === null || (int) $locked['imp_plan_series_id'] > 0) {
                $this->db->RollbackTrans();
                return $this->fail('This item already repeats.');
            }
            $seriesId = $this->insertSeries([
                'kingdom_id' => $k,
                'park_id' => $p,
                'rule' => $clean['Rule'],
                'interval_weeks' => $clean['IntervalWeeks'],
                'weekday' => $clean['Weekday'],
                'week_of_month' => $clean['WeekOfMonth'],
                'month_day' => 0,
                'start_date' => $start,
                'until_date' => $clean['Until'],
                'lead_days' => 0,
                'parkday_id' => 0,
                'template' => self::encodeJson($template),
            ]);
            $ok = $seriesId > 0
                && $this->exec(
                    'UPDATE ' . DB_PREFIX . 'imp_plan_item SET imp_plan_series_id = :s WHERE imp_plan_item_id = :id',
                    ['s' => $seriesId, 'id' => $itemId]
                )
                && $this->exec(
                    'INSERT IGNORE INTO ' . DB_PREFIX . 'imp_plan_series_occurrence (imp_plan_series_id, occurrence_date, imp_plan_item_id)
                     VALUES (:s, :d, :id)',
                    ['s' => $seriesId, 'd' => $start, 'id' => $itemId]
                );
            if ($ok) {
                $this->planLog('item', $itemId, 'series_create', ['title' => (string) $row['title'], 'series_id' => $seriesId, 'rule' => $clean['Rule']], $k, $p);
            }
            if (!$ok || !$this->db->CommitTrans()) {
                $this->db->RollbackTrans();
                return $this->fail("The repeat couldn't be saved. Please try again.");
            }
        } catch (Throwable $e) {
            $this->db->RollbackTrans();
            error_log('ImpPlanSeries::createFromItem: ' . $e->getMessage());
            return $this->fail("The repeat couldn't be saved. Please try again.");
        }

        $created = $this->materializeOne($seriesId, $this->today(null));
        return $this->ok(['SeriesId' => $seriesId, 'Created' => $created]);
    }

    /**
     * A weekly "See you at {park}" post that follows a park day (template
     * parkday.1, two days before each park day, for a year). Park scopes
     * only, need view; one active series per park day. $channelIds: active
     * channels of this park. Each post starts with a caption (ImpPlanIdea,
     * a different one each week) and belongs to the person who set it up.
     * → SeriesId, Created.
     */
    public function createForParkDay(int $k, int $p, int $parkdayId, array $channelIds, string $tz): array
    {
        $gate = $this->need($k, $p);
        if ((int) $gate['Status'] !== 0) {
            return $gate;
        }
        if ($p <= 0) {
            return $this->fail('Park days belong to a park.');
        }
        $pd = $parkdayId > 0 ? $this->parkdayRow($parkdayId) : null;
        if ($pd === null || (int) $pd['park_id'] !== $p) {
            return $this->fail('That park day could not be found.');
        }
        $ids = [];
        foreach ($channelIds as $v) {
            if (!is_numeric($v) || (int) $v <= 0) {
                return $this->fail('Unknown channel.');
            }
            $ids[(int) $v] = true;
        }
        $ids = array_keys($ids);
        if ($ids !== []) {
            $known = $this->rows(
                'SELECT imp_plan_channel_id FROM ' . DB_PREFIX . 'imp_plan_channel
                  WHERE kingdom_id = :k AND park_id = :p AND active = 1
                    AND imp_plan_channel_id IN (' . implode(',', array_map('intval', $ids)) . ')',
                ['k' => $k, 'p' => $p]
            );
            if (count($known) !== count($ids)) {
                return $this->fail('Unknown channel.');
            }
        }

        $tpl = $this->parkdayTemplate();
        $park = $this->row('SELECT name FROM ' . DB_PREFIX . 'park WHERE park_id = :p', ['p' => $p]);
        $parkName = $park === null ? '' : trim((string) $park['name']);
        $today = $this->today(null);
        $rule = self::parkdayRule($pd);
        $template = [
            'Type' => (string) $tpl['type'],
            // {weekday} is filled in per occurrence.
            'Title' => str_replace('{park}', $parkName, (string) $tpl['title']),
            'Caption' => '',
            'Notes' => '',
            'Details' => [],
            'ChannelIds' => $ids,
            'AssigneeId' => $this->ownerHere($k, $p),
            'CampaignId' => 0,
            'HasTime' => false,
            'Time' => '',
            'Tz' => trim($tz),
            'Private' => false,
            'TemplateKey' => (string) $tpl['key'],
        ];

        $this->db->BeginTrans();
        try {
            $existing = $this->row(
                'SELECT imp_plan_series_id FROM ' . DB_PREFIX . 'imp_plan_series
                  WHERE kingdom_id = :k AND park_id = :p AND parkday_id = :pd AND active = 1 AND until_date >= :today LIMIT 1 FOR UPDATE',
                ['k' => $k, 'p' => $p, 'pd' => $parkdayId, 'today' => $today]
            );
            if ($existing !== null) {
                $this->db->RollbackTrans();
                return $this->fail('This park day already has a repeating post.');
            }
            $seriesId = $this->insertSeries([
                'kingdom_id' => $k,
                'park_id' => $p,
                'rule' => $rule === null ? 'weekly' : (string) $rule['Rule'],
                'interval_weeks' => $rule === null ? 1 : (int) ($rule['IntervalWeeks'] ?? 1),
                'weekday' => $rule === null ? 0 : (int) ($rule['Weekday'] ?? 0),
                'week_of_month' => $rule === null ? 0 : (int) ($rule['WeekOfMonth'] ?? 0),
                'month_day' => $rule === null ? 0 : (int) ($rule['MonthDay'] ?? 0),
                'start_date' => $today,
                'until_date' => self::addDays($today, self::MAX_SPAN_DAYS),
                'lead_days' => -(int) $tpl['offset'],
                'parkday_id' => $parkdayId,
                'template' => self::encodeJson($template),
            ]);
            if ($seriesId <= 0 || !$this->db->CommitTrans()) {
                $this->db->RollbackTrans();
                return $this->fail("The repeat couldn't be saved. Please try again.");
            }
        } catch (Throwable $e) {
            $this->db->RollbackTrans();
            error_log('ImpPlanSeries::createForParkDay: ' . $e->getMessage());
            return $this->fail("The repeat couldn't be saved. Please try again.");
        }

        $created = $this->materializeOne($seriesId, $today);
        return $this->ok(['SeriesId' => $seriesId, 'Created' => $created]);
    }

    /** Stop a series (its creator or a manager of its scope). Items already made stay. → SeriesId. */
    public function stop(int $seriesId): array
    {
        $s = $seriesId > 0 ? $this->seriesRow($seriesId) : null;
        if ($s === null) {
            return $this->fail('That repeat could not be found.');
        }
        $k = (int) $s['kingdom_id'];
        $p = (int) $s['park_id'];
        $gate = $this->need($k, $p);
        if ((int) $gate['Status'] !== 0) {
            return $gate;
        }
        if ((int) $s['created_by'] !== $this->actor && !$this->isManagerHere($k, $p)) {
            return $this->denied('Only the person who set up this repeat, or an officer, can stop it.');
        }
        if ((int) $s['active'] === 1) {
            if (!$this->exec('UPDATE ' . DB_PREFIX . 'imp_plan_series SET active = 0 WHERE imp_plan_series_id = :s', ['s' => $seriesId])) {
                return $this->fail("The repeat couldn't be stopped. Please try again.");
            }
            $tpl = self::decodeJson((string) $s['template']);
            $first = $this->row(
                'SELECT imp_plan_item_id FROM ' . DB_PREFIX . 'imp_plan_series_occurrence
                  WHERE imp_plan_series_id = :s ORDER BY occurrence_date LIMIT 1',
                ['s' => $seriesId]
            );
            $this->planLog('item', $first === null ? 0 : (int) $first['imp_plan_item_id'], 'series_stop', ['title' => (string) ($tpl['Title'] ?? ''), 'series_id' => $seriesId], $k, $p);
        }
        return $this->ok(['SeriesId' => $seriesId]);
    }

    // -----------------------------------------------------------------------
    // Reads
    // -----------------------------------------------------------------------

    /**
     * The park's next park day on or after $from as ImpPlanIdea facts: meet,
     * meet_lc, meet_day, meet_date, meet_info. $parkdayId > 0 asks for that
     * one; otherwise an in-person park day comes before a practice, an arts
     * day or an online one, because that is where to send someone new.
     * [] when none falls in the next PARKDAY_FACT_DAYS days. Park days are
     * public, so no role is needed.
     *
     * @return array<string, string>
     */
    public function parkdayFacts(int $parkId, string $from, int $parkdayId = 0): array
    {
        if ($parkId <= 0 || !$this->validDate($from)) {
            return [];
        }
        $best = null;
        foreach ($this->rows('SELECT * FROM ' . DB_PREFIX . 'parkday WHERE park_id = :p ORDER BY parkday_id', ['p' => $parkId]) as $pd) {
            if ($parkdayId > 0 && (int) $pd['parkday_id'] !== $parkdayId) {
                continue;
            }
            $rule = self::parkdayRule($pd);
            $date = $rule === null ? null : (self::occurrences($rule, $from, self::addDays($from, self::PARKDAY_FACT_DAYS))[0] ?? null);
            if ($date === null) {
                continue;
            }
            $online = (int) $pd['online'] === 1;
            $rank = [$online || (string) $pd['purpose'] !== 'park-day' ? 1 : 0, $online ? 1 : 0, $date, (string) $pd['time']];
            if ($best === null || $rank < $best['rank']) {
                $best = ['rank' => $rank, 'pd' => $pd, 'date' => $date];
            }
        }
        if ($best === null) {
            return [];
        }
        $pd = $best['pd'];
        $purpose = (string) $pd['purpose'];
        $meet = $purpose === 'other' ? 'Our next get-together' : (self::PURPOSES[$purpose] ?? 'Park day');
        $place = 'online';
        if ((int) $pd['online'] !== 1) {
            $at = (int) $pd['alternate_location'] === 1 && trim((string) $pd['address']) !== ''
                ? $pd
                : $this->row('SELECT address, city FROM ' . DB_PREFIX . 'park WHERE park_id = :p', ['p' => $parkId]);
            $place = $at === null ? '' : self::shortAddress((string) $at['address'], (string) $at['city']);
        }
        $date = ImpPlanIdea::dayLabel($best['date']);
        return [
            'meet' => $meet,
            'meet_lc' => $purpose === 'other' ? 'our next get-together' : lcfirst($meet),
            'meet_day' => (string) strtok($date, ','),
            'meet_date' => $date,
            'online' => $place === 'online' ? '1' : '',
            'meet_info' => ImpPlanIdea::info($date, ImpPlanIdea::timeLabel((string) $pd['time']), $place === '' || $place === 'online' ? $place : 'at ' . $place),
        ];
    }

    /** A postal address as people say it: no country or ZIP code, the city added when it is missing. */
    private static function shortAddress(string $address, string $city): string
    {
        $address = trim(preg_replace('/\s+/u', ' ', $address) ?? '', ' ,');
        $address = preg_replace('/,?\s*(USA|United States( of America)?|Canada)\.?$/i', '', $address) ?? $address;
        $address = trim(preg_replace('/\s+(\d{5}(-\d{4})?|[A-Z]\d[A-Z] ?\d[A-Z]\d)$/', '', $address) ?? $address, ' ,');
        $city = trim($city);
        if ($city !== '' && mb_stripos($address, $city) === false) {
            $address = $address === '' ? $city : $address . ', ' . $city;
        }
        return $address;
    }

    /**
     * Need view. The scope's series, active first, newest first: [{SeriesId,
     * Rule, IntervalWeeks, Weekday, WeekOfMonth, MonthDay, StartDate,
     * UntilDate, LeadDays, ParkdayId, Title, Type, Private, Active,
     * CreatedBy, CreatedByPersona, CanStop, NextDates (up to 3 occurrence
     * dates from today)}]. A private series reads "Private item" to anyone
     * outside its exact-scope team who did not create it.
     */
    public function listing(int $k, int $p): array
    {
        $gate = $this->need($k, $p);
        if ((int) $gate['Status'] !== 0) {
            return $gate;
        }
        $today = $this->today(null);
        $isManager = $this->isManagerHere($k, $p);
        $exact = null;
        $out = [];
        foreach ($this->rows(
            'SELECT * FROM ' . DB_PREFIX . 'imp_plan_series
              WHERE kingdom_id = :k AND park_id = :p
              ORDER BY active DESC, imp_plan_series_id DESC LIMIT 200',
            ['k' => $k, 'p' => $p]
        ) as $s) {
            $tpl = self::decodeJson((string) $s['template']);
            $private = !empty($tpl['Private']);
            $creator = (int) $s['created_by'];
            $title = (string) ($tpl['Title'] ?? '');
            if ($private && $creator !== $this->actor) {
                $exact ??= $this->isExactTeam($this->actor, $k, $p);
                if (!$exact) {
                    $title = 'Private item';
                }
            }
            $rule = $this->ruleOf($s);
            $next = [];
            // A series past its end makes nothing more: it is over, not running.
            $active = (int) $s['active'] === 1 && (string) $s['until_date'] >= $today;
            if ($active && $rule !== null) {
                $next = array_slice(self::occurrences($rule, $today, self::addDays($today, self::MAX_SPAN_DAYS)), 0, 3);
            }
            $out[] = [
                'SeriesId' => (int) $s['imp_plan_series_id'],
                'Rule' => (string) $s['rule'],
                'IntervalWeeks' => (int) $s['interval_weeks'],
                'Weekday' => (int) $s['weekday'],
                'WeekOfMonth' => (int) $s['week_of_month'],
                'MonthDay' => (int) $s['month_day'],
                'StartDate' => (string) $s['start_date'],
                'UntilDate' => (string) $s['until_date'],
                'LeadDays' => (int) $s['lead_days'],
                'ParkdayId' => (int) $s['parkday_id'],
                'Title' => $title,
                'Type' => (string) ($tpl['Type'] ?? 'social'),
                'Private' => $private,
                'Active' => $active,
                'CreatedBy' => $creator,
                'CreatedByPersona' => $this->personaOf($creator),
                'CanStop' => $active && ($creator === $this->actor || $isManager),
                'NextDates' => $next,
            ];
        }
        return $this->ok(['Series' => $out]);
    }

    /**
     * Need view. Make the scope's due occurrences: for each active series,
     * every occurrence date from today to today + HORIZON_DAYS (and not past
     * its end) that has no occurrence row becomes an item dated
     * occurrence − lead days (skipped when that is already past). Runs per
     * series inside a transaction that holds the series row, so two page
     * loads never make the same occurrence twice. → Created.
     */
    public function materialize(int $k, int $p, ?string $nowUtc = null): array
    {
        $gate = $this->need($k, $p);
        if ((int) $gate['Status'] !== 0) {
            return $gate;
        }
        $today = $this->today($nowUtc);
        $created = 0;
        foreach ($this->rows(
            'SELECT imp_plan_series_id FROM ' . DB_PREFIX . 'imp_plan_series
              WHERE kingdom_id = :k AND park_id = :p AND active = 1 AND until_date >= :today',
            ['k' => $k, 'p' => $p, 'today' => $today]
        ) as $s) {
            $created += $this->materializeOne((int) $s['imp_plan_series_id'], $today);
        }
        return $this->ok(['Created' => $created]);
    }

    /**
     * The park's park days in [$from, $to] (at most 366 days), soonest
     * first: [{ParkdayId, Date, Time ('H:i'), Purpose (label)}]. Park days are
     * public on the park's profile, so no role is needed.
     *
     * @return list<array{ParkdayId:int, Date:string, Time:string, Purpose:string}>
     */
    public function parkDayDates(int $parkId, string $from, string $to): array
    {
        if ($parkId <= 0 || !$this->validDate($from) || !$this->validDate($to) || $to < $from
            || $to > self::addDays($from, self::MAX_SPAN_DAYS)) {
            return [];
        }
        $out = [];
        foreach ($this->rows(
            'SELECT * FROM ' . DB_PREFIX . 'parkday WHERE park_id = :p ORDER BY parkday_id',
            ['p' => $parkId]
        ) as $pd) {
            $rule = self::parkdayRule($pd);
            if ($rule === null) {
                continue;
            }
            $time = substr((string) $pd['time'], 0, 5);
            foreach (self::occurrences($rule, $from, $to) as $d) {
                $out[] = [
                    'ParkdayId' => (int) $pd['parkday_id'],
                    'Date' => $d,
                    'Time' => $time,
                    'Purpose' => self::PURPOSES[(string) $pd['purpose']] ?? 'Park day',
                ];
            }
        }
        usort($out, static fn (array $a, array $b): int => [$a['Date'], $a['Time'], $a['ParkdayId']] <=> [$b['Date'], $b['Time'], $b['ParkdayId']]);
        return $out;
    }

    /**
     * The dates a repeat rule makes inside [from, to], sorted (pure; mirrors
     * ImpPlanCore.occurrences, shared cases in
     * tests/js/fixtures/imp-plan-occurrences.json). $rule: Rule (weekly |
     * every_n_weeks | monthly_weekday | monthly_day), Weekday (ISO 1-7),
     * IntervalWeeks (1-12, every_n_weeks), WeekOfMonth (1-4, 5 = last),
     * MonthDay (1-31; past a short month's end, its last day), Start and
     * Until (optional Y-m-d bounds). every_n_weeks counts its weeks from the
     * first Weekday on or after Start (from, when there is no Start). A bad
     * rule or range is [].
     *
     * Strict (optional, true for rules read from ork_parkday, as ORK's
     * Park::CalculateNextParkDay reads them): WeekOfMonth 5 is the fifth
     * Weekday, and a month without one is skipped; a MonthDay past a month's
     * end skips that month. Rules made by createFromItem are not strict.
     *
     * @return list<string>
     */
    public static function occurrences(array $rule, string $from, string $to): array
    {
        $f = self::dayNum($from);
        $t = self::dayNum($to);
        if ($f === null || $t === null) {
            return [];
        }
        $start = null;
        $until = null;
        if (trim((string) ($rule['Start'] ?? '')) !== '') {
            $start = self::dayNum((string) $rule['Start']);
            if ($start === null) {
                return [];
            }
        }
        if (trim((string) ($rule['Until'] ?? '')) !== '') {
            $until = self::dayNum((string) $rule['Until']);
            if ($until === null) {
                return [];
            }
        }
        $lo = $start === null ? $f : max($f, $start);
        $hi = $until === null ? $t : min($t, $until);
        if ($lo > $hi) {
            return [];
        }
        $kind = (string) ($rule['Rule'] ?? '');
        $out = [];

        if ($kind === 'weekly' || $kind === 'every_n_weeks') {
            $wd = self::intIn($rule['Weekday'] ?? null, 1, 7);
            $n = $kind === 'weekly' ? 1 : self::intIn($rule['IntervalWeeks'] ?? null, 1, 12);
            if ($wd === null || $n === null) {
                return [];
            }
            $step = 7 * $n;
            $origin = $start ?? $f;
            $anchor = $origin + ((($wd % 7) - self::dow($origin) + 7) % 7);
            $z = $anchor >= $lo ? $anchor : $anchor + (int) ceil(($lo - $anchor) / $step) * $step;
            for (; $z <= $hi; $z += $step) {
                $out[] = self::fromNum($z);
            }
            return $out;
        }
        if ($kind !== 'monthly_weekday' && $kind !== 'monthly_day') {
            return [];
        }
        $strict = ($rule['Strict'] ?? false) === true;
        $wd = null;
        $wom = null;
        $md = null;
        if ($kind === 'monthly_weekday') {
            $wd = self::intIn($rule['Weekday'] ?? null, 1, 7);
            $wom = self::intIn($rule['WeekOfMonth'] ?? null, 1, 5);
            if ($wd === null || $wom === null) {
                return [];
            }
        } else {
            $md = self::intIn($rule['MonthDay'] ?? null, 1, 31);
            if ($md === null) {
                return [];
            }
        }
        [$y, $m] = array_map('intval', explode('-', substr(self::fromNum($lo), 0, 7)));
        [$ly, $lm] = array_map('intval', explode('-', substr(self::fromNum($hi), 0, 7)));
        while ($y < $ly || ($y === $ly && $m <= $lm)) {
            $dim = (int) gmdate('t', gmmktime(0, 0, 0, $m, 1, $y));
            if ($md !== null) {
                $z = $strict && $md > $dim ? null : self::dayOf($y, $m, min($md, $dim));
            } elseif ($wom < 5 || $strict) {
                $first = self::dayOf($y, $m, 1);
                $z = $first + ((($wd % 7) - self::dow($first) + 7) % 7) + 7 * ($wom - 1);
                if ($z > $first + $dim - 1) {
                    $z = null;   // strict: no fifth Weekday this month
                }
            } else {
                $end = self::dayOf($y, $m, $dim);
                $z = $end - ((self::dow($end) - ($wd % 7) + 7) % 7);
            }
            if ($z !== null && $z >= $lo && $z <= $hi) {
                $out[] = self::fromNum($z);
            }
            if (++$m > 12) {
                $m = 1;
                $y++;
            }
        }
        return $out;
    }

    // -----------------------------------------------------------------------
    // Materializing
    // -----------------------------------------------------------------------

    /** Make one series' due occurrences; returns how many items were made. */
    private function materializeOne(int $seriesId, string $today): int
    {
        $horizon = self::addDays($today, self::HORIZON_DAYS);
        $made = 0;
        $this->db->BeginTrans();
        try {
            $s = $this->row(
                'SELECT * FROM ' . DB_PREFIX . 'imp_plan_series WHERE imp_plan_series_id = :s FOR UPDATE',
                ['s' => $seriesId]
            );
            if ($s === null || (int) $s['active'] !== 1) {
                $this->db->RollbackTrans();
                return 0;
            }
            $k = (int) $s['kingdom_id'];
            $p = (int) $s['park_id'];
            $parkdayId = (int) $s['parkday_id'];
            $pd = null;
            if ($parkdayId > 0) {
                $pd = $this->parkdayRow($parkdayId);
                if ($pd === null || (int) $pd['park_id'] !== $p) {
                    // The park day is gone: the series stops; made items stay.
                    $this->exec('UPDATE ' . DB_PREFIX . 'imp_plan_series SET active = 0 WHERE imp_plan_series_id = :s', ['s' => $seriesId]);
                    $this->db->CommitTrans();
                    return 0;
                }
            }
            $rule = $this->ruleOf($s, $pd);
            $dates = $rule === null ? [] : self::occurrences($rule, $today, $horizon);
            if ($dates === []) {
                $this->db->RollbackTrans();
                return 0;
            }
            $have = [];
            foreach ($this->rows(
                'SELECT occurrence_date FROM ' . DB_PREFIX . 'imp_plan_series_occurrence
                  WHERE imp_plan_series_id = :s AND occurrence_date BETWEEN :a AND :b',
                ['s' => $seriesId, 'a' => $today, 'b' => $horizon]
            ) as $o) {
                $have[(string) $o['occurrence_date']] = true;
            }
            $tpl = self::decodeJson((string) $s['template']);
            $lead = (int) $s['lead_days'];
            $creator = (int) $s['created_by'];
            // Items belong to the person who set the repeat up while they keep a role here.
            $author = $creator > 0 && Ork3::$Lib->impaccess->roleFor($creator, $k, $p) !== null ? $creator : $this->actor;
            foreach ($dates as $occ) {
                if (isset($have[$occ])) {
                    continue;
                }
                $date = self::addDays($occ, -$lead);
                if ($date < $today) {
                    continue;   // too late to plan for this one
                }
                $itemId = $this->makeItem($k, $p, $author, $tpl, $date, $occ, $seriesId, $parkdayId > 0);
                if ($itemId <= 0) {
                    continue;
                }
                $this->exec(
                    'INSERT IGNORE INTO ' . DB_PREFIX . 'imp_plan_series_occurrence (imp_plan_series_id, occurrence_date, imp_plan_item_id)
                     VALUES (:s, :d, :id)',
                    ['s' => $seriesId, 'd' => $occ, 'id' => $itemId]
                );
                $made++;
            }
            if (!$this->db->CommitTrans()) {
                $this->db->RollbackTrans();
                return 0;
            }
        } catch (Throwable $e) {
            $this->db->RollbackTrans();
            error_log('ImpPlanSeries::materialize: ' . $e->getMessage());
            return 0;
        }
        return $made;
    }

    /**
     * One occurrence through ImpPlanItem::create (so every item rule applies).
     * When the template no longer validates (an assignee who lost access, a
     * campaign or channel that is gone) it retries without those.
     */
    private function makeItem(int $k, int $p, int $author, array $tpl, string $date, string $occurrence, int $seriesId, bool $parkday): int
    {
        $title = (string) ($tpl['Title'] ?? '');
        $caption = (string) ($tpl['Caption'] ?? '');
        if ($parkday && trim($caption) === '') {
            $s = $this->seriesRow($seriesId);
            $caption = ImpPlanIdea::parkdayCaption(
                intdiv((int) self::dayNum($occurrence), 7),
                $this->parkdayFacts($p, $occurrence, (int) ($s['parkday_id'] ?? 0)) + ['group' => $this->scopeName($k, $p)],
                $this->brandTags($k, $p)
            );
        }
        if ($parkday) {
            // {weekday} names the park day itself, not the day the post goes out.
            $title = str_replace('{weekday}', gmdate('l', strtotime($occurrence . ' 00:00:00 UTC')), $title);
        }
        $in = [
            'Type' => (string) ($tpl['Type'] ?? 'social'),
            'Title' => $title,
            'Date' => $date,
            'Time' => !empty($tpl['HasTime']) ? (string) ($tpl['Time'] ?? '') : '',
            'Tz' => (string) ($tpl['Tz'] ?? ''),
            'Caption' => $caption,
            'Notes' => (string) ($tpl['Notes'] ?? ''),
            'Details' => is_array($tpl['Details'] ?? null) ? $tpl['Details'] : [],
            'ChannelIds' => is_array($tpl['ChannelIds'] ?? null) ? $tpl['ChannelIds'] : [],
            'AssigneeId' => (int) ($tpl['AssigneeId'] ?? 0),
            'CampaignId' => (int) ($tpl['CampaignId'] ?? 0),
            'Private' => !empty($tpl['Private']),
            'SeriesId' => $seriesId,
        ];
        if (isset($tpl['TemplateKey'])) {
            $in['TemplateKey'] = (string) $tpl['TemplateKey'];
        }
        $items = $this->items($author);
        $tries = [
            $in,
            ['AssigneeId' => 0, 'CampaignId' => 0] + $in,
            ['AssigneeId' => 0, 'CampaignId' => 0, 'ChannelIds' => []] + $in,
        ];
        foreach ($tries as $try) {
            $r = $items->create($k, $p, $try);
            if ((int) $r['Status'] === 0) {
                return (int) $r['ItemId'];
            }
            if ((int) $r['Status'] !== 1) {
                break;   // denied: retrying won't help
            }
        }
        return 0;
    }

    /** The rule array occurrences() takes for a stored series (a park-day series reads its park day); null when it has none. */
    private function ruleOf(array $s, ?array $pd = null): ?array
    {
        if ((int) $s['parkday_id'] > 0) {
            $pd ??= $this->parkdayRow((int) $s['parkday_id']);
            $rule = $pd === null ? null : self::parkdayRule($pd);
            if ($rule === null) {
                return null;
            }
            $rule['Start'] = $rule['Start'] ?? (string) $s['start_date'];
            $rule['Until'] = (string) $s['until_date'];
            return $rule;
        }
        return [
            'Rule' => (string) $s['rule'],
            'IntervalWeeks' => (int) $s['interval_weeks'],
            'Weekday' => (int) $s['weekday'],
            'WeekOfMonth' => (int) $s['week_of_month'],
            'MonthDay' => (int) $s['month_day'],
            'Start' => (string) $s['start_date'],
            'Until' => (string) $s['until_date'],
        ];
    }

    /**
     * An ork_parkday row's recurrence as a rule: weekly → weekly;
     * every-x-weeks → every_n_weeks from its start_date; week-of-month →
     * monthly_weekday; monthly → monthly_day. Monthly rules are Strict, as
     * Park::CalculateNextParkDay reads the row: week_of_month 5 is the fifth
     * weekday (none that month, no park day) and month_day 29-31 skips the
     * months too short for it. null when the row has no usable rule.
     */
    private static function parkdayRule(array $pd): ?array
    {
        $wd = self::WEEKDAYS[(string) ($pd['week_day'] ?? '')] ?? 0;
        switch ((string) ($pd['recurrence'] ?? '')) {
            case 'weekly':
                return $wd > 0 ? ['Rule' => 'weekly', 'Weekday' => $wd] : null;
            case 'every-x-weeks':
                $start = substr((string) ($pd['start_date'] ?? ''), 0, 10);
                $n = (int) ($pd['week_interval'] ?? 0);
                if ($wd <= 0 || $n < 1 || $n > 12 || self::dayNum($start) === null || $start === self::NO_DATE) {
                    return null;
                }
                return ['Rule' => 'every_n_weeks', 'IntervalWeeks' => $n, 'Weekday' => $wd, 'Start' => $start];
            case 'week-of-month':
                $w = (int) ($pd['week_of_month'] ?? 0);
                return $wd > 0 && $w >= 1 && $w <= 5 ? ['Rule' => 'monthly_weekday', 'Weekday' => $wd, 'WeekOfMonth' => $w, 'Strict' => true] : null;
            case 'monthly':
                $d = (int) ($pd['month_day'] ?? 0);
                return $d >= 1 && $d <= 31 ? ['Rule' => 'monthly_day', 'MonthDay' => $d, 'Strict' => true] : null;
        }
        return null;
    }

    /**
     * A createFromItem rule, checked, with defaults from the item's date.
     * → Rule, IntervalWeeks, Weekday, WeekOfMonth, Until; or Error.
     */
    private static function cleanRule(array $rule, string $start): array
    {
        $kind = (string) ($rule['Rule'] ?? '');
        if (!in_array($kind, self::RULES, true)) {
            return ['Error' => 'Choose how often it repeats.'];
        }
        $startNum = self::dayNum($start);
        if ($startNum === null) {
            return ['Error' => 'Choose a date.'];
        }
        $iso = self::dow($startNum) === 0 ? 7 : self::dow($startNum);
        $wd = isset($rule['Weekday']) && $rule['Weekday'] !== '' && (int) $rule['Weekday'] !== 0
            ? self::intIn($rule['Weekday'], 1, 7) : $iso;
        if ($wd === null) {
            return ['Error' => 'Choose a day of the week.'];
        }
        $n = 1;
        if ($kind === 'every_n_weeks') {
            $n = self::intIn($rule['IntervalWeeks'] ?? null, 1, 12);
            if ($n === null) {
                return ['Error' => 'Choose every 1 to 12 weeks.'];
            }
        }
        $wom = 0;
        if ($kind === 'monthly_weekday') {
            $wom = isset($rule['WeekOfMonth']) && $rule['WeekOfMonth'] !== '' && (int) $rule['WeekOfMonth'] !== 0
                ? self::intIn($rule['WeekOfMonth'], 1, 5) : (int) ceil((int) substr($start, 8, 2) / 7);
            if ($wom === null) {
                return ['Error' => 'Choose which week of the month.'];
            }
        }
        $max = self::addDays($start, self::MAX_SPAN_DAYS);
        $until = trim((string) ($rule['Until'] ?? ''));
        if ($until === '') {
            $until = $max;
        } elseif (self::dayNum($until) === null || $until < $start) {
            return ['Error' => 'Choose an end date after the first one.'];
        } elseif ($until > $max) {
            return ['Error' => 'A repeat can run for up to a year. Choose an earlier end date.'];
        }
        return ['Rule' => $kind, 'IntervalWeeks' => $n, 'Weekday' => $wd, 'WeekOfMonth' => $wom, 'Until' => $until];
    }

    // -----------------------------------------------------------------------
    // Rows
    // -----------------------------------------------------------------------

    private function insertSeries(array $cols): int
    {
        $cols += ['active' => 1, 'created_by' => $this->actor, 'created_at' => gmdate('Y-m-d H:i:s')];
        $names = array_keys($cols);
        $ok = $this->exec(
            'INSERT INTO ' . DB_PREFIX . 'imp_plan_series (' . implode(', ', $names) . ')
             VALUES (:' . implode(', :', $names) . ')',
            $cols
        );
        return $ok ? $this->lastId() : 0;
    }

    private function seriesRow(int $id): ?array
    {
        return $this->row('SELECT * FROM ' . DB_PREFIX . 'imp_plan_series WHERE imp_plan_series_id = :s', ['s' => $id]);
    }

    private function itemRow(int $id): ?array
    {
        return $this->row('SELECT * FROM ' . DB_PREFIX . 'imp_plan_item WHERE imp_plan_item_id = :id', ['id' => $id]);
    }

    private function parkdayRow(int $id): ?array
    {
        return $this->row('SELECT * FROM ' . DB_PREFIX . 'parkday WHERE parkday_id = :id', ['id' => $id]);
    }

    /** @return list<int> */
    private function channelIdsOf(int $itemId): array
    {
        return array_map(
            static fn (array $r): int => (int) $r['imp_plan_channel_id'],
            $this->rows(
                'SELECT imp_plan_channel_id FROM ' . DB_PREFIX . 'imp_plan_item_channel
                  WHERE imp_plan_item_id = :id ORDER BY imp_plan_channel_id',
                ['id' => $itemId]
            )
        );
    }

    /** The parkday.1 row of ImpPlanTemplate (a built-in fallback if it is missing). */
    private function parkdayTemplate(): array
    {
        foreach (ImpPlanTemplate::TEMPLATES['parkday'] ?? [] as $t) {
            if (($t['key'] ?? '') === 'parkday.1') {
                return $t;
            }
        }
        return ['key' => 'parkday.1', 'offset' => -self::PARKDAY_LEAD_DAYS, 'type' => 'social', 'title' => 'See you at {park} {weekday}'];
    }

    private function items(?int $actor = null): ImpPlanItem
    {
        $i = new ImpPlanItem();
        $i->setActor($actor ?? $this->actor);
        return $i;
    }

    private function today(?string $nowUtc): string
    {
        return substr($this->nowUtc($nowUtc), 0, 10);
    }

    // -----------------------------------------------------------------------
    // Pure helpers (day numbers: days since 1970-01-01, UTC)
    // -----------------------------------------------------------------------

    private static function dayNum(string $s): ?int
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', trim($s), $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }
        return self::dayOf((int) $m[1], (int) $m[2], (int) $m[3]);
    }

    private static function dayOf(int $y, int $m, int $d): int
    {
        // Midnight UTC is an exact multiple of a day, before 1970 too.
        return intdiv(gmmktime(0, 0, 0, $m, $d, $y), 86400);
    }

    private static function fromNum(int $n): string
    {
        return gmdate('Y-m-d', $n * 86400);
    }

    /** 0 = Sunday … 6 = Saturday (1970-01-01 was a Thursday). */
    private static function dow(int $n): int
    {
        return (($n % 7) + 7 + 4) % 7;
    }

    private static function addDays(string $date, int $days): string
    {
        $n = self::dayNum($date);
        return $n === null ? $date : self::fromNum($n + $days);
    }

    /** An integer in [lo, hi] (ints, integral floats and digit strings), else null. */
    private static function intIn($v, int $lo, int $hi): ?int
    {
        if (is_int($v)) {
            $n = $v;
        } elseif (is_float($v) && floor($v) === $v) {
            $n = (int) $v;
        } elseif (is_string($v) && preg_match('/^\s*-?\d+\s*$/', $v) === 1) {
            $n = (int) trim($v);
        } else {
            return null;
        }
        return $n >= $lo && $n <= $hi ? $n : null;
    }

    private static function decodeJson(string $s): array
    {
        $v = json_decode($s, true);
        return is_array($v) ? $v : [];
    }

    private static function encodeJson(array $v): string
    {
        $j = json_encode((object) $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        return $j === false ? '{}' : $j;
    }
}

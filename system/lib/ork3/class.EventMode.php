<?php

/**
 * Event Mode: the attendee app for an occurrence that is running now.
 * Pure rules (static, no database) plus the few queries the prompt and the page need.
 * Not exposed on the JSON gateway.
 */
class EventMode extends Ork3
{
    public const PROMPT_CACHE_KEY     = 'event_mode_prompt_cache';
    public const PROMPT_TTL           = 120;   // seconds
    public const PROMPT_FAILED_KEY    = 'event_mode_prompt_failed'; // ['uid'=>int,'at'=>int] in the PHP session: the last lookup failed
    public const PROMPT_BACKOFF       = 20;    // seconds a failed lookup is not retried
    public const PROMPT_DISMISSED_KEY = 'event_mode_prompt_dismissed'; // ['uid'=>int,'keys'=>list<string>] (max 20 keys), held in the PHP session, read only for the same uid
    public const PROMPT_DISMISSED_MAX = 20;
    public const SHARED_CACHE_TTL     = 30;    // seconds, Ghettocache
    public const SHARED_STALE_TTL     = 600;   // seconds: last good shared copy, served while another request rebuilds
    public const SHARED_LOCK_TTL      = 15;    // seconds: rebuild lock (memcached add)
    public const PERSONAL_TTL         = 20;    // seconds: per-viewer Me/Others memo
    public const PERSONAL_KEEP_TTL    = 300;   // seconds: how long the memo entry lives (deltas reuse its Dietary)
    public const BOARD_DAY_START_MIN  = 300;   // 5:00am tail, matches evb-core BOARD_DAY_START
    public const SHARED_WARN_BYTES    = 900000; // log a shared entry this big (memcached refuses items over ~1MB)
    public const ROSTER_RSVP_STATUSES = ['going', 'interested']; // RSVPs that see the roster

    private const DIET_COLUMNS = [
        'DietVegetarian' => 'Vegetarian', 'DietVegan' => 'Vegan', 'DietHalal' => 'Halal',
        'DietKosher' => 'Kosher', 'DietKeto' => 'Keto', 'DietPaleo' => 'Paleo',
    ];
    private const RESTRICT_COLUMNS = [
        'RestrictDairy' => 'No dairy', 'RestrictEggs' => 'No eggs', 'RestrictFish' => 'No fish',
        'RestrictHoney' => 'No honey', 'RestrictPoultry' => 'No poultry', 'RestrictBeef' => 'No beef',
        'RestrictPork' => 'No pork', 'RestrictShellfish' => 'No shellfish',
    ];
    private const ALLERGEN_COLUMNS = [
        'AllergenMilk' => 'Milk', 'AllergenEggs' => 'Eggs', 'AllergenFish' => 'Fish',
        'AllergenShellfish' => 'Shellfish', 'AllergenTreenuts' => 'Tree nuts', 'AllergenPeanuts' => 'Peanuts',
        'AllergenWheat' => 'Wheat', 'AllergenSoy' => 'Soy', 'AllergenSesame' => 'Sesame',
        'AllergenGarlic' => 'Garlic', 'AllergenGluten' => 'Gluten', 'AllergenOnion' => 'Onion',
        'AllergenMushroom' => 'Mushroom', 'AllergenCorn' => 'Corn', 'AllergenCoconut' => 'Coconut',
        'AllergenCocoa' => 'Cocoa', 'AllergenNightshades' => 'Nightshades',
    ];

    public function __construct()
    {
        parent::__construct();
    }

    /** @return array{0:string,1:string}|null [firstDay, lastDay] as Y-m-d */
    private static function dayRange(?string $start, ?string $end): ?array
    {
        $start = trim((string)$start);
        if (!preg_match('/^(\d{4}-\d{2}-\d{2})/', $start, $m) || $m[1] === '0000-00-00') {
            return null;
        }
        $first = $m[1];
        $last = $first;
        $end = trim((string)$end);
        if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $end, $e) && $e[1] !== '0000-00-00' && $end >= $start) {
            $last = $e[1];
        }
        return [$first, $last];
    }

    /**
     * First day = DATE(start); last = DATE(end) if end >= start else first; running when
     * first <= today <= last, or today == last+1 and time < 05:00. $now is 'Y-m-d H:i[:s]'.
     */
    public static function IsRunning(?string $start, ?string $end, string $now): bool
    {
        return self::State($start, $end, $now) === 'live';
    }

    /** 'upcoming' | 'live' | 'ended' by the same day rule. */
    public static function State(?string $start, ?string $end, string $now): string
    {
        $range = self::dayRange($start, $end);
        if ($range === null || !preg_match('/^(\d{4}-\d{2}-\d{2})(?:[ T](\d{2}):(\d{2}))?/', $now, $n)) {
            return 'ended';
        }
        $today = $n[1];
        $min = isset($n[2]) ? ((int)$n[2]) * 60 + (int)$n[3] : 0;
        [$first, $last] = $range;
        if ($today < $first) {
            return 'upcoming';
        }
        if ($today <= $last) {
            return 'live';
        }
        $dayAfter = date('Y-m-d', strtotime($last . ' 12:00:00 +1 day'));
        if ($today === $dayAfter && $min < self::BOARD_DAY_START_MIN) {
            return 'live';
        }
        return 'ended';
    }

    /**
     * The occurrence an Event Mode link without one opens: the running one (latest start
     * when several run), else the next upcoming, else the latest past; 0 for none.
     *
     * @param list<array{DetailId: int, Start: string, End: string}> $occurrences
     */
    public static function PickOccurrence(array $occurrences, string $now): int
    {
        $best = null;
        foreach ($occurrences as $o) {
            $state = self::State($o['Start'], $o['End'], $now);
            $rank = ['live' => 0, 'upcoming' => 1, 'ended' => 2][$state];
            // Soonest first for upcoming, latest first otherwise; ties go to the higher id.
            $cmp = $best === null ? -1 : ($rank <=> $best['rank']);
            if ($cmp === 0) {
                $byStart = strcmp($o['Start'], $best['Start']);
                $cmp = $state === 'upcoming' ? $byStart : -$byStart;
            }
            if ($cmp < 0 || ($cmp === 0 && $o['DetailId'] > $best['DetailId'])) {
                $best = $o + ['rank' => $rank];
            }
        }
        return $best === null ? 0 : (int)$best['DetailId'];
    }

    /** PickOccurrence over the event's occurrences; 0 when it has none or they cannot be read. */
    public function default_occurrence_id(int $eventId): int
    {
        if ($eventId <= 0) {
            return 0;
        }
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT event_calendardetail_id, event_start, event_end FROM ' . DB_PREFIX . 'event_calendardetail
             WHERE event_id = ' . $eventId
        );
        $list = [];
        while ($rs && $rs->Next()) {
            $list[] = [
                'DetailId' => (int)$rs->event_calendardetail_id,
                'Start' => (string)$rs->event_start,
                'End' => (string)$rs->event_end,
            ];
        }
        return self::PickOccurrence($list, date('Y-m-d H:i'));
    }

    /** True while the uid's last failed prompt lookup is too recent to try again. $failed is PROMPT_FAILED_KEY's value. */
    public static function PromptBackingOff($failed, int $uid, int $now): bool
    {
        return is_array($failed)
            && (int)($failed['uid'] ?? 0) === $uid
            && $now - (int)($failed['at'] ?? 0) < self::PROMPT_BACKOFF;
    }

    /**
     * Keep running candidates; order signed_in first, then later Start, then higher DetailId.
     * Returns null or ['Pick' => candidate, 'Others' => list<candidate>].
     */
    public static function PickPrompt(array $candidates, string $now): ?array
    {
        $running = [];
        foreach ($candidates as $c) {
            if (self::IsRunning($c['Start'] ?? null, $c['End'] ?? null, $now)) {
                $running[] = $c;
            }
        }
        if (!$running) {
            return null;
        }
        usort($running, function ($a, $b) {
            $sa = !empty($a['SignedIn']) ? 1 : 0;
            $sb = !empty($b['SignedIn']) ? 1 : 0;
            if ($sa !== $sb) {
                return $sb <=> $sa;
            }
            $c = strcmp((string)($b['Start'] ?? ''), (string)($a['Start'] ?? ''));
            if ($c !== 0) {
                return $c;
            }
            return ((int)($b['DetailId'] ?? 0)) <=> ((int)($a['DetailId'] ?? 0));
        });
        $pick = array_shift($running);
        return ['Pick' => $pick, 'Others' => array_values($running)];
    }

    /**
     * Pure memo: returns ['hit' => bool, 'entry' => list<candidate>, 'cache' => array].
     * Hit when is_array($cache), $cache['uid'] === $uid, isset($cache['list']),
     * $now - $cache['at'] < PROMPT_TTL. On miss calls $compute() once.
     */
    public static function MemoPrompt($cache, int $uid, int $now, callable $compute): array
    {
        if (
            is_array($cache)
            && isset($cache['uid'], $cache['at'], $cache['list'])
            && $cache['uid'] === $uid
            && is_array($cache['list'])
            && is_numeric($cache['at'])
            && ($now - (int)$cache['at']) < self::PROMPT_TTL
        ) {
            return ['hit' => true, 'entry' => $cache['list'], 'cache' => $cache];
        }
        $list = $compute();
        if (!is_array($list)) {
            $list = [];
        }
        return [
            'hit'   => false,
            'entry' => $list,
            'cache' => ['uid' => $uid, 'at' => $now, 'list' => $list],
        ];
    }

    /**
     * Board day of $now ('Y-m-d H:i[:s]'): the calendar date of now minus the 5:00am
     * tail, so 00:30 Saturday still belongs to Friday (matches evb-core boardDay).
     */
    public static function BoardDay(string $now): string
    {
        if (!preg_match('/^(\d{4}-\d{2}-\d{2})(?:[ T](\d{2}):(\d{2}))?/', $now, $n)) {
            return date('Y-m-d');
        }
        $min = isset($n[2]) ? ((int)$n[2]) * 60 + (int)$n[3] : 0;
        if (isset($n[2]) && $min < self::BOARD_DAY_START_MIN) {
            return date('Y-m-d', strtotime($n[1] . ' 12:00:00 -1 day'));
        }
        return $n[1];
    }

    /** Dismiss key of a candidate on a board day: "{DetailId}:{Y-m-d}". */
    public static function PromptKey(array $c, string $boardDay): string
    {
        return ((int)($c['DetailId'] ?? 0)) . ':' . $boardDay;
    }

    /** Only a 'going' RSVP or a sign-in earns the strip before the event is running. */
    private static function committed(array $c): bool
    {
        return !empty($c['SignedIn']) || (string)($c['RsvpStatus'] ?? '') === 'going';
    }

    /**
     * Prompt array of the architecture §2.3 from candidates (null when none), given
     * server now and the dismissed-key list. Keys use the board day (now - 5h).
     * Dismissed candidates are skipped and the next running one is picked; More counts
     * the other running, not-dismissed candidates. A candidate not running on the server
     * clock but within the window is returned with Visible=false (the device clock may
     * un-hide); that hidden fallback is only for 'going' RSVPs and sign-ins, so an
     * 'interested' RSVP shows the strip only while the event is running.
     */
    public static function BuildPrompt(array $candidates, string $now, array $dismissed): ?array
    {
        $today = substr($now, 0, 10);
        $boardDay = self::BoardDay($now);
        $open = [];
        foreach ($candidates as $c) {
            if (!in_array(self::PromptKey($c, $boardDay), $dismissed, true)) {
                $open[] = $c;
            }
        }
        $picked = self::PickPrompt($open, $now);
        if ($picked !== null) {
            $c = $picked['Pick'];
            return self::promptRow($c, self::PromptKey($c, $boardDay), true, count($picked['Others']));
        }
        // Nothing running on the server clock: offer the best in-window candidate hidden.
        $pool = [];
        foreach ($open as $c) {
            if (!self::committed($c)) {
                continue;
            }
            if (self::State($c['Start'] ?? null, $c['End'] ?? null, $now) !== 'ended') {
                // upcoming but within the candidate window (the query already bounds it)
                $pool[] = $c;
            } else {
                // ended on the server clock; the device may be a day behind: keep it too
                $range = self::dayRange($c['Start'] ?? null, $c['End'] ?? null);
                if ($range !== null && $range[1] >= date('Y-m-d', strtotime($today . ' 12:00:00 -1 day'))) {
                    $pool[] = $c;
                }
            }
        }
        if (!$pool) {
            return null;
        }
        usort($pool, function ($a, $b) {
            $sa = !empty($a['SignedIn']) ? 1 : 0;
            $sb = !empty($b['SignedIn']) ? 1 : 0;
            if ($sa !== $sb) {
                return $sb <=> $sa;
            }
            $c = strcmp((string)($b['Start'] ?? ''), (string)($a['Start'] ?? ''));
            return $c !== 0 ? $c : ((int)($b['DetailId'] ?? 0)) <=> ((int)($a['DetailId'] ?? 0));
        });
        $c = $pool[0];
        return self::promptRow($c, self::PromptKey($c, $boardDay), false, 0);
    }

    private static function promptRow(array $c, string $key, bool $visible, int $more): array
    {
        $signedIn = !empty($c['SignedIn']);
        return [
            'EventId'    => (int)$c['EventId'],
            'DetailId'   => (int)$c['DetailId'],
            'Name'       => (string)$c['Name'],
            'Reason'     => $signedIn ? 'signed_in' : 'rsvp',
            'RsvpStatus' => (string)($c['RsvpStatus'] ?? ''),
            'Start'      => substr((string)($c['Start'] ?? ''), 0, 16),
            'End'        => substr((string)($c['End'] ?? ''), 0, 16),
            'Visible'    => $visible,
            'Key'        => $key,
            'More'       => $more,
        ];
    }

    /** '^\d+:\d{4}-\d{2}-\d{2}$' */
    public static function IsValidPromptKey(string $key): bool
    {
        return (bool)preg_match('/^\d+:\d{4}-\d{2}-\d{2}\z/', $key);
    }

    /** Append $key, de-duplicate, keep the newest PROMPT_DISMISSED_MAX. */
    public static function AddDismissedKey(array $list, string $key): array
    {
        $list = array_values(array_filter($list, fn ($k) => $k !== $key));
        $list[] = $key;
        if (count($list) > self::PROMPT_DISMISSED_MAX) {
            $list = array_slice($list, -self::PROMPT_DISMISSED_MAX);
        }
        return array_values($list);
    }

    /**
     * Dismissed keys of $uid from the stored value ['uid'=>int,'keys'=>list<string>].
     * Another user's list, or the old unscoped list shape, reads as empty.
     */
    public static function DismissedFor($stored, int $uid): array
    {
        if (!is_array($stored) || !isset($stored['uid'], $stored['keys']) || (int)$stored['uid'] !== $uid || $uid <= 0 || !is_array($stored['keys'])) {
            return [];
        }
        return array_values(array_filter($stored['keys'], 'is_string'));
    }

    /** Stored value after $uid dismisses $key (another user's list is replaced). */
    public static function StoreDismissed($stored, int $uid, string $key): array
    {
        return ['uid' => $uid, 'keys' => self::AddDismissedKey(self::DismissedFor($stored, $uid), $key)];
    }

    /**
     * A dismiss request is accepted only for a valid key whose DetailId is one of the
     * viewer's current prompt candidates and whose date is within a day of the board day.
     */
    public static function IsDismissableKey(string $key, array $candidates, string $now): bool
    {
        if (!self::IsValidPromptKey($key)) {
            return false;
        }
        [$detail, $date] = explode(':', $key, 2);
        $day = self::BoardDay($now);
        $ts = strtotime($day . ' 12:00:00');
        if ($date < date('Y-m-d', strtotime('-1 day', $ts)) || $date > date('Y-m-d', strtotime('+1 day', $ts))) {
            return false;
        }
        foreach ($candidates as $c) {
            if ((int)($c['DetailId'] ?? 0) === (int)$detail && (int)$detail > 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * Candidates for the prompt (architecture §6.2). $q: ['MundaneId'=>int,
     * 'Today'=>'Y-m-d' (optional)]. Takes a caller-supplied MundaneId and no token, so
     * the name is lower-case with '_' (JsonServer::validate_method refuses it) and the
     * first parameter is not $request (JsonServer::IsExposed refuses it).
     * Throws RuntimeException when the query fails, so a failure is never read (and
     * memoised) as "no candidates".
     * @return list<array{EventId:int,DetailId:int,Name:string,Start:string,End:string,SignedIn:bool,Rsvp:bool,RsvpStatus:string}>
     */
    public function active_occurrences_for_player(array $q): array
    {
        $uid = (int)($q['MundaneId'] ?? 0);
        if ($uid <= 0) {
            return [];
        }
        $today = (string)($q['Today'] ?? date('Y-m-d'));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $today)) {
            $today = date('Y-m-d');
        }
        $ts = strtotime($today . ' 12:00:00');
        $windowStart = date('Y-m-d', strtotime('-1 day', $ts));
        $windowEnd   = date('Y-m-d', strtotime('+1 day', $ts));
        $floor       = date('Y-m-d', strtotime('-62 days', $ts));
        $rsvpCeil    = date('Y-m-d', strtotime('+2 days', $ts));

        // Both branches lead on mundane_id (attendance: unique_attendance (mundane_id, date, ...),
        // event_rsvp: mundane_id); the RSVP branch is bounded by the occurrence start window.
        $this->db->Clear();
        $rs = @$this->db->DataSet(
            "SELECT cd.event_calendardetail_id, cd.event_id, e.name, cd.event_start, cd.event_end,
                    MAX(src.signed_in) AS signed_in, MAX(src.rsvp) AS rsvp,
                    MAX(CASE WHEN src.rsvp = 1 THEN src.rsvp_status ELSE '' END) AS rsvp_status
             FROM (
                 SELECT event_calendardetail_id, 1 AS signed_in, 0 AS rsvp, '' AS rsvp_status
                   FROM " . DB_PREFIX . "attendance
                  WHERE mundane_id = {$uid} AND event_calendardetail_id > 0 AND date >= '{$floor}'
                 UNION ALL
                 SELECT r.event_calendardetail_id, 0, 1, r.status AS rsvp_status
                   FROM " . DB_PREFIX . "event_rsvp r
                   JOIN " . DB_PREFIX . "event_calendardetail rcd ON rcd.event_calendardetail_id = r.event_calendardetail_id
                  WHERE r.mundane_id = {$uid} AND r.status IN ('going','interested')
                    AND rcd.event_start >= '{$floor}' AND rcd.event_start < '{$rsvpCeil}'
             ) src
             JOIN " . DB_PREFIX . "event_calendardetail cd ON cd.event_calendardetail_id = src.event_calendardetail_id
             JOIN " . DB_PREFIX . "event e ON e.event_id = cd.event_id
             WHERE (e.status IS NULL OR e.status = 'published')
               AND DATE(cd.event_start) <= '{$windowEnd}'
               AND DATE(CASE WHEN cd.event_end >= cd.event_start THEN cd.event_end ELSE cd.event_start END) >= '{$windowStart}'
             GROUP BY cd.event_calendardetail_id, cd.event_id, e.name, cd.event_start, cd.event_end"
        );
        self::assertQueryOk($rs, 'prompt candidates');
        $out = [];
        if ($rs) {
            while ($rs->Next()) {
                $out[] = [
                    'EventId'    => (int)$rs->event_id,
                    'DetailId'   => (int)$rs->event_calendardetail_id,
                    'Name'       => (string)$rs->name,
                    'Start'      => (string)$rs->event_start,
                    'End'        => (string)$rs->event_end,
                    'SignedIn'   => ((int)$rs->signed_in) === 1,
                    'Rsvp'       => ((int)$rs->rsvp) === 1,
                    'RsvpStatus' => (string)$rs->rsvp_status,
                ];
            }
        }
        return $out;
    }

    /** Throw when a DataSet result carries a SQLSTATE other than 00000 (yapo never returns false). */
    private static function assertQueryOk($rs, string $what): void
    {
        $err = is_object($rs) && isset($rs->__ERROR[0]) ? $rs->__ERROR[0] : null;
        $state = $err !== null ? (string)($err[1] ?? '') : 'no result';
        if (!is_object($rs) || ($state !== '00000' && $state !== '')) {
            throw new RuntimeException('EventMode ' . $what . ' query failed [' . $state . ']: ' . (string)($err[2][2] ?? ''));
        }
    }

    /**
     * Roster rows (architecture §7). Raw rows, one per player, ordered by persona.
     * Active, unsuspended, non-Legend players only (ork_mundane has no hide-attendance flag).
     * Lower-case '_' name: not callable over the JSON gateway.
     * @return list<array{MundaneId:int,Persona:string,ParkAbbr:string,ParkName:string,KingdomAbbr:string,ClassName:string,LastDate:string,Online:bool}>
     */
    public function get_roster(array $q): array
    {
        $detail = (int)($q['EventCalendarDetailId'] ?? 0);
        if ($detail <= 0) {
            return [];
        }
        $this->db->Clear();
        $rs = $this->db->DataSet(
            "SELECT a.mundane_id, m.persona,
                    p.abbreviation AS park_abbr, p.name AS park_name, k.abbreviation AS kingdom_abbr,
                    MAX(a.date) AS last_date, MIN(a.online) AS online_only,
                    SUBSTRING_INDEX(GROUP_CONCAT(c.name ORDER BY a.date DESC SEPARATOR '\\n'), '\\n', 1) AS class_name
             FROM " . DB_PREFIX . "attendance a
             JOIN " . DB_PREFIX . "mundane m ON m.mundane_id = a.mundane_id
             LEFT JOIN " . DB_PREFIX . "park p ON p.park_id = m.park_id
             LEFT JOIN " . DB_PREFIX . "kingdom k ON k.kingdom_id = m.kingdom_id
             LEFT JOIN " . DB_PREFIX . "class c ON c.class_id = a.class_id
             WHERE a.event_calendardetail_id = {$detail} AND a.mundane_id > 0
               AND m.active = 1 AND m.suspended = 0 AND m.is_legend = 0
             GROUP BY a.mundane_id, m.persona, p.abbreviation, p.name, k.abbreviation
             ORDER BY m.persona, a.mundane_id"
        );
        $out = [];
        if ($rs) {
            while ($rs->Next()) {
                $out[] = [
                    'MundaneId'   => (int)$rs->mundane_id,
                    'Persona'     => (string)$rs->persona,
                    'ParkAbbr'    => (string)$rs->park_abbr,
                    'ParkName'    => (string)$rs->park_name,
                    'KingdomAbbr' => (string)$rs->kingdom_abbr,
                    'ClassName'   => (string)$rs->class_name,
                    'LastDate'    => substr((string)$rs->last_date, 0, 10),
                    'Online'      => ((int)$rs->online_only) === 1,
                ];
            }
        }
        return $out;
    }

    /**
     * Viewer's own attendance + profile flags for the occurrence. Takes a caller-supplied
     * MundaneId and no token: lower-case '_' name, not callable over the JSON gateway.
     * @return array{SignedIn:bool,SignedInDates:list<string>,ClassName:string,Waivered:bool,Persona:string,ParkAbbr:string,KingdomAbbr:string}
     */
    public function get_viewer_status(array $q)
    {
        $uid = (int)($q['MundaneId'] ?? 0);
        $detail = (int)($q['EventCalendarDetailId'] ?? 0);
        $status = [
            'SignedIn' => false, 'SignedInDates' => [], 'ClassName' => '',
            'Waivered' => false, 'Persona' => '', 'ParkAbbr' => '', 'KingdomAbbr' => '',
        ];
        if ($uid <= 0 || $detail <= 0) {
            return $status;
        }
        $this->db->Clear();
        $rs = $this->db->DataSet(
            "SELECT a.date, c.name AS class_name
             FROM " . DB_PREFIX . "attendance a LEFT JOIN " . DB_PREFIX . "class c ON c.class_id = a.class_id
             WHERE a.mundane_id = {$uid} AND a.event_calendardetail_id = {$detail}
             ORDER BY a.date DESC"
        );
        if ($rs) {
            while ($rs->Next()) {
                $d = substr((string)$rs->date, 0, 10);
                if (!in_array($d, $status['SignedInDates'], true)) {
                    $status['SignedInDates'][] = $d;
                }
                if ($status['ClassName'] === '' && (string)$rs->class_name !== '') {
                    $status['ClassName'] = (string)$rs->class_name;
                }
            }
        }
        $status['SignedIn'] = count($status['SignedInDates']) > 0;

        $this->db->Clear();
        $rs = $this->db->DataSet(
            "SELECT m.persona, m.waivered, p.abbreviation AS park_abbr, k.abbreviation AS kingdom_abbr
             FROM " . DB_PREFIX . "mundane m
             LEFT JOIN " . DB_PREFIX . "park p ON p.park_id = m.park_id
             LEFT JOIN " . DB_PREFIX . "kingdom k ON k.kingdom_id = m.kingdom_id
             WHERE m.mundane_id = {$uid} LIMIT 1"
        );
        if ($rs && $rs->Next()) {
            $status['Persona']     = (string)$rs->persona;
            $status['Waivered']    = ((int)$rs->waivered) === 1;
            $status['ParkAbbr']    = (string)$rs->park_abbr;
            $status['KingdomAbbr'] = (string)$rs->kingdom_abbr;
        }
        return $status;
    }

    /** Event status ('published' | other | null when the event does not exist). */
    public function GetEventStatus(int $eventId): ?string
    {
        $this->db->Clear();
        $rs = $this->db->DataSet(
            "SELECT status FROM " . DB_PREFIX . "event WHERE event_id = " . (int)$eventId . " LIMIT 1"
        );
        if ($rs && $rs->Next()) {
            $s = $rs->status;
            return ($s === null || $s === '') ? 'published' : (string)$s;
        }
        return null;
    }

    public function GetSharedPayload(int $eventId, int $detailId, string $token): array
    {
        $entry = $this->sharedEntry($eventId, $detailId, $token);
        if ($entry['Result'] !== 'ok') {
            return ['Result' => $entry['Result']];
        }
        return ['Result' => 'ok'] + $entry['Shared'];
    }

    /**
     * Heraldry URL of the event's host: its park when it has one, otherwise its kingdom.
     * Same file layout and cache-buster as Heraldry::GetHeraldryUrl (park %05d, kingdom
     * %04d), but '' when no file exists so the masthead can fall back to plain text.
     */
    private static function hostHeraldryUrl(int $parkId, int $kingdomId): string
    {
        if ($parkId > 0) {
            [$dir, $http, $name] = [DIR_PARK_HERALDRY, HTTP_PARK_HERALDRY, sprintf('%05d', $parkId)];
        } elseif ($kingdomId > 0) {
            [$dir, $http, $name] = [DIR_KINGDOM_HERALDRY, HTTP_KINGDOM_HERALDRY, sprintf('%04d', $kingdomId)];
        } else {
            return '';
        }
        $file = Common::resolve_image_ext($dir, $name);
        if ($file === '' || !file_exists($dir . $file)) {
            return '';
        }
        return $http . $file . '?v=' . filemtime($dir . $file);
    }

    private static function validSharedEntry($e): bool
    {
        return is_array($e) && is_array($e['Shared'] ?? null) && isset($e['Shared']['Rev'])
            && is_array($e['Managers'] ?? null) && is_array($e['Roster'] ?? null) && isset($e['RosterRev']);
    }

    /**
     * memcached set() with its result checked (Ghettocache::cache ignores it). A failed
     * set or an entry near the ~1MB item limit is logged so an oversized event, which
     * would otherwise rebuild on every poll, is visible.
     */
    private static function storeEntry($cache, string $call, string $key, array $entry, int $ttl): void
    {
        $bytes = strlen(serialize($entry));
        if ($bytes > self::SHARED_WARN_BYTES) {
            error_log("EventMode $call $key: entry is $bytes bytes (warn above " . self::SHARED_WARN_BYTES . ')');
        }
        $ok = $cache->memcache->set("{$cache->prefix}.$call.$key", $entry, $ttl);
        if ($ok === false) {
            $code = method_exists($cache->memcache, 'getResultCode') ? (string)$cache->memcache->getResultCode() : '?';
            error_log("EventMode $call $key: memcached set failed (code $code, $bytes bytes)");
        }
    }

    /**
     * Published check for a cached copy (DESIGN §0 C7: a cached copy never outlives a
     * publish -> draft flip). Reads the SearchService.Event cache, which SetEventStatus
     * and every event save bust (Ghettocache::bust_event_search), so a hit costs no query;
     * the DB is asked only when that search does not list the event.
     */
    private function isPublished(int $eventId): bool
    {
        $rows = (new SearchService())->Event(null, null, null, null, null, null, $eventId, null, null, 1, 0, false);
        if (is_array($rows) && (int)($rows[0]['EventId'] ?? 0) === $eventId) {
            return true;
        }
        return $this->GetEventStatus($eventId) === 'published';
    }

    /**
     * Cached shared entry: ['Result'=>'ok','Shared'=>payload-with-Rev,'Managers'=>list<int>]
     * or ['Result'=>'refused'|'not_found']. Managers (staff with can_manage) stays out of
     * the payload; it lets the per-viewer part derive Me.CanManage without a second
     * GetOccurrencePageData. On a miss one request takes a memcached add() lock and
     * rebuilds; concurrent requests serve the last good copy (SHARED_STALE_TTL) if there
     * is one, otherwise they rebuild too.
     */
    private function sharedEntry(int $eventId, int $detailId, string $token): array
    {
        $cache = Ork3::$Lib->ghettocache;
        $key = $cache->key([$eventId, $detailId]);
        $hit = $cache->get('EventMode.shared', $key, self::SHARED_CACHE_TTL);
        $lock = $cache->prefix . '.EventMode.shared.lock.' . $key;
        $locked = false;
        if (self::validSharedEntry($hit)) {
            if ($this->isPublished($eventId)) {
                return ['Result' => 'ok'] + $hit;
            }
            $cache->bust('EventMode.shared', $key);
            $cache->bust('EventMode.sharedStale', $key);
        } else {
            $locked = (bool)$cache->memcache->add($lock, 1, self::SHARED_LOCK_TTL);
            if (!$locked) {
                $stale = $cache->get('EventMode.sharedStale', $key, self::SHARED_STALE_TTL);
                if (self::validSharedEntry($stale) && $this->isPublished($eventId)) {
                    return ['Result' => 'ok'] + $stale;
                }
            }
        }
        try {
            $built = $this->buildShared($eventId, $detailId, $token);
            if ($built['Result'] === 'ok' && $built['Shared']['Event']['Status'] === 'published') {
                $entry = $built;
                unset($entry['Result']);
                self::storeEntry($cache, 'EventMode.shared', $key, $entry, self::SHARED_CACHE_TTL);
                self::storeEntry($cache, 'EventMode.sharedStale', $key, $entry, self::SHARED_STALE_TTL);
            }
            return $built;
        } finally {
            if ($locked) {
                $cache->memcache->delete($lock);
            }
        }
    }

    /** Uncached build of the shared entry (see sharedEntry). */
    private function buildShared(int $eventId, int $detailId, string $token): array
    {
        $cd = (new SearchService())->CalendarDetail($detailId, $token);
        $atParkId = is_array($cd) ? (int)($cd['AtParkId'] ?? 0) : 0;
        $occ = $this->occurrencePageData($eventId, $detailId, 0, $token, $atParkId);
        if (!is_array($occ)) {
            $status = $this->GetEventStatus($eventId);
            if ($status === null) {
                return ['Result' => 'not_found'];
            }
            return ['Result' => $status === 'published' ? 'not_found' : 'refused'];
        }

        $infoRows = (new SearchService())->Event(null, null, null, null, null, null, $eventId, null, null, 1, 0, true, $token);
        $info = is_array($infoRows) ? ($infoRows[0] ?? []) : [];
        if (!is_array($cd) || (int)($cd['EventId'] ?? 0) !== $eventId || empty($info['EventId'])) {
            return ['Result' => 'not_found'];
        }
        $evStatus = (string)($occ['EventStatus'] ?? 'published');

        $staffList = is_array($occ['StaffList'] ?? null) ? $occ['StaffList'] : [];
        $staffIds = [];
        $managers = [];
        $staff = [];
        foreach ($staffList as $s) {
            $staffIds[(int)$s['MundaneId']] = true;
            if (!empty($s['CanManage'])) {
                $managers[] = (int)$s['MundaneId'];
            }
            $staff[] = [
                'MundaneId' => (int)$s['MundaneId'],
                'Persona' => (string)($s['Persona'] ?? ''),
                'RoleName' => (string)($s['RoleName'] ?? ''),
                'LeadCategories' => array_values(array_map('strval', (array)($s['LeadCategories'] ?? []))),
            ];
        }

        $siteMap = (new EventSiteMap())->forOccurrence($detailId);
        $allCats = EventPlanning::ScheduleCategories();
        $usedCats = [];
        $schedule = [];
        foreach ((array)($occ['ScheduleList'] ?? []) as $it) {
            $leads = [];
            foreach ((array)($it['Leads'] ?? []) as $l) {
                $leads[] = ['MundaneId' => (int)$l['MundaneId'], 'Persona' => (string)($l['Persona'] ?? '')];
            }
            $cat = (string)($it['Category'] ?? '');
            $cat2 = (string)($it['SecondaryCategory'] ?? '');
            foreach ([$cat, $cat2] as $c) {
                if ($c !== '' && isset($allCats[$c])) {
                    $usedCats[$c] = true;
                }
            }
            $schedule[] = [
                'EventScheduleId' => (int)$it['EventScheduleId'],
                'Title' => (string)($it['Title'] ?? ''),
                'StartTime' => self::NaiveDateTime($it['StartTime'] ?? ''),
                'EndTime' => self::NaiveDateTime($it['EndTime'] ?? ''),
                'Location' => (string)($it['Location'] ?? ''),
                // The site-map place this location names (by any of its names), else ''.
                'Place' => (string)($siteMap['PlaceKeys'][EventSiteMap::placeKey((string)($it['Location'] ?? ''))] ?? ''),
                'Description' => (string)($it['Description'] ?? ''),
                'Category' => $cat,
                'SecondaryCategory' => $cat2,
                'Menu' => (string)($it['Menu'] ?? ''),
                'Cost' => isset($it['Cost']) ? (float)$it['Cost'] : 0.0,
                'Dietary' => (string)($it['Dietary'] ?? ''),
                'Allergens' => (string)($it['Allergens'] ?? ''),
                'Leads' => $leads,
            ];
        }
        $categories = [];
        foreach (array_keys($usedCats) as $c) {
            $d = $allCats[$c];
            $categories[$c] = [
                'Icon' => (string)($d['icon'] ?? 'fa-calendar'),
                'Color' => (string)($d['color'] ?? ''),
                'Bg' => (string)($d['bg'] ?? ''),
                'ColorDark' => (string)($d['colorDark'] ?? ''),
                'BgDark' => (string)($d['bgDark'] ?? ''),
                'Bold' => (string)($d['bold'] ?? ''),
            ];
        }

        $fees = [];
        foreach ((array)($occ['EventFees'] ?? []) as $f) {
            $fees[] = ['AdmissionType' => (string)($f['AdmissionType'] ?? ''), 'Cost' => (float)($f['Cost'] ?? 0)];
        }
        $links = [];
        foreach ((array)($occ['ExternalLinks'] ?? []) as $l) {
            $url = self::httpUrl($l['Url'] ?? '');
            if ($url === '') {
                continue;
            }
            $icon = (string)($l['Icon'] ?? '');
            $links[] = [
                'Title' => (string)($l['Title'] ?? ''),
                'Url' => $url,
                'Icon' => preg_match('/^fa-[a-z0-9-]+$/', $icon) ? $icon : 'fa-link',
            ];
        }

        $rsvp = $this->rsvpCounts($detailId, $token);
        $roster = [];
        $onSite = 0;
        foreach ($this->get_roster(['EventCalendarDetailId' => $detailId]) as $r) {
            if (empty($r['Online'])) {
                $onSite++;
            }
            // Every field is read by the People tab (evm-app.js personRow / Core.rosterFilter
            // / Core.isHereToday) or the no-JS render (EventMode_index.tpl).
            $roster[] = [
                'MundaneId' => (int)$r['MundaneId'],     // profile link, avatar colour, YOU badge
                'Persona' => (string)$r['Persona'],
                'ParkAbbr' => (string)$r['ParkAbbr'],     // "My park" filter, tpl meta line
                'ParkName' => (string)$r['ParkName'],     // JS meta line
                'KingdomAbbr' => (string)$r['KingdomAbbr'],
                'ClassName' => (string)$r['ClassName'],
                'LastDate' => (string)$r['LastDate'],     // "Here today" filter/count
                'Online' => (bool)$r['Online'],           // ONLINE badge, excluded from "here today"
                'IsStaff' => isset($staffIds[(int)$r['MundaneId']]),
            ];
        }

        $description = rawurldecode((string)($cd['Description'] ?? ''));

        $shared = [
            'Event' => [
                'EventId' => $eventId,
                'DetailId' => $detailId,
                'Name' => (string)($info['Name'] ?? ''),
                'EventType' => (string)($cd['EventType'] ?? ''),
                'Status' => $evStatus,
                'Start' => self::NaiveDateTime($cd['EventStart'] ?? ''),
                'End' => self::NaiveDateTime($cd['EventEnd'] ?? ''),
                'Price' => (float)($cd['Price'] ?? 0),
                'DescriptionHtml' => $description === '' ? '' : ork_markdown_safe($description),
                'HeraldryUrl' => (!empty($info['HasHeraldry']) ? Common::event_image_url(DIR_EVENT_HERALDRY, HTTP_EVENT_HERALDRY, $eventId) : ''),
                'BannerUrl' => !empty($info['HasBanner']) ? Common::event_image_url(DIR_EVENT_BANNER, HTTP_EVENT_BANNER, $eventId) : '',
                'BannerOffsetX' => isset($info['BannerOffsetX']) ? max(0, min(100, (int)$info['BannerOffsetX'])) : 50,
                'BannerOffsetY' => isset($info['BannerOffsetY']) ? max(0, min(100, (int)$info['BannerOffsetY'])) : 50,
                'Url' => self::httpUrl($cd['Url'] ?? ''),
                'UrlName' => (string)($cd['UrlName'] ?? ''),
                'Kingdom' => ['Id' => (int)($info['KingdomId'] ?? 0), 'Name' => (string)($info['KingdomName'] ?? '')],
                'Park' => ['Id' => (int)($info['ParkId'] ?? 0), 'Name' => (string)($info['ParkName'] ?? '')],
                // Masthead identity when the event has no banner: the host park's heraldry,
                // else the host kingdom's. Public, like the Kingdom/Park profile pages.
                'HostName' => (string)((int)($info['ParkId'] ?? 0) > 0 ? ($info['ParkName'] ?? '') : ($info['KingdomName'] ?? '')),
                'HostHeraldryUrl' => self::hostHeraldryUrl((int)($info['ParkId'] ?? 0), (int)($info['KingdomId'] ?? 0)),
                'DetailUrl' => UIR . 'Event/detail/' . $eventId . '/' . $detailId,
                'ModeUrl' => UIR . 'EventMode/index/' . $eventId . '/' . $detailId,
            ],
            'Venue' => self::venuePart($cd, (array)($occ['AtPark'] ?? [])),
            'Schedule' => $schedule,
            'Categories' => $categories === [] ? new stdClass() : $categories,
            'Staff' => $staff,
            'Fees' => $fees,
            'Links' => $links,
            'Counts' => [
                'Going' => (int)$rsvp['going'],
                'Interested' => (int)$rsvp['interested'],
                // Players with at least one on-site (online=0) sign-in to the occurrence so
                // far; online-only rows stay in Roster (Online=true) and are counted apart.
                'Here' => $onSite,
                'Online' => count($roster) - $onSite,
            ],
            'SiteMap' => self::siteMapPart($siteMap),
            'Weather' => null,
        ];
        // Rev covers the structural part only (not Counts, not the roster), so a check-in
        // surge changes RosterRev and Counts but leaves Rev, and polls stay deltas.
        $structural = $shared;
        unset($structural['Counts']);
        $shared = ['Rev' => self::revOf($structural)] + $shared;

        return [
            'Result' => 'ok',
            'Shared' => $shared,
            'Roster' => $roster,
            'RosterRev' => self::revOf($roster),
            'Managers' => array_values(array_unique($managers)),
        ];
    }

    /**
     * Where the occurrence is. With no address of its own it is at $park (its "Held At" park,
     * else the event's own), as on the event page; a country alone is the form's default, not
     * an address. The park is named only when it is the site.
     */
    private static function venuePart(array $cd, array $park): array
    {
        $own = trim(($cd['Address'] ?? '') . ($cd['City'] ?? '') . ($cd['Province'] ?? '')) !== '';
        $parkHasAddress = trim(($park['Address'] ?? '') . ($park['City'] ?? '') . ($park['Province'] ?? '')) !== '';
        $src = !$own && $parkHasAddress ? $park : $cd;
        $mapLink = Common::event_map_link($cd['Location'] ?? null);
        if ($mapLink === '' && !$own && $parkHasAddress) {
            $mapLink = Common::event_map_link($park['Location'] ?? null);
        }
        return [
            'AtParkName' => !$own || (int)($cd['AtParkId'] ?? 0) > 0 ? (string)($park['Name'] ?? '') : '',
            'Address' => (string)($src['Address'] ?? ''),
            'City' => (string)($src['City'] ?? ''),
            'Province' => (string)($src['Province'] ?? ''),
            'PostalCode' => (string)($src['PostalCode'] ?? ''),
            'Country' => (string)($cd['Country'] ?? ''),
            'MapLink' => $mapLink,
            'MapUrl' => self::httpUrl($cd['MapUrl'] ?? ''),
            'MapUrlName' => (string)($cd['MapUrlName'] ?? ''),
        ];
    }

    /** The occurrence's site map as Event Mode draws it, or null when it has none. */
    private static function siteMapPart(array $siteMap): ?array
    {
        $map = $siteMap['Map'] ?? null;
        if (empty($map)) {
            return null;
        }
        $placeOf = [];
        foreach ($siteMap['Places'] as $place) {
            foreach ($place['PoiIds'] as $id) {
                $placeOf[$id] = (string)$place['Name'];
            }
        }
        $markers = [];
        foreach ($siteMap['Pois'] as $poi) {
            $icon = EventSiteMap::iconFor((string)$poi['Icon']);
            $hex = EventSiteMap::colorHex((string)$poi['Color']);
            $markers[] = [
                'Id' => (int)$poi['Id'],
                'Label' => (string)$poi['Label'],
                'Place' => $placeOf[(int)$poi['Id']] ?? (string)$poi['Label'],
                'X' => (float)$poi['X'],
                'Y' => (float)$poi['Y'],
                'Fa' => (string)$icon['fa'],
                'Style' => (string)$icon['style'],
                'Anchor' => (string)$icon['anchor'],
                'Color' => $hex !== '' ? $hex : (string)$icon['color'],
            ];
        }

        return [
            'Url' => (string)$map['Url'],
            'SmallUrl' => (string)($map['SmallUrl'] ?? ''), // 1200px rendition; '' when the picture is no bigger
            'Width' => (int)$map['Width'],
            'Height' => (int)$map['Height'],
            'Markers' => $markers,
        ];
    }

    private static function revOf(array $v): string
    {
        return substr(sha1(json_encode($v, JSON_INVALID_UTF8_SUBSTITUTE)), 0, 16);
    }

    /**
     * Roster sees: RSVP'd going/interested, signed in to this occurrence, staff, or a
     * staff manager (DESIGN: persona list is for people at the event, not any account).
     */
    public static function RosterEntitled(array $me): bool
    {
        return in_array((string)($me['Rsvp'] ?? ''), self::ROSTER_RSVP_STATUSES, true)
            || !empty($me['SignedIn']) || !empty($me['IsStaff']) || !empty($me['CanManage']);
    }

    /**
     * The viewer's roster part of the payload.
     * @return array{Roster:array,RosterHidden:bool,RosterRev:string}
     */
    private static function rosterPart(array $entry, array $me): array
    {
        if (!self::RosterEntitled($me)) {
            return ['Roster' => [], 'RosterHidden' => true, 'RosterRev' => ''];
        }
        return ['Roster' => $entry['Roster'], 'RosterHidden' => false, 'RosterRev' => (string)$entry['RosterRev']];
    }

    /**
     * Poll protocol; ['Result' => 'refused'|'not_found'] when unavailable, otherwise:
     *  - $rev !== current Rev (or ''): ['Result'=>'ok','Full'=>true,'Rev','RosterRev',
     *    'Payload' => shared + Me/Others + Roster/RosterHidden/RosterRev];
     *  - $rev === current Rev: ['Result'=>'ok','Full'=>false,'Rev','RosterRev','Counts',
     *    'Me','Others'], plus 'Roster' and 'RosterHidden' only when $rrev differs from
     *    the viewer's current RosterRev ('' while the roster is hidden from them).
     * $rev === '' (page render, first load) always rebuilds the viewer's part; polls
     * may reuse its short memo.
     */
    public function GetSnapshot(int $eventId, int $detailId, int $uid, string $token, string $rev, string $rrev = ''): array
    {
        $entry = $this->sharedEntry($eventId, $detailId, $token);
        if ($entry['Result'] !== 'ok') {
            return ['Result' => (string)$entry['Result']];
        }
        $shared = $entry['Shared'];
        $delta = $rev !== '' && $rev === (string)$shared['Rev'];
        $mode = $rev === '' ? 'fresh' : ($delta ? 'delta' : 'full');
        $personal = $this->GetPersonalPayload($eventId, $detailId, $uid, $token, $shared, $entry['Managers'], $mode);
        $roster = self::rosterPart($entry, $personal['Me']);
        if ($delta) {
            $out = [
                'Result' => 'ok', 'Full' => false, 'Rev' => $shared['Rev'], 'RosterRev' => $roster['RosterRev'],
                'Counts' => $shared['Counts'], 'Me' => $personal['Me'], 'Others' => $personal['Others'],
            ];
            if ($rrev !== $roster['RosterRev']) {
                $out['Roster'] = $roster['Roster'];
                $out['RosterHidden'] = $roster['RosterHidden'];
            }
            return $out;
        }
        return [
            'Result' => 'ok', 'Full' => true, 'Rev' => $shared['Rev'], 'RosterRev' => $roster['RosterRev'],
            'Payload' => $shared + $personal + $roster,
        ];
    }

    /**
     * Drop the shared (Counts/Roster) cache for an occurrence so a sign-in or RSVP shows on
     * the very next load instead of up to SHARED_CACHE_TTL later. Event id is looked up
     * from the detail id (the RSVP endpoints only know the detail).
     */
    public function bust_shared_for_detail(int $detailId): void
    {
        if ($detailId <= 0) {
            return;
        }
        $this->db->Clear();
        $rs = $this->db->DataSet(
            "SELECT event_id FROM " . DB_PREFIX . "event_calendardetail WHERE event_calendardetail_id = " . (int)$detailId . " LIMIT 1"
        );
        if ($rs && $rs->Next()) {
            $cache = Ork3::$Lib->ghettocache;
            $key = $cache->key([(int)$rs->event_id, $detailId]);
            $cache->bust('EventMode.shared', $key);
            $cache->bust('EventMode.sharedStale', $key);
        }
    }

    /** Drop the viewer's Me/Others memo (RSVP, sign-in, login and logout call this). */
    public function bust_personal(int $uid): void
    {
        if ($uid > 0) {
            $cache = Ork3::$Lib->ghettocache;
            $cache->bust('EventMode.personal', $cache->key([$uid]));
        }
    }

    /**
     * Per-viewer part (Me, Others). Memoised per viewer for PERSONAL_TTL seconds in
     * 'EventMode.personal' (one entry per uid, holding the detail it was built for),
     * busted by bust_personal(). $mode: 'fresh' ignores the memo; 'full' reuses a
     * fresh memo; 'delta' (Rev match) also reuses the last Dietary on a stale memo, so
     * the dietary lookup runs only on full builds. IsStaff/StaffRole/CanManage always
     * come from the (cached) shared Staff list and $managerIds; with $managerIds null
     * CanManage costs one indexed staff-row read.
     * @return array{Me:array,Others:array}
     */
    public function GetPersonalPayload(int $eventId, int $detailId, int $uid, string $token, array $shared, ?array $managerIds = null, string $mode = 'fresh'): array
    {
        $isStaff = false;
        $role = '';
        foreach ((array)($shared['Staff'] ?? []) as $s) {
            if ((int)$s['MundaneId'] === $uid) {
                $isStaff = true;
                $role = (string)$s['RoleName'];
                break;
            }
        }
        $canManage = $managerIds !== null
            ? in_array($uid, array_map('intval', $managerIds), true)
            : $this->staffCanManage($detailId, $uid);
        $staffBits = ['IsStaff' => $isStaff, 'StaffRole' => $role, 'CanManage' => $canManage];

        $cache = Ork3::$Lib->ghettocache;
        $key = $cache->key([$uid]);
        $memo = $cache->get('EventMode.personal', $key, self::PERSONAL_KEEP_TTL);
        $memoOk = is_array($memo) && (int)($memo['DetailId'] ?? 0) === $detailId
            && is_array($memo['Me'] ?? null) && is_array($memo['Others'] ?? null) && isset($memo['At']);
        if ($mode !== 'fresh' && $memoOk && (time() - (int)$memo['At']) < self::PERSONAL_TTL) {
            return ['Me' => array_merge($memo['Me'], $staffBits), 'Others' => $memo['Others']];
        }

        $vs = $this->get_viewer_status(['MundaneId' => $uid, 'EventCalendarDetailId' => $detailId]);
        $rsvp = $this->rsvpStatus($detailId, $uid, $token);

        $others = [];
        $othersOk = true;
        $now = date('Y-m-d H:i');
        try {
            $candidates = $this->active_occurrences_for_player(['MundaneId' => $uid]);
        } catch (RuntimeException $e) {
            error_log($e->getMessage());
            $candidates = [];
            $othersOk = false;
        }
        foreach ($candidates as $c) {
            if ((int)$c['DetailId'] === $detailId) {
                continue;
            }
            $start = self::NaiveDateTime($c['Start'] ?? '');
            $end = self::NaiveDateTime($c['End'] ?? '');
            if (!self::IsRunning($start, $end, $now)) {
                continue;
            }
            $others[] = [
                'EventId' => (int)$c['EventId'],
                'DetailId' => (int)$c['DetailId'],
                'Name' => (string)$c['Name'],
                'Start' => $start,
                'End' => $end,
                'Reason' => !empty($c['SignedIn']) ? 'signed_in' : 'rsvp',
            ];
        }

        $dietary = ($mode === 'delta' && $memoOk && is_array($memo['Me']['Dietary'] ?? null))
            ? $memo['Me']['Dietary']
            : $this->dietary($uid);

        $me = [
            'MundaneId' => $uid,
            'Persona' => (string)$vs['Persona'],
            'ParkAbbr' => (string)$vs['ParkAbbr'],
            'KingdomAbbr' => (string)$vs['KingdomAbbr'],
            'Rsvp' => is_string($rsvp) ? $rsvp : '',
            'SignedIn' => (bool)$vs['SignedIn'],
            'SignedInDates' => array_values($vs['SignedInDates']),
            'ClassName' => (string)$vs['ClassName'],
            'Waivered' => (bool)$vs['Waivered'],
            'IsStaff' => $isStaff,
            'StaffRole' => $role,
            'CanManage' => $canManage,
            'Dietary' => $dietary,
        ];
        if ($othersOk) {
            $cache->cache('EventMode.personal', $key, ['DetailId' => $detailId, 'At' => time(), 'Me' => $me, 'Others' => $others]);
        }
        return ['Me' => $me, 'Others' => $others];
    }

    /** The viewer's own staff row has can_manage (what StaffCaps.CanManage reports). */
    private function staffCanManage(int $detailId, int $uid): bool
    {
        if ($detailId <= 0 || $uid <= 0) {
            return false;
        }
        $this->db->Clear();
        $rs = $this->db->DataSet(
            "SELECT can_manage FROM " . DB_PREFIX . "event_staff
             WHERE event_calendardetail_id = {$detailId} AND mundane_id = {$uid} LIMIT 1"
        );
        return $rs && $rs->Next() && (int)$rs->can_manage === 1;
    }

    private function apiOk($r): bool
    {
        if (is_array($r['Status'] ?? null)) {
            return ($r['Status']['Status'] ?? 1) == 0;
        }
        return ($r['Status'] ?? 1) == 0;
    }

    /** Occurrence page data from EventPlanning, or null when it refuses. */
    private function occurrencePageData(int $eventId, int $detailId, int $uid, string $token, int $atParkId): ?array
    {
        $r = (new EventPlanning())->GetOccurrencePageData([
            'Token' => $token,
            'EventId' => $eventId,
            'EventCalendarDetailId' => $detailId,
            'MundaneId' => $uid,
            'AtParkId' => $atParkId,
            'IncludeDietary' => 0,
        ]);
        return $this->apiOk($r) ? $r : null;
    }

    /** @return array{going:int,interested:int,total:int} */
    private function rsvpCounts(int $detailId, string $token): array
    {
        $r = (new Event())->GetRsvpCounts(['EventCalendarDetailId' => $detailId, 'Token' => $token]);
        if (!$this->apiOk($r)) {
            return ['going' => 0, 'interested' => 0, 'total' => 0];
        }
        return [
            'going' => (int)($r['Going'] ?? 0),
            'interested' => (int)($r['Interested'] ?? 0),
            'total' => (int)($r['Total'] ?? 0),
        ];
    }

    /** @return string|false the viewer's RSVP status */
    private function rsvpStatus(int $detailId, int $uid, string $token)
    {
        $r = (new Event())->GetRsvpStatus(['EventCalendarDetailId' => $detailId, 'MundaneId' => $uid, 'Token' => $token]);
        if (!$this->apiOk($r)) {
            return false;
        }
        $status = (string)($r['RsvpStatus'] ?? '');
        return $status !== '' ? $status : false;
    }

    /** 'Y-m-d H:i:s' (or zero date) -> 'Y-m-d H:i'; '' when unusable. */
    public static function NaiveDateTime($v): string
    {
        $v = (string)$v;
        if (!preg_match('/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2})/', $v, $m) || $m[1] === '0000-00-00') {
            return '';
        }
        return $m[1] . ' ' . $m[2];
    }

    private static function httpUrl($u): string
    {
        $u = trim((string)$u);
        return preg_match('~^https?://~i', $u) ? $u : '';
    }

    private function dietary(int $uid): array
    {
        $row = (new Player())->GetDietaryPreferences($uid);
        $out = ['IsAnonymous' => true, 'NoRestrictions' => false, 'Labels' => []];
        if (!is_array($row)) {
            return $out;
        }
        $out['IsAnonymous'] = !empty($row['IsAnonymous']);
        $out['NoRestrictions'] = !empty($row['NoRestrictions']);
        $labels = [];
        foreach (self::DIET_COLUMNS as $k => $label) {
            if (!empty($row[$k])) {
                $labels[] = $label;
            }
        }
        foreach (self::RESTRICT_COLUMNS as $k => $label) {
            if (!empty($row[$k])) {
                $labels[] = $label;
            }
        }
        foreach (self::ALLERGEN_COLUMNS as $k => $label) {
            $lvl = (int)($row[$k] ?? 0);
            if ($lvl >= 1) {
                $labels[] = $label . ' (' . ($lvl >= 2 ? 'severe' : 'mild') . ')';
            }
        }
        $out['Labels'] = $labels;
        return $out;
    }
}

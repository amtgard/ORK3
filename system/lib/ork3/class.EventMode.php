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
    public const PROMPT_DISMISSED_KEY = 'event_mode_prompt_dismissed'; // list<string>, max 20
    public const PROMPT_DISMISSED_MAX = 20;
    public const SHARED_CACHE_TTL     = 30;    // seconds, Ghettocache
    public const BOARD_DAY_START_MIN  = 300;   // 5:00am tail, matches evb-core BOARD_DAY_START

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
     * Prompt array of the architecture §2.3 from candidates (null when none), given
     * server now and the dismissed-key list. Visible = IsRunning(server now) && Key
     * not dismissed. A candidate not running on the server clock but within the window
     * is returned with Visible=false (the device clock may un-hide). Dismissed → null.
     */
    public static function BuildPrompt(array $candidates, string $now, array $dismissed): ?array
    {
        $today = substr($now, 0, 10);
        $picked = self::PickPrompt($candidates, $now);
        if ($picked !== null) {
            $c = $picked['Pick'];
            $key = ((int)$c['DetailId']) . ':' . $today;
            if (in_array($key, $dismissed, true)) {
                return null;
            }
            return self::promptRow($c, $key, true, count($picked['Others']));
        }
        // Nothing running on the server clock: offer the best in-window candidate hidden.
        $pool = [];
        foreach ($candidates as $c) {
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
        $key = ((int)$c['DetailId']) . ':' . $today;
        if (in_array($key, $dismissed, true)) {
            return null;
        }
        return self::promptRow($c, $key, false, 0);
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
        $list = array_values(array_filter($list, fn($k) => $k !== $key));
        $list[] = $key;
        if (count($list) > self::PROMPT_DISMISSED_MAX) {
            $list = array_slice($list, -self::PROMPT_DISMISSED_MAX);
        }
        return array_values($list);
    }

    /**
     * Candidates for the prompt (architecture §6.2). $request: ['MundaneId'=>int,
     * 'Today'=>'Y-m-d' (optional)].
     * @return list<array{EventId:int,DetailId:int,Name:string,Start:string,End:string,SignedIn:bool,Rsvp:bool,RsvpStatus:string}>
     */
    public function GetActiveOccurrencesForPlayer(array $request): array
    {
        $uid = (int)($request['MundaneId'] ?? 0);
        if ($uid <= 0) {
            return [];
        }
        $today = (string)($request['Today'] ?? date('Y-m-d'));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $today)) {
            $today = date('Y-m-d');
        }
        $ts = strtotime($today . ' 12:00:00');
        $windowStart = date('Y-m-d', strtotime('-1 day', $ts));
        $windowEnd   = date('Y-m-d', strtotime('+1 day', $ts));
        $floor       = date('Y-m-d', strtotime('-62 days', $ts));

        $this->db->Clear();
        $rs = $this->db->DataSet(
            "SELECT cd.event_calendardetail_id, cd.event_id, e.name, cd.event_start, cd.event_end,
                    MAX(src.signed_in) AS signed_in, MAX(src.rsvp) AS rsvp,
                    MAX(CASE WHEN src.rsvp = 1 THEN src.rsvp_status ELSE '' END) AS rsvp_status
             FROM (
                 SELECT event_calendardetail_id, 1 AS signed_in, 0 AS rsvp, '' AS rsvp_status
                   FROM " . DB_PREFIX . "attendance
                  WHERE mundane_id = {$uid} AND event_calendardetail_id > 0 AND date >= '{$floor}'
                 UNION ALL
                 SELECT event_calendardetail_id, 0, 1, status AS rsvp_status
                   FROM " . DB_PREFIX . "event_rsvp
                  WHERE mundane_id = {$uid} AND status IN ('going','interested')
             ) src
             JOIN " . DB_PREFIX . "event_calendardetail cd ON cd.event_calendardetail_id = src.event_calendardetail_id
             JOIN " . DB_PREFIX . "event e ON e.event_id = cd.event_id
             WHERE (e.status IS NULL OR e.status = 'published')
               AND DATE(cd.event_start) <= '{$windowEnd}'
               AND DATE(CASE WHEN cd.event_end >= cd.event_start THEN cd.event_end ELSE cd.event_start END) >= '{$windowStart}'
             GROUP BY cd.event_calendardetail_id, cd.event_id, e.name, cd.event_start, cd.event_end"
        );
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

    /**
     * Roster rows (architecture §7). Raw rows, one per player, ordered by persona.
     * @return list<array{MundaneId:int,Persona:string,ParkAbbr:string,ParkName:string,KingdomAbbr:string,ClassName:string,LastDate:string,Online:bool}>
     */
    public function GetRoster(array $request): array
    {
        $detail = (int)($request['EventCalendarDetailId'] ?? 0);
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
     * Viewer's own attendance + profile flags for the occurrence.
     * @return array{SignedIn:bool,SignedInDates:list<string>,ClassName:string,Waivered:bool,Persona:string,ParkAbbr:string,KingdomAbbr:string}
     */
    public function GetViewerStatus(array $request)
    {
        $uid = (int)($request['MundaneId'] ?? 0);
        $detail = (int)($request['EventCalendarDetailId'] ?? 0);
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
}

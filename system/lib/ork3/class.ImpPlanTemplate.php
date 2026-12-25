<?php

/**
 * Marketing Planner promotion timeline templates (planner-design §4.4, §5.6).
 * Pure: no SQL, no I/O, all static. Templates are suggestions only: the anchor
 * panel lists their rows and the user ticks the ones to add.
 *
 * Each row: key, offset (days from the event start), time ('' = the scope's
 * default post time), type (ImpPlanItem type), title pattern ({event}, {place},
 * {weekday}, {park}), channels (a channel hint, see resolveChannels()), size
 * (Image Studio size key or ''), kingdom_only (dropped at park scopes),
 * ask_share, hint ('' | 'library_upload'), assign_hint, details (merged into
 * the item's details JSON). The words an item starts with are in ImpPlanIdea.
 */
class ImpPlanTemplate
{
    public const TITLE_MAX = 160;

    public const LABELS = [
        'major'   => 'Major event',
        'day'     => 'Day event',
        'meeting' => 'Meeting / Althing',
        'demo'    => 'Demo / recruitment',
        'parkday' => 'Park day',
    ];

    public const TEMPLATES = [
        'major' => [
            ['key' => 'major.1', 'offset' => -56, 'time' => '', 'type' => 'social', 'title' => 'Save the date: {event}', 'channels' => 'feed+discord', 'size' => 'ig_portrait', 'kingdom_only' => false, 'ask_share' => false, 'hint' => '', 'assign_hint' => '', 'details' => []],
            ['key' => 'major.2', 'offset' => -56, 'time' => '', 'type' => 'listing', 'title' => 'Create the Facebook event for {event}', 'channels' => 'none', 'size' => 'fb_event', 'kingdom_only' => false, 'ask_share' => false, 'hint' => '', 'assign_hint' => '', 'details' => ['venue' => 'facebook_event']],
            ['key' => 'major.3', 'offset' => -42, 'time' => '', 'type' => 'print', 'title' => 'Flyer for parks and game stores', 'channels' => 'none', 'size' => '', 'kingdom_only' => false, 'ask_share' => false, 'hint' => '', 'assign_hint' => '', 'details' => []],
            ['key' => 'major.4', 'offset' => -28, 'time' => '', 'type' => 'social', 'title' => 'Details: site, cost, what to bring', 'channels' => 'feed', 'size' => 'ig_portrait', 'kingdom_only' => false, 'ask_share' => false, 'hint' => '', 'assign_hint' => '', 'details' => []],
            ['key' => 'major.5', 'offset' => -21, 'time' => '', 'type' => 'social', 'title' => 'Ask parks to share {event}', 'channels' => 'feed', 'size' => 'ig_portrait', 'kingdom_only' => true, 'ask_share' => true, 'hint' => '', 'assign_hint' => '', 'details' => []],
            ['key' => 'major.6', 'offset' => -14, 'time' => '', 'type' => 'social', 'title' => 'Rides and carpools', 'channels' => 'feed+discord', 'size' => 'landscape', 'kingdom_only' => false, 'ask_share' => false, 'hint' => '', 'assign_hint' => '', 'details' => []],
            ['key' => 'major.7', 'offset' => -7, 'time' => '', 'type' => 'social', 'title' => 'What to bring', 'channels' => 'feed+story', 'size' => 'story', 'kingdom_only' => false, 'ask_share' => false, 'hint' => '', 'assign_hint' => '', 'details' => []],
            ['key' => 'major.8', 'offset' => -1, 'time' => '', 'type' => 'social', 'title' => 'Tomorrow!', 'channels' => 'story', 'size' => 'story', 'kingdom_only' => false, 'ask_share' => false, 'hint' => '', 'assign_hint' => '', 'details' => []],
            ['key' => 'major.9', 'offset' => 0, 'time' => '10:00', 'type' => 'social', 'title' => 'Live from {event}', 'channels' => 'story', 'size' => 'story', 'kingdom_only' => false, 'ask_share' => false, 'hint' => '', 'assign_hint' => 'the photographer', 'details' => []],
            ['key' => 'major.10', 'offset' => 2, 'time' => '', 'type' => 'social', 'title' => 'Thank you + photo recap', 'channels' => 'feed', 'size' => '', 'kingdom_only' => false, 'ask_share' => false, 'hint' => 'library_upload', 'assign_hint' => '', 'details' => []],
            ['key' => 'major.11', 'offset' => 7, 'time' => '', 'type' => 'social', 'title' => 'Court and results recap', 'channels' => 'feed', 'size' => '', 'kingdom_only' => true, 'ask_share' => false, 'hint' => '', 'assign_hint' => '', 'details' => []],
        ],
        'day' => [
            ['key' => 'day.1', 'offset' => -21, 'time' => '', 'type' => 'social', 'title' => 'Announce {event}', 'channels' => 'feed+discord', 'size' => 'ig_portrait', 'kingdom_only' => false, 'ask_share' => false, 'hint' => '', 'assign_hint' => '', 'details' => []],
            ['key' => 'day.2', 'offset' => -21, 'time' => '', 'type' => 'listing', 'title' => 'Create the Facebook event', 'channels' => 'none', 'size' => 'fb_event', 'kingdom_only' => false, 'ask_share' => false, 'hint' => '', 'assign_hint' => '', 'details' => ['venue' => 'facebook_event']],
            ['key' => 'day.3', 'offset' => -7, 'time' => '', 'type' => 'social', 'title' => 'Reminder: {event} is coming up', 'channels' => 'feed+discord', 'size' => '', 'kingdom_only' => false, 'ask_share' => false, 'hint' => '', 'assign_hint' => '', 'details' => []],
            ['key' => 'day.4', 'offset' => -1, 'time' => '', 'type' => 'social', 'title' => 'Tomorrow!', 'channels' => 'story', 'size' => 'story', 'kingdom_only' => false, 'ask_share' => false, 'hint' => '', 'assign_hint' => '', 'details' => []],
            ['key' => 'day.5', 'offset' => 2, 'time' => '', 'type' => 'social', 'title' => 'Thank you + photos', 'channels' => 'feed', 'size' => '', 'kingdom_only' => false, 'ask_share' => false, 'hint' => 'library_upload', 'assign_hint' => '', 'details' => []],
        ],
        'meeting' => [
            ['key' => 'meeting.1', 'offset' => -14, 'time' => '', 'type' => 'newsletter', 'title' => 'Notice: {event}', 'channels' => 'none', 'size' => '', 'kingdom_only' => false, 'ask_share' => false, 'hint' => '', 'assign_hint' => '', 'details' => []],
            ['key' => 'meeting.2', 'offset' => -14, 'time' => '', 'type' => 'social', 'title' => 'Notice: {event}', 'channels' => 'feed+discord', 'size' => '', 'kingdom_only' => false, 'ask_share' => false, 'hint' => '', 'assign_hint' => '', 'details' => []],
            ['key' => 'meeting.3', 'offset' => -2, 'time' => '', 'type' => 'social', 'title' => 'Reminder: {event}', 'channels' => 'discord', 'size' => '', 'kingdom_only' => false, 'ask_share' => false, 'hint' => '', 'assign_hint' => '', 'details' => []],
        ],
        'demo' => [
            ['key' => 'demo.1', 'offset' => -21, 'time' => '', 'type' => 'print', 'title' => 'Flyers for {place}', 'channels' => 'none', 'size' => '', 'kingdom_only' => false, 'ask_share' => false, 'hint' => '', 'assign_hint' => '', 'details' => []],
            ['key' => 'demo.2', 'offset' => -14, 'time' => '', 'type' => 'listing', 'title' => 'List on community calendars', 'channels' => 'none', 'size' => '', 'kingdom_only' => false, 'ask_share' => false, 'hint' => '', 'assign_hint' => '', 'details' => ['venue' => 'community_calendar']],
            ['key' => 'demo.3', 'offset' => -7, 'time' => '', 'type' => 'social', 'title' => 'Come find us at {place}', 'channels' => 'feed+discord', 'size' => 'ig_portrait', 'kingdom_only' => false, 'ask_share' => false, 'hint' => '', 'assign_hint' => '', 'details' => []],
            ['key' => 'demo.4', 'offset' => 0, 'time' => '', 'type' => 'in_person', 'title' => 'Demo kit: loaner gear, flyers, sign-up sheet', 'channels' => 'none', 'size' => '', 'kingdom_only' => false, 'ask_share' => false, 'hint' => '', 'assign_hint' => '', 'details' => ['bring' => ['flyers', 'loaner_gear', 'signup_sheet']]],
            ['key' => 'demo.5', 'offset' => 3, 'time' => '', 'type' => 'social', 'title' => 'Welcome, new players', 'channels' => 'feed', 'size' => '', 'kingdom_only' => false, 'ask_share' => false, 'hint' => '', 'assign_hint' => '', 'details' => []],
        ],
        'parkday' => [
            // Used by ImpPlanSeries::createForParkDay.
            ['key' => 'parkday.1', 'offset' => -2, 'time' => '', 'type' => 'social', 'title' => 'See you at {park} {weekday}', 'channels' => 'feed+discord', 'size' => 'ig_square', 'kingdom_only' => false, 'ask_share' => false, 'hint' => '', 'assign_hint' => '', 'details' => []],
        ],
    ];

    /**
     * Rows a plan needs however late it starts: when their day has passed they
     * move up to today (the flyer to tomorrow).
     */
    private const MUST = ['major.1', 'major.2', 'major.3', 'day.1', 'day.2', 'meeting.1', 'meeting.2', 'demo.1', 'demo.2', 'demo.3'];

    /** Titles that only make sense on time, and what they become when the row moved up. */
    private const LATE_TITLES = ['major.1' => 'Announce {event}'];

    /** A late row that is only nice to have is fitted in when it can sit this many days from its neighbors. */
    private const FILL_GAP_DAYS = 3;

    /** A flyer needs this many days on the wall to be worth printing. */
    private const FLYER_MIN_DAYS = 7;

    /** Event types that always get the major-event timeline. Matched case-insensitively. */
    private const MAJOR_TYPES = ['coronation', 'midreign', 'endreign', 'crown qualifications', 'interkingdom event', 'weaponmaster', 'warmaster', 'dragonmaster'];

    private const MEETING_TYPES = ['meeting', 'althing'];

    /**
     * Platforms with a feed / a story, from the ImpPlanChannel::PLATFORMS table
     * (planner-design §4.2). Held here so this class stays free of dependencies.
     */
    private const FEED_PLATFORMS = ['facebook_page', 'facebook_group', 'instagram', 'x', 'bluesky', 'threads'];
    private const STORY_PLATFORMS = ['facebook_page', 'instagram', 'tiktok'];

    /** Template key for an event: by event type first, then by length. `demo` is only ever chosen by hand. */
    public static function pick(string $eventType, bool $multiDay): string
    {
        $t = strtolower(trim($eventType));
        if (in_array($t, self::MAJOR_TYPES, true)) {
            return 'major';
        }
        if (in_array($t, self::MEETING_TYPES, true)) {
            return 'meeting';
        }
        return $multiDay ? 'major' : 'day';
    }

    /** The rows of one template, in table order; kingdom_only rows are dropped at park scopes. Unknown key → []. */
    public static function rows(string $key, bool $isParkScope): array
    {
        $out = [];
        foreach (self::TEMPLATES[$key] ?? [] as $row) {
            if ($isParkScope && $row['kingdom_only']) {
                continue;
            }
            $out[] = $row;
        }
        return $out;
    }

    /**
     * Date a timeline's rows for an event running $start to $end, planned on
     * $today. On time, every row sits at its offset: before-event rows count
     * from the start, after-event rows from the end. When the plan starts
     * late, MUST rows whose day has passed move up to today, and the other
     * late rows are spread over the free days before the next row on time;
     * what doesn't fit stays in the past. Nothing moves once the event has begun.
     *
     * Each row gains: date, late (it moved up), past (its date has passed) and
     * crowded (another social post was moved onto its day). Sorted by date.
     *
     * @param list<array> $rows rows() of one template
     * @return list<array>
     */
    public static function schedule(array $rows, string $start, string $end, string $today): array
    {
        $end = $end < $start ? $start : $end;
        $before = $today < $start;
        $fill = [];
        $next = $start;
        foreach ($rows as $i => $r) {
            $off = (int) $r['offset'];
            $date = self::addDays($off > 0 ? $end : $start, $off);
            $late = false;
            if ($before && $date < $today) {
                if (in_array($r['key'], self::MUST, true)) {
                    $print = $r['type'] === 'print';
                    if (!$print || $today <= self::addDays($start, -self::FLYER_MIN_DAYS - 1)) {
                        $date = $print ? self::addDays($today, 1) : $today;
                        $late = true;
                    }
                } else {
                    $fill[] = $i;
                }
            } elseif ($off < 0 && $date > $today && $date < $next && $r['type'] === 'social') {
                $next = $date;
            }
            $rows[$i] = ['date' => $date, 'late' => $late] + $r;
        }
        $gap = $before ? self::daysBetween($today, $next) : 0;
        $n = min(count($fill), max(0, intdiv($gap, self::FILL_GAP_DAYS) - 1));
        for ($j = 0; $j < $n; $j++) {
            $rows[$fill[$j]] = ['date' => self::addDays($today, (int) round($gap * ($j + 1) / ($n + 1))), 'late' => true] + $rows[$fill[$j]];
        }
        $moved = [];
        foreach ($rows as $r) {
            if ($r['late'] && $r['type'] === 'social') {
                $moved[$r['date']] = true;
            }
        }
        foreach ($rows as $i => $r) {
            $rows[$i]['past'] = $r['date'] < $today;
            $rows[$i]['crowded'] = !$r['late'] && $r['type'] === 'social' && isset($moved[$r['date']]);
        }
        $rows = array_values($rows);
        usort($rows, static fn (array $a, array $b): int => $a['date'] <=> $b['date']);
        return $rows;
    }

    /** The row's title pattern; $late when schedule() moved it up. */
    public static function titlePattern(array $row, bool $late): string
    {
        return $late ? (self::LATE_TITLES[$row['key']] ?? (string) $row['title']) : (string) $row['title'];
    }

    private static function addDays(string $date, int $days): string
    {
        return gmdate('Y-m-d', strtotime($date . ' 00:00:00 UTC') + $days * 86400);
    }

    private static function daysBetween(string $a, string $b): int
    {
        return intdiv(strtotime($b . ' 00:00:00 UTC') - strtotime($a . ' 00:00:00 UTC'), 86400);
    }

    /**
     * Fill a title pattern. Variables: event, place, weekday, park; a missing
     * variable becomes '' and the spacing is tidied. When the pattern has no
     * {event} and an event name is given, " · {event}" is appended so two
     * events' items can be told apart. Clipped to TITLE_MAX characters.
     */
    public static function title(string $pattern, array $vars): string
    {
        $clean = static fn ($v): string => trim(preg_replace('/\s+/u', ' ', (string) $v) ?? '');
        $map = [];
        foreach (['event', 'place', 'weekday', 'park'] as $name) {
            $map['{' . $name . '}'] = $clean($vars[$name] ?? '');
        }
        $title = $clean(strtr($pattern, $map));
        $event = $map['{event}'];
        if ($event !== '' && strpos($pattern, '{event}') === false) {
            $title = $title === '' ? $event : $title . ' · ' . $event;
        }
        return mb_substr($title, 0, self::TITLE_MAX);
    }

    /**
     * Channel hint → channel ids, in the order of $channels (active channel
     * rows with ChannelId and Platform; a row with a falsy Active is skipped).
     * Hints: feed, story, discord, group, feed+discord, feed+story; none / '' / unknown → [].
     */
    public static function resolveChannels(string $hint, array $channels): array
    {
        $parts = $hint === '' ? [] : explode('+', $hint);
        $platforms = [];
        foreach ($parts as $part) {
            switch ($part) {
                case 'feed':
                    $platforms = array_merge($platforms, self::FEED_PLATFORMS);
                    break;
                case 'story':
                    $platforms = array_merge($platforms, self::STORY_PLATFORMS);
                    break;
                case 'discord':
                    $platforms[] = 'discord';
                    break;
                case 'group':
                    $platforms[] = 'facebook_group';
                    break;
                default:
                    return [];
            }
        }
        if ($platforms === []) {
            return [];
        }
        $ids = [];
        foreach ($channels as $ch) {
            if (!is_array($ch) || (array_key_exists('Active', $ch) && !$ch['Active'])) {
                continue;
            }
            $id = (int) ($ch['ChannelId'] ?? 0);
            if ($id > 0 && in_array((string) ($ch['Platform'] ?? ''), $platforms, true) && !in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }
        return $ids;
    }

    /** −56 → "8 weeks before", −10 → "10 days before", 0 → "Day of", 7 → "1 week after" (weeks when divisible by 7). */
    public static function offsetLabel(int $days): string
    {
        if ($days === 0) {
            return 'Day of';
        }
        $n = abs($days);
        if ($n % 7 === 0) {
            $n = intdiv($n, 7);
            $unit = $n === 1 ? 'week' : 'weeks';
        } else {
            $unit = $n === 1 ? 'day' : 'days';
        }
        return $n . ' ' . $unit . ($days < 0 ? ' before' : ' after');
    }
}

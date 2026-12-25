<?php

require_once __DIR__ . '/imp_plan_base.php';

/**
 * Marketing Planner private calendar feeds (PL-S6, planner-design §5.9).
 *
 * Each person may turn on two feeds: "my items" (everything assigned to
 * them, in every scope) and "this group's plan" (one scope). A feed is a
 * secret URL holding a random 40-hex token; reset swaps the token so the old
 * URL stops working, disable deletes it.
 *
 * render() runs without a session: the token names the owner, and the
 * owner's access is re-checked on every fetch (a role at the scope, IMP on;
 * for "mine", per item scope). Anything else answers null, which the
 * controller turns into a 404. The text carries titles, type, channel names,
 * times and a link, never captions, notes or press contacts; a private item
 * is "Private item" because a feed is read by outside calendar services.
 *
 * Every link is built with ImpSuite::publicUrl(): feed text is stored by
 * other services, so a crafted Host header must not reach it.
 *
 * Not for the JSON/SOAP service whitelist (every public method would be exposed).
 */
class ImpPlanFeed
{
    use ImpPlanBase;

    public const KINDS = ['mine', 'scope'];

    /** Feed window, in days around today (by plan date). */
    public const WINDOW_BACK_DAYS = 30;
    public const WINDOW_AHEAD_DAYS = 180;

    /** At most this many events in one feed. */
    public const MAX_EVENTS = 500;

    /** A timed item is a 30-minute event. */
    public const TIMED_MINUTES = 30;

    /** last_used_at is written at most this often. */
    private const TOUCH_SECONDS = 3600;

    private const PRIVATE_TITLE = 'Private item';

    /** Type labels (planner design §4.1). */
    private const TYPE_LABELS = [
        'social' => 'Social post',
        'print' => 'Print run',
        'press' => 'Press outreach',
        'listing' => 'Event listing',
        'newsletter' => 'Newsletter / announcement',
        'in_person' => 'In person',
        'other' => 'Other',
    ];

    public function __construct()
    {
        global $DB;
        $this->db = $DB;
    }

    // -----------------------------------------------------------------------
    // The owner's switches
    // -----------------------------------------------------------------------

    /** Need view. The actor's two feeds as seen from this page: Mine {On, Url}, Scope {On, Url}. */
    public function status(int $k, int $p): array
    {
        $gate = $this->need($k, $p);
        if ((int) $gate['Status'] !== 0) {
            return $gate;
        }
        $out = [];
        foreach (self::KINDS as $kind) {
            $row = $this->feedRow($kind, $k, $p);
            $out[ucfirst($kind)] = [
                'On' => $row !== null,
                'Url' => $row === null ? '' : self::feedUrl((string) $row['token']),
            ];
        }
        return $this->ok($out);
    }

    /** Need view. Turn a feed on ('mine' | 'scope'); an existing feed keeps its URL. → Kind, On, Url. */
    public function enable(string $kind, int $k, int $p): array
    {
        $gate = $this->gate($kind, $k, $p);
        if ($gate !== null) {
            return $gate;
        }
        $row = $this->feedRow($kind, $k, $p);
        if ($row !== null) {
            return $this->ok(['Kind' => $kind, 'On' => true, 'Url' => self::feedUrl((string) $row['token'])]);
        }
        [$fk, $fp] = $kind === 'mine' ? [0, 0] : [$k, $p];
        $token = self::newToken();
        $ok = $this->exec(
            'INSERT IGNORE INTO ' . DB_PREFIX . 'imp_plan_feed (mundane_id, kind, kingdom_id, park_id, token, created_at)
             VALUES (:uid, :kind, :k, :p, :token, :at)',
            ['uid' => $this->actor, 'kind' => $kind, 'k' => $fk, 'p' => $fp, 'token' => $token, 'at' => gmdate('Y-m-d H:i:s')]
        );
        // Read back by the owner key: a second tab may have won the insert.
        $row = $this->feedRow($kind, $k, $p);
        if (!$ok || $row === null) {
            return $this->fail("The calendar feed couldn't be turned on. Please try again.");
        }
        return $this->ok(['Kind' => $kind, 'On' => true, 'Url' => self::feedUrl((string) $row['token'])]);
    }

    /** Need view. A new URL for the feed (turning it on if it was off); the old URL stops working at once. → Kind, On, Url. */
    public function reset(string $kind, int $k, int $p): array
    {
        $gate = $this->gate($kind, $k, $p);
        if ($gate !== null) {
            return $gate;
        }
        $row = $this->feedRow($kind, $k, $p);
        if ($row === null) {
            return $this->enable($kind, $k, $p);
        }
        $token = self::newToken();
        if (!$this->exec(
            'UPDATE ' . DB_PREFIX . 'imp_plan_feed SET token = :token, created_at = :at, last_used_at = NULL
              WHERE imp_plan_feed_id = :id',
            ['token' => $token, 'at' => gmdate('Y-m-d H:i:s'), 'id' => (int) $row['imp_plan_feed_id']]
        )) {
            return $this->fail("The calendar feed couldn't be reset. Please try again.");
        }
        return $this->ok(['Kind' => $kind, 'On' => true, 'Url' => self::feedUrl($token)]);
    }

    /** Need view. Turn a feed off; its URL stops working. → Kind, On (false). */
    public function disable(string $kind, int $k, int $p): array
    {
        $gate = $this->gate($kind, $k, $p);
        if ($gate !== null) {
            return $gate;
        }
        [$fk, $fp] = $kind === 'mine' ? [0, 0] : [$k, $p];
        if (!$this->exec(
            'DELETE FROM ' . DB_PREFIX . 'imp_plan_feed
              WHERE mundane_id = :uid AND kind = :kind AND kingdom_id = :k AND park_id = :p',
            ['uid' => $this->actor, 'kind' => $kind, 'k' => $fk, 'p' => $fp]
        )) {
            return $this->fail("The calendar feed couldn't be turned off. Please try again.");
        }
        return $this->ok(['Kind' => $kind, 'On' => false]);
    }

    // -----------------------------------------------------------------------
    // The feed itself (no session)
    // -----------------------------------------------------------------------

    /**
     * The ICS text for $token (a trailing '.ics' is accepted), or null: an
     * unknown token, an owner who is gone or suspended, or (scope feed) an
     * owner with no role at the scope or a scope with IMP off. A "mine" feed
     * keeps only the items whose scope the owner can still use. Window:
     * today − 30 … today + 180 days by plan date, at most 500 events,
     * skipped items left out.
     */
    public function render(string $token, ?string $nowUtc = null): ?string
    {
        $token = strtolower(trim($token));
        if (substr($token, -4) === '.ics') {
            $token = substr($token, 0, -4);
        }
        if (preg_match('/^[0-9a-f]{40}$/', $token) !== 1) {
            return null;
        }
        $feed = $this->row('SELECT * FROM ' . DB_PREFIX . 'imp_plan_feed WHERE token = :t', ['t' => $token]);
        if ($feed === null) {
            return null;
        }
        $owner = (int) $feed['mundane_id'];
        $person = $this->row(
            'SELECT active, suspended FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = :uid',
            ['uid' => $owner]
        );
        if ($person === null || (int) $person['active'] !== 1 || (int) $person['suspended'] !== 0) {
            return null;
        }

        $now = $this->nowUtc($nowUtc);
        $today = substr($now, 0, 10);
        $from = gmdate('Y-m-d', strtotime($today . ' 00:00:00 UTC') - self::WINDOW_BACK_DAYS * 86400);
        $to = gmdate('Y-m-d', strtotime($today . ' 00:00:00 UTC') + self::WINDOW_AHEAD_DAYS * 86400);
        $access = Ork3::$Lib->impaccess;

        if ((string) $feed['kind'] === 'scope') {
            $k = (int) $feed['kingdom_id'];
            $p = (int) $feed['park_id'];
            if ($access->roleFor($owner, $k, $p) === null || !$access->isEnabled($k, $p)) {
                return null;
            }
            $rows = $this->rows(
                'SELECT * FROM ' . DB_PREFIX . "imp_plan_item
                  WHERE kingdom_id = :k AND park_id = :p AND plan_date BETWEEN :a AND :b AND status <> 'skipped'
                  ORDER BY plan_date, due_utc, imp_plan_item_id LIMIT " . self::MAX_EVENTS,
                ['k' => $k, 'p' => $p, 'a' => $from, 'b' => $to]
            );
            $name = $this->scopeName($k, $p);
            $calName = 'Marketing plan' . ($name === '' ? '' : ' · ' . $name);
        } else {
            $usable = [];
            $rows = [];
            foreach ($this->rows(
                'SELECT * FROM ' . DB_PREFIX . "imp_plan_item
                  WHERE assignee_id = :uid AND plan_date BETWEEN :a AND :b AND status <> 'skipped'
                  ORDER BY plan_date, due_utc, imp_plan_item_id LIMIT " . (self::MAX_EVENTS * 4),
                ['uid' => $owner, 'a' => $from, 'b' => $to]
            ) as $r) {
                $key = (int) $r['kingdom_id'] . ':' . (int) $r['park_id'];
                $usable[$key] ??= $access->roleFor($owner, (int) $r['kingdom_id'], (int) $r['park_id']) !== null
                    && $access->isEnabled((int) $r['kingdom_id'], (int) $r['park_id']);
                if ($usable[$key]) {
                    $rows[] = $r;
                    if (count($rows) >= self::MAX_EVENTS) {
                        break;
                    }
                }
            }
            $calName = 'My marketing items';
        }

        $channels = $this->channelNames(array_map(static fn (array $r): int => (int) $r['imp_plan_item_id'], $rows));
        $events = [];
        foreach ($rows as $r) {
            $id = (int) $r['imp_plan_item_id'];
            $private = (int) $r['is_private'] === 1;
            $type = (string) $r['type'];
            $url = ImpSuite::publicUrl(
                'ImpPlan/item/' . ImpAccess::scopeToken((int) $r['kingdom_id'], (int) $r['park_id'])
                . '&id=' . $id . ($type === 'social' ? '&kit=1' : '')
            );
            $what = $private ? self::PRIVATE_TITLE : (self::TYPE_LABELS[$type] ?? '');
            if (!$private && ($channels[$id] ?? []) !== []) {
                $what .= ' · ' . implode(', ', $channels[$id]);
            }
            $timed = (int) $r['has_time'] === 1;
            $events[] = [
                'Id' => $id,
                'Title' => $private ? self::PRIVATE_TITLE : (string) $r['title'],
                'Description' => $what . "\n" . $url,
                'Url' => $url,
                'AllDay' => !$timed,
                'Date' => (string) $r['plan_date'],
                'StartUtc' => (string) $r['due_utc'],
                'StampUtc' => (string) $r['updated_at'],
            ];
        }

        $this->touch((int) $feed['imp_plan_feed_id'], $feed['last_used_at'] ?? null, $now);
        return self::ics($events, $calName, self::host());
    }

    /**
     * RFC 5545 text (pure): CRLF line ends, lines folded at 75 octets (never
     * inside a UTF-8 character), text values with \ ; , and newlines escaped.
     * $events: [{Id, Title, Description, Url, AllDay, Date ('Y-m-d', all-day),
     * StartUtc ('Y-m-d H:i:s', timed; a 30-minute event), StampUtc}].
     */
    public static function ics(array $events, string $calName, string $host): string
    {
        $host = preg_replace('/[^A-Za-z0-9.\-]/', '', $host) ?: 'ork';
        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//ORK//IMP Planner//EN',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'X-WR-CALNAME:' . self::escapeText($calName),
        ];
        foreach ($events as $e) {
            if (!empty($e['AllDay'])) {
                $date = (string) ($e['Date'] ?? '');
                $t = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? strtotime($date . ' 00:00:00 UTC') : false;
                if ($t === false) {
                    continue;
                }
                $when = ['DTSTART;VALUE=DATE:' . gmdate('Ymd', $t), 'DTEND;VALUE=DATE:' . gmdate('Ymd', $t + 86400)];
            } else {
                $start = self::utcStamp((string) ($e['StartUtc'] ?? ''));
                if ($start === null) {
                    continue;
                }
                $t = (int) strtotime((string) $e['StartUtc'] . ' UTC');
                $when = ['DTSTART:' . $start, 'DTEND:' . gmdate('Ymd\THis\Z', $t + self::TIMED_MINUTES * 60)];
            }
            $lines[] = 'BEGIN:VEVENT';
            $lines[] = 'UID:imp-plan-' . (int) ($e['Id'] ?? 0) . '@' . $host;
            $lines[] = 'DTSTAMP:' . (self::utcStamp((string) ($e['StampUtc'] ?? '')) ?? '19700101T000000Z');
            array_push($lines, ...$when);
            $lines[] = 'SUMMARY:' . self::escapeText((string) ($e['Title'] ?? ''));
            if ((string) ($e['Description'] ?? '') !== '') {
                $lines[] = 'DESCRIPTION:' . self::escapeText((string) $e['Description']);
            }
            $url = preg_replace('/[\x00-\x1F\x7F]/', '', (string) ($e['Url'] ?? ''));
            if ($url !== '') {
                $lines[] = 'URL:' . $url;
            }
            $lines[] = 'END:VEVENT';
        }
        $lines[] = 'END:VCALENDAR';
        return implode("\r\n", array_map([self::class, 'fold'], $lines)) . "\r\n";
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    /** The gate shared by the switches: a known kind, a signed-in actor, view at [k,p]. null = go ahead. */
    private function gate(string $kind, int $k, int $p): ?array
    {
        if (!in_array($kind, self::KINDS, true)) {
            return $this->fail('Choose which calendar feed.');
        }
        $gate = $this->need($k, $p);
        return (int) $gate['Status'] !== 0 ? $gate : null;
    }

    private function feedRow(string $kind, int $k, int $p): ?array
    {
        [$fk, $fp] = $kind === 'mine' ? [0, 0] : [$k, $p];
        return $this->row(
            'SELECT * FROM ' . DB_PREFIX . 'imp_plan_feed
              WHERE mundane_id = :uid AND kind = :kind AND kingdom_id = :k AND park_id = :p',
            ['uid' => $this->actor, 'kind' => $kind, 'k' => $fk, 'p' => $fp]
        );
    }

    /** @return array<int, list<string>> item id => channel names */
    private function channelNames(array $itemIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $itemIds), static fn (int $i): bool => $i > 0)));
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach ($this->rows(
            'SELECT ic.imp_plan_item_id, c.name FROM ' . DB_PREFIX . 'imp_plan_item_channel ic
               JOIN ' . DB_PREFIX . 'imp_plan_channel c ON c.imp_plan_channel_id = ic.imp_plan_channel_id
              WHERE ic.imp_plan_item_id IN (' . implode(',', $ids) . ')
              ORDER BY c.sort_order, c.name'
        ) as $r) {
            $out[(int) $r['imp_plan_item_id']][] = (string) $r['name'];
        }
        return $out;
    }

    /** Stamp last_used_at, at most once an hour. */
    private function touch(int $feedId, $lastUsed, string $now): void
    {
        $last = $lastUsed === null || $lastUsed === '' ? false : strtotime((string) $lastUsed . ' UTC');
        if ($last !== false && strtotime($now . ' UTC') - $last < self::TOUCH_SECONDS) {
            return;
        }
        $this->exec(
            'UPDATE ' . DB_PREFIX . 'imp_plan_feed SET last_used_at = :at WHERE imp_plan_feed_id = :id',
            ['at' => $now, 'id' => $feedId]
        );
    }

    private static function feedUrl(string $token): string
    {
        return ImpSuite::publicUrl('ImpPlan/feed/' . $token . '.ics');
    }

    private static function newToken(): string
    {
        return bin2hex(random_bytes(20));
    }

    /** The public base's host, for event UIDs. */
    private static function host(): string
    {
        $h = (string) parse_url(ImpSuite::publicBase(), PHP_URL_HOST);
        return $h === '' ? 'ork' : $h;
    }

    /** 'Y-m-d H:i:s' (UTC) → 'YYYYMMDDTHHMMSSZ'; null when it does not parse. */
    private static function utcStamp(string $s): ?string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $s) !== 1) {
            return null;
        }
        $t = strtotime($s . ' UTC');
        return $t === false ? null : gmdate('Ymd\THis\Z', $t);
    }

    /** RFC 5545 TEXT escaping. */
    private static function escapeText(string $s): string
    {
        $s = str_replace(["\r\n", "\r"], "\n", $s);
        $s = str_replace(['\\', ';', ',', "\n"], ['\\\\', '\\;', '\\,', '\\n'], $s);
        return preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/', '', $s) ?? '';
    }

    /** Fold a content line at 75 octets; continuation lines start with one space. */
    private static function fold(string $line): string
    {
        if (strlen($line) <= 75) {
            return $line;
        }
        $out = [];
        $limit = 75;
        while (strlen($line) > $limit) {
            $cut = $limit;
            // Never split a UTF-8 character: back up over continuation bytes.
            while ($cut > 0 && (ord($line[$cut]) & 0xC0) === 0x80) {
                $cut--;
            }
            $out[] = substr($line, 0, $cut);
            $line = substr($line, $cut);
            $limit = 74;   // the leading space counts
        }
        $out[] = $line;
        return implode("\r\n ", $out);
    }
}

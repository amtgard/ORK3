<?php

require_once __DIR__ . '/imp_db.php';

/**
 * IMP counted short links: Route=Go/{code} (orkui/index.php) counts a visit
 * and redirects to a target the server checked when the code was made. The
 * codes are printed, so a link outlives everything around it: it works logged
 * out, with Marketing off, after its design is deleted, and when counting
 * fails; a target that is gone lands on the group's page instead.
 *
 * A link belongs to a source (SOURCES: a saved design; other modules can add
 * their own kind) and is reused per source and target. Only the link, the day
 * and a number are stored about visits, never who made them.
 */
class ImpLink
{
    use ImpDb;

    public const SOURCES = ['design'];

    /** ImpPrintQr::KINDS that open an address (a contact card opens nothing). */
    public const TARGETS = ['event', 'scope', 'website', 'url'];

    /** No 0/o, 1/i/l or u: the code can be read off paper. */
    private const ALPHABET = '23456789abcdefghjkmnpqrstvwxyz';

    private const CODE_LENGTH = 7;

    private const CODE_RE = '/^[2-9a-hjkmnp-tv-z]{5,12}$/';

    public const E_LINK = "The counted link couldn't be made.";

    /** User agents that fetch pages for themselves: previews, crawlers, monitors, scripts. */
    private const BOTS = '/bot\b|bot[\/;]|crawl|spider|slurp|preview|facebookexternalhit|whatsapp|embedly|monitor|uptime|pingdom|headless|curl\/|wget\/|python-|java\/|okhttp|go-http-client|libwww/i';

    public function __construct()
    {
        global $DB;
        $this->db = $DB;
    }

    /** The address printed in a code. */
    public static function url(string $code): string
    {
        return ImpSuite::publicBase() . '?Route=Go/' . $code;
    }

    // -----------------------------------------------------------------------
    // Making and reading links (the caller has checked the source and the scope)
    // -----------------------------------------------------------------------

    /**
     * The code for a target of a source, made once and reused. $target:
     * Kind (TARGETS), EventId, Url (the address ImpPrintQr::build() checked;
     * one from outside the ORK is checked again here).
     * '' when it can't be made. $sourceId 0 (not saved yet) always makes a new
     * one, for adopt() to claim.
     */
    public function codeFor(string $sourceKind, int $sourceId, int $k, int $p, array $target): string
    {
        $kind = (string) ($target['Kind'] ?? '');
        $url = (string) ($target['Url'] ?? '');
        $id = $kind === 'event' ? (int) ($target['EventId'] ?? 0) : 0;
        if ($this->actor <= 0 || !in_array($sourceKind, self::SOURCES, true) || !in_array($kind, self::TARGETS, true)
            || (in_array($kind, ['website', 'url'], true) && ImpPrintQr::normalizeUrl($url) === null) || ($kind === 'event' && $id <= 0)) {
            return '';
        }
        $px = DB_PREFIX;
        // A typed address is its own target; the other kinds follow their record.
        $same = ['kind' => $sourceKind, 'id' => $sourceId, 'target' => $kind, 'target_id' => $id, 'url' => $url];
        if ($sourceId > 0) {
            $r = $this->row(
                "SELECT code FROM {$px}imp_link
                  WHERE source_kind = :kind AND source_id = :id AND target_kind = :target AND target_id = :target_id"
                    . ($kind === 'url' ? ' AND BINARY target_url = :url' : '') . ' ORDER BY imp_link_id LIMIT 1',
                $kind === 'url' ? $same : array_diff_key($same, ['url' => 0])
            );
            if ($r !== null) {
                return (string) $r['code'];
            }
        }
        for ($try = 0; $try < 4; $try++) {
            $code = self::randomCode();
            if ($this->row("SELECT imp_link_id FROM {$px}imp_link WHERE code = :code", ['code' => $code]) !== null) {
                continue;
            }
            if ($this->exec(
                "INSERT INTO {$px}imp_link
                    (code, source_kind, source_id, target_kind, target_id, target_url, kingdom_id, park_id, created_by, created_at)
                 VALUES (:code, :kind, :id, :target, :target_id, :url, :k, :p, :actor, NOW())",
                $same + ['code' => $code, 'k' => $k, 'p' => $p, 'actor' => $this->actor]
            )) {
                return $code;
            }
        }
        return '';
    }

    /** Gives links the actor made before saving (source 0) to the source they became. */
    public function adopt(string $sourceKind, int $sourceId, int $k, int $p, array $codes): void
    {
        if ($sourceId <= 0 || $this->actor <= 0) {
            return;
        }
        foreach (array_slice(array_filter($codes, 'is_string'), 0, 20) as $code) {
            if (preg_match(self::CODE_RE, $code)) {
                $this->exec(
                    'UPDATE ' . DB_PREFIX . 'imp_link SET source_id = :id
                      WHERE code = :code AND source_kind = :kind AND source_id = 0 AND created_by = :actor
                        AND kingdom_id = :k AND park_id = :p',
                    ['id' => $sourceId, 'code' => $code, 'kind' => $sourceKind, 'actor' => $this->actor, 'k' => $k, 'p' => $p]
                );
            }
        }
    }

    /** Visits per source: source id => total, only for sources that have a link. */
    public function visitsFor(string $sourceKind, array $sourceIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $sourceIds), static fn (int $i): bool => $i > 0)));
        if ($ids === []) {
            return [];
        }
        $px = DB_PREFIX;
        $out = [];
        foreach ($this->rows(
            "SELECT l.source_id, COALESCE(SUM(d.visits), 0) AS visits
               FROM {$px}imp_link l
               LEFT JOIN {$px}imp_link_day d ON d.imp_link_id = l.imp_link_id
              WHERE l.source_kind = :kind AND l.source_id IN (" . implode(',', $ids) . ')
              GROUP BY l.source_id',
            ['kind' => $sourceKind]
        ) as $r) {
            $out[(int) $r['source_id']] = (int) $r['visits'];
        }
        return $out;
    }

    // -----------------------------------------------------------------------
    // A visit
    // -----------------------------------------------------------------------

    /**
     * Where a code goes now, counted unless a bot asked. Never fails: an
     * unknown code, or any error, is the ORK's front page.
     */
    public function visit(string $code, string $userAgent, bool $prefetch = false): string
    {
        $front = ImpPrintQr::scopeUrl(0, 0);
        try {
            $code = strtolower($code);
            $link = preg_match(self::CODE_RE, $code)
                ? $this->row('SELECT * FROM ' . DB_PREFIX . 'imp_link WHERE code = :code', ['code' => $code])
                : null;
            if ($link === null) {
                return $front;
            }
            $to = $this->target($link);
        } catch (\Throwable $e) {
            return $front;
        }
        if (!$prefetch && !self::isBot($userAgent)) {
            try {
                $this->exec(
                    'INSERT INTO ' . DB_PREFIX . 'imp_link_day (imp_link_id, day, visits) VALUES (:id, CURDATE(), 1)
                     ON DUPLICATE KEY UPDATE visits = visits + 1',
                    ['id' => (int) $link['imp_link_id']]
                );
            } catch (\Throwable $e) {
                // The visitor still gets there.
            }
        }
        return $to;
    }

    public static function isBot(string $userAgent): bool
    {
        return trim($userAgent) === '' || preg_match(self::BOTS, $userAgent) === 1;
    }

    /** The target's address today; the group's page when the target is gone. */
    private function target(array $link): string
    {
        $k = (int) $link['kingdom_id'];
        $p = (int) $link['park_id'];
        switch ((string) $link['target_kind']) {
            case 'event':
                $id = (int) $link['target_id'];
                if ($this->row('SELECT event_id FROM ' . DB_PREFIX . 'event WHERE event_id = :id', ['id' => $id]) !== null) {
                    return ImpPrintQr::eventUrl($id);
                }
                break;
            case 'website':
                // The website the park lists now, else the one it had.
                $now = Ork3::$Lib->impprintqr->parkWebsite($p);
                return $now !== '' ? $now : (ImpPrintQr::normalizeUrl((string) $link['target_url']) ?? $this->scopePage($k, $p));
            case 'url':
                return ImpPrintQr::normalizeUrl((string) $link['target_url']) ?? $this->scopePage($k, $p);
        }
        return $this->scopePage($k, $p);
    }

    /** A group's page; a park that is gone or retired (merged away) gives its kingdom's, a gone kingdom the front page. */
    private function scopePage(int $k, int $p): string
    {
        $px = DB_PREFIX;
        if ($p > 0) {
            $r = $this->row("SELECT kingdom_id, active FROM {$px}park WHERE park_id = :p", ['p' => $p]);
            if ($r !== null && (string) $r['active'] === 'Active') {
                return ImpPrintQr::scopeUrl($k, $p);
            }
            $k = $r !== null ? (int) $r['kingdom_id'] : $k;
        }
        $live = $k > 0 && $this->row("SELECT kingdom_id FROM {$px}kingdom WHERE kingdom_id = :k", ['k' => $k]) !== null;
        return ImpPrintQr::scopeUrl($live ? $k : 0, 0);
    }

    private static function randomCode(): string
    {
        $out = '';
        for ($i = 0; $i < self::CODE_LENGTH; $i++) {
            $out .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }
        return $out;
    }
}

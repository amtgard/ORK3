<?php

require_once __DIR__ . '/imp_db.php';

/**
 * IMP QR codes: the module matrices (phpqrcode, no quiet zone) and every rule
 * about what a printed code may point to. ORK-made addresses (an event, a
 * scope's profile) come from ImpSuite::publicBase(); typed addresses and
 * contact cards are validated here. build() refuses what cannot be encoded
 * (Status 1) and warns, never refuses, about what would mislead a scanner:
 * an insecure address, a test server, a page behind a sign-in, a draft event,
 * a server with no fixed public address.
 *
 * The browser draws the matrix as vector rectangles; other modules (Brand's
 * sheet, the press page) take a bare matrix from matrixEnvelope().
 */
class ImpPrintQr
{
    use ImpDb;

    public const PRODUCTION_HOSTS = ImpSuite::PRODUCTION_HOSTS;

    public const MAX_PAYLOAD_BYTES = 300;

    public const KINDS = ['event', 'scope', 'website', 'url', 'vcard'];

    /** ORK controllers whose pages need a sign-in: any controller whose name starts with 'Imp', and these. */
    public const LOGIN_CONTROLLERS = ['Admin', 'Attendance', 'Login', 'SignIn'];

    /** 'Controller/action' pairs that are public although their controller is on the list above. */
    public const PUBLIC_ROUTES = [
        'Imp/release', 'ImpBrand/public', 'ImpBrand/file', 'ImpPress/kit', 'ImpPress/read', 'ImpPress/file',
        'ImpPress/photo', 'ImpPress/logo', 'ImpPress/pdf', 'ImpPress/pressuse',
    ];

    private const URL_MAX = 300;
    private const VCARD_ORG_MAX = 80;
    private const VCARD_EMAIL_MAX = 120;
    private const VCARD_PHONE_MAX = 30;

    private const E_KIND = 'Choose what the code should open.';
    private const E_EVENT = 'That event could not be found.';
    private const E_WEBSITE = 'This park has no website on its ORK page.';
    private const E_URL = 'Enter a web address that starts with https://';
    private const E_VCARD = 'Add a group name and at least one of email, phone or website.';
    private const E_TOO_LONG = "That's too much for one QR code. Use a shorter address.";
    private const E_EMPTY = 'There is nothing to put in the code.';

    private const WARNINGS = [
        'qr_http' => "This address isn't secure (http). Use https:// if the site supports it.",
        'qr_test_server' => 'This code points to a test server.',
        'qr_login_route' => 'This page needs a sign-in. People who scan the code will see a login page.',
        'qr_draft_event' => "This event is still a draft. People who scan the code won't see it until it's published.",
        'qr_no_public_base' => 'This server has no fixed public address. Ask an ORK admin before printing.',
    ];

    public function __construct()
    {
        global $DB;
        $this->db = $DB;
    }

    // -----------------------------------------------------------------------
    // The public base and ORK-made addresses
    // -----------------------------------------------------------------------

    public static function publicBase(): string
    {
        return ImpSuite::publicBase();
    }

    /** The public base's host is not a production host. */
    public static function isTestServer(): bool
    {
        return !in_array(self::host(self::publicBase()), self::PRODUCTION_HOSTS, true);
    }

    /** An event's public page; no occurrence id (the ORK redirects to the next one). */
    public static function eventUrl(int $eventId): string
    {
        return ImpSuite::publicUrl('Event/detail/' . $eventId);
    }

    /** A scope's public profile: the park, the kingdom, or the ORK's front page for Amtgard. */
    public static function scopeUrl(int $k, int $p): string
    {
        if ($p > 0) {
            return ImpSuite::publicUrl('Park/profile/' . $p);
        }
        if ($k > 0) {
            return ImpSuite::publicUrl('Kingdom/profile/' . $k);
        }
        return self::publicBase() . 'index.php';
    }

    // -----------------------------------------------------------------------
    // Typed addresses and contact cards
    // -----------------------------------------------------------------------

    /**
     * A typed web address, trimmed, or null: at most 300 characters, scheme
     * http or https, a host with a dot, no whitespace or control characters.
     */
    public static function normalizeUrl(string $raw): ?string
    {
        $url = trim($raw);
        if ($url === '' || strlen($url) > self::URL_MAX || preg_match('/[\s\x00-\x1F\x7F]/', $url)) {
            return null;
        }
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return null;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = (string) ($parts['host'] ?? '');
        if (($scheme !== 'http' && $scheme !== 'https') || strpos($host, '.') === false) {
            return null;
        }
        return $url;
    }

    /** The address as printed under a code: no scheme, no leading www., no trailing slash. */
    public static function displayUrl(string $url): string
    {
        $s = preg_replace('#^[a-z][a-z0-9+.\-]*://#i', '', trim($url));
        $s = preg_replace('/^www\./i', '', (string) $s);
        return rtrim((string) $s, '/');
    }

    /**
     * A vCard 3.0 from typed fields only, or null. org is required (at most
     * 80); email, phone and url are each kept only when they pass their
     * filter, and at least one must survive.
     */
    public static function vcard(array $f): ?string
    {
        $fields = self::vcardFields($f);
        if ($fields === null) {
            return null;
        }
        $lines = ['BEGIN:VCARD', 'VERSION:3.0', 'FN:' . self::vcardEscape($fields['org']), 'ORG:' . self::vcardEscape($fields['org'])];
        foreach (['email' => 'EMAIL', 'phone' => 'TEL', 'url' => 'URL'] as $key => $tag) {
            if ($fields[$key] !== '') {
                $lines[] = $tag . ':' . self::vcardEscape($fields[$key]);
            }
        }
        $lines[] = 'END:VCARD';
        return implode("\r\n", $lines);
    }

    /**
     * The contact-card fields as they will be encoded, or null when the card
     * is invalid.
     *
     * @return array{org:string, email:string, phone:string, url:string}|null
     */
    private static function vcardFields(array $f): ?array
    {
        $str = static fn (string $key): string => is_scalar($f[$key] ?? null) ? trim((string) $f[$key]) : '';

        $org = $str('org');
        $org = (string) preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/', '', str_replace("\r\n", "\n", $org));
        if ($org === '' || mb_strlen($org) > self::VCARD_ORG_MAX) {
            return null;
        }

        $email = $str('email');
        if ($email !== '' && (strlen($email) > self::VCARD_EMAIL_MAX || filter_var($email, FILTER_VALIDATE_EMAIL) === false)) {
            $email = '';
        }

        $phone = $str('phone');
        if ($phone !== '' && (strlen($phone) > self::VCARD_PHONE_MAX || !preg_match('/^[0-9+() .\-]+$/', $phone) || !preg_match('/[0-9]/', $phone))) {
            $phone = '';
        }

        $url = $str('url');
        if ($url !== '') {
            $url = self::normalizeUrl(self::withScheme($url)) ?? '';
        }

        if ($email === '' && $phone === '' && $url === '') {
            return null;
        }
        return ['org' => $org, 'email' => $email, 'phone' => $phone, 'url' => $url];
    }

    private static function vcardEscape(string $v): string
    {
        return str_replace(['\\', ',', ';', "\r\n", "\n", "\r"], ['\\\\', '\\,', '\\;', '\\n', '\\n', '\\n'], $v);
    }

    /** 'https://' in front of an address that has no scheme. */
    private static function withScheme(string $url): string
    {
        $url = trim($url);
        return preg_match('#^[a-z][a-z0-9+.\-]*://#i', $url) ? $url : 'https://' . $url;
    }

    // -----------------------------------------------------------------------
    // Matrices
    // -----------------------------------------------------------------------

    /**
     * The module matrix at error correction 'Q' (or 'M'): n rows of n
     * characters, '1' = dark, no quiet zone.
     *
     * @return array{n:int, rows:list<string>}
     */
    public static function matrix(string $payload, string $level): array
    {
        require_once DIR_LIB . 'phpqrcode/phpqrcode.php';
        // phpqrcode predates PHP 8's float-to-int deprecations; keep them out of JSON replies.
        $was = error_reporting(error_reporting() & ~E_DEPRECATED);
        // phpqrcode tries two masks picked with rand() (QR_FIND_FROM_RANDOM). A fixed seed makes
        // one payload give one matrix, so the preview, the PDF and a cached reply agree; the
        // generator is reseeded randomly afterwards.
        mt_srand(crc32($level . "\0" . $payload));
        try {
            $frame = QRcode::text($payload, false, $level === 'M' ? QR_ECLEVEL_M : QR_ECLEVEL_Q, 1, 0);
        } finally {
            mt_srand();
            error_reporting($was);
        }
        $rows = array_values(array_map('strval', is_array($frame) ? $frame : []));
        return ['n' => count($rows), 'rows' => $rows];
    }

    /**
     * A bare matrix at level Q for other modules (Brand's sheet, the press
     * page). No rules about the target: the caller owns what it encodes.
     *
     * @return array{Status:int, Error:string, Size?:int, Rows?:list<string>}
     */
    public static function matrixEnvelope(string $text): array
    {
        $text = trim($text);
        if ($text === '') {
            return ['Status' => 1, 'Error' => self::E_EMPTY];
        }
        if (strlen($text) > self::MAX_PAYLOAD_BYTES) {
            return ['Status' => 1, 'Error' => self::E_TOO_LONG];
        }
        $m = self::matrix($text, 'Q');
        if ($m['n'] === 0) {
            return ['Status' => 1, 'Error' => self::E_TOO_LONG];
        }
        return ['Status' => 0, 'Error' => '', 'Size' => $m['n'], 'Rows' => $m['rows']];
    }

    // -----------------------------------------------------------------------
    // Reads
    // -----------------------------------------------------------------------

    /** The park's ORK website (ork_park.url), 'https://' added when it has no scheme; '' when unusable. */
    public function parkWebsite(int $parkId): string
    {
        if ($parkId <= 0) {
            return '';
        }
        $r = $this->row('SELECT url FROM ' . DB_PREFIX . 'park WHERE park_id = :park_id', ['park_id' => $parkId]);
        $raw = trim((string) ($r['url'] ?? ''));
        if ($raw === '') {
            return '';
        }
        return self::normalizeUrl(self::withScheme($raw)) ?? '';
    }

    // -----------------------------------------------------------------------
    // Print Studio's entry point
    // -----------------------------------------------------------------------

    /**
     * The code for one target in scope [k,p]. The actor needs a role there
     * and IMP on (NEED_VIEW). Target: ['kind' => one of KINDS, 'event_id' =>
     * int, 'url' => string, 'vcard' => ['org','email','phone','url']].
     * Payload Qr: Kind, Payload (the exact encoded string), Opens (the
     * payload for URL kinds, '' for a card), Display, Fields (a card's fields
     * as encoded, else []), Matrix ['q' => matrix, 'm' => matrix] and
     * Warnings [[Code, Message]].
     */
    public function build(int $k, int $p, array $target): array
    {
        $gate = Ork3::$Lib->impaccess->checkScopeAt($this->actor, $k, $p, ImpAccess::NEED_VIEW);
        if ((int) $gate['Status'] !== 0) {
            return ['Status' => (int) $gate['Status'], 'Error' => (string) $gate['Error']];
        }

        $kind = is_string($target['kind'] ?? null) ? $target['kind'] : '';
        if (!in_array($kind, self::KINDS, true)) {
            return $this->fail(self::E_KIND);
        }

        $fields = [];
        $draft = false;
        switch ($kind) {
            case 'event':
                $eventId = (int) ($target['event_id'] ?? 0);
                $ev = $eventId > 0
                    ? $this->row('SELECT event_id, status FROM ' . DB_PREFIX . 'event WHERE event_id = :event_id', ['event_id' => $eventId])
                    : null;
                if ($ev === null) {
                    return $this->fail(self::E_EVENT);
                }
                $draft = (string) $ev['status'] === 'draft';
                $payload = self::eventUrl($eventId);
                break;
            case 'scope':
                $payload = self::scopeUrl($k, $p);
                break;
            case 'website':
                $payload = $this->parkWebsite($p);
                if ($payload === '') {
                    return $this->fail(self::E_WEBSITE);
                }
                break;
            case 'url':
                $payload = self::normalizeUrl(is_string($target['url'] ?? null) ? $target['url'] : '');
                if ($payload === null) {
                    return $this->fail(self::E_URL);
                }
                break;
            default: // vcard
                $in = is_array($target['vcard'] ?? null) ? $target['vcard'] : [];
                $fields = self::vcardFields($in);
                $payload = $fields === null ? null : self::vcard($fields);
                if ($payload === null) {
                    return $this->fail(self::E_VCARD);
                }
                break;
        }

        if (strlen($payload) > self::MAX_PAYLOAD_BYTES) {
            return $this->fail(self::E_TOO_LONG);
        }

        $isUrl = $kind !== 'vcard';
        return $this->ok(['Qr' => [
            'Kind' => $kind,
            'Payload' => $payload,
            'Opens' => $isUrl ? $payload : '',
            'Display' => $isUrl ? self::displayUrl($payload) : '',
            'Fields' => $fields ?? [],
            'Matrix' => ['q' => self::matrix($payload, 'Q'), 'm' => self::matrix($payload, 'M')],
            'Warnings' => $isUrl ? self::warnings($kind, $payload, $draft) : [],
        ]]);
    }

    /**
     * build(), with the code opening a counted short link instead (Route=Go,
     * ImpLink) that belongs to $designId, or to no design yet (0). Opens and
     * Display stay the page's own address: that is what the paper says. Adds
     * Code, and Scans (the design's visits so far); when no link can be made the direct code is returned, Code ''.
     */
    public function buildCounted(int $k, int $p, array $target, int $designId): array
    {
        $r = $this->build($k, $p, $target);
        if ((int) $r['Status'] !== 0) {
            return $r;
        }
        $r['Qr']['Code'] = '';
        $r['Scans'] = null;
        if (!in_array($r['Qr']['Kind'], ImpLink::TARGETS, true)) {
            return $r;
        }
        if ($designId > 0 && Ork3::$Lib->impdesign->scopeOf($designId) !== [$k, $p]) {
            $designId = 0;
        }
        $links = Ork3::$Lib->implink;
        $links->setActor($this->actor);
        $code = $links->codeFor('design', $designId, $k, $p, [
            'Kind' => $r['Qr']['Kind'], 'EventId' => (int) ($target['event_id'] ?? 0), 'Url' => $r['Qr']['Payload'],
        ]);
        if ($code !== '') {
            $r['Qr']['Code'] = $code;
            $r['Qr']['Payload'] = ImpLink::url($code);
            $r['Qr']['Matrix'] = ['q' => self::matrix($r['Qr']['Payload'], 'Q'), 'm' => self::matrix($r['Qr']['Payload'], 'M')];
        }
        $r['Scans'] = $links->visitsFor('design', [$designId])[$designId] ?? null;
        return $r;
    }

    // -----------------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------------

    /** @return list<array{Code:string, Message:string}> */
    private static function warnings(string $kind, string $url, bool $draft): array
    {
        $orkMade = $kind === 'event' || $kind === 'scope';
        $host = self::host($url);
        $baseHost = self::host(self::publicBase());
        $codes = [];

        // ORK-made addresses come from publicBase(), which already upgrades a production host.
        if (!$orkMade && strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'http') {
            $codes[] = 'qr_http';
        }
        if (($host !== '' && $host === $baseHost && self::isTestServer()) || self::isTestHost($host)) {
            $codes[] = 'qr_test_server';
        }
        if ($host !== '' && ($host === $baseHost || in_array($host, self::PRODUCTION_HOSTS, true)) && self::needsSignIn($url)) {
            $codes[] = 'qr_login_route';
        }
        if ($kind === 'event' && $draft) {
            $codes[] = 'qr_draft_event';
        }
        // A test server already carries its own warning.
        if ($orkMade && !ImpSuite::publicBaseIsFixed() && !self::isTestServer()) {
            $codes[] = 'qr_no_public_base';
        }
        return array_map(static fn (string $c): array => ['Code' => $c, 'Message' => self::WARNINGS[$c]], $codes);
    }

    /** Lower-case host of a URL, without IPv6 brackets; '' when it has none. */
    private static function host(string $url): string
    {
        return trim(strtolower((string) parse_url(trim($url), PHP_URL_HOST)), '[]');
    }

    private static function isTestHost(string $host): bool
    {
        if ($host === '') {
            return false;
        }
        return $host === 'localhost'
            || filter_var($host, FILTER_VALIDATE_IP) !== false
            || str_ends_with($host, '.test')
            || str_ends_with($host, '.local');
    }

    /**
     * The URL's Route names a page behind a sign-in: its controller starts
     * with 'Imp' or is in LOGIN_CONTROLLERS, and its controller/action pair
     * is not in PUBLIC_ROUTES. Compared without regard to case.
     */
    private static function needsSignIn(string $url): bool
    {
        $query = (string) parse_url($url, PHP_URL_QUERY);
        if ($query === '') {
            return false;
        }
        parse_str($query, $params);
        $route = '';
        foreach ($params as $key => $value) {
            if (strcasecmp((string) $key, 'Route') === 0 && is_string($value)) {
                $route = trim($value, " /");
                break;
            }
        }
        if ($route === '') {
            return false;
        }
        $segments = explode('/', $route);
        $controller = strtolower($segments[0]);
        $action = strtolower($segments[1] ?? '');
        $gated = str_starts_with($controller, 'imp')
            || in_array($controller, array_map('strtolower', self::LOGIN_CONTROLLERS), true);
        if (!$gated) {
            return false;
        }
        return !in_array($controller . '/' . $action, array_map('strtolower', self::PUBLIC_ROUTES), true);
    }
}

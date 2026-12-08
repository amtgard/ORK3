<?php

require_once __DIR__ . '/imp_db.php';
require_once __DIR__ . '/imp_suite_hub.php';
require_once __DIR__ . '/imp_suite_hooks.php';

/**
 * The IMP suite shell: the module registry, the two-level nav, "Working for"
 * scope-switch targets, help topics and public URLs (this file), plus the hub
 * aggregate (imp_suite_hub.php) and the cross-module hooks
 * (imp_suite_hooks.php). Ork3::$Lib->impsuite.
 *
 * A provider module declares itself with SUITE_MODULE / SUITE_PAGES constants
 * on its lib class; until it does, it is invisible everywhere. Routes are
 * returned without UIR (e.g. 'Imp/studio/p12&plan=5').
 */
class ImpSuite
{
    use ImpDb;
    use ImpSuiteHub;
    use ImpSuiteHooks;

    public const WEEK_DAYS = 7;            // today + 6
    public const GAP_DAYS = 30;            // events with nothing planned: horizon
    public const REPORT_NEWS_DAYS = 30;    // My-report outcomes age out
    public const TEAM_REVIEW_DAYS = 180;   // "every six months"
    public const CHECKLIST_PHOTOS = 10;    // "first 10 photos"
    public const SWITCHER_COUNT_CAP = 6;   // other manager scopes counted per page
    public const USER_MARKS = ['reports_seen'];
    public const SCOPE_MARKS = ['checklist_dismissed', 'team_reviewed'];

    /** Takedown reason labels; the same words as imp-library.js. */
    public const REASON_LABELS = [
        'no_consent'    => "A person in it didn't agree to its use",
        'photographer'  => "The photographer didn't give permission",
        'minor'         => 'Someone in it is under 18',
        'inappropriate' => "It's inappropriate",
        'other'         => 'Something else',
    ];

    /** Hosts whose http:// fallback base is upgraded to https://. */
    public const PRODUCTION_HOSTS = ['ork.amtgard.com'];

    /**
     * Display order. provider '' = built in. pages: key => [label, icon, route,
     * manager, admin, scoped, query, nav].
     */
    public const MODULES = [
        'home'    => ['label' => 'Home', 'title' => 'Marketing home', 'icon' => 'fa-house',
            'provider' => '', 'help' => 'imp', 'photos' => false, 'manager' => false,
            'pages' => ['home' => ['label' => 'Home', 'icon' => 'fa-house', 'route' => 'Imp/home']]],
        'planner' => ['label' => 'Planner', 'title' => 'Planner', 'icon' => 'fa-calendar-days',
            'provider' => 'ImpPlan', 'help' => 'planner', 'photos' => false, 'manager' => false, 'pages' => []],
        'library' => ['label' => 'Photo Library', 'title' => 'Photo Library', 'icon' => 'fa-images',
            'provider' => '', 'help' => 'imp', 'photos' => true, 'manager' => false,
            'pages' => [
                'browse'  => ['label' => 'Browse', 'icon' => 'fa-images', 'route' => 'Imp/index'],
                'upload'  => ['label' => 'Upload', 'icon' => 'fa-upload', 'route' => 'Imp/upload'],
                'reports' => ['label' => 'My reports', 'icon' => 'fa-flag', 'route' => 'Imp/index', 'query' => ['reports' => 1]],
            ]],
        'image'   => ['label' => 'Image Studio', 'title' => 'Image Studio', 'icon' => 'fa-wand-magic-sparkles',
            'provider' => '', 'help' => 'image', 'photos' => true, 'manager' => false,
            'pages' => ['studio' => ['label' => 'Image Studio', 'icon' => 'fa-wand-magic-sparkles', 'route' => 'Imp/studio']]],
        'print'   => ['label' => 'Print Studio', 'title' => 'Print Studio', 'icon' => 'fa-print',
            'provider' => 'ImpPrint', 'help' => 'print', 'photos' => true, 'manager' => false, 'pages' => []],
        'press'   => ['label' => 'Press Kit', 'title' => 'Press Kit & Downloads', 'icon' => 'fa-newspaper',
            'provider' => 'ImpPress', 'help' => 'press', 'photos' => true, 'manager' => false, 'pages' => []],
        'brand'   => ['label' => 'Brand', 'title' => 'Brand Guidelines', 'icon' => 'fa-palette',
            'provider' => 'ImpBrand', 'help' => 'brand', 'photos' => false, 'manager' => false, 'pages' => []],
        'team'    => ['label' => 'Team & approvals', 'title' => 'Team & approvals', 'icon' => 'fa-user-shield',
            'provider' => '', 'help' => 'imp', 'photos' => false, 'manager' => true,
            'pages' => [
                'approvals' => ['label' => 'Approvals', 'icon' => 'fa-inbox', 'route' => 'Imp/queues', 'manager' => true],
                'team'      => ['label' => 'Team', 'icon' => 'fa-user-shield', 'route' => 'Imp/access', 'manager' => true],
                'tags'      => ['label' => 'Tags', 'icon' => 'fa-tags', 'route' => 'Imp/tags', 'admin' => true, 'scoped' => false],
            ]],
    ];

    /** Help topic => file under docs/. The help whitelist. */
    public const HELP_FILES = [
        'imp' => 'imp-guide.md', 'image' => 'imp-image-studio-guide.md', 'planner' => 'imp-planner-guide.md',
        'print' => 'imp-print-guide.md', 'press' => 'imp-press-guide.md', 'brand' => 'imp-brand-guide.md',
    ];

    private const PAGE_DEFAULTS = ['manager' => false, 'admin' => false, 'scoped' => true, 'query' => [], 'nav' => true];

    /** Test seam: module key => provider object (shipped) or null (forced not shipped). */
    private static ?array $providers = null;

    public function __construct()
    {
        global $DB;
        $this->db = $DB;
    }

    // -----------------------------------------------------------------------
    // Registry (static, no DB)
    // -----------------------------------------------------------------------

    /**
     * Tests only: key => object counts as shipped (pages from its SUITE_PAGES
     * when defined); key => null forces "not shipped"; null restores class
     * lookup. Every test that sets it resets it to null in tearDown.
     */
    public static function setProviders(?array $map): void
    {
        self::$providers = $map;
    }

    public static function shipped(string $key): bool
    {
        $row = self::MODULES[$key] ?? null;
        if ($row === null) {
            return false;
        }
        if ($row['provider'] === '') {
            return true;
        }
        if (self::$providers !== null && array_key_exists($key, self::$providers)) {
            return is_object(self::$providers[$key]);
        }
        $class = $row['provider'];
        return class_exists($class, false)
            && defined($class . '::SUITE_MODULE')
            && constant($class . '::SUITE_MODULE') === $key;
    }

    /** @return list<string> shipped module keys in display order */
    public static function shippedKeys(): array
    {
        return array_values(array_filter(array_keys(self::MODULES), [self::class, 'shipped']));
    }

    /** The registry row with pages resolved and normalized, plus 'key'; null when unknown or not shipped. */
    public static function module(string $key): ?array
    {
        if (!self::shipped($key)) {
            return null;
        }
        $row = self::MODULES[$key];
        $pages = $row['provider'] === '' ? $row['pages'] : self::providerPages($key, $row);
        $row['pages'] = [];
        foreach ($pages as $pk => $page) {
            $row['pages'][(string) $pk] = $page + self::PAGE_DEFAULTS;
        }
        return $row + ['key' => $key];
    }

    /**
     * '<page route>/<token>' plus the page's own query and $query as
     * '&name=value'; null, '' and 0 values are skipped. A 'scoped' => false
     * page gets no token. $page '' = the module's first page. '' when the
     * module is not shipped or the page is unknown. Hidden pages are routable.
     */
    public static function route(string $key, string $token, array $query = [], string $page = ''): string
    {
        $m = self::module($key);
        if ($m === null || $m['pages'] === []) {
            return '';
        }
        $row = $page === '' ? reset($m['pages']) : ($m['pages'][$page] ?? null);
        if ($row === null) {
            return '';
        }
        return self::pageRoute($row, $token, $query);
    }

    /** ['key', 'file', 'title', 'release'] for a whitelisted topic whose file is readable; null otherwise. */
    public static function helpDoc(string $key): ?array
    {
        $file = self::HELP_FILES[$key] ?? null;
        if ($file === null || !defined('DIR_BASENAME') || !is_readable(DIR_BASENAME . 'docs/' . $file)) {
            return null;
        }
        if ($key === 'imp') {
            return ['key' => 'imp', 'file' => $file, 'title' => 'How Marketing works', 'release' => true];
        }
        $label = $key;
        $photos = false;
        foreach (self::MODULES as $row) {
            if ($row['help'] === $key) {
                $label = $row['label'];
                $photos = (bool) $row['photos'];
                break;
            }
        }
        return ['key' => $key, 'file' => $file, 'title' => 'How ' . $label . ' works', 'release' => $photos];
    }

    /** The module's help topic when its guide exists, else 'imp'. */
    public static function helpKeyFor(string $moduleKey): string
    {
        $help = self::MODULES[$moduleKey]['help'] ?? 'imp';
        return self::helpDoc($help) !== null ? $help : 'imp';
    }

    /** 'Thu 10 Dec'; '' for anything that is not a real Y-m-d date. */
    public static function dayLabel(string $ymd): string
    {
        $d = DateTime::createFromFormat('!Y-m-d', $ymd);
        if ($d === false || $d->format('Y-m-d') !== $ymd) {
            return '';
        }
        return $d->format('D j M');
    }

    /** 'just now' under an hour, 'N hours' under a day, else 'N days'; '' for an unreadable time. */
    public static function waited(string $since, string $now): string
    {
        $a = strtotime($since);
        $b = strtotime($now);
        if ($a === false || $b === false) {
            return '';
        }
        $secs = $b - $a;
        if ($secs < 3600) {
            return 'just now';
        }
        if ($secs < 86400) {
            $n = intdiv($secs, 3600);
            return $n . ($n === 1 ? ' hour' : ' hours');
        }
        $n = intdiv($secs, 86400);
        return $n . ($n === 1 ? ' day' : ' days');
    }

    // -----------------------------------------------------------------------
    // Nav and scope switching (pure)
    // -----------------------------------------------------------------------

    /**
     * $scope = ['token', 'enabled', ...]; $shipped = shippedKeys();
     * $counts = ['planner' => 2, 'team' => 3] (absent = 0). No row ever points
     * where the viewer would be refused.
     *
     * @return array{Nav: list<array>, Subnav: list<array>}
     */
    public static function buildNav(
        array $scope,
        string $role,
        bool $isAdmin,
        array $shipped,
        array $counts,
        string $moduleKey,
        string $pageKey
    ): array {
        $token = (string) ($scope['token'] ?? '');
        $enabled = !empty($scope['enabled']);
        if (!isset(self::MODULES[$moduleKey])) {
            $moduleKey = 'home';
        }
        $nav = [];
        $subnav = [];
        foreach (array_keys(self::MODULES) as $key) {
            if (!in_array($key, $shipped, true)) {
                continue;
            }
            $pages = self::openPages($key, $role, $isAdmin, $enabled);
            if ($pages === []) {
                continue;
            }
            $nav[] = [
                'key' => $key,
                'label' => self::MODULES[$key]['label'],
                'icon' => self::MODULES[$key]['icon'],
                'route' => self::pageRoute(reset($pages), $token),
                'current' => $key === $moduleKey,
                'count' => (int) ($counts[$key] ?? 0),
            ];
            // The sub-nav is drawn for any module with more than one registry page.
            if ($key === $moduleKey && count(self::module($key)['pages']) > 1) {
                foreach ($pages as $pk => $page) {
                    $subnav[] = [
                        'key' => $pk,
                        'label' => $page['label'],
                        'icon' => $page['icon'],
                        'route' => self::pageRoute($page, $token),
                        'current' => $pk === $pageKey,
                        'count' => ($key === 'team' && $pk === 'approvals') ? (int) ($counts['team'] ?? 0) : 0,
                    ];
                }
            }
        }
        return ['Nav' => $nav, 'Subnav' => $subnav];
    }

    /**
     * Where "Working for" sends the viewer for $target (a myScopes() row:
     * ['token', 'role', 'enabled', ...]). Request parameters never survive;
     * only the page's own query does.
     */
    public static function switchRoute(string $moduleKey, string $pageKey, array $target): string
    {
        $token = (string) ($target['token'] ?? '');
        if (empty($target['enabled'])) {
            return 'Imp/access/' . $token;
        }
        $home = 'Imp/home/' . $token;
        $m = self::module($moduleKey);
        if ($m === null || $m['pages'] === []) {
            return $home;
        }
        $page = $pageKey === '' ? null : ($m['pages'][$pageKey] ?? null);
        $isManager = ($target['role'] ?? '') === 'manager';
        if (!$isManager && (!empty($m['manager']) || ($page !== null && ($page['manager'] || $page['admin'])))) {
            return $home;
        }
        if ($page !== null && !$page['scoped']) {
            return $home;
        }
        if ($page === null || !$page['nav']) {
            // An item page or a hidden page: the module's first page the target may open.
            foreach ($m['pages'] as $row) {
                if ($row['nav'] && $row['scoped'] && !$row['admin'] && (!$row['manager'] || $isManager)) {
                    return self::pageRoute($row, $token);
                }
            }
            return $home;
        }
        return self::pageRoute($page, $token);
    }

    /** First enabled scope's hub; else the first scope's access page; else null. */
    public static function landingRoute(array $myScopes): ?string
    {
        foreach ($myScopes as $s) {
            if (!empty($s['enabled'])) {
                return 'Imp/home/' . $s['token'];
            }
        }
        $first = reset($myScopes);
        return $first === false ? null : 'Imp/access/' . $first['token'];
    }

    // -----------------------------------------------------------------------
    // Public URLs
    // -----------------------------------------------------------------------

    /**
     * $configured when not empty; else $fallback with http:// upgraded to
     * https:// for a production host. Either way with a trailing '/'.
     */
    public static function publicBaseFrom(string $configured, string $fallback): string
    {
        $configured = trim($configured);
        if ($configured !== '') {
            $base = $configured;
        } else {
            $base = trim($fallback);
            $host = strtolower((string) parse_url($base, PHP_URL_HOST));
            if (stripos($base, 'http://') === 0 && in_array($host, self::PRODUCTION_HOSTS, true)) {
                $base = 'https://' . substr($base, 7);
            }
        }
        return substr($base, -1) === '/' ? $base : $base . '/';
    }

    /** The base of every printed, encoded, shared or stored URL. */
    public static function publicBase(): string
    {
        return self::publicBaseFrom(
            defined('IMP_PUBLIC_URL') ? (string) IMP_PUBLIC_URL : '',
            defined('HTTP_UI_REMOTE') ? (string) HTTP_UI_REMOTE : ''
        );
    }

    /** true when production pinned the public base (IMP_PUBLIC_URL); the fallback follows the Host header. */
    public static function publicBaseIsFixed(): bool
    {
        return defined('IMP_PUBLIC_URL') && trim((string) IMP_PUBLIC_URL) !== '';
    }

    public static function publicUrl(string $route): string
    {
        return self::publicBase() . 'index.php?Route=' . $route;
    }

    // -----------------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------------

    /** A provider module's raw pages: SUITE_PAGES, else one 'main' page at Imp/<key>. */
    private static function providerPages(string $key, array $row): array
    {
        $pages = null;
        if (self::$providers !== null && array_key_exists($key, self::$providers)) {
            $obj = self::$providers[$key];
            $rc = new ReflectionClass($obj);
            if ($rc->hasConstant('SUITE_PAGES')) {
                $pages = $rc->getConstant('SUITE_PAGES');
            }
        } elseif (defined($row['provider'] . '::SUITE_PAGES')) {
            $pages = constant($row['provider'] . '::SUITE_PAGES');
        }
        if (!is_array($pages) || $pages === []) {
            $pages = ['main' => ['label' => $row['label'], 'icon' => $row['icon'], 'route' => 'Imp/' . $key]];
        }
        return $pages;
    }

    /** The module's pages this viewer may see in the nav, in order (normalized rows). */
    private static function openPages(string $key, string $role, bool $isAdmin, bool $enabled): array
    {
        if (!$enabled && $key !== 'team') {
            return [];
        }
        $m = self::module($key);
        if ($m === null) {
            return [];
        }
        $isManager = $role === 'manager';
        if (!empty($m['manager']) && !$isManager) {
            return [];
        }
        $out = [];
        foreach ($m['pages'] as $pk => $page) {
            if (!$page['nav'] || ($page['manager'] && !$isManager) || ($page['admin'] && !$isAdmin)) {
                continue;
            }
            if (!$enabled && $pk !== 'team' && $pk !== 'tags') {
                continue;
            }
            $out[$pk] = $page;
        }
        return $out;
    }

    /** One normalized page row in $token, with its own query and $query. */
    private static function pageRoute(array $page, string $token, array $query = []): string
    {
        $route = (string) $page['route'];
        if (($page['scoped'] ?? true) && $token !== '') {
            $route .= '/' . $token;
        }
        foreach (array_merge((array) ($page['query'] ?? []), $query) as $name => $value) {
            if ($value === null || $value === '' || $value === 0 || $value === '0' || $value === false || is_array($value)) {
                continue;
            }
            $route .= '&' . rawurlencode((string) $name) . '=' . rawurlencode((string) $value);
        }
        return $route;
    }

    /** The provider object for a shipped provider module (the seam's, else the shared lib singleton). */
    private function provider(string $key): ?object
    {
        if (!self::shipped($key)) {
            return null;
        }
        $class = self::MODULES[$key]['provider'];
        if ($class === '') {
            return null;
        }
        if (self::$providers !== null && array_key_exists($key, self::$providers)) {
            return self::$providers[$key];
        }
        $name = strtolower($class);
        $lib = Ork3::$Lib ?? null;
        $obj = ($lib !== null && isset($lib->$name)) ? $lib->$name : null;
        return is_object($obj) ? $obj : null;
    }

    /**
     * Ask a shipped provider an optional question. $default unless the module
     * is shipped and its provider has $method. The provider acts as this
     * actor for the call and gets its previous actor back afterwards. Any
     * Throwable is logged and answered with $default.
     */
    private function ask(string $key, string $method, array $args, $default)
    {
        $obj = $this->provider($key);
        if ($obj === null || !method_exists($obj, $method)) {
            return $default;
        }
        $restore = method_exists($obj, 'actor') && method_exists($obj, 'setActor');
        $prev = $restore ? (int) $obj->actor() : 0;
        try {
            if (method_exists($obj, 'setActor')) {
                $obj->setActor($this->actor);
            }
            return $obj->$method(...$args);
        } catch (Throwable $e) {
            error_log('ImpSuite: ' . self::MODULES[$key]['provider'] . '::' . $method . ' failed: ' . $e->getMessage());
            return $default;
        } finally {
            if ($restore) {
                $obj->setActor($prev);
            }
        }
    }
}

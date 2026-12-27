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
        'library' => ['label' => 'Photos', 'title' => 'Photos', 'icon' => 'fa-images',
            'provider' => '', 'help' => 'imp', 'photos' => true, 'manager' => false,
            'pages' => [
                'browse'  => ['label' => 'Browse', 'icon' => 'fa-images', 'route' => 'Imp/index'],
                'upload'  => ['label' => 'Upload', 'icon' => 'fa-upload', 'route' => 'Imp/upload'],
                'reports' => ['label' => 'Photos I reported', 'icon' => 'fa-flag', 'route' => 'Imp/index', 'query' => ['reports' => 1], 'nav' => false],
            ]],
        'image'   => ['label' => 'Posts', 'title' => 'Posts', 'icon' => 'fa-wand-magic-sparkles',
            'provider' => '', 'help' => 'image', 'photos' => true, 'manager' => false,
            'pages' => ['studio' => ['label' => 'Posts', 'icon' => 'fa-wand-magic-sparkles', 'route' => 'Imp/studio']]],
        'print'   => ['label' => 'Flyers', 'title' => 'Flyers', 'icon' => 'fa-print',
            'provider' => 'ImpPrint', 'help' => 'print', 'photos' => true, 'manager' => false, 'pages' => []],
        'press'   => ['label' => 'Press', 'title' => 'Press', 'icon' => 'fa-newspaper',
            'provider' => 'ImpPress', 'help' => 'press', 'photos' => true, 'manager' => false, 'pages' => []],
        'brand'   => ['label' => 'Brand', 'title' => 'Brand', 'icon' => 'fa-palette',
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
        return ['key' => $key, 'file' => $file, 'title' => 'Help with ' . $label, 'release' => $photos];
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

    /**
     * Where Zapier, Make and the sites behind them fetch a sent post's image.
     * On a site served from the root it is the clean /imp-post/{token}.jpg
     * (nginx.ork3.config), so the CDN can let automated fetchers through by
     * path, as it does for /ics/. Anywhere else, the plain route.
     */
    public static function postImageUrl(string $token): string
    {
        return preg_match('#^(https?://[^/]+)/orkui/$#Di', self::publicBase(), $m) === 1
            ? $m[1] . '/imp-post/' . $token . '.jpg'
            : self::publicUrl('ImpPlan/sendimage/' . $token . '.jpg');
    }

    // -----------------------------------------------------------------------
    // The header, in one call
    // -----------------------------------------------------------------------

    /**
     * Everything the shell header needs. $scope is the gate's resolved scope
     * (kingdom_id, park_id, name, token, enabled); $role the actor's role
     * there. An unknown $moduleKey is treated as 'home'; an empty $pageKey as
     * the module's first page.
     */
    public function page(array $scope, string $role, bool $isAdmin, string $moduleKey, string $pageKey): array
    {
        if (!isset(self::MODULES[$moduleKey]) || !self::shipped($moduleKey)) {
            $moduleKey = 'home';
        }
        $k = (int) ($scope['kingdom_id'] ?? 0);
        $p = (int) ($scope['park_id'] ?? 0);
        $token = (string) ($scope['token'] ?? ImpAccess::scopeToken($k, $p));
        $scope['token'] = $token;
        $enabled = !empty($scope['enabled']);
        $isManager = $role === 'manager';
        $row = self::MODULES[$moduleKey];
        $module = self::module($moduleKey);
        if ($pageKey === '' && $module !== null && $module['pages'] !== []) {
            $pageKey = (string) array_key_first($module['pages']);
        }

        $pending = $isManager ? $this->pendingCounts($k, $p) : null;
        $counts = [];
        if ($pending !== null) {
            $counts['team'] = $pending['Total'];
        }
        if ($enabled) {
            $counts['planner'] = (int) $this->ask('planner', 'suiteNavCount', [$k, $p], 0);
        }
        $nav = self::buildNav($scope, $role, $isAdmin, self::shippedKeys(), $counts, $moduleKey, $pageKey);

        $help = self::helpKeyFor($moduleKey);
        $doc = self::helpDoc($help);

        return [
            'Module' => ['key' => $moduleKey, 'label' => $row['label'], 'title' => $row['title'], 'icon' => $row['icon']],
            'Page' => $pageKey,
            'PageTitle' => $row['title'] . ' · Marketing',
            'Nav' => $nav['Nav'],
            'Subnav' => $nav['Subnav'],
            'Scopes' => $this->switcher($scope, $role, $pending, $moduleKey, $pageKey),
            'Pending' => $pending,
            'HelpDoc' => $help,
            'HelpTitle' => $doc !== null ? $doc['title'] : 'How Marketing works',
            'HelpRelease' => $doc !== null ? (bool) $doc['release'] : true,
            'ShowRule' => (bool) $row['photos'],
            'Urls' => array_column($nav['Nav'], 'route', 'key'),
        ];
    }

    /**
     * The "Working for" rows: the actor's scopes plus the scope in view (an
     * admin reaching it by URL), each with its switch route and waiting count
     * (-1 = not counted: a member scope, a disabled one, or past the cap).
     */
    private function switcher(array $scope, string $role, ?array $pending, string $moduleKey, string $pageKey): array
    {
        $token = (string) $scope['token'];
        $list = Ork3::$Lib->impaccess->myScopes($this->actor);
        $seen = false;
        foreach ($list as $s) {
            if ((string) $s['token'] === $token) {
                $seen = true;
                break;
            }
        }
        if (!$seen) {
            $list[] = [
                'kingdom_id' => (int) ($scope['kingdom_id'] ?? 0),
                'park_id' => (int) ($scope['park_id'] ?? 0),
                'name' => (string) ($scope['name'] ?? ''),
                'token' => $token,
                'role' => $role,
                'enabled' => !empty($scope['enabled']),
            ];
        }
        $counted = 0;
        $out = [];
        foreach ($list as $s) {
            $current = (string) $s['token'] === $token;
            if ($current) {
                $s['role'] = $role;
            }
            $manager = (string) $s['role'] === 'manager';
            $on = !empty($s['enabled']);
            $waiting = -1;
            if ($current) {
                $waiting = ($pending !== null && $on) ? (int) $pending['Total'] : -1;
            } elseif ($manager && $on && $counted < self::SWITCHER_COUNT_CAP) {
                $counted++;
                $waiting = (int) $this->pendingCounts((int) $s['kingdom_id'], (int) $s['park_id'])['Total'];
            }
            $out[] = [
                'token' => (string) $s['token'],
                'name' => (string) $s['name'],
                'role' => (string) $s['role'],
                'enabled' => $on,
                'current' => $current,
                'waiting' => $waiting,
                'route' => self::switchRoute($moduleKey, $pageKey, $s),
            ];
        }
        return $out;
    }

    // -----------------------------------------------------------------------
    // Pending work: the one count behind every badge, and Needs you
    // -----------------------------------------------------------------------

    /**
     * ['Shares', 'Takedowns', 'Donations', 'Modules' => [key => n (non-zero only)], 'Total'].
     * All zeros unless the actor manages [k, p].
     */
    public function pendingCounts(int $k, int $p): array
    {
        $zero = ['Shares' => 0, 'Takedowns' => 0, 'Donations' => 0, 'Modules' => [], 'Total' => 0];
        if ($k < 0 || $p < 0 || !$this->access()->isManager($this->actor, $k, $p)) {
            return $zero;
        }
        $shares = 0;
        if ($p === 0) {
            $share = Ork3::$Lib->impshare;
            $share->setActor($this->actor);
            $shares = (int) $share->pendingCount($k);
        }
        $takedown = Ork3::$Lib->imptakedown;
        $takedown->setActor($this->actor);
        $takedowns = (int) $takedown->openCount($k, $p);
        $donation = Ork3::$Lib->impdonation;
        $donation->setActor($this->actor);
        $donations = (int) $donation->pendingCount($k, $p);
        $modules = [];
        foreach ($this->providerKeys() as $key) {
            $n = $this->ask($key, 'suitePendingCount', [$k, $p], 0);
            $n = is_numeric($n) ? (int) $n : 0;
            if ($n > 0) {
                $modules[$key] = $n;
            }
        }
        return [
            'Shares' => $shares,
            'Takedowns' => $takedowns,
            'Donations' => $donations,
            'Modules' => $modules,
            'Total' => $shares + $takedowns + $donations + array_sum($modules),
        ];
    }

    /**
     * What waits on the managers of [k, p]: takedown reports, share requests,
     * donated photos (one item per donor) and provider items, urgent first,
     * then oldest. Status 3 unless the actor manages [k, p]. Total is
     * pendingCounts()['Total']; an item standing for several has their number
     * in Count.
     */
    public function needsYou(int $k, int $p, int $limit = 20): array
    {
        if ($k < 0 || $p < 0 || !$this->access()->isManager($this->actor, $k, $p)) {
            return $this->denied();
        }
        $limit = max(1, $limit);
        $token = ImpAccess::scopeToken($k, $p);
        $items = [];

        $takedown = Ork3::$Lib->imptakedown;
        $takedown->setActor($this->actor);
        $q = $takedown->queue($k, $p);
        foreach ((int) ($q['Status'] ?? 1) === 0 ? $q['Takedowns'] : [] as $t) {
            $urgent = in_array((string) $t['Reason'], ImpTakedown::HIDE_REASONS, true) && (string) $t['PhotoStatus'] === 'hidden';
            $items[] = [
                'Kind' => 'takedown',
                'Id' => (int) $t['TakedownId'],
                'What' => 'Reported photo: “' . $t['Title'] . '”',
                'Why' => self::REASON_LABELS[(string) $t['Reason']] ?? '',
                'Who' => !empty($t['FiledByHidden']) ? '' : (string) $t['FiledBy'],
                'Since' => (string) $t['FiledAt'],
                'Urgent' => $urgent,
                'UrgentLabel' => $urgent ? 'Hidden from everyone until you decide' : '',
                'Route' => self::route('team', $token, ['report' => (int) $t['TakedownId']], 'approvals'),
            ];
        }

        if ($p === 0) {
            $share = Ork3::$Lib->impshare;
            $share->setActor($this->actor);
            $q = $share->queue($k);
            foreach ((int) ($q['Status'] ?? 1) === 0 ? $q['Shares'] : [] as $s) {
                $items[] = [
                    'Kind' => 'share',
                    'Id' => (int) $s['ShareId'],
                    'What' => 'Share request: “' . $s['Title'] . '” from ' . $s['From'],
                    'Why' => '',
                    'Who' => (string) $s['RequestedBy'],
                    'Since' => (string) $s['RequestedAt'],
                    'Urgent' => false,
                    'UrgentLabel' => '',
                    'Route' => self::route('team', $token, ['share' => (int) $s['ShareId']], 'approvals'),
                ];
            }
        }

        $donation = Ork3::$Lib->impdonation;
        $donation->setActor($this->actor);
        $q = $donation->queue($k, $p);
        $donors = [];
        foreach ((int) ($q['Status'] ?? 1) === 0 ? $q['Donations'] : [] as $d) {
            $donors[$d['DonorId']][] = $d;
        }
        foreach ($donors as $rows) {
            $n = count($rows);
            $items[] = [
                'Kind' => 'donation',
                'Id' => $rows[0]['PhotoId'],
                'Count' => $n,
                'What' => $n === 1 ? 'Donated photo: “' . $rows[0]['Title'] . '”' : $n . ' donated photos',
                'Why' => '',
                'Who' => $rows[0]['Donor'],
                'Since' => $rows[0]['DonatedAt'],
                'Urgent' => false,
                'UrgentLabel' => '',
                'Route' => self::route('team', $token, ['donation' => $rows[0]['PhotoId']], 'approvals'),
            ];
        }

        foreach ($this->providerKeys() as $key) {
            $rows = $this->ask($key, 'suitePendingItems', [$k, $p, $limit], []);
            if (!is_array($rows)) {
                continue;
            }
            foreach ($rows as $r) {
                if (is_array($r)) {
                    $items[] = self::providerItem($key, $r);
                }
            }
        }

        $now = $this->dbNow();
        foreach ($items as &$it) {
            $it['Waited'] = self::waited($it['Since'], $now);
        }
        unset($it);
        usort($items, static fn (array $a, array $b): int => [!$a['Urgent'], $a['Since']] <=> [!$b['Urgent'], $b['Since']]);
        $items = array_slice($items, 0, $limit);

        $counts = $this->pendingCounts($k, $p);
        return $this->ok([
            'Items' => $items,
            'Total' => $counts['Total'],
            'More' => max(0, $counts['Total'] - array_sum(array_map(static fn (array $i): int => (int) ($i['Count'] ?? 1), $items))),
            'Counts' => $counts,
        ]);
    }

    /** A provider's Needs-you row, shape-checked: missing keys default, Kind is the module key. */
    private static function providerItem(string $key, array $r): array
    {
        $str = static fn ($v): string => is_scalar($v) ? (string) $v : '';
        return [
            'Kind' => $key,
            'Id' => is_numeric($r['Id'] ?? null) ? (int) $r['Id'] : 0,
            'What' => $str($r['What'] ?? ''),
            'Why' => $str($r['Why'] ?? ''),
            'Who' => $str($r['Who'] ?? ''),
            'Since' => $str($r['Since'] ?? ''),
            'Urgent' => !empty($r['Urgent']),
            'UrgentLabel' => $str($r['UrgentLabel'] ?? ''),
            'Route' => $str($r['Route'] ?? ''),
        ];
    }

    // -----------------------------------------------------------------------
    // Marks
    // -----------------------------------------------------------------------

    /** The actor's own mark (USER_MARKS). Status 1 for an unknown mark or no actor. */
    public function setUserMark(string $mark): array
    {
        if (!in_array($mark, self::USER_MARKS, true)) {
            return $this->fail('Unknown mark.');
        }
        if ($this->actor <= 0) {
            return $this->fail('Sign in first.');
        }
        $ok = $this->exec(
            'INSERT INTO ' . DB_PREFIX . 'imp_user_mark (mundane_id, mark, marked_at)
             VALUES (:uid, :mark, NOW())
             ON DUPLICATE KEY UPDATE marked_at = NOW()',
            ['uid' => $this->actor, 'mark' => $mark]
        );
        return $ok ? $this->ok() : $this->fail('Could not save that.');
    }

    /**
     * The actor's mark on [k, p] (SCOPE_MARKS). Needs a role there while the
     * scope is on; 'team_reviewed' needs an officer. Status 1 for an unknown mark.
     */
    public function setScopeMark(int $k, int $p, string $mark, string $detail = ''): array
    {
        if (!in_array($mark, self::SCOPE_MARKS, true)) {
            return $this->fail('Unknown mark.');
        }
        $need = $mark === 'team_reviewed' ? ImpAccess::NEED_MANAGE : ImpAccess::NEED_VIEW;
        $gate = $this->access()->checkScopeAt($this->actor, $k, $p, $need);
        if ((int) $gate['Status'] !== 0) {
            return ['Status' => (int) $gate['Status'], 'Error' => (string) $gate['Error']];
        }
        if ($mark === 'team_reviewed' && !$this->access()->isOfficer($this->actor, $k, $p)) {
            return $this->denied('Only an officer can review the team.');
        }
        $ok = $this->exec(
            'INSERT INTO ' . DB_PREFIX . 'imp_scope_mark (kingdom_id, park_id, mundane_id, mark, detail, marked_at)
             VALUES (:k, :p, :uid, :mark, :detail, NOW())
             ON DUPLICATE KEY UPDATE marked_at = NOW(), detail = :detail',
            ['k' => $k, 'p' => $p, 'uid' => $this->actor, 'mark' => $mark, 'detail' => mb_substr($detail, 0, 64)]
        );
        return $ok ? $this->ok() : $this->fail('Could not save that.');
    }

    /** 'checklist' closes the first-run checklist for [k, p]; 'reports' acknowledges My-report outcomes. */
    public function dismiss(int $k, int $p, string $what): array
    {
        return match ($what) {
            'checklist' => $this->setScopeMark($k, $p, 'checklist_dismissed'),
            'reports' => $this->setUserMark('reports_seen'),
            default => $this->fail('Unknown item.'),
        };
    }

    /** When the actor set $mark ('Y-m-d H:i:s'); '' when unset. */
    public function userMarkAt(string $mark): string
    {
        if ($this->actor <= 0 || !in_array($mark, self::USER_MARKS, true)) {
            return '';
        }
        $r = $this->row(
            'SELECT marked_at FROM ' . DB_PREFIX . 'imp_user_mark WHERE mundane_id = :uid AND mark = :mark',
            ['uid' => $this->actor, 'mark' => $mark]
        );
        return $r === null ? '' : (string) $r['marked_at'];
    }

    /** Did the actor set $mark on [k, p]? */
    public function hasScopeMark(int $k, int $p, string $mark): bool
    {
        if ($this->actor <= 0 || !in_array($mark, self::SCOPE_MARKS, true)) {
            return false;
        }
        return $this->row(
            'SELECT 1 AS hit FROM ' . DB_PREFIX . 'imp_scope_mark
              WHERE kingdom_id = :k AND park_id = :p AND mundane_id = :uid AND mark = :mark',
            ['k' => $k, 'p' => $p, 'uid' => $this->actor, 'mark' => $mark]
        ) !== null;
    }

    // -----------------------------------------------------------------------
    // Team review
    // -----------------------------------------------------------------------

    /**
     * Is the scope's member list due a look? 'officers_changed' when someone
     * was granted by a person who no longer manages the scope and the last
     * review saw a different stale set; else 'six_months' when the last review
     * (or the oldest grant, never reviewed) is older than TEAM_REVIEW_DAYS.
     * Officers only (Status 3 for anyone else): leads are on the list themselves.
     */
    public function teamReview(int $k, int $p): array
    {
        if ($k < 0 || $p < 0 || !$this->access()->isOfficer($this->actor, $k, $p)) {
            return $this->denied();
        }
        $state = $this->teamState($k, $p);
        $px = DB_PREFIX;
        $last = $this->row(
            "SELECT detail, marked_at FROM {$px}imp_scope_mark
              WHERE kingdom_id = :k AND park_id = :p AND mark = 'team_reviewed'
              ORDER BY marked_at DESC LIMIT 1",
            ['k' => $k, 'p' => $p]
        );
        $reason = '';
        if ($state['Stale'] !== [] && ($last === null || (string) $last['detail'] !== $state['Sig'])) {
            $reason = 'officers_changed';
        } elseif ($state['Members'] > 0) {
            $since = $last !== null ? (string) $last['marked_at'] : $state['Oldest'];
            $cut = $this->row('SELECT DATE_SUB(NOW(), INTERVAL ' . self::TEAM_REVIEW_DAYS . ' DAY) AS cutoff');
            if ($since !== '' && $cut !== null && $since < (string) $cut['cutoff']) {
                $reason = 'six_months';
            }
        }
        return $this->ok([
            'Due' => $reason !== '',
            'Reason' => $reason,
            'Stale' => $state['Stale'],
            'Members' => $state['Members'],
            'Route' => self::route('team', ImpAccess::scopeToken($k, $p), ['review' => 1], 'team'),
        ]);
    }

    /** The actor confirms the member list: a team_reviewed mark carrying the stale-set signature. */
    public function teamReviewed(int $k, int $p): array
    {
        if ($k < 0 || $p < 0 || !$this->access()->isOfficer($this->actor, $k, $p)) {
            return $this->denied();
        }
        $sig = $this->teamState($k, $p)['Sig'];
        $r = $this->setScopeMark($k, $p, 'team_reviewed', $sig);
        if ((int) $r['Status'] !== 0) {
            return $r;
        }
        $this->audit('teamReviewed', ['kingdom_id' => $k, 'park_id' => $p], 'imp_scope_mark', $p > 0 ? $p : $k, null, ['detail' => $sig]);
        return $this->teamReview($k, $p);
    }

    /** Stale rows, their signature, the member count and the oldest grant time for [k, p]. */
    private function teamState(int $k, int $p): array
    {
        $px = DB_PREFIX;
        $rows = $this->rows(
            "SELECT im.mundane_id, im.role, im.granted_by, im.granted_at, COALESCE(m.persona, '') AS persona,
                    COALESCE(g.persona, '') AS granted_by_persona
               FROM {$px}imp_member im
               LEFT JOIN {$px}mundane m ON m.mundane_id = im.mundane_id
               LEFT JOIN {$px}mundane g ON g.mundane_id = im.granted_by
              WHERE im.kingdom_id = :k AND im.park_id = :p
              ORDER BY im.mundane_id",
            ['k' => $k, 'p' => $p]
        );
        $access = $this->access();
        $managing = [];
        $stale = [];
        $oldest = '';
        foreach ($rows as $r) {
            $at = (string) $r['granted_at'];
            if ($oldest === '' || ($at !== '' && $at < $oldest)) {
                $oldest = $at;
            }
            $by = (int) $r['granted_by'];
            if ($by <= 0) {
                continue;
            }
            // A lead was an officer's choice; a member may also have been added by a lead.
            $lead = (string) $r['role'] === 'lead';
            $key = $by . ($lead ? ':lead' : '');
            $managing[$key] ??= $lead ? $access->isOfficer($by, $k, $p) : $access->isManager($by, $k, $p);
            if (!$managing[$key]) {
                $stale[] = [
                    'mundane_id' => (int) $r['mundane_id'],
                    'persona' => (string) $r['persona'],
                    'granted_by_persona' => (string) $r['granted_by_persona'],
                    'granted_at' => $at,
                ];
            }
        }
        $ids = array_column($stale, 'mundane_id');
        sort($ids);
        return [
            'Stale' => $stale,
            'Sig' => $ids === [] ? '' : substr(sha1(implode(',', $ids)), 0, 16),
            'Members' => count($rows),
            'Oldest' => $oldest,
        ];
    }

    // -----------------------------------------------------------------------
    // Brand
    // -----------------------------------------------------------------------

    /** The member brand for [k, p] (Brand's resolve() unwrapped); null when Brand is absent or refuses. */
    public function brand(int $k, int $p): ?array
    {
        $r = $this->ask('brand', 'resolve', [$k, $p, 'member'], null);
        if (!is_array($r) || (int) ($r['Status'] ?? 1) !== 0) {
            return null;
        }
        return is_array($r['Brand'] ?? null) ? $r['Brand'] : null;
    }

    // -----------------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------------

    /** The shared ImpAccess, acting as this actor. */
    private function access(): ImpAccess
    {
        $a = Ork3::$Lib->impaccess;
        $a->setActor($this->actor);
        return $a;
    }

    /** @return list<string> shipped provider (non-built-in) module keys, in display order */
    private function providerKeys(): array
    {
        return array_values(array_filter(self::shippedKeys(), static fn (string $k): bool => self::MODULES[$k]['provider'] !== ''));
    }

    /** The database clock, so waits compare against the same clock that stamped them. */
    private function dbNow(): string
    {
        $r = $this->row('SELECT NOW() AS now');
        return $r === null ? date('Y-m-d H:i:s') : (string) $r['now'];
    }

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
        // While Marketing is off, ORK admins keep the photos and the approvals (ImpAccess::NEED_LIBRARY).
        if (!$enabled && $key !== 'team' && !($isAdmin && $key === 'library')) {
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
            if (!$enabled && $pk !== 'team' && $pk !== 'tags' && !($isAdmin && ($pk === 'browse' || $pk === 'approvals'))) {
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
        try {
            return $this->asSuiteActor($obj, static fn () => $obj->$method(...$args));
        } catch (Throwable $e) {
            error_log('ImpSuite: ' . self::MODULES[$key]['provider'] . '::' . $method . ' failed: ' . $e->getMessage());
            return $default;
        }
    }
}

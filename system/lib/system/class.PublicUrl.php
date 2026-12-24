<?php

/**
 * PublicUrl: the short addresses the public sees, and the routes behind them.
 *
 *   www.amtgard.com/join                     Page/view/join
 *   www.amtgard.com/post/{slug}              Blog/post/{slug}
 *   crystalgroves.amtgard.com/officers       Site/page/crystalgroves/officers
 *   anglersrift.amtgard.com/                 Site/view/anglersrift     (park form 'subdomain')
 *   crystalgroves.amtgard.com/anglersrift/   Site/view/anglersrift     (park form 'path')
 *
 * A kingdom or park has ONE stub (ork_cms_site.slug); it is the /k/{stub} path,
 * and the subdomain once ORK_SITE_BASE_DOMAIN is set.
 *
 * Configuration (all optional; see config.dist.php):
 *   ORK_FRONTDOOR_HOST    host that serves the Amtgard pages
 *   ORK_SITE_BASE_DOMAIN  domain the kingdom and park subdomains hang from
 *   ORK_PARK_ADDRESS      'subdomain' (default) or 'path': which park form is official
 *
 * Short paths are UNDERSTOOD on any host. They are only HANDED OUT (links,
 * canonical tags, redirects) once the matching host is configured.
 *
 * Pure: $cfg is passed in, and the one thing that needs the database (what a
 * stub belongs to) arrives as a callable:
 *   fn(string $stub): ?array{type: 'kingdom'|'park', parent: string}
 */
class PublicUrl
{
    /** Subdomains that are never a kingdom or park. Site stubs may not use them. */
    public const RESERVED_LABELS = array(
        'www', 'ork', 'ork2', 'play', 'idp', 'auth', 'login', 'sso', 'api', 'cdn', 'assets', 'static',
        'mail', 'smtp', 'imap', 'pop', 'mx', 'email', 'webmail', 'ftp', 'sftp', 'ssh', 'vpn',
        'ns', 'ns1', 'ns2', 'mysql', 'db', 'dev', 'test', 'staging', 'beta', 'admin', 'status',
        'wiki', 'amtwiki', 'blog', 'news', 'shop', 'store', 'forum', 'forums', 'm', 'mobile', 'app',
    );

    /** DNS limit on one label. */
    public const MAX_LABEL = 63;

    /** First path segments that belong to the server or another router. */
    private const NOT_OURS = array('orkui', 'orkservice', 'assets', 'system', 'k', 'p', 'ics', 'index.php');

    public static function config(): array
    {
        $get = fn (string $name) => defined($name) ? strtolower(trim((string) constant($name))) : '';
        return array(
            'front' => $get('ORK_FRONTDOOR_HOST'),
            'base'  => trim($get('ORK_SITE_BASE_DOMAIN'), '.'),
            'park'  => $get('ORK_PARK_ADDRESS') === 'path' ? 'path' : 'subdomain',
        );
    }

    /** The stub a kingdom/park subdomain names, or null when $host is not one. */
    public static function siteLabel(string $host, array $cfg): ?string
    {
        if ($cfg['base'] === '') {
            return null;
        }
        $host = HostSplit::normalize($host);
        if ($host === HostSplit::normalize($cfg['front'])) {
            return null;
        }
        $base = HostSplit::normalize($cfg['base']);
        if (substr($host, -strlen($base) - 1) !== '.' . $base) {
            return null;
        }
        $label = substr($host, 0, -strlen($base) - 1);
        if (!preg_match('/^[a-z0-9-]+$/', $label) || in_array($label, self::RESERVED_LABELS, true)) {
            return null;
        }
        return $label;
    }

    /**
     * The route behind a short path, or null when the path is not ours.
     *
     * @param string|null $label the stub from the host (siteLabel()), or null for the front door
     */
    public static function routeFor(string $path, ?string $label, array $cfg, callable $info): ?string
    {
        $path  = trim($path, '/');
        $parts = $path === '' ? array() : explode('/', $path);
        $first = strtolower($parts[0] ?? '');

        if ($path === 'sitemap.xml') {
            return $label === null ? 'Sitemap' : 'Site/sitemap/' . $label;
        }
        if ($path === 'robots.txt') {
            return $label === null ? null : 'Site/robots/' . $label;
        }
        if (in_array($first, self::NOT_OURS, true)) {
            return null;
        }
        foreach ($parts as $part) {
            if (!preg_match('/^[A-Za-z0-9_-]+$/', $part)) {
                return null;
            }
        }

        // {kingdom}/{park}/... : the path form of a park, under its own kingdom only.
        if ($label !== null && $first !== '') {
            $park = $info($first);
            if ($park !== null && $park['type'] === 'park' && $park['parent'] === $label) {
                $label = $first;
                array_shift($parts);
                $path  = implode('/', $parts);
                $first = strtolower($parts[0] ?? '');
            }
        }

        $isBlog = $path === 'blog';
        $isRss  = $path === 'rss' || $path === 'blog/rss';
        $isPost = $first === 'post' && count($parts) === 2;

        if ($label === null) {
            if ($path === '') {
                return '';
            }
            if ($isBlog) {
                return 'Blog/index';
            }
            if ($isRss) {
                return 'Blog/rss';
            }
            return $isPost ? 'Blog/post/' . $parts[1] : 'Page/view/' . $path;
        }

        if ($path === '') {
            return 'Site/view/' . $label;
        }
        if ($isBlog) {
            return 'Site/blog/' . $label;
        }
        if ($isRss) {
            return 'Site/rss/' . $label;
        }
        return $isPost ? 'Site/post/' . $label . '/' . $parts[1] : 'Site/page/' . $label . '/' . $path;
    }

    /** A kingdom/park address, or null when subdomains are off or the stub cannot be one. */
    public static function siteUrl(string $stub, string $path, array $cfg, string $scheme, callable $info): ?string
    {
        if ($cfg['base'] === '' || $stub === '' || strlen($stub) > self::MAX_LABEL
            || in_array($stub, self::RESERVED_LABELS, true)) {
            return null;
        }
        $path = ltrim($path, '/');
        if ($cfg['park'] === 'path') {
            $site = $info($stub);
            if ($site !== null && $site['type'] === 'park' && $site['parent'] !== '') {
                return $scheme . '://' . $site['parent'] . '.' . $cfg['base'] . '/' . $stub . '/' . $path;
            }
        }
        return $scheme . '://' . $stub . '.' . $cfg['base'] . '/' . $path;
    }

    /** The short address for an internal route, or null when it has none. */
    public static function urlFor(string $route, array $cfg, string $scheme, callable $info): ?string
    {
        $parts      = explode('/', trim($route, '/'));
        $controller = strtolower($parts[0]);
        $action     = strtolower($parts[1] ?? '');
        $rest       = array_slice($parts, 2);

        if ($controller === 'site') {
            $stub = strtolower($rest[0] ?? '');
            $tail = implode('/', array_slice($rest, 1));
            $below = array(
                'view' => '', 'page' => $tail, 'blog' => 'blog', 'rss' => 'rss', 'post' => 'post/' . $tail,
            );
            return isset($below[$action]) ? self::siteUrl($stub, $below[$action], $cfg, $scheme, $info) : null;
        }

        if ($cfg['front'] === '') {
            return null;
        }
        $front = $scheme . '://' . $cfg['front'] . '/';
        $tail  = implode('/', $rest);

        if ($controller === '' || $controller === 'home') {
            return $front;
        }
        if ($controller === 'page' && $action === 'view' && $tail !== '') {
            return $tail === 'home' ? $front : $front . $tail;
        }
        if ($controller === 'blog') {
            if ($action === '' || $action === 'index') {
                return $front . 'blog';
            }
            if ($action === 'rss') {
                return $front . 'blog/rss';
            }
            return ($action === 'post' && $tail !== '') ? $front . 'post/' . $tail : null;
        }
        return null;
    }

    /**
     * A page served at a short address is not under /orkui/, so a relative
     * "index.php?Route=…" or "?Route=…" link would resolve to the wrong place.
     * Point them at the app's own path.
     */
    public static function anchorRelativeLinks(string $html, string $uir): string
    {
        $path = (string) preg_replace('#^https?://[^/]+#i', '', $uir); // /orkui/index.php?Route=
        return (string) preg_replace_callback(
            '~\b(href|action)=(["\'])(?:index\.php)?\?Route=~',
            fn ($m) => $m[1] . '=' . $m[2] . $path,
            $html
        );
    }

    /**
     * Point a page's href/content attributes at the short addresses. One pass over
     * the finished HTML, so navigation, block buttons, breadcrumbs and canonical
     * tags need not each know the rule.
     */
    public static function shortenLinks(string $html, string $uir, array $cfg, string $scheme, callable $info): string
    {
        $path    = (string) preg_replace('#^https?://[^/]+#i', '', $uir); // /orkui/index.php?Route=
        $pattern = '~\b(href|content)="(?:' . preg_quote($uir, '~') . '|' . preg_quote($path, '~') . ')'
            . '((?:Page|Blog|Site)(?:/[A-Za-z0-9_/-]*)?)((?:&amp;|&|#)[^"]*)?"~';

        return (string) preg_replace_callback($pattern, function ($m) use ($cfg, $scheme, $info) {
            $url = self::urlFor($m[2], $cfg, $scheme, $info);
            if ($url === null) {
                return $m[0];
            }
            $extra = $m[3] ?? '';
            if ($extra !== '' && $extra[0] === '&') {
                $extra = '?' . preg_replace('/^&(amp;)?/', '', $extra);
            }
            return $m[1] . '="' . $url . $extra . '"';
        }, $html);
    }
}

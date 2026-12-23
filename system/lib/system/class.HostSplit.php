<?php

/**
 * HostSplit: one application, two public hostnames.
 *
 *   front-door host (www.amtgard.com)  the landing page, CMS pages, news and
 *                                      the kingdom / park sites. Nobody logs in.
 *   app host        (ork.amtgard.com)  the ORK itself, and the only place anyone
 *                                      logs in. OGRE authoring happens here too.
 *
 * Each page lives on ONE host. An ORK page asked for on the front-door host is
 * redirected to the app host, and a front-door page asked for on the app host
 * is redirected to the front-door host, with one exception: a logged-in person
 * keeps the front-door pages on the app host, because that is where an editor
 * sees them with the edit controls. Login therefore never starts on the
 * front-door host, which is what keeps the IdP's registered return address
 * (built from the request host in Controller_Login::login_oauth) valid, and the
 * host-only session cookie where it was minted.
 *
 * OFF unless the deployment config defines BOTH hosts:
 *
 *     define('ORK_APP_HOST', 'ork.amtgard.com');
 *     define('ORK_FRONTDOOR_HOST', 'www.amtgard.com');
 *
 * With either missing, or on any other hostname (localhost, a container IP),
 * decide() answers "serve" and nothing changes.
 *
 * On the app host the site root is the Kingdoms Directory, the ORK's home page.
 * The landing page stays reachable there for editors as Route=Home.
 *
 * Pure: decide() takes everything it reads as arguments, so it is unit-tested
 * without a request (tests/Unit/HostSplitTest.php). orkui/index.php is the one
 * caller, before it dispatches.
 */
class HostSplit
{
    /** Serve the request as it stands. */
    public const SERVE = 'serve';
    /** Serve a different route, with no redirect (the result carries 'route'). */
    public const REROUTE = 'reroute';
    /** Send the browser to the other host (the result carries 'host' and 'route'). */
    public const REDIRECT = 'redirect';

    /** The route that names the landing page explicitly. */
    public const HOME_ROUTE = 'Home';

    /** Controllers that ARE the front door (lowercase). '' is the site root. */
    private const FRONTDOOR = ['', 'home', 'page', 'blog', 'site'];

    /**
     * Controllers that answer on either host: machine endpoints a page on that
     * host calls back to (every *Ajax controller is added in isNeutral()).
     */
    private const NEUTRAL = ['health', 'sitemap'];

    /** Google Tag Manager containers: the ORK's own, and the public website's. */
    public const GTM_ORK = 'GTM-5HZHGSLT';
    public const GTM_WEBSITE = 'GTM-5G9VNJBN';

    /**
     * Which Tag Manager container a page loads ('' = none). The website's is
     * loaded only on a configured front-door host, so visits to the ORK, and to
     * dev copies, never land in the website's Analytics. Kingdom and park sites
     * load nothing.
     */
    public static function gtmContainer(string $host, bool $isOrgSite, string $appHost, string $frontHost): string
    {
        if ($isOrgSite) {
            return '';
        }
        $app   = self::normalize($appHost);
        $front = self::normalize($frontHost);
        $split = $app !== '' && $front !== '' && $app !== $front;
        return ($split && self::normalize($host) === $front) ? self::GTM_WEBSITE : self::GTM_ORK;
    }

    /** Lowercase a host and drop its port and any trailing dot. */
    public static function normalize(string $host): string
    {
        $host = strtolower(trim($host));
        $host = (string) preg_replace('/:\d+$/', '', $host);
        return rtrim($host, '.');
    }

    /** ORK_APP_HOST as configured (it may carry a port), or ''. */
    public static function appHost(): string
    {
        return defined('ORK_APP_HOST') ? trim((string) constant('ORK_APP_HOST')) : '';
    }

    /** ORK_FRONTDOOR_HOST as configured (it may carry a port), or ''. */
    public static function frontDoorHost(): string
    {
        return defined('ORK_FRONTDOOR_HOST') ? trim((string) constant('ORK_FRONTDOOR_HOST')) : '';
    }

    /** Both hosts are configured, and they differ. */
    public static function configured(): bool
    {
        $app   = self::normalize(self::appHost());
        $front = self::normalize(self::frontDoorHost());
        return $app !== '' && $front !== '' && $app !== $front;
    }

    /**
     * What to do with a request.
     *
     * @param string $host      the request Host header
     * @param string $route     the Route parameter ('' for the site root)
     * @param bool   $loggedIn  the session carries a user
     * @param string $appHost   ORK_APP_HOST ('' = not configured)
     * @param string $frontHost ORK_FRONTDOOR_HOST ('' = not configured)
     * @return array{action: string, route?: string, host?: string}
     */
    public static function decide(string $host, string $route, bool $loggedIn, string $appHost, string $frontHost): array
    {
        // Redirects go to the host exactly as configured, port included (a dev
        // deployment on :19080); hosts are COMPARED without port or case.
        $appTarget   = strtolower(rtrim(trim($appHost), '.'));
        $frontTarget = strtolower(rtrim(trim($frontHost), '.'));
        $host      = self::normalize($host);
        $appHost   = self::normalize($appHost);
        $frontHost = self::normalize($frontHost);
        if ($appHost === '' || $frontHost === '' || $appHost === $frontHost) {
            return ['action' => self::SERVE];
        }

        $controller = strtolower(trim((string) explode('/', $route)[0]));
        if (self::isNeutral($controller)) {
            return ['action' => self::SERVE];
        }
        $isFrontDoor = in_array($controller, self::FRONTDOOR, true);

        if ($host === $frontHost) {
            if (!$isFrontDoor) {
                return ['action' => self::REDIRECT, 'host' => $appTarget, 'route' => $route];
            }
            // Route=Home is the app host's name for the landing page; here it is the root.
            return $controller === 'home'
                ? ['action' => self::REROUTE, 'route' => '']
                : ['action' => self::SERVE];
        }

        if ($host === $appHost) {
            if ($controller === '') {
                return ['action' => self::REROUTE, 'route' => 'Directory'];
            }
            if (!$isFrontDoor) {
                return ['action' => self::SERVE];
            }
            if (!$loggedIn) {
                return ['action' => self::REDIRECT, 'host' => $frontTarget, 'route' => $controller === 'home' ? '' : $route];
            }
            return $controller === 'home'
                ? ['action' => self::REROUTE, 'route' => '']
                : ['action' => self::SERVE];
        }

        // Any other hostname (localhost, a staging alias, a container IP): untouched.
        return ['action' => self::SERVE];
    }

    /**
     * A front-door nav link as it should read on $host. On the app host the
     * site root is the Kingdoms Directory, so a link meant for the landing page
     * (the nav's "Home") has to name it: ...index.php?Route= becomes
     * ...index.php?Route=Home. Everything else, and every other host, is
     * returned untouched.
     */
    public static function navHref(string $href, string $host, string $appHost, string $frontHost): string
    {
        $appHost   = self::normalize($appHost);
        $frontHost = self::normalize($frontHost);
        if ($appHost === '' || $frontHost === '' || $appHost === $frontHost || self::normalize($host) !== $appHost) {
            return $href;
        }
        return substr($href, -16) === 'index.php?Route=' ? $href . self::HOME_ROUTE : $href;
    }

    private static function isNeutral(string $controller): bool
    {
        return in_array($controller, self::NEUTRAL, true) || substr($controller, -4) === 'ajax';
    }

    /**
     * The same request on the other host: its path and query kept, so a pretty
     * /k/{slug} URL stays pretty. $route replaces the Route parameter only when
     * it differs from the one asked for (Home -> the root).
     *
     * @param string $scheme      'https' or 'http'
     * @param string $host        the host to send the browser to
     * @param string $requestUri  $_SERVER['REQUEST_URI']
     * @param string $fromRoute   the Route asked for
     * @param string $toRoute     the Route to land on
     */
    public static function redirectUrl(string $scheme, string $host, string $requestUri, string $fromRoute, string $toRoute): string
    {
        $uri = $requestUri !== '' && $requestUri[0] === '/' ? $requestUri : '/';
        if ($fromRoute !== $toRoute) {
            $uri = (string) preg_replace('/([?&]Route=)[^&]*/', '${1}' . str_replace('%2F', '/', rawurlencode($toRoute)), $uri, 1);
        }
        return $scheme . '://' . $host . $uri;
    }
}

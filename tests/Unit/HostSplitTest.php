<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/system/lib/system/class.HostSplit.php';

/**
 * HostSplit::decide / redirectUrl: which hostname a page lives on, who is
 * redirected, and to where. Pure; no request, no database.
 */
final class HostSplitTest extends TestCase
{
    private const APP = 'ork.example.org';
    private const FRONT = 'www.example.org';

    /** @return array{action: string, route?: string, host?: string} */
    private function decide(string $host, string $route, bool $loggedIn = false): array
    {
        return HostSplit::decide($host, $route, $loggedIn, self::APP, self::FRONT);
    }

    public function testNothingChangesUntilBothHostsAreConfigured(): void
    {
        $serve = ['action' => HostSplit::SERVE];
        $this->assertSame($serve, HostSplit::decide(self::APP, '', false, '', ''));
        $this->assertSame($serve, HostSplit::decide(self::APP, '', false, self::APP, ''));
        $this->assertSame($serve, HostSplit::decide(self::FRONT, 'Player/profile/1', false, '', self::FRONT));
        $this->assertSame($serve, HostSplit::decide(self::APP, '', false, self::APP, self::APP));
    }

    public function testAnUnknownHostnameIsLeftAlone(): void
    {
        $this->assertSame(['action' => HostSplit::SERVE], $this->decide('localhost:19080', ''));
        $this->assertSame(['action' => HostSplit::SERVE], $this->decide('10.0.0.5', 'Player/profile/1'));
    }

    public function testTheFrontDoorHostServesTheLandingPageAndCmsPages(): void
    {
        foreach (['', 'Page/view/about', 'Blog', 'Blog/post/hello', 'Site/view/felfrost', 'Site/page/felfrost/join/us'] as $route) {
            $this->assertSame(['action' => HostSplit::SERVE], $this->decide(self::FRONT, $route), $route);
        }
    }

    public function testTheFrontDoorHostSendsOrkPagesToTheAppHost(): void
    {
        foreach (['Directory', 'Login', 'Login/login_oauth', 'Player/profile/5', 'Kingdom/profile/31', 'Cms', 'Atlas', 'Reports/roster/Park'] as $route) {
            $this->assertSame(
                ['action' => HostSplit::REDIRECT, 'host' => self::APP, 'route' => $route],
                $this->decide(self::FRONT, $route, true),
                $route
            );
        }
    }

    public function testLoginNeverStartsOnTheFrontDoorHost(): void
    {
        foreach ([false, true] as $loggedIn) {
            $this->assertSame(HostSplit::REDIRECT, $this->decide(self::FRONT, 'Login/login_oauth', $loggedIn)['action']);
            $this->assertSame(HostSplit::REDIRECT, $this->decide(self::FRONT, 'Login/oauth_callback', $loggedIn)['action']);
        }
    }

    public function testTheAppHostRootIsTheKingdomsDirectory(): void
    {
        $this->assertSame(['action' => HostSplit::REROUTE, 'route' => 'Directory'], $this->decide(self::APP, ''));
        $this->assertSame(['action' => HostSplit::REROUTE, 'route' => 'Directory'], $this->decide(self::APP, '', true));
    }

    public function testTheAppHostServesOrkPagesToEveryone(): void
    {
        foreach (['Directory', 'Login', 'Player/profile/5', 'Cms/settings'] as $route) {
            $this->assertSame(['action' => HostSplit::SERVE], $this->decide(self::APP, $route), $route);
            $this->assertSame(['action' => HostSplit::SERVE], $this->decide(self::APP, $route, true), $route);
        }
    }

    public function testVisitorsAskingTheAppHostForFrontDoorPagesGoToTheFrontDoorHost(): void
    {
        $this->assertSame(
            ['action' => HostSplit::REDIRECT, 'host' => self::FRONT, 'route' => 'Page/view/about'],
            $this->decide(self::APP, 'Page/view/about')
        );
        $this->assertSame(
            ['action' => HostSplit::REDIRECT, 'host' => self::FRONT, 'route' => 'Site/view/felfrost'],
            $this->decide(self::APP, 'Site/view/felfrost')
        );
    }

    public function testLoggedInPeopleKeepFrontDoorPagesOnTheAppHost(): void
    {
        $this->assertSame(['action' => HostSplit::SERVE], $this->decide(self::APP, 'Page/view/about', true));
        $this->assertSame(['action' => HostSplit::SERVE], $this->decide(self::APP, 'Site/view/felfrost', true));
    }

    public function testHomeIsTheLandingPageByName(): void
    {
        // An editor on the app host gets the landing page; a visitor is sent to the front door's root.
        $this->assertSame(['action' => HostSplit::REROUTE, 'route' => ''], $this->decide(self::APP, 'Home', true));
        $this->assertSame(['action' => HostSplit::REDIRECT, 'host' => self::FRONT, 'route' => ''], $this->decide(self::APP, 'Home'));
        $this->assertSame(['action' => HostSplit::REROUTE, 'route' => ''], $this->decide(self::FRONT, 'Home'));
    }

    public function testAjaxHealthAndSitemapAnswerOnEitherHost(): void
    {
        foreach ([self::APP, self::FRONT] as $host) {
            foreach (['CmsAjax/view', 'SearchAjax/universal', 'Health', 'Sitemap'] as $route) {
                $this->assertSame(['action' => HostSplit::SERVE], $this->decide($host, $route), "$host $route");
            }
        }
    }

    public function testHostsCompareWithoutCasePortOrTrailingDot(): void
    {
        $this->assertSame(HostSplit::REROUTE, $this->decide('ORK.Example.org:443', '')['action']);
        $this->assertSame(HostSplit::REDIRECT, $this->decide('www.example.org.', 'Login')['action']);
        $this->assertSame('ork.example.org', HostSplit::normalize(' ORK.example.org:8443 '));
    }

    public function testRedirectsGoToTheHostAsConfiguredPortIncluded(): void
    {
        $r = HostSplit::decide('www.example.org:19080', 'Login', false, 'ORK.example.org:19080', 'www.example.org:19080');
        $this->assertSame(['action' => HostSplit::REDIRECT, 'host' => 'ork.example.org:19080', 'route' => 'Login'], $r);
    }

    public function testTheNavHomeLinkNamesTheLandingPageOnTheAppHostOnly(): void
    {
        $nav = static fn (string $href, string $host): string => HostSplit::navHref($href, $host, self::APP, self::FRONT);

        $this->assertSame('index.php?Route=Home', $nav('index.php?Route=', self::APP));
        $this->assertSame('/orkui/index.php?Route=Home', $nav('/orkui/index.php?Route=', self::APP . ':443'));
        $this->assertSame('https://ork.example.org/orkui/index.php?Route=Home', $nav('https://ork.example.org/orkui/index.php?Route=', self::APP));
        // Other links are left alone, and so is everything on the front-door host or an unknown one.
        $this->assertSame('index.php?Route=Page/view/about', $nav('index.php?Route=Page/view/about', self::APP));
        $this->assertSame('https://shop.example.com/', $nav('https://shop.example.com/', self::APP));
        $this->assertSame('index.php?Route=', $nav('index.php?Route=', self::FRONT));
        $this->assertSame('index.php?Route=', $nav('index.php?Route=', 'localhost:19080'));
        $this->assertSame('index.php?Route=', HostSplit::navHref('index.php?Route=', self::APP, '', ''));
    }

    public function testRedirectKeepsThePathAndQuery(): void
    {
        $this->assertSame(
            'https://ork.example.org/orkui/index.php?Route=Player/profile/5&tab=awards',
            HostSplit::redirectUrl('https', self::APP, '/orkui/index.php?Route=Player/profile/5&tab=awards', 'Player/profile/5', 'Player/profile/5')
        );
        // A pretty kingdom-site URL stays pretty.
        $this->assertSame(
            'https://www.example.org/k/felfrost/join',
            HostSplit::redirectUrl('https', self::FRONT, '/k/felfrost/join', 'Site/page/felfrost/join', 'Site/page/felfrost/join')
        );
    }

    public function testRedirectFromHomeLandsOnTheRoot(): void
    {
        $this->assertSame(
            'https://www.example.org/orkui/index.php?Route=',
            HostSplit::redirectUrl('https', self::FRONT, '/orkui/index.php?Route=Home', 'Home', '')
        );
    }

    public function testRedirectNeverLeavesTheNamedHost(): void
    {
        // A request URI is always a path; anything else falls back to the root.
        $this->assertSame('https://ork.example.org/', HostSplit::redirectUrl('https', self::APP, '', 'Login', 'Login'));
        $this->assertSame('https://ork.example.org/', HostSplit::redirectUrl('https', self::APP, 'https://evil.example/x', 'Login', 'Login'));
    }

    public function testWebsiteHostLoadsTheWebsiteTagManagerContainer(): void
    {
        $this->assertSame('GTM-5G9VNJBN', HostSplit::gtmContainer(self::FRONT, false, self::APP, self::FRONT));
        $this->assertSame('GTM-5G9VNJBN', HostSplit::gtmContainer(strtoupper(self::FRONT) . ':443', false, self::APP, self::FRONT));
    }

    public function testTheOrkKeepsItsOwnContainer(): void
    {
        $this->assertSame('GTM-5HZHGSLT', HostSplit::gtmContainer(self::APP, false, self::APP, self::FRONT));
        $this->assertSame('GTM-5HZHGSLT', HostSplit::gtmContainer('localhost:19080', false, self::APP, self::FRONT));
        // Not split yet (today's production): nothing changes.
        $this->assertSame('GTM-5HZHGSLT', HostSplit::gtmContainer(self::APP, false, '', ''));
        $this->assertSame('GTM-5HZHGSLT', HostSplit::gtmContainer(self::FRONT, false, '', self::FRONT));
    }

    public function testKingdomAndParkSitesLoadNeither(): void
    {
        $this->assertSame('', HostSplit::gtmContainer(self::FRONT, true, self::APP, self::FRONT));
        $this->assertSame('', HostSplit::gtmContainer(self::APP, true, self::APP, self::FRONT));
    }
}

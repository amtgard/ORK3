<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * PublicUrl: the short public addresses (/join, crystalgroves.amtgard.com) and
 * the internal routes behind them.
 */
final class PublicUrlTest extends TestCase
{
    private const OFF  = ['front' => '', 'base' => '', 'park' => 'subdomain'];
    private const ON   = ['front' => 'www.amtgard.com', 'base' => 'amtgard.com', 'park' => 'subdomain'];
    private const PATH = ['front' => 'www.amtgard.com', 'base' => 'amtgard.com', 'park' => 'path'];
    private const UIR  = 'https://www.amtgard.com/orkui/index.php?Route=';

    /** crystalgroves is a kingdom; anglersrift is one of its parks. */
    public static function info(string $stub): ?array
    {
        return [
            'crystalgroves' => ['type' => 'kingdom', 'parent' => ''],
            'anglersrift'   => ['type' => 'park', 'parent' => 'crystalgroves'],
        ][$stub] ?? null;
    }

    public function testSiteLabel(): void
    {
        $this->assertSame('crystalgroves', PublicUrl::siteLabel('CrystalGroves.amtgard.com:443', self::ON));
        foreach (['www.amtgard.com', 'ork.amtgard.com', 'play.amtgard.com', 'amtgard.com', 'a.b.amtgard.com', 'evil-amtgard.com', 'localhost'] as $host) {
            $this->assertNull(PublicUrl::siteLabel($host, self::ON), $host);
        }
        $this->assertNull(PublicUrl::siteLabel('crystalgroves.amtgard.com', self::OFF));
    }

    public function testFrontDoorPaths(): void
    {
        $route = fn (string $path) => PublicUrl::routeFor($path, null, self::ON, [self::class, 'info']);
        $this->assertSame('', $route('/'));
        $this->assertSame('Page/view/join', $route('/join'));
        $this->assertSame('Page/view/join', $route('/join/'));
        $this->assertSame('Page/view/join/learn-the-basics', $route('/join/learn-the-basics'));
        $this->assertSame('Blog/index', $route('/blog'));
        $this->assertSame('Blog/rss', $route('/blog/rss'));
        $this->assertSame('Blog/post/opening-paladin', $route('/post/opening-paladin'));
        $this->assertSame('Sitemap', $route('/sitemap.xml'));
    }

    public function testPathsThatAreNotOurs(): void
    {
        foreach (['/orkui/index.php', '/assets/x', '/k/crystalgroves', '/p/anglersrift', '/ics/kingdom/1.ics', '/favicon.ico', '/a b', '/../etc'] as $path) {
            $this->assertNull(PublicUrl::routeFor($path, null, self::ON, [self::class, 'info']), $path);
        }
    }

    public function testKingdomAndParkHosts(): void
    {
        $route = fn (string $path, string $label) => PublicUrl::routeFor($path, $label, self::ON, [self::class, 'info']);
        $this->assertSame('Site/view/crystalgroves', $route('/', 'crystalgroves'));
        $this->assertSame('Site/page/crystalgroves/officers', $route('/officers', 'crystalgroves'));
        $this->assertSame('Site/blog/crystalgroves', $route('/blog', 'crystalgroves'));
        $this->assertSame('Site/post/crystalgroves/news', $route('/post/news', 'crystalgroves'));
        $this->assertSame('Site/sitemap/crystalgroves', $route('/sitemap.xml', 'crystalgroves'));
        $this->assertSame('Site/view/anglersrift', $route('/', 'anglersrift'));
        // The path form of a park, under its own kingdom only.
        $this->assertSame('Site/view/anglersrift', $route('/anglersrift/', 'crystalgroves'));
        $this->assertSame('Site/page/anglersrift/meet', $route('/anglersrift/meet', 'crystalgroves'));
        $this->assertSame('Site/page/wintersedge/anglersrift', $route('/anglersrift', 'wintersedge'));
    }

    public function testSiteAddresses(): void
    {
        $url = fn (string $stub, string $path, array $cfg) => PublicUrl::siteUrl($stub, $path, $cfg, 'https', [self::class, 'info']);
        $this->assertSame('https://crystalgroves.amtgard.com/', $url('crystalgroves', '', self::ON));
        $this->assertSame('https://anglersrift.amtgard.com/meet', $url('anglersrift', 'meet', self::ON));
        $this->assertSame('https://crystalgroves.amtgard.com/anglersrift/', $url('anglersrift', '', self::PATH));
        $this->assertSame('https://crystalgroves.amtgard.com/anglersrift/meet', $url('anglersrift', 'meet', self::PATH));
        $this->assertNull($url('crystalgroves', '', self::OFF));
        $this->assertNull($url(str_repeat('a', 64), '', self::ON), 'too long for a DNS label');
    }

    public function testRouteToAddress(): void
    {
        $url = fn (string $route, array $cfg = self::ON) => PublicUrl::urlFor($route, $cfg, 'https', [self::class, 'info']);
        $this->assertSame('https://www.amtgard.com/', $url(''));
        $this->assertSame('https://www.amtgard.com/', $url('Page/view/home'));
        $this->assertSame('https://www.amtgard.com/join', $url('Page/view/join'));
        $this->assertSame('https://www.amtgard.com/blog', $url('Blog/index'));
        $this->assertSame('https://www.amtgard.com/post/news', $url('Blog/post/news'));
        $this->assertSame('https://crystalgroves.amtgard.com/officers', $url('Site/page/crystalgroves/officers'));
        $this->assertNull($url('Player/profile/1'));
        $this->assertNull($url('Page/view/join', self::OFF));
    }

    public function testLinksInAPageAreShortened(): void
    {
        $html = '<a href="' . self::UIR . 'Page/view/join">J</a>'
            . '<a href="/orkui/index.php?Route=Blog/post/news#top">N</a>'
            . '<a href="' . self::UIR . 'Blog&amp;tag=war">T</a>'
            . '<meta property="og:url" content="' . self::UIR . 'Page/view/about">'
            . '<a href="' . self::UIR . 'Player/profile/1">P</a>'
            . '<a href="https://elsewhere.example/index.php?Route=Page/view/x">E</a>';

        $out = PublicUrl::shortenLinks($html, self::UIR, self::ON, 'https', [self::class, 'info']);

        $this->assertStringContainsString('href="https://www.amtgard.com/join"', $out);
        $this->assertStringContainsString('href="https://www.amtgard.com/post/news#top"', $out);
        $this->assertStringContainsString('href="https://www.amtgard.com/blog?tag=war"', $out);
        $this->assertStringContainsString('content="https://www.amtgard.com/about"', $out);
        $this->assertStringContainsString('Route=Player/profile/1', $out);
        $this->assertStringContainsString('elsewhere.example/index.php?Route=Page/view/x', $out);
    }

    public function testWildcardCanonicalHost(): void
    {
        $this->assertTrue(ork_host_matches('crystalgroves.amtgard.com', ['ork.amtgard.com', '*.amtgard.com']));
        $this->assertFalse(ork_host_matches('a.b.amtgard.com', ['*.amtgard.com']));
        $this->assertFalse(ork_host_matches('amtgard.com.evil.example', ['*.amtgard.com']));
        $this->assertFalse(ork_host_matches('evilamtgard.com', ['*.amtgard.com']));
    }

    /** On /join, "index.php?Route=Atlas" would resolve to /index.php, not the ORK. */
    public function testRelativeRouteLinksAreAnchoredToTheAppPath(): void
    {
        $uir = 'https://www.example.org/orkui/index.php?Route=';
        $this->assertSame(
            '<a href="/orkui/index.php?Route=Atlas">a</a> <a href="/orkui/index.php?Route=">b</a> '
                . "<form action='/orkui/index.php?Route=Search'> x.href = '<a href=\"/orkui/index.php?Route=Park/profile/' + p.id",
            PublicUrl::anchorRelativeLinks(
                '<a href="index.php?Route=Atlas">a</a> <a href="?Route=">b</a> '
                    . "<form action='index.php?Route=Search'> x.href = '<a href=\"?Route=Park/profile/' + p.id",
                $uir
            )
        );
        $keep = '<a href="/orkui/index.php?Route=Atlas"></a><a href="#top"></a><a href="?page=2"></a><a href="https://x.test/index.php?Route=A"></a>';
        $this->assertSame($keep, PublicUrl::anchorRelativeLinks($keep, $uir));
    }
}

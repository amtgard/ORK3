<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Sitemap: each page is named on the hostname that serves it, and the front
 * door has a section of its own.
 */
final class SitemapSiteTest extends TestCase
{
    private const UIR = 'https://ork.example.org/orkui/index.php?Route=';

    public function testWithoutASplitEverythingIsOnTheRequestHost(): void
    {
        $this->assertSame(
            ['app' => self::UIR, 'front' => self::UIR, 'origin' => 'https://ork.example.org'],
            Sitemap::Bases(self::UIR, '', '')
        );
        $same = Sitemap::Bases(self::UIR, 'ork.example.org', 'ORK.example.org');
        $this->assertSame(self::UIR, $same['front'], 'one hostname configured twice is not a split');
    }

    public function testOnASplitEachHalfIsOnItsOwnHostWhicheverHostAsked(): void
    {
        $expected = [
            'app'    => 'https://ork.example.org/orkui/index.php?Route=',
            'front'  => 'https://www.example.org/orkui/index.php?Route=',
            'origin' => 'https://www.example.org',
        ];
        $this->assertSame($expected, Sitemap::Bases(self::UIR, 'ork.example.org', 'www.example.org'));
        $this->assertSame(
            $expected,
            Sitemap::Bases('https://www.example.org/orkui/index.php?Route=', 'ork.example.org', 'www.example.org'),
            'the same answer when the crawler fetched it from the front door'
        );
    }

    public function testARelativeBaseHasNoOriginToAddressOrgSitesOn(): void
    {
        $bases = Sitemap::Bases('/orkui/index.php?Route=', 'ork.example.org', 'www.example.org');
        $this->assertSame('/orkui/index.php?Route=', $bases['front']);
        $this->assertSame('', $bases['origin']);
    }

    public function testTheFrontDoorSectionIsListedAndIsAValidSitemap(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $sitemap = new Sitemap();

        $this->assertStringContainsString('Sitemap/site</loc>', $sitemap->IndexXml());

        $xml = simplexml_load_string($sitemap->SiteXml());
        $this->assertNotFalse($xml);
        $this->assertSame('urlset', $xml->getName());
        foreach ($xml->url as $url) {
            $this->assertDoesNotMatchRegularExpression('#Route=(Park|Kingdom|Player)/#', (string) $url->loc);
        }
    }
}

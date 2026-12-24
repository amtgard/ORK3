<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Links written into a kingdom or park site's pages must land on that site.
 *
 * Content is stored with host-agnostic hrefs ('/orkui/index.php?Route=…') while
 * UIR carries a scheme and host, so comparing the two as strings missed every
 * stored link: "Find a park near you" on each kingdom's New Players page was a
 * 404. The second test follows every link in every starter page.
 */
final class CmsSiteLinksTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once DIR_TEMPLATE . 'default/frontdoor/_helpers.tpl';
    }

    public static function hrefForms(): array
    {
        $tail = 'index.php?Route=Page/view/parks';
        return [
            'as stored'        => ['/orkui/' . $tail],
            'relative'         => [$tail],
            'current host'     => [UIR . 'Page/view/parks'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('hrefForms')]
    public function testEveryStoredFormOfAPageLinkBecomesTheSitesOwn(string $href): void
    {
        self::assertSame(UIR . 'Site/page/my-kingdom/parks', fdSiteInternalHref($href, 'my-kingdom'));
    }

    public function testNewsLinks(): void
    {
        self::assertSame(UIR . 'Site/blog/k', fdSiteInternalHref('/orkui/index.php?Route=Blog', 'k'));
        self::assertSame(UIR . 'Site/post/k/hello', fdSiteInternalHref('/orkui/index.php?Route=Blog/post/hello', 'k'));
    }

    public function testOtherLinksAreLeftAlone(): void
    {
        foreach ([
            'https://example.org/orkui/index.php?Route=Page/view/parks',
            '/orkui/index.php?Route=Atlas',
            '/orkui/index.php?Route=Blogger/x',
            'https://discord.gg/x',
            '#pk-meet',
            '',
        ] as $href) {
            self::assertSame($href, fdSiteInternalHref($href, 'my-kingdom'));
        }
        self::assertSame('/orkui/index.php?Route=Page/view/parks', fdSiteInternalHref('/orkui/index.php?Route=Page/view/parks', ''));
    }

    public function testLinksInsideNestedFieldsAndBodyText(): void
    {
        $out = fdSiteLocalizeFields([
            'ctas' => [['href' => '/orkui/index.php?Route=Page/view/parks', 'label' => 'Go']],
            'body' => '<p><a href="/orkui/index.php?Route=Page/view/faq">FAQ</a></p>',
        ], 'k');
        self::assertSame(UIR . 'Site/page/k/parks', $out['ctas'][0]['href']);
        self::assertStringContainsString('Site/page/k/faq"', $out['body']);
        self::assertSame('Go', $out['ctas'][0]['label']);
    }

    public static function scopes(): array
    {
        return [['kingdom'], ['park']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('scopes')]
    public function testEveryStarterPageLinkLeadsToAStarterPage(string $scope): void
    {
        $prefix = '/orkui/index.php?Route=Page/view/';
        $pages  = CmsStarterContent::Registry($scope, [
            'org_label'        => 'Test Org',
            'org_label_start'  => 'Test Org',
            'parks_limit'      => 24,
            'parks_href'       => $prefix . 'parks',
            'new_players_href' => $prefix . 'new-players',
            'atlas_href'       => '/orkui/index.php?Route=Atlas',
            'clean'            => static fn ($html) => $html,
            'meta'             => static fn ($text) => $text,
            'starter_fields'   => static fn ($type, array $o = []) => $o,
        ]);
        $slugs = [];
        foreach ($pages as $def) {
            if (isset($def['attrs']['slug'])) {
                $slugs[] = $def['attrs']['slug'];
            }
        }
        self::assertNotEmpty($slugs);

        $followed = 0;
        array_walk_recursive($pages, static function ($value, $key) use ($slugs, &$followed) {
            if (!is_string($value) || !preg_match_all('~[^\s"\'<>]*\?Route=[^\s"\'<>]*~', $value, $m)) {
                return;
            }
            foreach ($m[0] as $href) {
                if (strpos($href, 'Route=Atlas') !== false) {
                    continue;
                }
                $to = fdSiteInternalHref($href, 'my-site');
                self::assertStringStartsWith(UIR . 'Site/page/my-site/', $to, "$key: $href");
                self::assertContains(substr($to, strlen(UIR . 'Site/page/my-site/')), $slugs, "$key: $href");
                $followed++;
            }
        });
        self::assertGreaterThan(0, $followed, 'no links found: the walk above has stopped working');
    }
}

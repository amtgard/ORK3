<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The DB-free pieces of the battle game library: the visibility rule, edit rule,
 * Markdown renderer, kill switch, and the JSON controller's pure decisions
 * (README 5.7, 5.8, 5.10, 5.14).
 */
final class BattleGamePureTest extends TestCase
{
    private const SLUG = 'abcdef0123456789';

    /** Viewers as literal arrays. Row scope: park 10 in kingdom 20; kingdom 21 is a principality of 20. */
    private static function viewers(): array
    {
        $base = BattleGame::emptyViewer();
        $in = static fn(array $over) => $over + $base;
        return [
            'owner'            => $in(['uid' => 1, 'park_id' => 77, 'kingdom_id' => 88, 'kingdom_match_ids' => [88]]),
            'samePark'         => $in(['uid' => 2, 'park_id' => 10, 'kingdom_id' => 20, 'kingdom_match_ids' => [20, 21]]),
            'sameKingdom'      => $in(['uid' => 3, 'park_id' => 12, 'kingdom_id' => 20, 'kingdom_match_ids' => [20, 21]]),
            'principality'     => $in(['uid' => 4, 'park_id' => 13, 'kingdom_id' => 21, 'parent_kingdom_id' => 20, 'kingdom_match_ids' => [21, 20]]),
            'otherKingdom'     => $in(['uid' => 5, 'park_id' => 14, 'kingdom_id' => 30, 'kingdom_match_ids' => [30]]),
            'signedOut'        => $base,
            'admin'            => $in(['uid' => 6, 'park_id' => 99, 'kingdom_id' => 98, 'kingdom_match_ids' => [98], 'is_admin' => true]),
            'parkOfficer'      => $in(['uid' => 7, 'park_id' => 99, 'kingdom_id' => 98, 'kingdom_match_ids' => [98], 'officer_park_ids' => [10]]),
            'kingdomOfficer'   => $in(['uid' => 8, 'park_id' => 99, 'kingdom_id' => 98, 'kingdom_match_ids' => [98], 'officer_kingdom_ids' => [20, 21]]),
        ];
    }

    /** Who may see an ACTIVE row of each visibility with no link. Written out by hand (README 5.7). */
    private const ALLOWED = [
        'private' => ['owner'],
        'park'    => ['owner', 'samePark', 'parkOfficer', 'kingdomOfficer'],
        // A park officer of the scope park who does not live there is not an officer of a KINGDOM share.
        'kingdom' => ['owner', 'samePark', 'sameKingdom', 'principality', 'kingdomOfficer'],
        'public'  => ['owner', 'samePark', 'sameKingdom', 'principality', 'otherKingdom', 'signedOut', 'admin', 'parkOfficer', 'kingdomOfficer'],
    ];

    public static function viewMatrix(): array
    {
        $out = [];
        foreach (array_keys(self::ALLOWED) as $vis) {
            foreach (array_keys(self::viewers()) as $who) {
                foreach (['none', 'right', 'wrong'] as $slug) {
                    foreach (['active', 'deleted', 'removed'] as $status) {
                        if ($status !== 'active') {
                            $expected = $who === 'admin';
                        } elseif ($slug === 'right') {
                            $expected = true;
                        } else {
                            $expected = in_array($who, self::ALLOWED[$vis], true);
                        }
                        $out["$vis / $who / slug $slug / $status"] = [$vis, $who, $slug, $status, $expected];
                    }
                }
            }
        }
        return $out;
    }

    #[DataProvider('viewMatrix')]
    public function testCanViewMatrix(string $vis, string $who, string $slug, string $status, bool $expected): void
    {
        $viewer = self::viewers()[$who];
        if ($slug !== 'none') {
            $viewer['via_slug'] = $slug === 'right' ? self::SLUG : 'zzzzzzzzzzzzzzzz';
        }
        $row = [
            'owner_mundane_id' => 1, 'visibility' => $vis, 'scope_park_id' => 10, 'scope_kingdom_id' => 20,
            'share_slug' => self::SLUG, 'status' => $status,
        ];
        $this->assertSame($expected, BattleGame::canView($row, $viewer));
    }

    public function testKingdomVisibilityReachesParentOfAPrincipalityRow(): void
    {
        // A row shared with principality 21; a viewer in its parent kingdom 20 (whose matches include 21).
        $row = ['owner_mundane_id' => 1, 'visibility' => 'kingdom', 'scope_park_id' => 11, 'scope_kingdom_id' => 21, 'share_slug' => null, 'status' => 'active'];
        $this->assertTrue(BattleGame::canView($row, self::viewers()['sameKingdom']));
        $this->assertTrue(BattleGame::canView($row, self::viewers()['principality']));
        $this->assertFalse(BattleGame::canView($row, self::viewers()['otherKingdom']));
        $this->assertFalse(BattleGame::canView($row, self::viewers()['signedOut']));
    }

    public function testOfficerOfScope(): void
    {
        $park = ['visibility' => 'park', 'scope_park_id' => 10, 'scope_kingdom_id' => 20];
        $v = self::viewers();
        $this->assertTrue(BattleGame::officerOfScope($park, $v['parkOfficer']));
        $this->assertTrue(BattleGame::officerOfScope($park, $v['kingdomOfficer']));
        $this->assertFalse(BattleGame::officerOfScope($park, $v['samePark']));
        $king = ['visibility' => 'kingdom', 'scope_park_id' => 10, 'scope_kingdom_id' => 20];
        $this->assertTrue(BattleGame::officerOfScope($king, $v['kingdomOfficer']));
        $this->assertFalse(BattleGame::officerOfScope($king, $v['parkOfficer']));
        $this->assertFalse(BattleGame::officerOfScope(['visibility' => 'private', 'scope_park_id' => 10, 'scope_kingdom_id' => 20], $v['kingdomOfficer']));
    }

    public function testCanEdit(): void
    {
        $v = self::viewers();
        $row = ['owner_mundane_id' => 1, 'status' => 'active'];
        $this->assertTrue(BattleGame::canEdit($row, $v['owner']));
        $this->assertFalse(BattleGame::canEdit($row, ['read_only' => true] + $v['owner']));
        $this->assertFalse(BattleGame::canEdit(['status' => 'deleted'] + $row, $v['owner']));
        $this->assertFalse(BattleGame::canEdit($row, $v['admin']));
        $this->assertFalse(BattleGame::canEdit($row, $v['samePark']));
        $this->assertFalse(BattleGame::canEdit($row, $v['signedOut']));
    }

    public function testSlugComparedSafely(): void
    {
        $row = ['owner_mundane_id' => 1, 'visibility' => 'private', 'share_slug' => null, 'status' => 'active'];
        $viewer = ['via_slug' => ''] + self::viewers()['samePark'];
        $this->assertFalse(BattleGame::canView($row, $viewer));
        $viewer['via_slug'] = 'anything';
        $this->assertFalse(BattleGame::canView($row, $viewer));
        $row['share_slug'] = '';
        $viewer['via_slug'] = '';
        $this->assertFalse(BattleGame::canView($row, $viewer));
    }

    public function testEnabled(): void
    {
        if (defined('BGL_ENABLED')) {
            $this->assertSame((bool) constant('BGL_ENABLED'), BattleGame::enabled());
            return;
        }
        $this->assertTrue(BattleGame::enabled());
    }

    // ------------------------------------------------------------- markdown

    private function md(string $s): string
    {
        return (new BattleGame())->renderMarkdown($s);
    }

    public function testRenderMarkdownEscapesRawHtml(): void
    {
        $html = $this->md("**a** <script>alert(1)</script> <img src=x onerror=alert(1)>");
        $this->assertStringContainsString('<strong>a</strong>', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('<img', $html);
    }

    public function testRenderMarkdownBlocksDangerousLinks(): void
    {
        foreach (['[x](javascript:alert(1))', '[x](JavaScript:alert(1))', '[x](data:text/html;base64,AAAA)', '[x](ftp://example.org/f)', '[x](/relative)', '<ftp://example.org/f>'] as $md) {
            $html = $this->md($md);
            $this->assertStringNotContainsString('<a', $html, $md);
            $this->assertStringNotContainsString('href', $html, $md);
        }
    }

    public function testRenderMarkdownImageBecomesAltText(): void
    {
        $html = $this->md('![a <b>bold</b> alt](http://x.example/i.png)');
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString('x.example', $html);
        $this->assertStringNotContainsString('<b>', $html);
        $this->assertStringContainsString('a &lt;b&gt;bold&lt;/b&gt; alt', $html);
    }

    public function testRenderMarkdownLinksCarryRel(): void
    {
        foreach (['[x](https://e.org)', '<https://e.org>', 'see https://e.org/page now', '[m](mailto:a@e.org)', '[ref][r]' . "\n\n[r]: https://e.org"] as $md) {
            $html = $this->md($md);
            $this->assertStringContainsString('rel="noopener nofollow ugc"', $html, $md);
            $this->assertMatchesRegularExpression('/href="(https?:\/\/|mailto:)/', $html, $md);
        }
    }

    public function testRenderMarkdownBreaksAndEmpty(): void
    {
        $this->assertStringContainsString('<br />', $this->md("one\ntwo"));
        $this->assertSame('', (new BattleGame())->renderMarkdown(null));
        $this->assertSame('', (new BattleGame())->renderMarkdown("  \n "));
    }

    // ---------------------------------------------------------------- ajax

    private function ajaxClass(): ?string
    {
        $file = DIR_UI . 'controller/controller.BattleGameAjax.php';
        if (!is_file($file)) {
            return null;
        }
        require_once $file;
        return Controller_BattleGameAjax::class;
    }

    public function testCsrfExemptPinned(): void
    {
        $class = $this->ajaxClass();
        if ($class === null) {
            $this->markTestIncomplete('Controller_BattleGameAjax arrives in task 5.');
        }
        $this->assertSame(['get', 'preview_md'], (new ReflectionClass($class))->getConstant('CSRF_EXEMPT'));
    }
}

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
        $in = static fn (array $over) => $over + $base;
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

    /** Review M1: an image with a non-allowed target must not raise a PHP warning. */
    public function testRenderMarkdownImageWithBadTargetRaisesNoWarning(): void
    {
        set_error_handler(static function (int $no, string $str): bool {
            throw new ErrorException($str, 0, $no);
        });
        try {
            foreach (['![a](/x.png)', '![a](javascript:alert(1))', '![a](data:image/png;base64,AAA)', '[![img](javascript:a)](https://e.org)'] as $md) {
                $html = $this->md($md);
                $this->assertStringNotContainsString('<img', $html, $md);
                $this->assertStringNotContainsString('javascript', strtolower($html), $md);
            }
            $this->assertSame('<p>a</p>', $this->md('![a](/x.png)'));
            $this->assertSame('<p>a</p>', $this->md('![a](javascript:x)'));
        } finally {
            restore_error_handler();
        }
    }

    /** Review N3: link titles would become native tooltips (README 5.9), so they are dropped. */
    public function testRenderMarkdownDropsLinkTitles(): void
    {
        $html = $this->md('[a](https://e.org "tip")');
        $this->assertStringContainsString('href="https://e.org"', $html);
        $this->assertStringNotContainsString('title=', $html);
    }

    public function testRenderMarkdownLinksCarryRel(): void
    {
        foreach (['[x](https://e.org)', '<https://e.org>', 'see https://e.org/page now', '[m](mailto:a@e.org)', '[ref][r]' . "\n\n[r]: https://e.org"] as $md) {
            $html = $this->md($md);
            $this->assertStringContainsString('rel="noopener nofollow noreferrer ugc"', $html, $md);
            $this->assertMatchesRegularExpression('/href="(https?:\/\/|mailto:)/', $html, $md);
        }
    }

    public function testRenderMarkdownBreaksAndEmpty(): void
    {
        $this->assertStringContainsString('<br />', $this->md("one\ntwo"));
        $this->assertSame('', (new BattleGame())->renderMarkdown(null));
        $this->assertSame('', (new BattleGame())->renderMarkdown("  \n "));
    }

    // ------------------------------------------------------------- page params

    private function pageCtl(): string
    {
        require_once DIR_UI . 'controller/controller.BattleGame.php';
        return Controller_BattleGame::class;
    }

    /** The two private static helpers of the page controller (private so the router cannot reach them, review n-1). */
    private static function param(string $name, $value): int
    {
        return (new ReflectionMethod(Controller_BattleGame::class, $name))->invoke(null, $value);
    }

    /** Review M7: a huge page parameter must stay an int (it overflowed into a float and a TypeError). */
    public function testPageParamIsClamped(): void
    {
        $c = $this->pageCtl();
        $this->assertSame(1, self::param('pageParam', null));
        $this->assertSame(1, self::param('pageParam', 'abc'));
        $this->assertSame(1, self::param('pageParam', '-5'));
        $this->assertSame(1, self::param('pageParam', ['x']));
        $this->assertSame(7, self::param('pageParam', '7'));
        $this->assertSame(100000, self::param('pageParam', '9999999999999999999'));
        $this->assertSame(100000, self::param('pageParam', '100001'));
        $this->assertIsInt((self::param('pageParam', '9999999999999999999') - 1) * 25);
    }

    /** Review N5: BattleGame/game/12/34 is game 12, not game 1234. */
    public function testIdParamTakesTheFirstSegment(): void
    {
        $c = $this->pageCtl();
        $this->assertSame(12, self::param('idParam', '12'));
        $this->assertSame(12, self::param('idParam', '12/34'));
        $this->assertSame(12, self::param('idParam', '12abc'));
        $this->assertSame(0, self::param('idParam', 'abc'));
        $this->assertSame(0, self::param('idParam', null));
        $this->assertSame(0, self::param('idParam', ''));
    }

    // ---------------------------------------------------------------- ajax

    private function ajax(): string
    {
        require_once DIR_UI . 'controller/controller.BattleGameAjax.php';
        return Controller_BattleGameAjax::class;
    }

    /** Call a private helper of the controller without running its constructor. */
    private function callPrivate(string $method, array $args)
    {
        $ctl = (new ReflectionClass($this->ajax()))->newInstanceWithoutConstructor();
        $m   = new ReflectionMethod($this->ajax(), $method);
        $m->setAccessible(true);
        return $m->invokeArgs($ctl, $args);
    }

    public function testCsrfExemptPinned(): void
    {
        $this->assertSame(['get', 'preview_md', 'search', 'tags', 'activity', 'field_list', 'field_get', 'field_owners', 'layout_list', 'layout_rebase_preview', 'suggest', 'plays', 'play_parks'], (new ReflectionClass($this->ajax()))->getConstant('CSRF_EXEMPT'));
    }

    public function testDecideCsrf(): void
    {
        $token = str_repeat('a', 64);
        // Read-only actions are exempt, signed in or not, with or without a header.
        $this->assertNull($this->callPrivate('decideCsrf', ['get', 5, null, $token]));
        $this->assertNull($this->callPrivate('decideCsrf', ['preview_md', 5, 'wrong', $token]));
        $this->assertNull($this->callPrivate('decideCsrf', ['search', 5, null, $token]));
        $this->assertNull($this->callPrivate('decideCsrf', ['tags', 5, null, $token]));
        $this->assertNull($this->callPrivate('decideCsrf', ['activity', 5, null, $token]));
        foreach (['field_list', 'field_get', 'field_owners', 'layout_list', 'layout_rebase_preview'] as $act) {
            $this->assertNull($this->callPrivate('decideCsrf', [$act, 5, null, $token]), $act);
        }
        // Every field action that changes state needs the token (phase 5).
        foreach (['field_create', 'field_save', 'field_meta', 'field_rules', 'field_visibility', 'field_share_link', 'field_clone', 'field_transfer', 'field_delete'] as $act) {
            $this->assertSame(3, $this->callPrivate('decideCsrf', [$act, 5, null, $token])['status'], $act);
            $this->assertNull($this->callPrivate('decideCsrf', [$act, 5, $token, $token]), $act . ' with the token');
        }
        // Every layout action that changes state needs the token (phase 6).
        foreach (['layout_create', 'layout_save', 'layout_rebase', 'layout_dismiss_rebase', 'layout_rename', 'layout_reorder', 'layout_delete', 'layout_ack', 'layout_adopt'] as $act) {
            $this->assertSame(3, $this->callPrivate('decideCsrf', [$act, 5, null, $token])['status'], $act);
            $this->assertNull($this->callPrivate('decideCsrf', [$act, 5, $token, $token]), $act . ' with the token');
        }
        // Moderation and sharing change state, so they are not exempt.
        foreach (['unshare', 'release', 'remove', 'restore', 'copy', 'save', 'unsave'] as $act) {
            $this->assertSame(3, $this->callPrivate('decideCsrf', [$act, 5, null, $token])['status'], $act);
        }
        $this->assertSame(3, $this->callPrivate('decideCsrf', ['set_visibility', 5, null, $token])['status']);
        $this->assertSame(3, $this->callPrivate('decideCsrf', ['share_link', 5, 'wrong', $token])['status']);
        // Signed out: login check answers later.
        $this->assertNull($this->callPrivate('decideCsrf', ['create', 0, null, '']));
        // Signed in: header must match.
        foreach ([null, '', 'wrong', str_repeat('b', 64)] as $bad) {
            $body = $this->callPrivate('decideCsrf', ['create', 5, $bad, $token]);
            $this->assertSame(3, $body['status']);
            $this->assertTrue($body['csrf']);
            $this->assertNotSame('', $body['error']);
        }
        $this->assertNull($this->callPrivate('decideCsrf', ['update', 5, $token, $token]));
        // No session token minted yet: nothing matches, not even an empty header.
        $this->assertSame(3, $this->callPrivate('decideCsrf', ['delete', 5, '', ''])['status']);
        // An unknown action is not exempt.
        $this->assertSame(3, $this->callPrivate('decideCsrf', ['anything', 5, null, $token])['status']);
    }

    public function testWireFromDomain(): void
    {
        $ok = $this->callPrivate('wireFromDomain', [['Status' => 0, 'Error' => '', 'Id' => 7, 'Rev' => 1, 'Ids' => ['teams' => ['n1' => 3]],
            'UpdatedAt' => '2026-12-14 10:00:00', 'LayoutRefsCleared' => 0]]);
        $this->assertSame(['status' => 0, 'id' => 7, 'rev' => 1, 'ids' => ['teams' => ['n1' => 3]], 'updated_at' => '2026-12-14 10:00:00', 'layout_refs_cleared' => 0], $ok);
        $stale = $this->callPrivate('wireFromDomain', [['Status' => 1, 'Error' => 'Changed.', 'Stale' => true]]);
        $this->assertSame(['status' => 1, 'error' => 'Changed.', 'stale' => true], $stale);
        $invalid = $this->callPrivate('wireFromDomain', [['Status' => 1, 'Error' => 'Fix.', 'Errors' => ['core.title' => 'This is required.']]]);
        $this->assertSame(['status' => 1, 'error' => 'Fix.', 'errors' => ['core.title' => 'This is required.']], $invalid);
        $denied = $this->callPrivate('wireFromDomain', [['Status' => 3, 'Error' => "You can't edit this game."]]);
        $this->assertSame(['status' => 3, 'error' => "You can't edit this game."], $denied);
        $game = $this->callPrivate('wireFromDomain', [['Status' => 0, 'Error' => '', 'Game' => ['id' => 1, 'core' => ['title' => 'x']]]]);
        $this->assertSame(['status' => 0, 'game' => ['id' => 1, 'core' => ['title' => 'x']]], $game);
    }

    public function testControllerHelpersAreNotRoutable(): void
    {
        foreach (['jsonOut', 'requireLogin', 'decideCsrf', 'wireFromDomain', 'gameField', 'sessionUid', 'getBody', 'searchBody', 'tagsBody', 'setVisibilityBody', 'shareLinkBody', 'copyBody', 'saveBody', 'unsaveBody', 'slugField', 'unshareBody', 'releaseBody', 'removeBody', 'restoreBody', 'activityBody', 'subjectField', 'textField', 'moderationBody', 'jsonListOrError', 'docOrError', 'ownerTypeField', 'fieldListBody', 'fieldGetBody', 'fieldCreateBody', 'fieldSaveBody', 'fieldMetaBody', 'fieldRulesBody', 'fieldShareLinkBody', 'linkOffBody'] as $m) {
            $this->assertTrue((new ReflectionMethod($this->ajax(), $m))->isPrivate(), $m);
        }
        $public = array_map(
            static fn ($m) => $m->getName(),
            array_filter((new ReflectionClass($this->ajax()))->getMethods(ReflectionMethod::IS_PUBLIC), static fn ($m) => $m->getDeclaringClass()->getName() === Controller_BattleGameAjax::class)
        );
        sort($public);
        $this->assertSame(['__construct', 'activity', 'copy', 'create', 'credit_confirm', 'credit_remove', 'delete', 'field_clone', 'field_create', 'field_delete', 'field_get', 'field_list', 'field_meta', 'field_owners', 'field_rules', 'field_save', 'field_share_link', 'field_transfer', 'field_visibility', 'get', 'layout_ack', 'layout_adopt', 'layout_create', 'layout_delete', 'layout_dismiss_rebase', 'layout_list', 'layout_rebase', 'layout_rebase_preview', 'layout_rename', 'layout_reorder', 'layout_save', 'link_off', 'play_log', 'play_parks', 'play_undo', 'plays', 'preview_md', 'release', 'remove', 'restore', 'save', 'search', 'set_visibility', 'share_link', 'suggest', 'tags', 'transfer', 'unsave', 'unshare', 'update'], $public);
    }

    public function testCreditLine(): void
    {
        $this->assertNull(BattleGame::creditLine(null, true));
        $this->assertNull(BattleGame::creditLine(null, false));
        $parent = ['battlegame_id' => 12, 'title' => 'Capture the Flag', 'persona' => 'Dex'];
        $this->assertSame(['text' => 'Copied from “Capture the Flag” by Dex', 'game_id' => 12], BattleGame::creditLine($parent, true));
        $this->assertSame(['text' => 'Copied from “Capture the Flag”', 'game_id' => 12], BattleGame::creditLine(['persona' => ''] + $parent, true));
        $hidden = BattleGame::creditLine($parent, false);
        $this->assertSame(['text' => 'Copied from another game', 'game_id' => null], $hidden);
        $this->assertStringNotContainsString('Capture', json_encode($hidden));
    }

    // ------------------------------------------------------------ phase 4: who may unshare and release

    private static function modViewer(array $over = []): array
    {
        return $over + BattleGame::emptyViewer();
    }

    private static function modRow(string $visibility, array $over = []): array
    {
        return $over + [
            'status' => 'active', 'visibility' => $visibility, 'owner_mundane_id' => 9, 'scope_park_id' => 5, 'scope_kingdom_id' => 2,
            'hold_by' => null, 'hold_level' => null,
        ];
    }

    public function testHoldLevelForParkRows(): void
    {
        $row = self::modRow('park');
        $this->assertSame('park', BattleGame::holdLevelFor($row, self::modViewer(['uid' => 1, 'officer_park_ids' => [5]])));
        $this->assertSame('kingdom', BattleGame::holdLevelFor($row, self::modViewer(['uid' => 1, 'officer_kingdom_ids' => [2]])));
        $this->assertSame('park', BattleGame::holdLevelFor($row, self::modViewer(['uid' => 1, 'officer_park_ids' => [5], 'officer_kingdom_ids' => [2]])), 'the nearer level wins');
        $this->assertNull(BattleGame::holdLevelFor($row, self::modViewer(['uid' => 1, 'officer_park_ids' => [6]])), 'officer of another park');
        $this->assertNull(BattleGame::holdLevelFor($row, self::modViewer(['uid' => 1, 'officer_kingdom_ids' => [3]])), 'officer of another kingdom');
        $this->assertSame('admin', BattleGame::holdLevelFor($row, self::modViewer(['uid' => 1, 'is_admin' => true])));
        $this->assertNull(BattleGame::holdLevelFor($row, self::modViewer(['uid' => 9])), 'the owner is not a moderator of their own game');
        $this->assertNull(BattleGame::holdLevelFor($row, self::modViewer(['uid' => 1, 'park_id' => 5, 'kingdom_id' => 2])), 'a park-mate is a plain player');
        $this->assertSame('park', BattleGame::holdLevelFor($row, self::modViewer(['uid' => 9, 'officer_park_ids' => [5]])), 'an officer may unshare their own game');
    }

    public function testHoldLevelForKingdomPublicAndPrivateRows(): void
    {
        $row = self::modRow('kingdom', ['scope_park_id' => 0]);
        $this->assertSame('kingdom', BattleGame::holdLevelFor($row, self::modViewer(['uid' => 1, 'officer_kingdom_ids' => [2]])));
        $this->assertNull(BattleGame::holdLevelFor($row, self::modViewer(['uid' => 1, 'officer_park_ids' => [5]])), 'a park officer does not moderate a kingdom share');
        $this->assertNull(BattleGame::holdLevelFor($row, self::modViewer(['uid' => 1, 'officer_kingdom_ids' => [3]])));
        // A principality officer holds the principality, not its parent kingdom.
        $this->assertNull(BattleGame::holdLevelFor($row, self::modViewer(['uid' => 1, 'officer_kingdom_ids' => [20]])));
        $this->assertSame('admin', BattleGame::holdLevelFor($row, self::modViewer(['uid' => 1, 'is_admin' => true])));
        foreach (['public', 'private'] as $vis) {
            $r = self::modRow($vis);
            $this->assertNull(BattleGame::holdLevelFor($r, self::modViewer(['uid' => 1, 'officer_park_ids' => [5], 'officer_kingdom_ids' => [2]])), $vis . ': officers cannot');
            // An admin holds at admin level on a public row only; a private game is never opened by a hold (review I2).
            $this->assertSame($vis === 'public' ? 'admin' : null, BattleGame::holdLevelFor($r, self::modViewer(['uid' => 1, 'is_admin' => true])), $vis);
            $this->assertNull(BattleGame::holdLevelFor($r, self::modViewer(['uid' => 9])), $vis . ': owner');
        }
        foreach (['deleted', 'removed'] as $st) {
            $this->assertNull(BattleGame::holdLevelFor(self::modRow('public', ['status' => $st]), self::modViewer(['uid' => 1, 'is_admin' => true])), $st);
        }
        $this->assertNull(BattleGame::holdLevelFor($row, BattleGame::emptyViewer()), 'signed out');
    }

    public function testCanReleaseMatrix(): void
    {
        $held = static fn (string $level, array $over = []) => self::modRow('private', ['hold_by' => 4, 'hold_level' => $level] + $over);
        $parkOff = self::modViewer(['uid' => 1, 'officer_park_ids' => [5]]);
        $kingOff = self::modViewer(['uid' => 2, 'officer_kingdom_ids' => [2]]);
        $otherK  = self::modViewer(['uid' => 3, 'officer_kingdom_ids' => [3], 'officer_park_ids' => [6]]);
        $admin   = self::modViewer(['uid' => 4, 'is_admin' => true]);
        $owner   = self::modViewer(['uid' => 9]);

        $this->assertTrue(BattleGame::canRelease($held('park'), $parkOff));
        $this->assertTrue(BattleGame::canRelease($held('park'), $kingOff), 'a kingdom officer may release a park hold');
        $this->assertFalse(BattleGame::canRelease($held('kingdom'), $parkOff), 'a park officer may not release a kingdom hold');
        $this->assertTrue(BattleGame::canRelease($held('kingdom'), $kingOff));
        $this->assertFalse(BattleGame::canRelease($held('admin'), $parkOff));
        $this->assertFalse(BattleGame::canRelease($held('admin'), $kingOff));
        $this->assertTrue(BattleGame::canRelease($held('admin'), $admin));
        foreach (['park', 'kingdom', 'admin'] as $lvl) {
            $this->assertTrue(BattleGame::canRelease($held($lvl), $admin), 'admin releases ' . $lvl);
            $this->assertFalse(BattleGame::canRelease($held($lvl), $otherK), 'another place ' . $lvl);
            $this->assertFalse(BattleGame::canRelease($held($lvl), $owner), 'the owner never releases ' . $lvl);
            $this->assertFalse(BattleGame::canRelease($held($lvl), BattleGame::emptyViewer()), 'signed out ' . $lvl);
        }
        $this->assertFalse(BattleGame::canRelease(self::modRow('private'), $admin), 'nothing held, nothing to release');
        $this->assertFalse(BattleGame::canRelease($held('bogus'), $parkOff), 'an unknown level releases for admins only');
        $this->assertTrue(BattleGame::canRelease($held('bogus'), $admin));
    }

    public function testSuggestRequestsAreNormalisedAndWhitelisted(): void
    {
        $n = BattleGame::normalizeSuggest([
            'park_id' => '12', 'date' => '2026-02-30', 'n' => '0', 'youth' => 'on', 'rules' => ['no_projectiles', 'hard_surface', 'bogus'],
            'modes' => 'ditch,nope', 'minutes' => '45', 'evil' => 'x', 'props' => ['nonsense'],
        ]);
        $this->assertSame(12, $n['park_id']);
        $this->assertNull($n['date']);
        $this->assertNull($n['n']);
        $this->assertTrue($n['youth']);
        $this->assertSame(['no_projectiles'], $n['rules']);
        $this->assertSame(45, $n['minutes']);
        $this->assertSame([], $n['props']);
        $this->assertArrayNotHasKey('evil', $n);
        $this->assertSame('2026-12-15', BattleGame::normalizeSuggest(['date' => '2026-12-15'])['date']);
        $this->assertSame(0, BattleGame::normalizeSuggest([])['park_id']);
    }
}

<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Phase 11: who keeps a game, who manages it, and where a hold may be placed. Pure arrays, no DB. */
final class BattleGameOwnershipPureTest extends TestCase
{
    private static function row(string $type, int $id, int $author = 99, array $extra = []): array
    {
        return $extra + ['owner_type' => $type, 'owner_id' => $id, 'owner_mundane_id' => $author, 'status' => 'active',
                         'visibility' => 'private', 'scope_park_id' => 0, 'scope_kingdom_id' => 0, 'share_slug' => null];
    }

    private static function viewer(array $set = []): array
    {
        return $set + BattleGame::emptyViewer();
    }

    public function testOwnerRef(): void
    {
        $this->assertSame(['player', 5], BattleGame::ownerRef(['owner_mundane_id' => 5]));
        $this->assertSame(['player', 5], BattleGame::ownerRef(['owner_type' => 'player', 'owner_id' => 0, 'owner_mundane_id' => 5]));
        $this->assertSame(['player', -1], BattleGame::ownerRef(['owner_type' => 'player', 'owner_id' => -1, 'owner_mundane_id' => 5]), 'only 0 means legacy, as personalOwnerSql reads it (review 11, n-1)');
        $this->assertSame(['player', 7], BattleGame::ownerRef(['owner_type' => 'player', 'owner_id' => 7, 'owner_mundane_id' => 5]));
        $this->assertSame(['park', 10], BattleGame::ownerRef(['owner_type' => 'park', 'owner_id' => 10, 'owner_mundane_id' => 5]));
        $this->assertSame(['kingdom', 20], BattleGame::ownerRef(['owner_type' => 'kingdom', 'owner_id' => 20, 'owner_mundane_id' => 5]));
        $this->assertSame(['park', 0], BattleGame::ownerRef(['owner_type' => 'park', 'owner_id' => 0, 'owner_mundane_id' => 5]), 'an org row with no id is never the author\'s');
        $this->assertSame(['none', 0], BattleGame::ownerRef(['owner_type' => 'bogus', 'owner_id' => 3, 'owner_mundane_id' => 5]));
    }

    /** 6 rows x 8 viewers: the expected table is written out (48 cells). */
    public static function managesProvider(): array
    {
        // Rows: player5, legacy5 (owner_id 0), park10, park11 (retired, reached through its kingdom), kingdom20, kingdom21 (principality of 20)
        $rows = [
            'player5'  => self::row('player', 5, 5),
            'legacy5'  => self::row('player', 0, 5),
            'park10'   => self::row('park', 10, 5),
            'park11'   => self::row('park', 11, 5),
            'kingdom20' => self::row('kingdom', 20, 5),
            'kingdom21' => self::row('kingdom', 21, 5),
        ];
        $viewers = [
            'out'       => self::viewer(),
            'uid5'      => self::viewer(['uid' => 5]),
            'uid6'      => self::viewer(['uid' => 6]),
            'park10off' => self::viewer(['uid' => 6, 'officer_park_ids' => [10], 'manage_park_ids' => [10]]),
            'manageOnly' => self::viewer(['uid' => 6, 'manage_park_ids' => [10, 11]]),
            'king20'    => self::viewer(['uid' => 6, 'officer_kingdom_ids' => [20, 21], 'manage_park_ids' => [10, 11]]),
            'king21'    => self::viewer(['uid' => 6, 'officer_kingdom_ids' => [21]]),
            'admin'     => self::viewer(['uid' => 6, 'is_admin' => true]),
        ];
        $want = [
            //            player5 legacy5 park10 park11 king20 king21
            'out'        => [0, 0, 0, 0, 0, 0],
            'uid5'       => [1, 1, 0, 0, 0, 0],
            'uid6'       => [0, 0, 0, 0, 0, 0],
            'park10off'  => [0, 0, 1, 0, 0, 0],
            'manageOnly' => [0, 0, 1, 1, 0, 0],
            'king20'     => [0, 0, 1, 1, 1, 1],
            'king21'     => [0, 0, 0, 0, 0, 1],
            'admin'      => [0, 0, 0, 0, 0, 0],
        ];
        $out = [];
        foreach ($viewers as $vn => $v) {
            $i = 0;
            foreach ($rows as $rn => $r) {
                $out["$vn x $rn"] = [$r, $v, (bool) $want[$vn][$i++]];
            }
        }
        return $out;
    }

    #[DataProvider('managesProvider')]
    public function testManagesMatrix(array $row, array $viewer, bool $expected): void
    {
        $this->assertSame($expected, BattleGame::manages($row, $viewer));
    }

    public function testCanViewPrivateOrgRows(): void
    {
        $row = self::row('park', 10, 99);
        $mgr = self::viewer(['uid' => 6, 'officer_park_ids' => [10]]);
        $ro  = ['read_only' => true] + $mgr;
        $this->assertTrue(BattleGame::canView($row, $mgr));
        $this->assertTrue(BattleGame::canView($row, $ro), 'a read-only officer still reads what they manage');
        $this->assertFalse(BattleGame::canView($row, self::viewer(['uid' => 6, 'is_admin' => true])), 'Q23: an admin reads no private game');
        $this->assertFalse(BattleGame::canView($row, self::viewer(['uid' => 99])), 'the author who is no longer an officer is a stranger');
        $this->assertFalse(BattleGame::canView($row, self::viewer()));
        $this->assertTrue($ro['read_only']);
    }

    public function testCanEditNeedsNotReadOnly(): void
    {
        $row = self::row('kingdom', 20, 99);
        $mgr = self::viewer(['uid' => 6, 'officer_kingdom_ids' => [20]]);
        $this->assertTrue(BattleGame::canEdit($row, $mgr));
        $this->assertFalse(BattleGame::canEdit($row, ['read_only' => true] + $mgr));
        $this->assertFalse(BattleGame::canEdit(['status' => 'deleted'] + $row, $mgr));
        $this->assertFalse(BattleGame::canEdit($row, self::viewer(['uid' => 99])));
    }

    public function testCollectionRowsStillUseTheAuthorColumn(): void
    {
        $row = ['owner_mundane_id' => 5, 'visibility' => 'private', 'status' => 'active', 'scope_park_id' => 0, 'scope_kingdom_id' => 0, 'share_slug' => null];
        $this->assertTrue(BattleGame::canView($row, self::viewer(['uid' => 5])));
        $this->assertTrue(BattleGame::canEdit($row, self::viewer(['uid' => 5])));
        $this->assertFalse(BattleGame::canView($row, self::viewer(['uid' => 6, 'officer_park_ids' => [5], 'manage_park_ids' => [5], 'is_admin' => true])));
        $this->assertFalse(BattleGame::canEdit($row, self::viewer(['uid' => 6])));
    }

    public function testIsPersonalOwner(): void
    {
        $five = self::viewer(['uid' => 5, 'officer_park_ids' => [10], 'manage_park_ids' => [10]]);
        $this->assertTrue(BattleGame::isPersonalOwner(self::row('player', 5, 9), $five));
        $this->assertTrue(BattleGame::isPersonalOwner(self::row('player', 0, 5), $five), 'legacy row');
        $this->assertFalse(BattleGame::isPersonalOwner(self::row('player', 6, 5), $five), 'the author of a game someone else keeps is not its owner');
        $this->assertFalse(BattleGame::isPersonalOwner(self::row('park', 10, 5), $five), 'an officer of the keeping park is not its personal owner');
        $this->assertFalse(BattleGame::isPersonalOwner(self::row('park', 5, 5), $five));
        $this->assertFalse(BattleGame::isPersonalOwner(self::row('player', 5, 5), self::viewer()));
    }

    public static function holdAllowedProvider(): array
    {
        $out = [];
        $want = [
            'player'  => ['park' => true, 'kingdom' => true, 'parent' => true, 'admin' => true],
            'park'    => ['park' => false, 'kingdom' => true, 'parent' => true, 'admin' => true],
            'kingdom' => ['park' => false, 'kingdom' => false, 'parent' => true, 'admin' => true],
        ];
        foreach ($want as $type => $levels) {
            foreach ($levels as $level => $ok) {
                $out["$type at $level"] = [$type, $level, $ok];
            }
        }
        return $out;
    }

    #[DataProvider('holdAllowedProvider')]
    public function testHoldAllowedFor(string $type, string $level, bool $ok): void
    {
        $this->assertSame($ok, BattleGame::holdAllowedFor(self::row($type, 4, 4), $level));
    }

    public function testHoldLevelForOrgRows(): void
    {
        $parkGame = self::row('park', 10, 99, ['visibility' => 'park', 'scope_park_id' => 10, 'scope_kingdom_id' => 20]);
        $parkOff  = self::viewer(['uid' => 6, 'officer_park_ids' => [10], 'manage_park_ids' => [10]]);
        $kingOff  = self::viewer(['uid' => 7, 'officer_kingdom_ids' => [20], 'manage_park_ids' => [10]]);
        $parentOf = self::viewer(['uid' => 8, 'officer_kingdom_ids' => [20], 'officer_via_parent_kingdom_ids' => [20]]);
        $admin    = self::viewer(['uid' => 9, 'is_admin' => true]);
        $both     = self::viewer(['uid' => 10, 'officer_park_ids' => [10], 'officer_kingdom_ids' => [20], 'manage_park_ids' => [10]]);
        $this->assertNull(BattleGame::holdLevelFor($parkGame, $parkOff));
        $this->assertSame('kingdom', BattleGame::holdLevelFor($parkGame, $kingOff));
        $this->assertSame('parent', BattleGame::holdLevelFor($parkGame, $parentOf));
        $this->assertSame('admin', BattleGame::holdLevelFor($parkGame, $admin));
        $this->assertSame('kingdom', BattleGame::holdLevelFor($parkGame, $both), 'park officer who is also a kingdom officer holds at kingdom');

        $kGame = self::row('kingdom', 20, 99, ['visibility' => 'kingdom', 'scope_kingdom_id' => 20]);
        $this->assertNull(BattleGame::holdLevelFor($kGame, $kingOff), 'the keeping kingdom\'s own officer cannot hold');
        $this->assertSame('parent', BattleGame::holdLevelFor($kGame, $parentOf));
        $this->assertSame('admin', BattleGame::holdLevelFor($kGame, $admin));

        $priv = self::row('park', 10, 99, ['visibility' => 'private']);
        $this->assertNull(BattleGame::holdLevelFor($priv, $admin));
    }

    public function testHoldLevelForPlayerRowsUnchanged(): void
    {
        $row = self::row('player', 4, 4, ['visibility' => 'park', 'scope_park_id' => 10, 'scope_kingdom_id' => 20]);
        $this->assertSame('park', BattleGame::holdLevelFor($row, self::viewer(['uid' => 6, 'officer_park_ids' => [10], 'officer_kingdom_ids' => [20]])));
    }

    public function testOrgGamesEnabled(): void
    {
        if (defined('BGL_ORG_GAMES')) {
            $this->assertSame((bool) constant('BGL_ORG_GAMES'), BattleGame::orgGamesEnabled());
        } else {
            $this->assertTrue(BattleGame::orgGamesEnabled());
        }
        $code = 'require ' . var_export(dirname(__DIR__) . '/bootstrap.php', true) . '; echo BattleGame::orgGamesEnabled() ? "on" : "off";';
        foreach (['1' => 'off', '0' => 'on'] as $env => $expect) {
            $out = (string) shell_exec('ENVIRONMENT=TEST BGL_ORG_OFF=' . $env . ' ' . escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>/dev/null');
            $this->assertStringEndsWith($expect, trim($out), 'BGL_ORG_OFF=' . $env);
        }
    }
}

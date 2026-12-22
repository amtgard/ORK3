<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** BattleGame::viewer(): the README 5.7 array, built from real org rows. */
final class BattleGameViewerTest extends TestCase
{
    use BattleGameFixture;

    private int $kingdomK;
    private int $kingdomP;
    private int $parkA;
    private int $parkB;

    protected function setUp(): void
    {
        $this->setUpBattleGameFixture();
        $this->kingdomK = $this->kingdom('K');
        $this->kingdomP = $this->kingdom('P', $this->kingdomK);
        $this->parkA    = $this->park($this->kingdomK, 'A');
        $this->parkB    = $this->park($this->kingdomP, 'B');
    }

    protected function tearDown(): void
    {
        $this->tearDownBattleGameFixture();
    }

    private function viewer(int $uid, ?string $slug = null): array
    {
        return (new BattleGame())->viewer($uid, $slug);
    }

    public function testKingdomMatchIds(): void
    {
        $inK = $this->player('inK', $this->parkA, $this->kingdomK);
        $inP = $this->player('inP', $this->parkB, $this->kingdomP);
        $vk = $this->viewer($inK);
        $this->assertEqualsCanonicalizing([$this->kingdomK, $this->kingdomP], $vk['kingdom_match_ids']);
        $this->assertSame($inK, $vk['uid']);
        $this->assertSame($this->parkA, $vk['park_id']);
        $vp = $this->viewer($inP);
        $this->assertEqualsCanonicalizing([$this->kingdomP, $this->kingdomK], $vp['kingdom_match_ids']);
        $this->assertSame($this->kingdomK, $vp['parent_kingdom_id']);
    }

    public function testOfficerSets(): void
    {
        $parkOfficer = $this->player('po', $this->parkA, $this->kingdomK);
        $this->officer($parkOfficer, 'park', $this->parkA);
        $kingOfficer = $this->player('ko', $this->parkA, $this->kingdomK);
        $this->officer($kingOfficer, 'kingdom', $this->kingdomK);
        $plain = $this->player('plain', $this->parkA, $this->kingdomK);

        $vp = $this->viewer($parkOfficer);
        $this->assertSame([$this->parkA], $vp['officer_park_ids']);
        $this->assertSame([], $vp['officer_kingdom_ids']);
        $vk = $this->viewer($kingOfficer);
        $this->assertEqualsCanonicalizing([$this->kingdomK, $this->kingdomP], $vk['officer_kingdom_ids']);
        $this->assertSame([], $vk['officer_park_ids']);
        $v0 = $this->viewer($plain);
        $this->assertSame([], $v0['officer_park_ids']);
        $this->assertSame([], $v0['officer_kingdom_ids']);
        $this->assertFalse($v0['is_admin']);
    }

    public function testPenaltyBoxedOfficerHoldsNothing(): void
    {
        $po = $this->player('boxed', $this->parkA, $this->kingdomK, ['penalty_box' => 1]);
        $this->officer($po, 'park', $this->parkA);
        $v = $this->viewer($po);
        $this->assertSame([], $v['officer_park_ids']);
        $this->assertTrue($v['read_only']);
    }

    public function testAdmin(): void
    {
        $admin = $this->player('admin', $this->parkA, $this->kingdomK);
        $this->officer($admin, 'admin', 0);
        $this->assertTrue($this->viewer($admin)['is_admin']);
    }

    public function testReadOnlyForSuspendedAndPenaltyBoxed(): void
    {
        $s = $this->player('susp', $this->parkA, $this->kingdomK, ['suspended' => 1]);
        $b = $this->player('box', $this->parkA, $this->kingdomK, ['penalty_box' => 1]);
        $ok = $this->player('fine', $this->parkA, $this->kingdomK);
        $this->assertTrue($this->viewer($s)['read_only']);
        $this->assertTrue($this->viewer($b)['read_only']);
        $this->assertFalse($this->viewer($ok)['read_only']);
    }

    public function testSignedOutAndUnknown(): void
    {
        $empty = BattleGame::emptyViewer();
        $this->assertSame($empty, $this->viewer(0));
        $this->assertEquals(['via_slug' => 'abc'] + $empty, $this->viewer(0, 'abc'));
        $this->assertSame($empty, $this->viewer(999999999));
    }

    public function testViewerIsCachedPerInstanceAndSlug(): void
    {
        $uid = $this->player('c', $this->parkA, $this->kingdomK);
        $bg = new BattleGame();
        $a = $bg->viewer($uid, 'slug1');
        $this->assertSame('slug1', $a['via_slug']);
        $this->assertNull($bg->viewer($uid)['via_slug']);
        $this->assertSame($a, $bg->viewer($uid, 'slug1'));
    }

    public function testManageParkIds(): void
    {
        $retired = $this->park($this->kingdomK, 'R');
        $this->pdo->exec("UPDATE " . DB_PREFIX . "park SET active = 'Retired' WHERE park_id = " . $retired);
        $po = $this->player('mpo', $this->parkA, $this->kingdomK);
        $this->officer($po, 'park', $this->parkA);
        $ko = $this->player('mko', $this->parkA, $this->kingdomK);
        $this->officer($ko, 'kingdom', $this->kingdomK);
        $po2 = $this->player('mpo2', $this->parkB, $this->kingdomP);
        $this->officer($po2, 'kingdom', $this->kingdomP);
        $boxed = $this->player('mbox', $this->parkA, $this->kingdomK, ['penalty_box' => 1]);
        $this->officer($boxed, 'park', $this->parkA);
        $plain = $this->player('mplain', $this->parkA, $this->kingdomK);

        $this->assertSame([$this->parkA], $this->viewer($po)['manage_park_ids']);
        $expectK = [$this->parkA, $this->parkB, $retired];
        sort($expectK);
        $this->assertSame($expectK, $this->viewer($ko)['manage_park_ids'], 'every park of the kingdom and of its principalities, retired ones too');
        $this->assertSame([$this->parkB], $this->viewer($po2)['manage_park_ids'], 'a principality officer manages only its own parks');
        $this->assertSame([], $this->viewer($boxed)['manage_park_ids']);
        $this->assertSame([], $this->viewer($plain)['manage_park_ids']);
        $this->assertSame([], $this->viewer(0)['manage_park_ids']);
        $this->assertSame([], BattleGame::emptyViewer()['manage_park_ids']);
    }

    public function testManageParkIdsAgreeWithFieldAdministers(): void
    {
        $xk = $this->kingdom('X');
        $parkX = $this->park($xk, 'X');
        $retired = $this->park($this->kingdomK, 'R2');
        $this->pdo->exec("UPDATE " . DB_PREFIX . "park SET active = 'Retired' WHERE park_id = " . $retired);
        $viewers = [0];
        foreach ([['park', $this->parkA], ['kingdom', $this->kingdomK], ['kingdom', $this->kingdomP], ['park', $parkX], ['admin', 0]] as $n => [$type, $scope]) {
            $u = $this->player('agr' . $n, $this->parkA, $this->kingdomK);
            $this->officer($u, $type, $scope);
            $viewers[] = $u;
        }
        $susp = $this->player('agrs', $this->parkA, $this->kingdomK, ['suspended' => 1]);
        $this->officer($susp, 'park', $this->parkA);
        $viewers[] = $susp;
        $viewers[] = $this->player('agrn', $this->parkA, $this->kingdomK);
        $field = new BattleGameField();
        foreach ($viewers as $uid) {
            $v = $this->viewer($uid);
            $mine = array_merge($v['officer_park_ids'], $v['manage_park_ids']);
            foreach ([$this->parkA, $this->parkB, $parkX, $retired] as $park) {
                $this->assertSame(
                    $field->administers($v, ['owner_type' => 'park', 'owner_id' => $park]),
                    in_array($park, $mine, true),
                    "viewer $uid park $park"
                );
            }
        }
    }
}

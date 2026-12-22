<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Phase 11, Task 7: library scopes, suggestions, the additions (card, export, runner, plans, collections, pitch)
 * and the field tools follow the org owner. Org shape: kingdom K, parks A and A2 in K; unrelated kingdom X with XP.
 * Au author (no office), Mem member of A, OA officer of A, OK officer of K, OX officer of X.
 */
final class BattleGameFeaturesOrgOwnedTest extends TestCase
{
    use BattleGameFixture;

    /** @var array<string, int> */
    private array $o = [];

    protected function setUp(): void
    {
        $this->setUpBattleGameFixture();
        $o = &$this->o;
        $o['K']  = $this->kingdom('K');
        $o['X']  = $this->kingdom('X');
        $o['A']  = $this->park($o['K'], 'A');
        $o['A2'] = $this->park($o['K'], 'A2');
        $o['XP'] = $this->park($o['X'], 'XP');
        $o['Au']  = $this->player('au', $o['A'], $o['K']);
        $o['Mem'] = $this->player('mem', $o['A'], $o['K']);
        $o['OA']  = $this->player('oa', $o['A'], $o['K']);
        $this->officer($o['OA'], 'park', $o['A']);
        $o['OK']  = $this->player('ok', $o['XP'], $o['X']);
        $this->officer($o['OK'], 'kingdom', $o['K']);
        $o['OX']  = $this->player('ox', $o['XP'], $o['X']);
        $this->officer($o['OX'], 'kingdom', $o['X']);
    }

    protected function tearDown(): void
    {
        if ($this->fx['mundane']) {
            $in = implode(',', array_map('intval', $this->fx['mundane']));
            $this->pdo->exec("DELETE FROM ork_battlegame_collection WHERE owner_mundane_id IN ($in)");
            $this->pdo->exec("DELETE FROM ork_battlegame_plan WHERE owner_mundane_id IN ($in)");
        }
        $this->tearDownBattleGameFixture();
    }

    private function bg(): BattleGame
    {
        return new BattleGame();
    }

    private function ids(array $r): array
    {
        $this->assertSame(0, $r['Status'], json_encode($r));
        return array_map(static fn($c) => (int) $c['id'], $r['Rows']);
    }

    private function find(int $uid, array $f): array
    {
        $b = $this->bg();
        return $this->ids($b->search($b->viewer($uid), $f + ['per_page' => 100]));
    }

    // ------------------------------------------------------------------ library scopes

    public function testOursScopeListsOnlyTheViewersOrgGames(): void
    {
        $o = $this->o;
        $a  = $this->completeOrgGame('park', $o['A'], $o['Au'], ['title' => 'BGLTEST ours A']);
        $k  = $this->completeOrgGame('kingdom', $o['K'], $o['Au'], ['title' => 'BGLTEST ours K']);
        $a2 = $this->completeOrgGame('park', $o['A2'], $o['Au'], ['title' => 'BGLTEST ours A2']);
        $x  = $this->completeOrgGame('kingdom', $o['X'], $o['OX'], ['title' => 'BGLTEST ours X']);
        $p  = $this->completeGame($o['OA'], ['title' => 'BGLTEST player game']);

        $oa = $this->find($o['OA'], ['scope' => 'ours']);
        $this->assertContains($a, $oa);
        $this->assertNotContains($k, $oa, 'authority flows down only');
        $this->assertNotContains($a2, $oa);
        $this->assertNotContains($x, $oa);
        $this->assertNotContains($p, $oa, 'a personal game is "mine", not "ours"');

        $ok = $this->find($o['OK'], ['scope' => 'ours']);
        foreach ([$a, $k, $a2] as $id) {
            $this->assertContains($id, $ok);
        }
        $this->assertNotContains($x, $ok);
        $this->assertNotContains($p, $ok);

        $this->assertSame([], array_intersect([$a, $k, $a2, $x, $p], $this->find($o['Mem'], ['scope' => 'ours'])));
        $this->assertSame([], array_intersect([$a, $k, $a2, $x, $p], $this->find($o['Au'], ['scope' => 'ours'])), 'the author keeps no say once the game belongs to the park');
        $this->assertSame([], $this->find(0, ['scope' => 'ours']));
        $mine = $this->find($o['Au'], ['scope' => 'mine']);
        $this->assertSame([], array_intersect([$a, $k, $a2], $mine), 'mine is the personal owner list');
    }

    public function testParkRouteAndOwnerFilter(): void
    {
        $o = $this->o;
        $priv = $this->completeOrgGame('park', $o['A'], $o['Au'], ['title' => 'BGLTEST park private']);
        $pub  = $this->completeOrgGame('park', $o['A'], $o['Au'], ['title' => 'BGLTEST park public', 'visibility' => 'public']);
        $kg   = $this->completeOrgGame('kingdom', $o['K'], $o['Au'], ['title' => 'BGLTEST kingdom private']);

        $route = ['scope' => 'park', 'scope_park_id' => $o['A']];
        $this->assertContains($priv, $this->find($o['OA'], $route));
        $this->assertNotContains($priv, $this->find($o['Mem'], $route), 'a private park game is for its officers');
        $this->assertContains($pub, $this->find($o['Mem'], $route));

        $mineOrg = $this->find($o['OA'], ['owner' => 'park:' . $o['A']]);
        $this->assertContains($priv, $mineOrg);
        $this->assertContains($pub, $mineOrg);
        $this->assertNotContains($kg, $mineOrg);
        $byOwner = $this->find($o['OK'], ['owner' => 'kingdom:' . $o['K']]);
        $this->assertContains($kg, $byOwner);
        $this->assertNotContains($priv, $byOwner);
        $this->assertNotContains($kg, $this->find($o['OX'], ['owner' => 'kingdom:' . $o['K']]));
        $this->assertNotContains($kg, $this->find($o['Mem'], ['scope' => 'kingdom', 'scope_kingdom_id' => $o['K']]));
        $this->assertContains($kg, $this->find($o['OK'], ['scope' => 'kingdom', 'scope_kingdom_id' => $o['K']]));
    }

    public function testParkOwnedGamesRankFirstForTheirPark(): void
    {
        $o = $this->o;
        $own   = $this->completeOrgGame('park', $o['A'], $o['Au'], ['title' => 'BGLTEST rank own'], ['total_min' => 4, 'total_max' => 40]);
        $other = $this->completeOrgGame('park', $o['A2'], $o['Au'], ['title' => 'BGLTEST rank other'], ['total_min' => 4, 'total_max' => 40]);
        $b = $this->bg();
        $c = $b->suggestCandidates($b->viewer($o['OA']), 10, BattleGame::normalizeFilters([]), false, $o['A'], $o['K']);
        $order = array_map(static fn($r) => (int) $r['battlegame_id'], $c['rows']);
        $this->assertContains($own, $order);
        if (in_array($other, $order, true)) {
            $this->assertLessThan(array_search($other, $order, true), array_search($own, $order, true), "the park's own game comes first");
        }
        $row = ['battlegame_id' => 1, 'title' => 'x', 'total_min' => 4, 'total_max' => 40, 'duration_min' => 30, 'intensity' => 2, 'visibility' => 'private'];
        $ctx = ['park_id' => $o['A'], 'kingdom_id' => $o['K']];
        $park = BattleGameSuggest::rank([['owner_type' => 'park', 'owner_id' => $o['A']] + $row], 10, $ctx);
        $king = BattleGameSuggest::rank([['owner_type' => 'kingdom', 'owner_id' => $o['K']] + $row], 10, $ctx);
        $none = BattleGameSuggest::rank([['owner_type' => 'player', 'owner_id' => $o['Au']] + $row], 10, $ctx);
        $rows = static fn(array $r) => array_merge($r['great'], $r['fits'], $r['stretch']);
        $p = $rows($park)[0];
        $k = $rows($king)[0];
        $n = $rows($none)[0];
        $this->assertContains("This park's own game", $p['why']);
        $this->assertContains("This kingdom's own game", $k['why']);
        $this->assertGreaterThan($k['score'], $p['score']);
        $this->assertGreaterThan($n['score'], $k['score']);
        $elsewhere = $rows(BattleGameSuggest::rank([['owner_type' => 'park', 'owner_id' => $o['A2']] + $row], 10, $ctx))[0];
        $this->assertSame($n['score'], $elsewhere['score'], 'another park\'s game gets no boost');
    }

    // ------------------------------------------------------------------ additions

    public function testCardIsForTheKeepersOfAPrivateOrgGame(): void
    {
        $o = $this->o;
        $g = $this->completeOrgGame('park', $o['A'], $o['Au'], ['title' => 'BGLTEST card']);
        $this->assertSame(0, BattleGameCard::forPage($g, $o['OA'], null, '', 0, 'https://example.test/')['Status']);
        $this->assertSame(1, BattleGameCard::forPage($g, $o['Mem'], null, '', 0, 'https://example.test/')['Status']);
        $this->assertSame(1, BattleGameCard::forPage($g, 0, null, '', 0, 'https://example.test/')['Status']);
    }

    public function testExportNamesNoOwnerAtAnyDepth(): void
    {
        $o = $this->o;
        $g = $this->completeOrgGame('park', $o['A'], $o['Au'], ['title' => 'BGLTEST export', 'visibility' => 'public']);
        $r = BattleGameExport::build($g, $o['Mem'], null, 'json');
        $this->assertSame(0, $r['Status'], json_encode($r));
        $seen = [];
        $walk = function ($v) use (&$walk, &$seen): void {
            if (is_array($v)) {
                foreach ($v as $k => $x) {
                    $seen[] = (string) $k;
                    $walk($x);
                }
            }
        };
        $walk(json_decode($r['Body'], true));
        foreach (['owner', 'owner_type', 'owner_id', 'owner_mundane_id', 'author', 'updated_by', 'last_edited', 'can_transfer'] as $bad) {
            $this->assertNotContains($bad, $seen, $bad);
        }
        $priv = $this->completeOrgGame('park', $o['A'], $o['Au'], ['title' => 'BGLTEST export private']);
        $this->assertSame(0, BattleGameExport::build($priv, $o['OA'], null, 'json')['Status']);
        $this->assertSame(1, BattleGameExport::build($priv, $o['Mem'], null, 'json')['Status']);
    }

    public function testRunnerPayloadOnlyForThoseWhoSeeThePrivateGame(): void
    {
        $o = $this->o;
        $g = $this->completeOrgGame('park', $o['A'], $o['Au'], ['title' => 'BGLTEST runner']);
        $this->assertSame(0, $this->bg()->get($g, $o['OA'])['Status']);
        $this->assertSame(1, $this->bg()->get($g, $o['Mem'])['Status']);
        $game = $this->bg()->get($g, $o['OA'])['Game'];
        $payload = BattleGameRunner::payload($game);
        $this->assertIsArray($payload);
    }

    public function testCollectionsHoldAPrivateOrgGameOnlyForItsKeepers(): void
    {
        $o = $this->o;
        $g = $this->completeOrgGame('park', $o['A'], $o['Au'], ['title' => 'BGLTEST coll game']);
        $c = new BattleGameCollection();
        $mine = $c->create($o['OA'], 'BGLTEST OA list', '');
        $this->assertSame(0, $mine['Status'], json_encode($mine));
        $this->assertSame(0, $c->add($o['OA'], $mine['CollectionId'], $g)['Status']);
        $got = $c->get($mine['CollectionId'], $o['OA']);
        $this->assertSame([$g], array_column($got['Items'], 'id'));
        $theirs = $c->create($o['Mem'], 'BGLTEST Mem list', '');
        $this->assertSame(1, $c->add($o['Mem'], $theirs['CollectionId'], $g)['Status'], 'a member cannot see the private park game');
    }

    public function testPlansShowAPrivateOrgGameOnlyToItsKeepers(): void
    {
        $o = $this->o;
        $g = $this->completeOrgGame('park', $o['A'], $o['Au'], ['title' => 'BGLTEST plan game']);
        $p = new BattleGamePlan();
        $made = $p->create($o['OA'], 'BGLTEST plan', $o['A'], null, true);
        if ($made['Status'] !== 0) {
            $this->markTestSkipped('plans unavailable: ' . json_encode($made));
        }
        $id = (int) $made['PlanId'];
        $saved = $p->itemsSave($o['OA'], $id, [['game_id' => $g, 'minutes' => 20]]);
        $this->assertSame(0, $saved['Status'], json_encode($saved));
        $json = json_encode($p->get($id, $o['OA']));
        $this->assertStringContainsString('BGLTEST plan game', $json);
        // A shared plan is read by the park's officers; the kingdom officer manages the park's game too.
        $this->assertStringContainsString('BGLTEST plan game', json_encode($p->get($id, $o['OK'])));
        $this->assertSame(1, $p->get($id, $o['Mem'])['Status'], 'a member who cannot log play at the park does not read the plan');
        // Adding the game to a plan needs the right to see it.
        $mem = $p->create($o['Mem'], 'BGLTEST mem plan', $o['A'], null, false);
        if ($mem['Status'] === 0) {
            $this->assertSame(1, $p->itemsSave($o['Mem'], (int) $mem['PlanId'], [['game_id' => $g]])['Status']);
        }
    }

    public function testPitchIsEditedByKeepersWithAnOrgAwareRefusal(): void
    {
        $o = $this->o;
        $org = $this->completeOrgGame('park', $o['A'], $o['Au'], ['title' => 'BGLTEST pitch org', 'visibility' => 'public']);
        $per = $this->completeGame($o['Au'], ['title' => 'BGLTEST pitch own', 'visibility' => 'public']);
        $pi = new BattleGamePitch();
        try {
            $this->assertSame(0, $pi->save($o['OA'], $org, 'Come play.', 'Teach it.')['Status']);
            $this->assertSame(0, $pi->save($o['OA'], $org, '', '')['Status']);
            $r = $pi->save($o['Mem'], $org, 'x', 'y');
            $this->assertSame([3, "Only the game's keepers can change this."], [$r['Status'], $r['Error']]);
            $this->assertSame(3, $pi->save($o['Au'], $org, 'x', 'y')['Status'], 'the author lost the keys when the park took the game');
            $r = $pi->save($o['Mem'], $per, 'x', 'y');
            $this->assertSame([3, "Only the game's owner can change this."], [$r['Status'], $r['Error']]);
        } finally {
            $this->pdo->exec('DELETE FROM ork_battlegame_pitch WHERE battlegame_id IN (' . (int) $org . ',' . (int) $per . ')');
        }
    }
}

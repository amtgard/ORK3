<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Recommendations written in another kingdom, in the Court Planner. A rec keeps the
 * kingdomaward row of the kingdom the player was in, so a player who transferred, or
 * whose principality formed since, had every older rec refused with "That award
 * belongs to a different kingdom". They now plan on this kingdom's own row of the same
 * award (Award::kingdom_counterparts), including the archery ladder, which kingdoms
 * run as Hunter, Marksman, Sharpshooter or Archer.
 *
 * The curated ladder ids are production ids. A sandbox without them gets rows created
 * under those ids; a database that has them uses the real ones.
 */
final class CourtOtherKingdomRecTest extends TestCase
{
    private const ROSE         = 21;
    private const CUSTOM_AWARD = 94;
    private const HUNTER       = 6403; // Northern Lights
    private const MARKSMAN     = 7084; // Winter's Edge
    private const ARCHERY      = [
        7070 => 'Order of the Archer', 6576 => 'Order of the Archer',
        6403 => 'Order of the Hunter', 6771 => 'Order of the Hunter', 7249 => 'Order of the Hunter',
        7277 => 'Order of the Hunter', 7513 => 'Order of the Hunter',
        6311 => 'Order of the Marksman', 7084 => 'Order of the Marksman',
        7273 => 'Order of the Marksman', 7531 => 'Order of the Marksman',
        7055 => 'Order of the Sharpshooter',
    ];

    private CourtFixture $fx;
    /** @var list<int> */
    private array $createdKaIds = [];
    /** @var list<int> */
    private array $players = [];
    /** Where the recs were written, and where the players are now. */
    private int $old = 0;
    private int $home = 0;
    private int $park = 0;
    private array $officer = [];

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->fx = CourtFixture::create();
        unset($_SESSION['is_authorized_mundane_id']);

        $first      = $this->fx->firstKingdomId();
        $this->old  = $this->ladderRow(self::HUNTER, 'Order of the Hunter', $this->fx->otherKingdomId($first));
        $this->home = $this->ladderRow(self::MARKSMAN, 'Order of the Marksman', $first);
        $this->assertNotSame($this->old, $this->home);
        $this->park    = $this->fx->firstParkId($this->home);
        $this->officer = $this->fx->createPlayerWithToken('ok-officer', $this->home, $this->park);
        $this->players[] = (int) $this->officer['mundane_id'];
        $this->fx->insertScopedAuth($this->officer['mundane_id'], 0, $this->home, 'create');
        unset($_SESSION['is_authorized_mundane_id']);
    }

    protected function tearDown(): void
    {
        if (isset($this->fx)) {
            if ($this->players) {
                $this->fx->pdo()->exec('DELETE FROM ' . DB_PREFIX . 'awards WHERE mundane_id IN (' . implode(',', $this->players) . ')');
            }
            $this->fx->cleanup();
            if ($this->createdKaIds) {
                $this->fx->pdo()->exec('DELETE FROM ' . DB_PREFIX . 'kingdomaward WHERE kingdomaward_id IN (' . implode(',', $this->createdKaIds) . ')');
            }
        }
        unset($_SESSION['is_authorized_mundane_id']);
    }

    /** The kingdom that has ladder row $kaId, creating the row in $kingdomId if it is missing. */
    private function ladderRow(int $kaId, string $name, int $kingdomId): int
    {
        $found = (int) $this->fx->pdo()->query('SELECT kingdom_id FROM ' . DB_PREFIX . 'kingdomaward WHERE kingdomaward_id = ' . $kaId)->fetchColumn();
        if ($found > 0) {
            return $found;
        }
        $this->fx->pdo()->prepare('INSERT INTO ' . DB_PREFIX . 'kingdomaward (kingdomaward_id, kingdom_id, award_id, name) VALUES (?, ?, 0, ?)')
            ->execute([$kaId, $kingdomId, $name]);
        $this->createdKaIds[] = $kaId;

        return $kingdomId;
    }

    private function catalogKa(int $kingdomId, int $awardId): int
    {
        $id = (int) ($this->fx->kingdomAwardFor($kingdomId, $awardId)['kingdomaward_id'] ?? 0);

        return $id > 0 ? $id : $this->fx->createKingdomAward($kingdomId, $awardId, 'catalog-' . $awardId);
    }

    private function recipient(string $tag): int
    {
        return $this->players[] = (int) $this->fx->createPlayer('ok-' . $tag, $this->home, $this->park)['mundane_id'];
    }

    private function add(int $court, int $player, int $kaId, int $rank, int $recId): array|false
    {
        return (new \Court())->addAward($court, $this->home, $player, $kaId, $rank, $recId, 0, '', '', true, (int) $this->officer['mundane_id']);
    }

    /** @return list<array<string, mixed>> this player's rows in the Add from Recs list */
    private function pending(int $court, int $player): array
    {
        unset($_SESSION['is_authorized_mundane_id']);
        $rows = (new \Court())->getPendingRecommendations($this->home, $this->park, (int) $this->officer['mundane_id'], $court, (string) $this->officer['token']);

        return array_values(array_filter($rows, static fn ($r) => $r['MundaneId'] === $player));
    }

    public function testACatalogAwardMovesToThisKingdomsRow(): void
    {
        $oldKa  = $this->catalogKa($this->old, self::ROSE);
        $ownKa  = $this->catalogKa($this->home, self::ROSE);
        $player = $this->recipient('rose');
        $rec    = $this->fx->createRecommendation($player, $oldKa, self::ROSE, ['rank' => 3]);
        $court  = $this->fx->createCourt(['kingdom_id' => $this->home]);

        $this->assertSame($ownKa, $this->pending($court, $player)[0]['KingdomAwardId']);

        // A planner tab opened before the fix still posts the rec's own row.
        $line = $this->add($court, $player, $oldKa, 3, $rec);
        $this->assertIsArray($line);
        $saved = $this->fx->fetchAward((int) $line['CourtAwardId']);
        $this->assertSame($ownKa, (int) $saved['kingdomaward_id']);
        $this->assertSame($rec, (int) $saved['recommendations_id']);
        $this->assertSame(3, (int) $saved['rank']);
    }

    public function testArcheryAwardsAreInterchangeable(): void
    {
        $fallback = $this->old;
        foreach (self::ARCHERY as $kaId => $name) {
            $this->assertContains($kaId, Award::pseudoLadderKingdomAwardIds(), "$name ($kaId)");
            if ($kaId !== self::MARKSMAN) {
                $this->ladderRow($kaId, $name, $fallback);
            }
        }
        $own = Ork3::$Lib->award->kingdom_counterparts(array_keys(self::ARCHERY), $this->home);
        foreach (self::ARCHERY as $kaId => $name) {
            $this->assertSame(self::MARKSMAN, $own[$kaId]['KingdomAwardId'] ?? 0, "$name ($kaId)");
        }

        $player = $this->recipient('hunter');
        $rec    = $this->fx->createRecommendation($player, self::HUNTER, 0, ['rank' => 2]);
        $court  = $this->fx->createCourt(['kingdom_id' => $this->home]);
        $row    = $this->pending($court, $player)[0];
        $this->assertSame('Order of the Marksman', $row['AwardName']);
        $this->assertSame('Order of the Hunter', $row['RecommendedAs']);
        $this->assertSame(self::MARKSMAN, $this->add($court, $player, self::HUNTER, 2, $rec)['KingdomAwardId'] ?? 0);
    }

    public function testAKingdomOriginalAwardMatchesByNameOnly(): void
    {
        $there  = $this->fx->createKingdomAward($this->old, 0, 'Order of the Test Lantern');
        $here   = $this->fx->createKingdomAward($this->home, self::CUSTOM_AWARD, 'Order of the Test Lantern');
        $absent = $this->fx->createKingdomAward($this->old, 0, 'Order of the Test Nowhere');
        $own    = Ork3::$Lib->award->kingdom_counterparts([$there, $absent], $this->home);
        $this->assertSame($here, $own[$there]['KingdomAwardId'] ?? 0);
        $this->assertArrayNotHasKey($absent, $own);

        // Two rows of that name: no way to tell which, so neither.
        $this->fx->createKingdomAward($this->home, 0, 'Order of the Test Lantern');
        $this->assertSame([], Ork3::$Lib->award->kingdom_counterparts([$there], $this->home));
    }

    public function testAnAwardWithNoCounterpartIsStillRefused(): void
    {
        $player = $this->recipient('none');
        $court  = $this->fx->createCourt(['kingdom_id' => $this->home]);
        $absent = $this->fx->createKingdomAward($this->old, 0, 'Order of the Test Nowhere');
        $rec    = $this->fx->createRecommendation($player, $absent, 0, ['rank' => 0]);
        $this->assertFalse($this->add($court, $player, $absent, 0, $rec));

        $custom = $this->catalogKa($this->old, self::CUSTOM_AWARD);
        $this->catalogKa($this->home, self::CUSTOM_AWARD);
        $this->fx->pdo()->exec('UPDATE ' . DB_PREFIX . "kingdomaward SET name = 'Custom Award' WHERE kingdomaward_id = " . $custom . " AND name LIKE '%catalog-%'");
        $name = (new \Court())->kingdomAwardName($custom);
        if (strcasecmp($name, 'Custom Award') === 0) {
            $rec = $this->fx->createRecommendation($player, $custom, self::CUSTOM_AWARD, ['rank' => 0]);
            $this->assertFalse($this->add($court, $player, $custom, 0, $rec));
        }
    }

    public function testAnotherKingdomsAwardNeedsTheRecThatNamesIt(): void
    {
        $player = $this->recipient('idor');
        $court  = $this->fx->createCourt(['kingdom_id' => $this->home]);
        $oldKa  = $this->catalogKa($this->old, self::ROSE);
        $rec    = $this->fx->createRecommendation($player, self::HUNTER, 0, ['rank' => 1]);
        $this->assertFalse($this->add($court, $player, $oldKa, 1, 0), 'no rec');
        $this->assertFalse($this->add($court, $player, $oldKa, 1, $rec), 'a rec for something else');
        $this->assertFalse($this->add($court, $this->recipient('idor2'), self::HUNTER, 1, $rec), 'another player\'s rec');
    }

    public function testOldAndNewRecsAreOneHonor(): void
    {
        $player = $this->recipient('pair');
        $court  = $this->fx->createCourt(['kingdom_id' => $this->home]);
        $r1     = $this->fx->createRecommendation($player, self::HUNTER, 0, ['rank' => 4, 'date_recommended' => '2026-01-01']);
        $r2     = $this->fx->createRecommendation($player, self::MARKSMAN, 0, ['rank' => 4, 'date_recommended' => '2026-06-01']);

        $rows = $this->pending($court, $player);
        $this->assertCount(1, $rows);
        $this->assertSame(2, $rows[0]['SupportCount']);
        $this->assertSame($r1, $rows[0]['RecommendationsId']);

        $a = $this->add($court, $player, self::HUNTER, 4, $r1);
        $b = $this->add($court, $player, self::MARKSMAN, 4, $r2);
        $this->assertSame($a['CourtAwardId'], $b['CourtAwardId']);
        $this->assertTrue($b['AlreadyOnCourt']);
    }

    public function testGrantingTheLineClosesEveryRecForTheHonor(): void
    {
        $player = $this->recipient('close');
        $court  = $this->fx->createCourt(['kingdom_id' => $this->home]);
        $r1     = $this->fx->createRecommendation($player, self::HUNTER, 0, ['rank' => 4]);
        $r2     = $this->fx->createRecommendation($player, self::HUNTER, 0, ['rank' => 4]);
        $other  = $this->fx->createRecommendation($player, self::HUNTER, 0, ['rank' => 5]);
        $rose   = $this->fx->createRecommendation($player, $this->catalogKa($this->old, self::ROSE), self::ROSE, ['rank' => 4]);

        $line  = $this->add($court, $player, self::HUNTER, 4, $r1);
        $id    = (int) $line['CourtAwardId'];
        $c     = new \Court();
        $token = (string) $this->officer['token'];
        $this->assertTrue((bool) $c->stageAward($id, (int) $this->officer['mundane_id'], 'cited', 4));
        unset($_SESSION['is_authorized_mundane_id']);
        $res = $c->commitStagedAward($id, ['Token' => $token]);
        $this->assertSame('ok', $res['status'], json_encode($res));
        $this->assertSame('granted', $this->fx->fetchRecommendation($r1)['resolution'], 'the line\'s own rec');

        Ork3::$Lib->player->ResolveRecommendationCluster([
            'Token' => $token, 'MundaneId' => $player, 'KingdomAwardId' => self::MARKSMAN, 'Rank' => 4,
        ]);
        $this->assertSame('granted', $this->fx->fetchRecommendation($r2)['resolution'], 'its sibling');
        $this->assertSame(0, (int) $this->fx->fetchRecommendation($other)['deleted_by'], 'a higher rank stays open');
        $this->assertSame(0, (int) $this->fx->fetchRecommendation($rose)['deleted_by'], 'another award stays open');
    }

    public function testAGrantFromTheOldRecClosesTheCourtLine(): void
    {
        $player = $this->recipient('recon');
        $court  = $this->fx->createCourt(['kingdom_id' => $this->home]);
        $line   = (int) $this->add($court, $player, self::MARKSMAN, 4, 0)['CourtAwardId'];
        $rec    = $this->fx->createRecommendation($player, self::HUNTER, 0, ['rank' => 4]);
        $award  = $this->fx->createLedgerAward($player, self::HUNTER, 0, 4);

        (new \Court())->reconcileGrantForRecommendation($rec, $award, 0, 4, $player, self::HUNTER, 'leave', (int) $this->officer['mundane_id']);
        $this->assertSame('given', $this->fx->fetchAward($line)['status']);
    }

    public function testTheSmartGridOffersTheRec(): void
    {
        $player = $this->recipient('grid');
        $rec    = $this->fx->createRecommendation($player, $this->catalogKa($this->old, self::ROSE), self::ROSE, ['rank' => 1]);
        unset($_SESSION['is_authorized_mundane_id']);
        $state = (new \Court())->getSmartGridState($this->home, $this->park, 0, (int) $this->officer['mundane_id'], (string) $this->officer['token'], true);
        $rows  = array_column($state['Recs'], 'KingdomAwardId', 'RecommendationsId');
        $this->assertSame($this->catalogKa($this->home, self::ROSE), $rows[$rec] ?? 0);
    }
}

<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Support/BeltlineFixture.php';

/** Spec §11 row 32: promotions (Knight, Paragon, Master grants) never touch beltline links. */
final class BeltlinePromotionTest extends TestCase
{
    private BeltlineFixture $f;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        unset($_SESSION['is_authorized_mundane_id']);
        Legend::clearMemo();
        $this->f = BeltlineFixture::create();
        if ($this->f->ka(16) === 0 || $this->f->ka(203) === 0) {
            $this->markTestSkipped('Sandbox kingdom lacks belt title kingdom awards.');
        }
    }

    protected function tearDown(): void
    {
        unset($_SESSION['is_authorized_mundane_id']);
        if (isset($this->f)) {
            $this->f->cleanup();
        }
    }

    /** @return array{0:int,1:int,2:int} sponsor, associate, awards_id of a confirmed link */
    private function link(int $sponsorAward, int $kaId): array
    {
        $k = $this->f->player('pk');
        $this->f->grant($k, $sponsorAward);
        $p = $this->f->player('pp');
        $r = Beltline::request($k, 'associate', $p, $kaId, '2019-05-01', '');
        $this->assertSame(0, $r['Status'], json_encode($r));
        $c = Beltline::confirm($p, $r['Request']['RequestId']);
        $this->assertSame(0, $c['Status'], json_encode($c));

        return [$k, $p, (int) $this->f->requestRow($r['Request']['RequestId'])['awards_id']];
    }

    private function relationships(string $mode): array
    {
        $req = ['KingdomId' => $this->f->kingdom];
        if ($mode !== '') {
            $req['Mode'] = $mode;
        }

        return (new Report())->BeltlineData($req);
    }

    private function assertLinkIntact(array $before, int $id, int $k, int $p): void
    {
        $after = $this->f->awardRow($id);
        foreach (['awards_id', 'mundane_id', 'given_by_id', 'revoked', 'revocation', 'date'] as $col) {
            $this->assertSame((string) $before[$col], (string) $after[$col], $col);
        }
        $this->assertSame('0', (string) $after['revoked']);
        $this->assertSame($k, (int) Beltline::forPlayer($p)['Peers'][0]['PeerId']);
    }

    public function test_squire_link_survives_knight_paragon_and_master_grants(): void
    {
        [$k, $p, $id] = $this->link($this->f->awardIdFor('Knight'), $this->f->ka(16));
        $before = $this->f->awardRow($id);

        foreach (['Knight', 'Paragon', 'Master'] as $rank) {
            $this->f->grant($p, $this->f->awardIdFor($rank), 0, '2022-01-01');
            $this->assertLinkIntact($before, $id, $k, $p);
        }
        $rels = array_values(array_filter(
            $this->relationships('')['Relationships'],
            static fn (array $r): bool => (int) $r['RecipientId'] === $p
        ));
        $this->assertCount(1, $rels);
        $this->assertSame($k, (int) $rels[0]['GiverId']);
        $this->assertContains($p, array_map('intval', $this->relationships('')['AllKnightIds']));
    }

    public function test_apprentice_link_survives_paragon_grant(): void
    {
        [$k, $p, $id] = $this->link($this->f->awardIdFor('Paragon'), $this->f->ka(203));
        $before = $this->f->awardRow($id);
        $this->f->grant($p, $this->f->awardIdFor('Paragon'), 0, '2022-01-01');
        $this->assertLinkIntact($before, $id, $k, $p);
        $rels = array_values(array_filter(
            $this->relationships('Paragon')['Relationships'],
            static fn (array $r): bool => (int) $r['RecipientId'] === $p
        ));
        $this->assertCount(1, $rels);
        $this->assertSame($k, (int) $rels[0]['GiverId']);
        $this->assertContains($p, array_map('intval', $this->relationships('Paragon')['AllKnightIds']));
    }

    public function test_real_officer_add_award_knight_leaves_link_unchanged(): void
    {
        [$k, $p, $id] = $this->link($this->f->awardIdFor('Knight'), $this->f->ka(16));
        $before = $this->f->awardRow($id);
        // A park officer with CREATE (what AddAward demands over the recipient's park).
        $officer = $this->f->legend->addPlayer($this->f->park, 'pofficer')['mundane_id'];
        $this->f->pdo()->prepare(
            'INSERT INTO ' . DB_PREFIX . 'authorization (mundane_id, park_id, kingdom_id, event_id, unit_id, role) VALUES (?, ?, 0, 0, 0, ?)'
        )->execute([$officer, $this->f->park, AUTH_CREATE]);
        $token = $this->f->legend->addSession($officer);
        unset($_SESSION['is_authorized_mundane_id']);

        $r = (new Player())->AddAward([
            'Token' => $token, 'RecipientId' => $p, 'AwardId' => $this->f->awardIdFor('Knight'), 'KingdomAwardId' => 0,
            'Date' => date('Y-m-d'), 'ParkId' => $this->f->park, 'KingdomId' => 0, 'EventId' => 0,
            'GivenById' => 0, 'Rank' => 0, 'Note' => '', 'CustomName' => '',
        ]);
        $this->assertSame(0, (int) $r['Status'], json_encode($r));
        $this->assertLinkIntact($before, $id, $k, $p);
        $this->assertContains($p, array_map('intval', $this->relationships('')['AllKnightIds']));
    }
}

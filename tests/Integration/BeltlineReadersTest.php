<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Support/BeltlineFixture.php';

/** Read surfaces: Player::GetBeltlineForPlayer, Beltline::forPlayer and Report::BeltlineData (spec §11 rows 6, 11, 12, 18). */
final class BeltlineReadersTest extends TestCase
{
    private BeltlineFixture $f;
    /** @var list<int> temp kingdomaward rows to delete */
    private array $tempKa = [];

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
            foreach ($this->tempKa as $id) {
                $this->f->pdo()->exec('DELETE FROM ' . DB_PREFIX . 'kingdomaward WHERE kingdomaward_id = ' . (int) $id);
            }
        }
    }

    private function knight(): int
    {
        $k = $this->f->player('rk');
        $this->f->grant($k, $this->f->awardIdFor('Knight'));

        return $k;
    }

    /** @return array<string, mixed> */
    private function peersFor(int $p): array
    {
        $token = $this->f->legend->addSession($p);
        unset($_SESSION['is_authorized_mundane_id']);

        return (new Player())->GetBeltlineForPlayer(['Token' => $token, 'MundaneId' => $p]);
    }

    private function relationships(string $mode): array
    {
        $req = ['KingdomId' => $this->f->kingdom];
        if ($mode !== '') {
            $req['Mode'] = $mode;
        }
        $r = (new Report())->BeltlineData($req);

        return $r['Relationships'];
    }

    private function relFor(array $rels, int $recipient): array
    {
        return array_values(array_filter($rels, static fn (array $r): bool => (int) $r['RecipientId'] === $recipient));
    }

    public function test_pending_request_is_invisible_in_both_directions(): void
    {
        $k = $this->knight();
        $p = $this->f->player('rp');
        $this->assertSame(0, Beltline::request($k, 'associate', $p, $this->f->ka(16), '2019-05-01', '')['Status']);
        $r2 = $this->f->player('rq');
        $this->assertSame(0, Beltline::request($r2, 'peer', $k, $this->f->ka(16), '2019-05-01', '')['Status']);
        foreach ([$k, $p, $r2] as $who) {
            $bl = Beltline::forPlayer($who);
            $this->assertSame([], $bl['Peers']);
            $this->assertSame([], $bl['Associates']);
        }
        $this->assertSame([], $this->peersFor($p)['Peers']);
        $this->assertSame([], $this->peersFor($k)['Associates']);
        $this->assertSame([], $this->relFor($this->relationships(''), $p));
        $this->assertSame([], $this->relFor($this->relationships(''), $r2));
    }

    public function test_confirmed_link_shape_and_sponsor_view(): void
    {
        $k = $this->knight();
        $p = $this->f->player('rp');
        $id = Beltline::request($k, 'associate', $p, $this->f->ka(16), '2019-05-01', '')['Request']['RequestId'];
        $this->assertSame(0, Beltline::confirm($p, $id)['Status']);
        $awardsId = (int) $this->f->requestRow($id)['awards_id'];

        $peers = $this->peersFor($p)['Peers'];
        $this->assertCount(1, $peers);
        foreach (['AwardsId', 'PeerId', 'Persona', 'TitleName', 'Peerage', 'Date'] as $key) {
            $this->assertArrayHasKey($key, $peers[0]);
        }
        $this->assertSame($awardsId, (int) $peers[0]['AwardsId']);
        $this->assertSame($k, (int) $peers[0]['PeerId']);
        $this->assertSame('Squire', $peers[0]['Peerage']);

        $mine = $this->peersFor($k);
        $this->assertCount(1, $mine['Associates']);
        $this->assertSame($p, (int) $mine['Associates'][0]['RecipientId']);
        $this->assertCount(1, $mine['MyAssociates']);

        // A second association with the same person is still one MyAssociates entry.
        $this->f->grant($p, 14, $k);
        $mine = $this->peersFor($k);
        $this->assertCount(2, $mine['Associates']);
        $this->assertCount(1, $mine['MyAssociates']);
    }

    public function test_non_title_203_award_is_not_a_peer_anywhere(): void
    {
        $this->f->pdo()->exec(
            'INSERT INTO ' . DB_PREFIX . 'kingdomaward (is_title, title_class, kingdom_id, award_id, is_ladder, name, reign_limit, month_limit)
             VALUES (0, 0, ' . (int) $this->f->kingdom . ", 203, 0, 'Test Nontitle Apprentice', 0, 0)"
        );
        $kaId = (int) $this->f->pdo()->lastInsertId();
        $this->tempKa[] = $kaId;

        $k = $this->f->player('rk');
        $p = $this->f->player('rp');
        $this->f->grant($p, 203, $k, '2020-01-01', $kaId);

        $this->assertSame([], Beltline::forPlayer($p)['Peers']);
        $this->assertSame([], Beltline::forPlayer($k)['Associates']);
        $view = $this->peersFor($p);
        $this->assertSame([], $view['Peers']);
        $this->assertSame([], array_values(array_filter($view['Titles'], static fn (array $t): bool => $t['Peerage'] === 'Apprentice')));
        $this->assertSame([], $this->relFor($this->relationships('Paragon'), $p));
    }

    public function test_legacy_woman_at_arms_custom_award_reads_as_man_at_arms(): void
    {
        $k = $this->knight();
        $p = $this->f->player('rp');
        $customAward = (int) $this->f->pdo()->query('SELECT award_id FROM ' . DB_PREFIX . "award WHERE name = 'Custom Award' ORDER BY award_id LIMIT 1")->fetchColumn();
        if ($customAward === 0 || $this->f->ka($customAward, false) === 0) {
            $this->markTestSkipped('Sandbox kingdom has no Custom Award line.');
        }
        $id = $this->f->grant($p, $customAward, $k, '2018-01-01', $this->f->ka($customAward, false));
        $this->f->pdo()->exec('UPDATE ' . DB_PREFIX . "awards SET custom_name = 'Woman at Arms' WHERE awards_id = " . $id);

        $peers = Beltline::forPlayer($p)['Peers'];
        $this->assertCount(1, $peers);
        $this->assertSame('Man-At-Arms', $peers[0]['Peerage']);
        $this->assertSame($k, (int) $peers[0]['PeerId']);
    }

    public function test_revoked_link_leaves_every_surface_including_both_explorers(): void
    {
        $k = $this->knight();
        $p = $this->f->player('rp');
        $a = $this->f->player('ra');
        $this->f->grant($p, 16, $k);
        $apprentice = $this->f->grant($a, 203, $k, '2020-01-01', $this->f->ka(203));
        $knightLink = (int) $this->f->pdo()->query('SELECT MAX(awards_id) FROM ' . DB_PREFIX . 'awards WHERE mundane_id = ' . $p)->fetchColumn();
        $this->assertCount(1, $this->relFor($this->relationships(''), $p));
        $this->assertCount(1, $this->relFor($this->relationships('Paragon'), $a));

        $this->f->revoke($knightLink);
        $this->f->revoke($apprentice);

        $this->assertSame([], Beltline::forPlayer($p)['Peers']);
        $this->assertSame([], $this->peersFor($k)['Associates']);
        $this->assertSame([], $this->relFor($this->relationships(''), $p));
        $this->assertSame([], $this->relFor($this->relationships('Paragon'), $a));
    }
}

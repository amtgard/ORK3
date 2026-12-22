<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Support/BeltlineFixture.php';

final class BeltlineEndTest extends TestCase
{
    private BeltlineFixture $f;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        Legend::clearMemo();
        $this->f = BeltlineFixture::create();
        if ($this->f->ka(16) === 0 || $this->f->ka(203) === 0 || $this->f->ka(14) === 0 || $this->f->ka(15) === 0) {
            $this->markTestSkipped('Sandbox kingdom lacks belt title kingdom awards.');
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->f)) {
            $this->f->cleanup();
        }
    }

    /** A Knight sponsor and a plain associate. */
    private function knightAndPlayer(): array
    {
        $k = $this->f->player('bk');
        $this->f->grant($k, $this->f->awardIdFor('Knight'));

        return [$k, $this->f->player('bp')];
    }

    /** @return array{0:int,1:int,2:int} sponsor, associate, awards id of a confirmed Squire link */
    private function squireLink(): array
    {
        [$k, $p] = $this->knightAndPlayer();
        $id = $this->f->grant($p, 16, $k);

        return [$k, $p, $id];
    }

    public function test_associate_relinquishes(): void
    {
        [$k, $p, $id] = $this->squireLink();
        $e = Beltline::end($p, $id);
        $this->assertSame(0, $e['Status'], json_encode($e));
        $this->assertSame('recipient', $e['Side']);
        $this->assertSame('Relinquished by recipient', $e['Reason']);
        $row = $this->f->awardRow($id);
        $this->assertSame('1', (string) $row['revoked']);
        $this->assertSame('0', (string) $row['mundane_id']);
        $this->assertSame((string) $p, (string) $row['stripped_from']);
        $this->assertSame((string) $p, (string) $row['revoked_by_id']);
        $this->assertSame((string) $this->f->pdo()->query('SELECT CURDATE()')->fetchColumn(), $row['revoked_at']);
        $this->assertSame('Relinquished by recipient', $row['revocation']);
        $this->assertCount(1, $this->f->notices($k, 'beltline_relinquished'));
        $this->assertSame(1, $this->f->legend->count('danger_audit', "method_call = 'Beltline::end'"));
    }

    public function test_sponsor_releases(): void
    {
        [$k, $p, $id] = $this->squireLink();
        $e = Beltline::end($k, $id);
        $this->assertSame(0, $e['Status'], json_encode($e));
        $this->assertSame('sponsor', $e['Side']);
        $this->assertSame('Released by sponsor', $e['Reason']);
        $this->assertSame((string) $k, (string) $this->f->awardRow($id)['revoked_by_id']);
        $this->assertCount(1, $this->f->notices($p, 'beltline_released'));
    }

    public function test_lords_page_can_be_ended_by_either(): void
    {
        [$k, $p] = $this->knightAndPlayer();
        $a = $this->f->grant($p, 13, $k);
        $this->assertSame(0, Beltline::end($p, $a)['Status']);
        $q = $this->f->player('bq');
        $b = $this->f->grant($q, 13, $k);
        $this->assertSame(0, Beltline::end($k, $b)['Status']);
    }

    public function test_refusals(): void
    {
        [$k, $p, $id] = $this->squireLink();
        $stranger = $this->f->player('bs');
        $e = Beltline::end($stranger, $id);
        $this->assertSame(3, $e['Status']);
        $this->assertSame('not_yours', $e['Code']);
        $knighted = $this->f->grant($p, $this->f->awardIdFor('Knight'), $k);
        $this->assertSame('not_association', Beltline::end($p, $knighted)['Code']);
        $this->assertSame(0, Beltline::end($p, $id)['Status']);
        $this->assertSame('already_ended', Beltline::end($p, $id)['Code']);
        $this->assertSame('not_found', Beltline::end($p, 999999999)['Code']);
    }

    public function test_legend_party_refused(): void
    {
        [$k, $p, $id] = $this->squireLink();
        $this->f->setFlag($k, 'is_legend', 1);
        $e = Beltline::end($p, $id);
        $this->assertSame(3, $e['Status']);
        $this->assertSame('legend', $e['Code']);
        $this->f->setFlag($k, 'is_legend', 0);
        $this->f->setFlag($p, 'is_legend', 1);
        $this->assertSame('legend', Beltline::end($k, $id)['Code']);
    }

    public function test_ended_link_disappears_and_reactivates(): void
    {
        [$k, $p, $id] = $this->squireLink();
        $this->assertCount(1, Beltline::forPlayer($p)['Peers']);
        $this->assertCount(1, Beltline::forPlayer($k)['Associates']);
        $this->assertSame(0, Beltline::end($p, $id)['Status']);
        $this->assertSame([], Beltline::forPlayer($p)['Peers']);
        $this->assertSame([], Beltline::forPlayer($k)['Associates']);

        $rep = (new Report())->BeltlineData(['KingdomId' => $this->f->kingdom]);
        foreach ($rep['Relationships'] ?? [] as $rel) {
            $this->assertNotSame($p, (int) ($rel['RecipientId'] ?? 0));
        }

        $officer = $this->f->legend->addParkOfficer($this->f->park);
        $token = $this->f->legend->addSession($officer);
        unset($_SESSION['is_authorized_mundane_id']);
        $revoked = (new Player())->GetRevokedAwardsForPlayer(['Token' => $token, 'MundaneId' => $p]);
        $found = false;
        foreach (array_merge($revoked['RevokedAwards'] ?? [], $revoked['RevokedTitles'] ?? []) as $row) {
            if ((int) $row['AwardsId'] === $id) {
                $found = true;
                $this->assertSame('Relinquished by recipient', $row['Revocation'] ?? $row['revocation'] ?? $row['Reason'] ?? null, json_encode($row));
            }
        }
        $this->assertTrue($found, 'revoked row listed for officers: ' . json_encode($revoked));

        unset($_SESSION['is_authorized_mundane_id']);
        $this->f->legend->addAuthorization($officer, ['park_id' => $this->f->park], AUTH_CREATE);
        $re = (new Player())->ReactivateAward(['Token' => $token, 'AwardsId' => $id]);
        $this->assertSame(0, $re['Status'], json_encode($re));
        $row = $this->f->awardRow($id);
        $this->assertSame('0', (string) $row['revoked']);
        $this->assertSame((string) $p, (string) $row['mundane_id']);
        $this->assertSame('', $row['revocation']);
        $this->assertCount(1, Beltline::forPlayer($p)['Peers']);
    }

    public function test_for_player_shapes(): void
    {
        [$k, $p, $id] = $this->squireLink();
        $peer = Beltline::forPlayer($p)['Peers'][0];
        $this->assertSame(['AwardsId', 'PeerId', 'Persona', 'TitleName', 'Peerage', 'Date'], array_keys($peer));
        $this->assertSame($id, $peer['AwardsId']);
        $this->assertSame($k, $peer['PeerId']);
        $this->assertSame('Squire', $peer['Peerage']);
        $assoc = Beltline::forPlayer($k)['Associates'][0];
        $this->assertSame(['AwardsId', 'RecipientId', 'Persona', 'TitleName', 'Peerage', 'Date'], array_keys($assoc));
        $this->assertSame($p, $assoc['RecipientId']);
    }
}

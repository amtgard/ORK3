<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Support/BeltlineFixture.php';

/** Spec §6.9 / §11 row 20: Player::MergePlayer re-homes beltline requests via Beltline::onMerge. */
final class BeltlineMergeTest extends TestCase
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
        if ($this->f->ka(16) === 0 || $this->f->ka(14) === 0) {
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

    public function test_merge_withdraws_pending_and_rehomes_confirmed(): void
    {
        $a = $this->f->player('ma');
        $b = $this->f->player('mb');
        $k1 = $this->f->player('mk1');
        $k2 = $this->f->player('mk2');
        $this->f->grant($k1, $this->f->awardIdFor('Knight'));
        $this->f->grant($k2, $this->f->awardIdFor('Knight'));

        // Confirmed link: k1 sponsors $a (Squire).
        $r1 = Beltline::request($k1, 'associate', $a, $this->f->ka(16), '2019-05-01', '');
        $this->assertSame(0, $r1['Status'], json_encode($r1));
        $this->assertSame(0, Beltline::confirm($a, $r1['Request']['RequestId'])['Status']);
        $confirmedId = $r1['Request']['RequestId'];

        // Pending outgoing request from $a to k2 (Man-at-Arms).
        $r2 = Beltline::request($a, 'peer', $k2, $this->f->ka(14), '2019-06-01', '');
        $this->assertSame(0, $r2['Status'], json_encode($r2));
        $pendingId = $r2['Request']['RequestId'];
        $notice = $this->f->notices($k2, 'beltline_request')[0];

        $admin = $this->f->legend->addOrkAdmin($this->f->park);
        $token = $this->f->legend->addSession($admin);
        unset($_SESSION['is_authorized_mundane_id']);
        $res = (new Player())->MergePlayer(['Token' => $token, 'FromMundaneId' => $a, 'ToMundaneId' => $b]);
        $this->assertSame(0, (int) $res['Status'], json_encode($res));

        $pending = $this->f->requestRow($pendingId);
        $this->assertSame('withdrawn', $pending['status']);
        $this->assertNull($pending['pending_key']);
        $this->assertNotNull($this->f->legend->value('notification', 'dismissed_at', 'notification_id = ' . $notice['notification_id']));

        $confirmed = $this->f->requestRow($confirmedId);
        $this->assertSame('confirmed', $confirmed['status']);
        $this->assertSame((string) $b, (string) $confirmed['associate_id']);
        $this->assertSame((string) $k1, (string) $confirmed['sponsor_id']);
        $this->assertSame((string) $k1, (string) $confirmed['requested_by_id']);
        $this->assertSame((string) $b, (string) $this->f->awardRow((int) $confirmed['awards_id'])['mundane_id']);
        // The withdrawn row's requester was $a and now points at the survivor.
        $this->assertSame((string) $b, (string) $pending['requested_by_id']);
    }
}

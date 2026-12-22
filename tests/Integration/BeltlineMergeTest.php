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

    private function merge(int $from, int $to): void
    {
        $admin = $this->f->legend->addOrkAdmin($this->f->park);
        $token = $this->f->legend->addSession($admin);
        unset($_SESSION['is_authorized_mundane_id']);
        $res = (new Player())->MergePlayer(['Token' => $token, 'FromMundaneId' => $from, 'ToMundaneId' => $to]);
        $this->assertSame(0, (int) $res['Status'], json_encode($res));
    }

    private function knight(string $suffix): int
    {
        $k = $this->f->player($suffix);
        $this->f->grant($k, $this->f->awardIdFor('Knight'));

        return $k;
    }

    public function test_merge_repoints_third_party_pending_and_rehomes_confirmed(): void
    {
        $a = $this->f->player('ma');
        $b = $this->f->player('mb');
        $k1 = $this->knight('mk1');
        $k2 = $this->knight('mk2');

        // Confirmed link: k1 sponsors $a (Squire).
        $r1 = Beltline::request($k1, 'associate', $a, $this->f->ka(16), '2019-05-01', '');
        $this->assertSame(0, $r1['Status'], json_encode($r1));
        $this->assertSame(0, Beltline::confirm($a, $r1['Request']['RequestId'])['Status']);
        $confirmedId = $r1['Request']['RequestId'];

        // Pending outgoing request from $a to k2 (Man-at-Arms).
        $r2 = Beltline::request($a, 'peer', $k2, $this->f->ka(14), '2019-06-01', '');
        $this->assertSame(0, $r2['Status'], json_encode($r2));
        $outId = $r2['Request']['RequestId'];
        $outNoticeId = (int) $this->f->requestRow($outId)['notification_id'];

        // Pending incoming request to $a from k1 (Man-at-Arms): $a holds the notice.
        $r3 = Beltline::request($k1, 'associate', $a, $this->f->ka(14), '2019-07-01', '');
        $this->assertSame(0, $r3['Status'], json_encode($r3));
        $inId = $r3['Request']['RequestId'];
        $inNoticeId = (int) $this->f->requestRow($inId)['notification_id'];
        $this->assertGreaterThan(0, $inNoticeId);

        $this->merge($a, $b);

        // Re-pointed, still open, key rebuilt for the survivor, nobody's notice retired.
        $out = $this->f->requestRow($outId);
        $this->assertSame('pending', $out['status']);
        $this->assertSame((string) $b, (string) $out['associate_id']);
        $this->assertSame((string) $b, (string) $out['requested_by_id']);
        $this->assertStringStartsWith($k2 . ':' . $b . ':', (string) $out['pending_key']);
        $this->assertNull($this->f->legend->value('notification', 'dismissed_at', 'notification_id = ' . $outNoticeId));

        $in = $this->f->requestRow($inId);
        $this->assertSame('pending', $in['status']);
        $this->assertSame((string) $b, (string) $in['associate_id']);
        $this->assertSame((string) $k1, (string) $in['requested_by_id']);
        // The survivor now holds the notice and can answer the request.
        $this->assertSame((string) $b, (string) $this->f->legend->value('notification', 'mundane_id', 'notification_id = ' . $inNoticeId));
        $this->assertSame(1, Beltline::pendingIncomingCount($b));
        $this->assertSame(0, Beltline::confirm($b, $inId)['Status']);

        $confirmed = $this->f->requestRow($confirmedId);
        $this->assertSame('confirmed', $confirmed['status']);
        $this->assertSame((string) $b, (string) $confirmed['associate_id']);
        $this->assertSame((string) $k1, (string) $confirmed['sponsor_id']);
        $this->assertSame((string) $k1, (string) $confirmed['requested_by_id']);
        $this->assertSame((string) $b, (string) $this->f->awardRow((int) $confirmed['awards_id'])['mundane_id']);

        $this->assertSame(0, (int) $this->f->pdo()->query('SELECT COUNT(*) FROM ' . DB_PREFIX . "beltline_request WHERE sponsor_id = {$a} OR associate_id = {$a} OR requested_by_id = {$a}")->fetchColumn());
    }

    public function test_merge_withdraws_a_duplicate_and_tells_the_third_party(): void
    {
        $a = $this->f->player('ma');
        $b = $this->f->player('mb');
        $k = $this->knight('mk');

        $ra = Beltline::request($k, 'associate', $a, $this->f->ka(16), '2019-05-01', '');
        $rb = Beltline::request($k, 'associate', $b, $this->f->ka(16), '2019-05-01', '');
        $this->assertSame(0, $ra['Status'], json_encode($ra));
        $this->assertSame(0, $rb['Status'], json_encode($rb));
        $aNoticeId = (int) $this->f->requestRow($ra['Request']['RequestId'])['notification_id'];

        $this->merge($a, $b);

        $dup = $this->f->requestRow($ra['Request']['RequestId']);
        $this->assertSame('withdrawn', $dup['status']);
        $this->assertNull($dup['pending_key']);
        $this->assertSame((string) $b, (string) $dup['associate_id']);
        $this->assertNotNull($this->f->legend->value('notification', 'dismissed_at', 'notification_id = ' . $aNoticeId));
        $this->assertSame('pending', $this->f->requestRow($rb['Request']['RequestId'])['status']);

        $told = $this->f->notices($k, 'beltline_merged');
        $this->assertCount(1, $told);
        $this->assertStringContainsString('still open', (string) $told[0]['message']);
    }

    public function test_merge_deletes_requests_between_the_two_and_ends_their_association(): void
    {
        $a = $this->knight('ma');
        $b = $this->f->player('mb');

        // $a sponsors $b (Squire, confirmed) and has a pending Man-at-Arms request to $b.
        $r1 = Beltline::request($a, 'associate', $b, $this->f->ka(16), '2019-05-01', '');
        $this->assertSame(0, $r1['Status'], json_encode($r1));
        $this->assertSame(0, Beltline::confirm($b, $r1['Request']['RequestId'])['Status']);
        $awardsId = (int) $this->f->requestRow($r1['Request']['RequestId'])['awards_id'];
        $r2 = Beltline::request($a, 'associate', $b, $this->f->ka(14), '2019-06-01', '');
        $this->assertSame(0, $r2['Status'], json_encode($r2));
        $noticeId = (int) $this->f->requestRow($r2['Request']['RequestId'])['notification_id'];

        $this->merge($a, $b);

        $this->assertSame([], $this->f->requestRow($r1['Request']['RequestId']));
        $this->assertSame([], $this->f->requestRow($r2['Request']['RequestId']));
        $this->assertNotNull($this->f->legend->value('notification', 'dismissed_at', 'notification_id = ' . $noticeId));
        $this->assertSame(0, (int) $this->f->pdo()->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'beltline_request WHERE sponsor_id = associate_id')->fetchColumn());

        // The survivor is not left as their own Squire.
        $award = $this->f->awardRow($awardsId);
        $this->assertSame('1', (string) $award['revoked']);
        $this->assertSame('0', (string) $award['mundane_id']);
        $this->assertSame((string) $b, (string) $award['stripped_from']);
        $this->assertSame(Beltline::MERGED_REASON, $award['revocation']);
        $this->assertSame([], Beltline::forPlayer($b)['Peers']);
        $this->assertSame([], Beltline::forPlayer($b)['Associates']);
    }

    public function test_merge_expires_a_lapsed_request_instead_of_moving_it(): void
    {
        $a = $this->f->player('ma');
        $b = $this->f->player('mb');
        $k = $this->knight('mk');

        $r = Beltline::request($a, 'peer', $k, $this->f->ka(16), '2019-05-01', '');
        $this->assertSame(0, $r['Status'], json_encode($r));
        $id = $r['Request']['RequestId'];
        $this->f->pdo()->exec('UPDATE ' . DB_PREFIX . 'beltline_request SET expires_at = NOW() - INTERVAL 1 DAY WHERE beltline_request_id = ' . $id);

        $this->merge($a, $b);

        $row = $this->f->requestRow($id);
        $this->assertSame('expired', $row['status']);
        $this->assertNull($row['pending_key']);
        $this->assertSame((string) $b, (string) $row['requested_by_id']);
        $this->assertCount(1, $this->f->notices($b, 'beltline_expired'));
    }
}

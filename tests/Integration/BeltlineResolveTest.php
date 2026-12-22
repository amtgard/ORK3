<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Support/BeltlineFixture.php';

final class BeltlineResolveTest extends TestCase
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

    /** @return array{0:int,1:int,2:int} sponsor, associate, request id (sponsor asked) */
    private function pending(string $note = 'Taken at <b>Spring</b> War'): array
    {
        [$k, $p] = $this->knightAndPlayer();
        $r = Beltline::request($k, 'associate', $p, $this->f->ka(16), '2019-05-01', $note);
        $this->assertSame(0, $r['Status'], json_encode($r));

        return [$k, $p, $r['Request']['RequestId']];
    }

    public function test_confirm_by_responder(): void
    {
        [$k, $p, $id] = $this->pending();
        $notice = $this->f->notices($p, 'beltline_request')[0];
        $before = $this->f->awardCount($p);
        $c = Beltline::confirm($p, $id);
        $this->assertSame(0, $c['Status'], json_encode($c));
        $this->assertSame('peer', $c['OtherIs']);
        $this->assertSame($id, $c['RequestId']);
        $this->assertSame($k, $c['Association']['PeerId']);
        $this->assertSame($before + 1, $this->f->awardCount($p));
        $req = $this->f->requestRow($id);
        $this->assertSame('confirmed', $req['status']);
        $this->assertNull($req['pending_key']);
        $award = $this->f->awardRow((int) $req['awards_id']);
        $this->assertSame((string) $this->f->ka(16), (string) $award['kingdomaward_id']);
        $this->assertSame((string) $p, (string) $award['mundane_id']);
        $this->assertSame((string) $k, (string) $award['given_by_id']);
        $this->assertSame('Taken at Spring War', $award['note']);
        $this->assertSame('0', (string) $award['revoked']);
        $this->assertSame((string) $this->f->park, (string) $award['at_park_id']);
        $this->assertSame((string) $this->f->kingdom, (string) $award['at_kingdom_id']);
        $this->assertSame((string) $k, (string) $award['by_whom_id']);
        $this->assertNotNull($this->f->legend->value('notification', 'dismissed_at', 'notification_id = ' . $notice['notification_id']));
        $this->assertCount(1, $this->f->notices($k, 'beltline_confirmed'));
        $this->assertSame(1, $this->f->legend->count('danger_audit', "method_call = 'Beltline::confirm'"));
    }

    public function test_confirm_by_sponsor_responder(): void
    {
        [$k, $p] = $this->knightAndPlayer();
        $r = Beltline::request($p, 'peer', $k, $this->f->ka(16), '2019-05-01', '');
        $c = Beltline::confirm($k, $r['Request']['RequestId']);
        $this->assertSame(0, $c['Status'], json_encode($c));
        $this->assertSame('associate', $c['OtherIs']);
        $this->assertSame($p, $c['Association']['RecipientId']);
    }

    public function test_confirm_not_yours_and_not_open(): void
    {
        [$k, $p, $id] = $this->pending();
        $stranger = $this->f->player('bs');
        $this->assertSame('not_yours', Beltline::confirm($k, $id)['Code']);
        $this->assertSame(3, Beltline::confirm($k, $id)['Status']);
        $this->assertSame(3, Beltline::confirm($stranger, $id)['Status']);
        $this->assertSame(0, Beltline::confirm($p, $id)['Status']);
        $again = Beltline::confirm($p, $id);
        $this->assertSame('not_open', $again['Code']);
        $this->assertSame(1, $this->f->legend->count('awards', "mundane_id = $p"));
    }

    public function test_confirm_is_idempotent_with_officer_row(): void
    {
        [$k, $p, $id] = $this->pending();
        $officerRow = $this->f->grant($p, 16, $k);
        $this->assertSame(0, Beltline::confirm($p, $id)['Status']);
        $this->assertSame((string) $officerRow, (string) $this->f->requestRow($id)['awards_id']);
        $this->assertSame(1, $this->f->legend->count('awards', "mundane_id = $p"));
    }

    public function test_decline_and_withdraw(): void
    {
        [$k, $p, $id] = $this->pending();
        $notice = $this->f->notices($p, 'beltline_request')[0];
        $this->assertSame(3, Beltline::decline($k, $id)['Status']);
        $d = Beltline::decline($p, $id);
        $this->assertSame(0, $d['Status'], json_encode($d));
        $req = $this->f->requestRow($id);
        $this->assertSame('declined', $req['status']);
        $this->assertNull($req['pending_key']);
        $this->assertNotNull($this->f->legend->value('notification', 'dismissed_at', 'notification_id = ' . $notice['notification_id']));
        $this->assertCount(1, $this->f->notices($k, 'beltline_declined'));
        $this->assertSame(0, $this->f->legend->count('awards', "mundane_id = $p"));

        [$k2, $p2, $id2] = $this->pending();
        $this->assertSame(3, Beltline::withdraw($p2, $id2)['Status']);
        $w = Beltline::withdraw($k2, $id2);
        $this->assertSame(0, $w['Status'], json_encode($w));
        $this->assertSame('withdrawn', $this->f->requestRow($id2)['status']);
        $this->assertCount(0, $this->f->notices($p2, 'beltline_declined'));
        $this->assertNotNull($this->f->legend->value('notification', 'dismissed_at', 'notification_id = ' . $this->f->requestRow($id2)['notification_id']));
    }

    public function test_expiry(): void
    {
        [$k, $p, $id] = $this->pending();
        $this->f->pdo()->exec('UPDATE ' . DB_PREFIX . 'beltline_request SET expires_at = NOW() - INTERVAL 1 DAY WHERE beltline_request_id = ' . $id);
        $pf = Beltline::pendingFor($p);
        $this->assertSame([], $pf['Incoming']);
        $this->assertSame('expired', $this->f->requestRow($id)['status']);
        $this->assertCount(1, $this->f->notices($k, 'beltline_expired'));
        $this->assertSame('not_open', Beltline::confirm($p, $id)['Code']);
    }

    public function test_legend_sweep(): void
    {
        [$k, $p, $id] = $this->pending();
        $this->f->setFlag($k, 'is_legend', 1);
        $pf = Beltline::pendingFor($p);
        $this->assertSame([], $pf['Incoming']);
        $this->assertSame('expired', $this->f->requestRow($id)['status']);
    }

    public function test_pending_shapes_and_counts(): void
    {
        [$k, $p, $id] = $this->pending();
        $this->assertSame(1, Beltline::pendingIncomingCount($p));
        $this->assertSame(0, Beltline::pendingIncomingCount($k));
        $pf = Beltline::pendingFor($p);
        $this->assertCount(1, $pf['Incoming']);
        $this->assertSame([], $pf['Outgoing']);
        $row = $pf['Incoming'][0];
        $this->assertSame(
            ['RequestId', 'Direction', 'OtherIs', 'OtherId', 'OtherPersona', 'KingdomAwardId', 'AwardId', 'TitleName', 'Peerage', 'CustomName', 'AliasPeerage', 'StartDate', 'Note', 'CreatedAt', 'ExpiresAt', 'NotificationId'],
            array_keys($row)
        );
        $this->assertSame('', $row['CustomName']);
        $this->assertSame('', $row['AliasPeerage']);
        $this->assertSame($id, $row['RequestId']);
        $this->assertSame('incoming', $row['Direction']);
        $this->assertSame('peer', $row['OtherIs']);
        $this->assertSame($k, $row['OtherId']);
        $this->assertSame('Squire', $row['Peerage']);
        $this->assertSame('2019-05-01', $row['StartDate']);
        $this->assertSame((int) $this->f->notices($p, 'beltline_request')[0]['notification_id'], $row['NotificationId']);
        $out = Beltline::pendingFor($k);
        $this->assertSame([], $out['Incoming']);
        $this->assertSame('outgoing', $out['Outgoing'][0]['Direction']);
        $this->assertSame('associate', $out['Outgoing'][0]['OtherIs']);

        $this->f->pdo()->exec('UPDATE ' . DB_PREFIX . 'beltline_request SET expires_at = NOW() - INTERVAL 1 DAY WHERE beltline_request_id = ' . $id);
        $this->assertSame(0, Beltline::pendingIncomingCount($p));
    }

    public function test_expired_unswept_cannot_be_answered_or_withdrawn(): void
    {
        [$k, $p, $id] = $this->pending();
        $this->f->pdo()->exec('UPDATE ' . DB_PREFIX . 'beltline_request SET expires_at = NOW() - INTERVAL 1 DAY WHERE beltline_request_id = ' . $id);
        $this->assertSame('not_open', Beltline::confirm($p, $id)['Code'] ?? '');
        $this->assertSame('not_open', Beltline::decline($p, $id)['Code'] ?? '');
        $this->assertSame('not_open', Beltline::withdraw($k, $id)['Code'] ?? '');
        $this->assertSame('pending', $this->f->requestRow($id)['status']);
        $this->assertCount(0, $this->f->notices($k, 'beltline_declined'));
    }

    public function test_on_merge(): void
    {
        [$k, $p, $id] = $this->pending();
        $to = $this->f->player('bm');
        $this->assertTrue(Beltline::onMerge($p, $to));
        // A pending request with a third party follows the survivor and stays open.
        $req = $this->f->requestRow($id);
        $this->assertSame('pending', $req['status']);
        $this->assertSame("{$k}:{$to}:16", $req['pending_key']);
        $this->assertSame((string) $to, (string) $req['associate_id']);
    }
}

<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Support/BeltlineFixture.php';

final class BeltlineRequestTest extends TestCase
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

        return [$k, $this->f->player("bp")];
    }

    public function test_request_as_sponsor(): void
    {
        [$k, $p] = $this->knightAndPlayer();
        $before = $this->f->awardCount($p);
        $r = Beltline::request($k, 'associate', $p, $this->f->ka(16), '2019-05-01', 'Taken at war');
        $this->assertSame(0, $r['Status'], json_encode($r));
        $this->assertSame('outgoing', $r['Request']['Direction']);
        $this->assertSame('associate', $r['Request']['OtherIs']);
        $row = $this->f->requestRow($r['Request']['RequestId']);
        $this->assertSame('pending', $row['status']);
        $this->assertSame("$k:$p:16", $row['pending_key']);
        $this->assertSame((string) $k, (string) $row['requested_by_id']);
        $n = $this->f->notices($p, 'beltline_request');
        $this->assertCount(1, $n);
        $this->assertSame((string) $n[0]['notification_id'], (string) $row['notification_id']);
        $this->assertSame($before, $this->f->awardCount($p));
    }

    public function test_request_as_associate(): void
    {
        [$k, $p] = $this->knightAndPlayer();
        $r = Beltline::request($p, 'peer', $k, $this->f->ka(16), '2019-05-01', '');
        $this->assertSame(0, $r['Status'], json_encode($r));
        $this->assertSame('peer', $r['Request']['OtherIs']);
        $this->assertSame("$k:$p:16", $this->f->requestRow($r['Request']['RequestId'])['pending_key']);
        $this->assertCount(1, $this->f->notices($k, 'beltline_request'));
        $this->assertCount(0, $this->f->notices($p, 'beltline_request'));
    }

    public function test_note_is_stripped(): void
    {
        [$k, $p] = $this->knightAndPlayer();
        $r = Beltline::request($k, 'associate', $p, $this->f->ka(16), '2019-05-01', '<script>alert(1)</script>Hi');
        $this->assertSame(0, $r['Status']);
        $this->assertSame('alert(1)Hi', $this->f->requestRow($r['Request']['RequestId'])['note']);
    }

    private function assertRefused(array $r, int $status, string $code): void
    {
        $this->assertSame($status, $r['Status'], json_encode($r));
        $this->assertSame($code, $r['Code'], json_encode($r));
    }

    public function test_refusals(): void
    {
        [$k, $p] = $this->knightAndPlayer();
        $ka = $this->f->ka(16);
        $this->assertRefused(Beltline::request(0, 'associate', $p, $ka, '2019-05-01', ''), 5, 'not_logged_in');
        $this->assertRefused(Beltline::request($k, 'friend', $p, $ka, '2019-05-01', ''), 1, 'bad_direction');
        $this->assertRefused(Beltline::request($k, 'associate', $k, $ka, '2019-05-01', ''), 1, 'self');
        $this->assertRefused(Beltline::request($k, 'associate', 999999999, $ka, '2019-05-01', ''), 1, 'player_not_found');
        $this->assertRefused(Beltline::request($k, 'associate', $p, $ka, '1982-01-01', ''), 1, 'bad_date');
        $this->assertRefused(Beltline::request($k, 'associate', $p, $ka, date('Y-m-d', strtotime('+3 days')), ''), 1, 'bad_date');
        $this->assertRefused(Beltline::request($k, 'associate', $p, $ka, '2019-05-01', str_repeat('a', 401)), 1, 'note_too_long');
        $this->assertSame(0, $this->f->legend->count('beltline_request', "sponsor_id = $k"));
    }

    public function test_restricted_requester(): void
    {
        [$k, $p] = $this->knightAndPlayer();
        $this->f->setFlag($k, 'suspended', 1);
        $this->assertRefused(Beltline::request($k, 'associate', $p, $this->f->ka(16), '2019-05-01', ''), 3, 'account_restricted');
    }

    public function test_unavailable_other(): void
    {
        [$k] = $this->knightAndPlayer();
        $ka = $this->f->ka(16);
        $legend = $this->f->player('bl', 2020);
        $susp = $this->f->player('bs');
        $this->f->setFlag($susp, 'suspended', 1);
        $box = $this->f->player('bb');
        $this->f->setFlag($box, 'penalty_box', 1);
        foreach ([$legend, $susp, $box] as $o) {
            $this->assertRefused(Beltline::request($k, 'associate', $o, $ka, '2019-05-01', ''), 1, 'unavailable');
            $this->assertCount(0, $this->f->notices($o, 'beltline_request'));
        }
    }

    public function test_bad_titles(): void
    {
        [$k, $p] = $this->knightAndPlayer();
        $other = (int) $this->f->pdo()->query(
            'SELECT kingdomaward_id FROM ' . DB_PREFIX . 'kingdomaward WHERE award_id = 16 AND kingdom_id <> ' . $this->f->kingdom . ' AND is_title = 1 LIMIT 1'
        )->fetchColumn();
        if ($other > 0) {
            $this->assertRefused(Beltline::request($k, 'associate', $p, $other, '2019-05-01', ''), 1, 'bad_title');
        }
        $nonTitle = (int) $this->f->pdo()->query(
            'SELECT kingdomaward_id FROM ' . DB_PREFIX . 'kingdomaward WHERE award_id = 203 AND kingdom_id = ' . $this->f->kingdom . ' AND is_title = 0 LIMIT 1'
        )->fetchColumn();
        if ($nonTitle > 0) {
            $this->assertRefused(Beltline::request($k, 'associate', $p, $nonTitle, '2019-05-01', ''), 1, 'bad_title');
        }
        $this->assertRefused(Beltline::request($k, 'associate', $p, $this->f->ka(13), '2019-05-01', ''), 1, 'bad_title');
        $this->assertRefused(Beltline::request($k, 'associate', $p, 0, '2019-05-01', ''), 1, 'bad_title');
    }

    public function test_duplicates(): void
    {
        [$k, $p] = $this->knightAndPlayer();
        $this->f->grant($p, 16, $k);
        $this->assertRefused(Beltline::request($k, 'associate', $p, $this->f->ka(16), '2019-05-01', ''), 1, 'already_recorded');

        $q = $this->f->player('bq');
        $first = Beltline::request($k, 'associate', $q, $this->f->ka(16), '2019-05-01', '');
        $this->assertSame(0, $first['Status']);
        $this->assertRefused(Beltline::request($k, 'associate', $q, $this->f->ka(16), '2019-05-01', ''), 1, 'already_pending');
        $mirror = Beltline::request($q, 'peer', $k, $this->f->ka(16), '2019-05-01', '');
        $this->assertRefused($mirror, 1, 'incoming_exists');
        $this->assertSame($first['Request']['RequestId'], $mirror['RequestId']);
    }

    public function test_cooldown_after_decline(): void
    {
        [$k, $p] = $this->knightAndPlayer();
        $ka = $this->f->ka(16);
        $r = Beltline::request($k, 'associate', $p, $ka, '2019-05-01', '');
        $this->assertSame(0, Beltline::decline($p, $r['Request']['RequestId'])['Status']);
        $this->assertRefused(Beltline::request($k, 'associate', $p, $ka, '2019-05-01', ''), 1, 'cooldown');
        $this->assertSame(0, Beltline::request($p, 'peer', $k, $ka, '2019-05-01', '')['Status']);
    }

    public function test_pending_limit(): void
    {
        $k = $this->f->player('bk');
        $this->f->grant($k, $this->f->awardIdFor('Knight'));
        $ka = $this->f->ka(16);
        for ($i = 0; $i < 10; $i++) {
            $o = $this->f->player('bo' . $i);
            $this->assertSame(0, Beltline::request($k, 'associate', $o, $ka, '2019-05-01', '')['Status']);
        }
        $extra = $this->f->player('bx');
        $this->assertRefused(Beltline::request($k, 'associate', $extra, $ka, '2019-05-01', ''), 1, 'limit_pending');
    }

    public function test_expired_unswept_request_does_not_block_a_new_one(): void
    {
        [$k, $p] = $this->knightAndPlayer();
        $ka = $this->f->ka(16);
        $t = DB_PREFIX . 'beltline_request';

        // Own lapsed request: not "already asked"; it is expired and its key freed.
        $old = Beltline::request($k, 'associate', $p, $ka, '2019-05-01', '');
        $this->assertSame(0, $old['Status'], json_encode($old));
        $oldId = $old['Request']['RequestId'];
        $this->f->pdo()->exec("UPDATE {$t} SET expires_at = NOW() - INTERVAL 1 DAY WHERE beltline_request_id = {$oldId}");
        $new = Beltline::request($k, 'associate', $p, $ka, '2019-05-01', '');
        $this->assertSame(0, $new['Status'], json_encode($new));
        $this->assertSame('expired', $this->f->requestRow($oldId)['status']);
        $this->assertNull($this->f->requestRow($oldId)['pending_key']);
        $this->assertSame("$k:$p:16", $this->f->requestRow($new['Request']['RequestId'])['pending_key']);

        // The other side's lapsed request: not "they already asked you".
        $newId = $new['Request']['RequestId'];
        $this->f->pdo()->exec("UPDATE {$t} SET expires_at = NOW() - INTERVAL 1 DAY WHERE beltline_request_id = {$newId}");
        $back = Beltline::request($p, 'peer', $k, $ka, '2019-05-01', '');
        $this->assertSame(0, $back['Status'], json_encode($back));
        $this->assertSame('expired', $this->f->requestRow($newId)['status']);
    }

    public function test_expired_unswept_requests_do_not_count_toward_the_pending_limit(): void
    {
        $k = $this->f->player('bk');
        $this->f->grant($k, $this->f->awardIdFor('Knight'));
        $ka = $this->f->ka(16);
        for ($i = 0; $i < 10; $i++) {
            $o = $this->f->player('bo' . $i);
            $this->assertSame(0, Beltline::request($k, 'associate', $o, $ka, '2019-05-01', '')['Status']);
        }
        $this->f->pdo()->exec('UPDATE ' . DB_PREFIX . "beltline_request SET expires_at = NOW() - INTERVAL 1 DAY, created_at = NOW() - INTERVAL 2 DAY WHERE requested_by_id = {$k}");
        $extra = $this->f->player('bx');
        $this->assertSame(0, Beltline::request($k, 'associate', $extra, $ka, '2019-05-01', '')['Status']);
    }

    public function test_daily_limit(): void
    {
        $k = $this->f->player('bk');
        $this->f->grant($k, $this->f->awardIdFor('Knight'));
        $ka = $this->f->ka(16);
        for ($i = 0; $i < 10; $i++) {
            $o = $this->f->player('bo' . $i);
            $r = Beltline::request($k, 'associate', $o, $ka, '2019-05-01', '');
            $this->assertSame(0, $r['Status']);
            $this->assertSame(0, Beltline::withdraw($k, $r['Request']['RequestId'])['Status']);
        }
        $extra = $this->f->player('bx');
        $this->assertRefused(Beltline::request($k, 'associate', $extra, $ka, '2019-05-01', ''), 1, 'limit_daily');
    }
}

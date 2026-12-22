<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Support/BeltlineFixture.php';

final class NavAttentionCountTest extends TestCase
{
    private BeltlineFixture $f;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        Legend::clearMemo();
        $this->f = BeltlineFixture::create();
        if ($this->f->ka(16) === 0 || $this->f->awardIdFor('Knight') === 0) {
            $this->markTestSkipped('Sandbox kingdom lacks belt title kingdom awards.');
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->f)) {
            $this->f->cleanup();
        }
    }

    public function test_invalid_id_is_zero(): void
    {
        $this->assertSame(0, nav_attention_count(0));
        $this->assertSame(0, nav_attention_count(-5));
    }

    public function test_counts_incoming_request_and_notice_only(): void
    {
        $k = $this->f->player('nk');
        $this->f->grant($k, $this->f->awardIdFor('Knight'));
        $p = $this->f->player('np');
        $stranger = $this->f->player('ns');
        $n = new Notification();

        $this->assertSame(0, nav_attention_count($stranger));
        $this->assertSame(0, nav_attention_count($p));

        $r = Beltline::request($k, 'associate', $p, $this->f->ka(16), '2019-05-01', '');
        $this->assertSame(0, $r['Status'], json_encode($r));
        $id = (int) $r['Request']['RequestId'];

        // Responder: one request counts once, though it also left an unread notice.
        $this->assertSame(1, Beltline::pendingIncomingCount($p));
        $this->assertSame(1, $n->CountUnread($p));
        $this->assertSame(0, $n->CountUnread($p, ['beltline_request']));
        $this->assertSame(1, nav_attention_count($p));

        // Any other unread notice still adds to it.
        $n->Add($p, 'recs_passed_down', 'Test notice');
        $this->assertSame(2, nav_attention_count($p));
        $this->assertSame(2, $n->CountUnread($p));

        // Requester: own outgoing request is excluded, and they have no notice.
        $this->assertSame(0, Beltline::pendingIncomingCount($k));
        $this->assertSame($n->CountUnread($k), nav_attention_count($k));
        $this->assertSame(0, nav_attention_count($stranger));

        // Reading notices leaves only the pending request.
        $n->MarkAllRead($p);
        $this->assertSame(1, nav_attention_count($p));

        // A fresh unread beltline_request notice never adds a second count.
        $n->Add($p, 'beltline_request', 'Stale request notice');
        $this->assertSame(1, nav_attention_count($p));

        // Expired requests no longer count.
        $this->f->pdo()->exec('UPDATE ' . DB_PREFIX . 'beltline_request SET expires_at = NOW() - INTERVAL 1 DAY WHERE beltline_request_id = ' . $id);
        $this->assertSame(0, nav_attention_count($p));
    }
}

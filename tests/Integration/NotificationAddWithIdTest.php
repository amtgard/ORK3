<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Notification::AddWithId returns the new row id (0 on invalid/Legend/failed); Add keeps its 1/0
 * contract; Retire dismisses by id with no owner check.
 */
final class NotificationAddWithIdTest extends TestCase
{
    private LegendFixture $fixture;
    private int $park = 0;
    /** @var list<int> */
    private array $people = [];

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        Legend::clearMemo();
        $this->fixture = LegendFixture::create();
        $this->park    = $this->fixture->firstParkId();
    }

    protected function tearDown(): void
    {
        if (!isset($this->fixture)) {
            return;
        }
        if ($this->people) {
            $this->fixture->pdo()->exec('DELETE FROM ' . DB_PREFIX . 'notification WHERE mundane_id IN (' . implode(',', $this->people) . ')');
        }
        $this->fixture->cleanup();
    }

    private function player(string $suffix, int $legendYear = 0): int
    {
        $id = $this->fixture->addPlayer($this->park, $suffix, $legendYear)['mundane_id'];
        $this->people[] = $id;

        return $id;
    }

    public function test_add_with_id_returns_new_id(): void
    {
        $p   = $this->player('nw1');
        $msg = "O'Brien <b>x</b>";
        $id  = (new Notification())->AddWithId($p, 'beltline_request', $msg, '/x');
        $this->assertGreaterThan(0, $id);
        $where = 'notification_id = ' . $id;
        $this->assertSame($msg, $this->fixture->value('notification', 'message', $where));
        $this->assertSame('beltline_request', $this->fixture->value('notification', 'type', $where));
        $this->assertSame('/x', $this->fixture->value('notification', 'link', $where));
    }

    public function test_add_with_id_skips_legend(): void
    {
        $legend = $this->player('nw2', 2020);
        $this->assertSame(0, (new Notification())->AddWithId($legend, 't', 'm'));
        $this->assertSame(0, $this->fixture->count('notification', 'mundane_id = ' . $legend));
    }

    public function test_add_with_id_rejects_bad_id(): void
    {
        $this->assertSame(0, (new Notification())->AddWithId(0, 't', 'm'));
    }

    public function test_add_keeps_one_or_zero_contract(): void
    {
        $p = $this->player('nw3');
        $this->assertSame(1, (new Notification())->Add($p, 't', 'm'));
        $this->assertSame(0, (new Notification())->Add(0, 't', 'm'));
    }

    public function test_message_cut_to_400(): void
    {
        $p  = $this->player('nw4');
        $id = (new Notification())->AddWithId($p, 't', str_repeat('é', 450));
        $this->assertGreaterThan(0, $id);
        $stored = (string)$this->fixture->value('notification', 'message', 'notification_id = ' . $id);
        $this->assertSame(400, mb_strlen($stored));
    }

    public function test_retire_dismisses_without_owner(): void
    {
        $p  = $this->player('nw5');
        $n  = new Notification();
        $id = $n->AddWithId($p, 't', 'm');
        $this->assertNull($this->fixture->value('notification', 'dismissed_at', 'notification_id = ' . $id));
        $n->Retire($id);
        $this->assertNotNull($this->fixture->value('notification', 'dismissed_at', 'notification_id = ' . $id));
        $n->Retire(0);
        $this->assertTrue(true);
    }
}

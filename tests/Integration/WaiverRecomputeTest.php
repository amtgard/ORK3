<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Support/WaiverFixture.php';

/** Waiver::recompute / statusFor and the trusted writers: the flag invariant of spec §1. */
final class WaiverRecomputeTest extends TestCase
{
    private WaiverFixture $fx;
    private PDO $pdo;
    private int $kid = 0;
    private int $park = 0;
    private int $park2 = 0;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        unset($_SESSION['is_authorized_mundane_id']);
        Legend::clearMemo();
        $this->fx = WaiverFixture::create();
        $this->pdo = $this->fx->pdo();
        $this->kid = $this->fx->createKingdom('rc');
        $this->park = $this->fx->createPark($this->kid, 'a');
        $this->park2 = $this->fx->createPark($this->kid, 'b');
    }

    protected function tearDown(): void
    {
        if (isset($this->fx)) {
            Legend::clearMemo();
            $this->fx->cleanup();
        }
    }

    private function insert(int $mid, int $kid, string $status, ?string $expires, string $source = 'manual', ?string $signed = null): int
    {
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'waiver (mundane_id, kingdom_id, park_id, source, status, confirm_method, signed_at, expires_on, created_at, updated_at)
             VALUES (?, ?, 0, ?, ?, \'officer\', ?, ?, NOW(), NOW())'
        )->execute([$mid, $kid, $source, $status, $signed, $expires]);

        return (int) $this->pdo->lastInsertId();
    }

    private function days(int $n): string
    {
        return date('Y-m-d', strtotime(($n >= 0 ? '+' : '') . $n . ' days'));
    }

    private function rowStatus(int $wid): string
    {
        return (string) $this->pdo->query('SELECT status FROM ' . DB_PREFIX . 'waiver WHERE waiver_id = ' . $wid)->fetchColumn();
    }

    public function testNoRowsWaiveredSelfHealsLegacyRow(): void
    {
        $p = $this->fx->createPlayer($this->park, 'legacy', 1);
        $this->assertSame([], $this->fx->waiverRows($p['mundane_id']));
        $this->assertSame(1, Waiver::recompute($p['mundane_id']));
        $rows = $this->fx->waiverRows($p['mundane_id']);
        $this->assertCount(1, $rows);
        $this->assertSame('legacy', $rows[0]['source']);
        $this->assertSame('active', $rows[0]['status']);
        $this->assertNull($rows[0]['signed_at']);
        $this->assertNull($rows[0]['expires_on']);
        $this->assertSame($this->kid, (int) $rows[0]['kingdom_id']);
        $this->assertSame(1, $this->fx->flag($p['mundane_id']));
        // Running again must not mint a second row.
        Waiver::recompute($p['mundane_id']);
        $this->assertCount(1, $this->fx->waiverRows($p['mundane_id']));
    }

    public function testActiveUndatedRowSetsFlag(): void
    {
        $p = $this->fx->createPlayer($this->park, 'u');
        $this->insert($p['mundane_id'], $this->kid, 'active', null);
        $this->assertSame(1, Waiver::recompute($p['mundane_id']));
        $this->assertSame(1, $this->fx->flag($p['mundane_id']));
        $s = Waiver::statusFor($p['mundane_id']);
        $this->assertSame('active', $s['State']);
        $this->assertNull($s['ExpiresOn']);
    }

    public function testExpiredDateClearsFlagWithoutSweep(): void
    {
        $p = $this->fx->createPlayer($this->park, 'x', 1);
        $this->insert($p['mundane_id'], $this->kid, 'active', $this->days(-1));
        $this->assertSame(0, Waiver::recompute($p['mundane_id']));
        $this->assertSame(0, $this->fx->flag($p['mundane_id']));
        $this->assertSame('expired', Waiver::statusFor($p['mundane_id'])['State']);
        // Expiring today still counts.
        $q = $this->fx->createPlayer($this->park, 'x2');
        $this->insert($q['mundane_id'], $this->kid, 'active', $this->days(0));
        $this->assertSame(1, Waiver::recompute($q['mundane_id']));
    }

    public function testLegacyPendingRowNeverCounts(): void
    {
        $p = $this->fx->createPlayer($this->park, 'pend');
        $this->insert($p['mundane_id'], $this->kid, 'pending', null, 'link');
        $this->assertSame(0, Waiver::recompute($p['mundane_id']));
        $s = Waiver::statusFor($p['mundane_id']);
        $this->assertSame('none', $s['State']);
    }

    public function testOtherKingdomRowDoesNotCount(): void
    {
        $other = $this->fx->createKingdom('other');
        $p = $this->fx->createPlayer($this->park, 'ok');
        $this->insert($p['mundane_id'], $other, 'active', null);
        $this->assertSame(0, Waiver::recompute($p['mundane_id']));
        $this->assertSame('none', Waiver::statusFor($p['mundane_id'])['State']);
    }

    public function testRecordManualSupersedesPreviousActive(): void
    {
        $p = $this->fx->createPlayer($this->park, 'rm');
        $first = Waiver::recordManual(1, $p['mundane_id'], 'officer');
        $second = Waiver::recordManual(1, $p['mundane_id'], 'upload');
        $this->assertGreaterThan($first, $second);
        $active = array_filter($this->fx->waiverRows($p['mundane_id']), static fn ($r) => $r['status'] === 'active');
        $this->assertCount(1, $active);
        $this->assertSame($second, (int) array_values($active)[0]['waiver_id']);
        $this->assertSame('superseded', $this->rowStatus($first));
        $this->assertSame('upload', array_values($active)[0]['confirm_method']);
        $this->assertSame(1, $this->fx->flag($p['mundane_id']));
        // No config row for the kingdom: mode none, so no expiry.
        $this->assertNull(array_values($active)[0]['expires_on']);
    }

    public function testRecordManualExpiresPerConfig(): void
    {
        $p = $this->fx->createPlayer($this->park, 'rmc');
        $this->pdo->exec('INSERT INTO ' . DB_PREFIX . "waiver_config (kingdom_id, mode, expire_days, created_at, updated_at) VALUES ({$this->kid}, 'manual', 100, NOW(), NOW())");
        Waiver::recordManual(1, $p['mundane_id'], 'officer');
        $row = $this->fx->waiverRows($p['mundane_id'])[0];
        $this->assertSame($this->days(100), $row['expires_on']);
    }

    public function testRevokeAllClearsFlag(): void
    {
        $p = $this->fx->createPlayer($this->park, 'rv');
        Waiver::recordManual(1, $p['mundane_id'], 'officer');
        $this->insert($p['mundane_id'], $this->kid, 'pending', null, 'link');
        $this->assertSame(2, Waiver::revokeAll(1, $p['mundane_id'], 'officer'));
        $this->assertSame(0, $this->fx->flag($p['mundane_id']));
        foreach ($this->fx->waiverRows($p['mundane_id']) as $r) {
            $this->assertSame('revoked', $r['status']);
            $this->assertSame('officer', $r['status_reason']);
        }
        $this->assertSame('none', Waiver::statusFor($p['mundane_id'])['State']);
    }

    public function testExpireWaiversSetsExpiredReasonAndClearsFlag(): void
    {
        $p = $this->fx->createPlayer($this->park, 'ew');
        $w = Waiver::recordManual(1, $p['mundane_id'], 'officer');
        $r = Waiver::expireWaivers([$w], 1, 'bulk_expire');
        $this->assertSame(1, $r['Count']);
        $this->assertSame([$w], $r['WaiverIds']);
        $this->assertSame([$p['mundane_id']], $r['MundaneIds']);
        $row = $this->fx->waiverRows($p['mundane_id'])[0];
        $this->assertSame('expired', $row['status']);
        $this->assertSame('bulk_expire', $row['status_reason']);
        $this->assertSame(0, $this->fx->flag($p['mundane_id']));
        $this->assertSame('expired', Waiver::statusFor($p['mundane_id'])['State']);
    }

    public function testExpireWaiversBellsOnlyWithNotify(): void
    {
        $a = $this->fx->createPlayer($this->park, 'q1');
        $b = $this->fx->createPlayer($this->park, 'q2');
        $wa = Waiver::recordManual(1, $a['mundane_id'], 'officer');
        $wb = Waiver::recordManual(1, $b['mundane_id'], 'officer');
        Waiver::expireWaivers([$wa], 1, 'bulk_expire', false);
        Waiver::expireWaivers([$wb], 1, 'bulk_expire', true);
        $bells = static fn (PDO $pdo, int $mid): int => (int) $pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . "notification WHERE mundane_id = $mid AND type = 'waiver_expired'")->fetchColumn();
        $this->assertSame(0, $bells($this->pdo, $a['mundane_id']));
        $this->assertSame(1, $bells($this->pdo, $b['mundane_id']));
        $this->assertSame(0, (int) $this->fx->waiverRows($b['mundane_id'])[0]['notified_stage'], 'notified_stage is unused');
    }

    public function testExpireWaiversIgnoresNonActiveIds(): void
    {
        $p = $this->fx->createPlayer($this->park, 'na');
        $pend = $this->insert($p['mundane_id'], $this->kid, 'pending', null, 'link');
        $old = $this->insert($p['mundane_id'], $this->kid, 'superseded', null);
        $r = Waiver::expireWaivers([$pend, $old, 999999999, -4], 1, 'bulk_expire');
        $this->assertSame(0, $r['Count']);
        $this->assertSame('pending', $this->rowStatus($pend));
        $this->assertSame('superseded', $this->rowStatus($old));
        $this->assertSame(0, Waiver::expireWaivers([], 1, 'x')['Count']);
    }

    public function testExpireScopeSelfHealsAndExpiresKingdomAndParkSkippingLegends(): void
    {
        $legacy = $this->fx->createPlayer($this->park, 's1', 1);     // flag only, no row: must self-heal then expire
        $dated = $this->fx->createPlayer($this->park2, 's2');
        $legend = $this->fx->createPlayer($this->park, 's3', 1);
        $this->fx->setLegend($legend['mundane_id']);
        Legend::clearMemo();
        Waiver::recordManual(1, $dated['mundane_id'], 'officer');

        $r = Waiver::expireScope('park_id', $this->park, 1, 'bulk_expire');
        $this->assertSame([$legacy['mundane_id']], $r['MundaneIds']);
        $this->assertSame(0, $this->fx->flag($legacy['mundane_id']));
        $this->assertSame(1, $this->fx->flag($dated['mundane_id']));
        $this->assertSame(1, $this->fx->flag($legend['mundane_id']));
        $this->assertSame([], $this->fx->waiverRows($legend['mundane_id']));

        $r2 = Waiver::expireScope('kingdom_id', $this->kid, 1, 'bulk_expire');
        $this->assertSame([$dated['mundane_id']], $r2['MundaneIds']);
        $this->assertSame(0, $this->fx->flag($dated['mundane_id']));
        $this->assertSame(0, Waiver::expireScope('bogus', 1, 1, 'x')['Count']);
    }

    public function testOnPlayerMovedSameKingdomKeepVsClearVsNoConfig(): void
    {
        // No config row: keep (owner default, 2026-12-21).
        $a = $this->fx->createPlayer($this->park, 'm1');
        Waiver::recordManual(1, $a['mundane_id'], 'officer');
        $this->fx->movePlayer($a['mundane_id'], $this->park2);
        $this->assertSame(1, Waiver::onPlayerMoved($a['mundane_id'], $this->kid, $this->park, $this->kid, $this->park2, 1));
        $this->assertNull($this->fx->waiverRows($a['mundane_id'])[0]['status_reason']);

        // Config row with the default 'keep'.
        $this->pdo->exec('INSERT INTO ' . DB_PREFIX . "waiver_config (kingdom_id, mode, created_at, updated_at) VALUES ({$this->kid}, 'manual', NOW(), NOW())");
        $b = $this->fx->createPlayer($this->park, 'm2');
        Waiver::recordManual(1, $b['mundane_id'], 'officer');
        $this->fx->movePlayer($b['mundane_id'], $this->park2);
        $this->assertSame(1, Waiver::onPlayerMoved($b['mundane_id'], $this->kid, $this->park, $this->kid, $this->park2, 1));

        // Explicit clear.
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "waiver_config SET park_move_policy = 'clear' WHERE kingdom_id = {$this->kid}");
        $c = $this->fx->createPlayer($this->park, 'm3');
        Waiver::recordManual(1, $c['mundane_id'], 'officer');
        $this->fx->movePlayer($c['mundane_id'], $this->park2);
        $this->assertSame(0, Waiver::onPlayerMoved($c['mundane_id'], $this->kid, $this->park, $this->kid, $this->park2, 1));
    }

    public function testOnPlayerMovedCrossKingdomUnwaivers(): void
    {
        $other = $this->fx->createKingdom('x');
        $otherPark = $this->fx->createPark($other, 'x');
        $this->pdo->exec('INSERT INTO ' . DB_PREFIX . "waiver_config (kingdom_id, mode, park_move_policy, created_at, updated_at) VALUES ({$this->kid}, 'manual', 'keep', NOW(), NOW())");
        $p = $this->fx->createPlayer($this->park, 'cx');
        $w = Waiver::recordManual(1, $p['mundane_id'], 'officer');
        $this->fx->movePlayer($p['mundane_id'], $otherPark);
        $this->assertSame(0, Waiver::onPlayerMoved($p['mundane_id'], $this->kid, $this->park, $other, $otherPark, 1));
        $this->assertSame('active', $this->rowStatus($w), 'history stays');
        $this->assertSame(0, $this->fx->flag($p['mundane_id']));
        // Moving back restores it.
        $this->fx->movePlayer($p['mundane_id'], $this->park);
        $this->assertSame(1, Waiver::onPlayerMoved($p['mundane_id'], $other, $otherPark, $this->kid, $this->park, 1));
    }

    public function testOnPlayersMergedRepointsAndKeepsOneActive(): void
    {
        $from = $this->fx->createPlayer($this->park, 'mf');
        $to = $this->fx->createPlayer($this->park, 'mt');
        $wf = $this->insert($from['mundane_id'], $this->kid, 'active', $this->days(300));
        $wt = $this->insert($to['mundane_id'], $this->kid, 'active', $this->days(10));
        $this->pdo->exec('INSERT INTO ' . DB_PREFIX . "waiver_intent (nonce, mundane_id, kingdom_id, provider, created_at) VALUES ('aaaaaaaaaaaaaaaa', {$from['mundane_id']}, {$this->kid}, 'link', NOW())");
        $this->assertSame(1, Waiver::onPlayersMerged($from['mundane_id'], $to['mundane_id']));
        $this->assertSame('active', $this->rowStatus($wf), 'newest expiry wins');
        $this->assertSame('superseded', $this->rowStatus($wt));
        $this->assertSame($to['mundane_id'], (int) $this->pdo->query('SELECT mundane_id FROM ' . DB_PREFIX . 'waiver WHERE waiver_id = ' . $wf)->fetchColumn());
        $this->assertSame($to['mundane_id'], (int) $this->pdo->query('SELECT mundane_id FROM ' . DB_PREFIX . "waiver_intent WHERE nonce = 'aaaaaaaaaaaaaaaa'")->fetchColumn());
    }

    public function testStatusForRepairFixesStaleFlag(): void
    {
        $p = $this->fx->createPlayer($this->park, 'st');
        Waiver::recordManual(1, $p['mundane_id'], 'officer');
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "mundane SET waivered = 0 WHERE mundane_id = {$p['mundane_id']}");
        $this->assertSame(0, Waiver::statusFor($p['mundane_id'])['Waivered']);
        $this->assertSame(0, $this->fx->flag($p['mundane_id']));
        $this->assertSame(1, Waiver::statusFor($p['mundane_id'], true)['Waivered']);
        $this->assertSame(1, $this->fx->flag($p['mundane_id']));

        $q = $this->fx->createPlayer($this->park, 'st2', 1);
        $this->insert($q['mundane_id'], $this->kid, 'expired', $this->days(-5));
        $this->assertSame(0, Waiver::statusFor($q['mundane_id'], true)['Waivered']);
        $this->assertSame(0, $this->fx->flag($q['mundane_id']));
    }

    public function testNoticeForUsesModeAndCanSign(): void
    {
        $p = $this->fx->createPlayer($this->park, 'nf');
        $n = Waiver::noticeFor(Waiver::statusFor($p['mundane_id']));
        $this->assertSame('none', $n['State']);
        $this->assertSame('No waiver on file at your park.', $n['Message']);
        $this->assertNull($n['ActionLabel']);
        $this->assertNull($n['ActionHref']);
    }
}

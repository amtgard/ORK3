<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Support/WaiverFixture.php';
require_once __DIR__ . '/../Support/FakeWaiverProvider.php';

/** ork_mundane.waiver_expires: written by recompute, read through the predicate, no job. */
final class WaiverExpiryColumnTest extends TestCase
{
    private WaiverFixture $fx;
    private PDO $pdo;
    private int $kid = 0;
    private int $kid2 = 0;
    private int $park = 0;
    private int $park2 = 0;
    private array $officer = [];

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        unset($_SESSION['is_authorized_mundane_id']);
        Legend::clearMemo();
        WaiverProviders::reset();
        $this->fx = WaiverFixture::create();
        $this->pdo = $this->fx->pdo();
        $this->kid = $this->fx->createKingdom('xa');
        $this->kid2 = $this->fx->createKingdom('xb');
        $this->park = $this->fx->createPark($this->kid, 'a');
        $this->park2 = $this->fx->createPark($this->kid2, 'b');
        $this->officer = $this->fx->createKingdomOfficer($this->kid, 'ko');
    }

    protected function tearDown(): void
    {
        WaiverProviders::reset();
        if (isset($this->fx)) {
            Legend::clearMemo();
            $this->fx->cleanup();
        }
    }

    private function days(int $n): string
    {
        return date('Y-m-d', strtotime(($n >= 0 ? '+' : '') . $n . ' days'));
    }

    private function mode(int $kid, string $mode, ?int $expire): void
    {
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'waiver_config (kingdom_id, mode, expire_days, created_at, updated_at) VALUES (?, ?, ?, NOW(), NOW())')
            ->execute([$kid, $mode, $expire]);
    }

    public function testRecordWritesThePairForDatedAndNeverExpiringKingdoms(): void
    {
        $this->mode($this->kid, 'manual', 365);
        $this->mode($this->kid2, 'manual', null);
        $a = $this->fx->createPlayer($this->park, 'a');
        $b = $this->fx->createPlayer($this->park2, 'b');
        Waiver::recordManual($this->officer['mundane_id'], $a['mundane_id'], 'officer');
        Waiver::recordManual($this->officer['mundane_id'], $b['mundane_id'], 'officer');
        $this->assertSame(1, $this->fx->flag($a['mundane_id']));
        $this->assertSame($this->days(365), $this->fx->waiverExpires($a['mundane_id']));
        $this->assertSame(1, $this->fx->flag($b['mundane_id']));
        $this->assertNull($this->fx->waiverExpires($b['mundane_id']));
    }

    public function testRevokeClearsBoth(): void
    {
        $this->mode($this->kid, 'manual', 365);
        $a = $this->fx->createPlayer($this->park, 'a');
        Waiver::recordManual($this->officer['mundane_id'], $a['mundane_id'], 'officer');
        Waiver::revokeAll($this->officer['mundane_id'], $a['mundane_id'], 'test');
        $this->assertSame(0, $this->fx->flag($a['mundane_id']));
        $this->assertNull($this->fx->waiverExpires($a['mundane_id']));
    }

    public function testMoveToAnotherKingdomClearsThePair(): void
    {
        $this->mode($this->kid, 'manual', 365);
        $a = $this->fx->createPlayer($this->park, 'a');
        Waiver::recordManual($this->officer['mundane_id'], $a['mundane_id'], 'officer');
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "mundane SET kingdom_id = {$this->kid2}, park_id = {$this->park2} WHERE mundane_id = {$a['mundane_id']}");
        $this->assertSame(0, Waiver::onPlayerMoved($a['mundane_id'], $this->kid, $this->park, $this->kid2, $this->park2, 1));
        $this->assertSame(0, $this->fx->flag($a['mundane_id']));
        $this->assertNull($this->fx->waiverExpires($a['mundane_id']));
    }

    public function testRecomputeIsANoOpWhenNothingChanged(): void
    {
        $this->mode($this->kid, 'manual', 365);
        $a = $this->fx->createPlayer($this->park, 'a');
        Waiver::recordManual($this->officer['mundane_id'], $a['mundane_id'], 'officer');
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "mundane SET modified = '2001-02-03 04:05:06' WHERE mundane_id = {$a['mundane_id']}");
        Waiver::recompute($a['mundane_id']);
        $mod = (string) $this->pdo->query('SELECT modified FROM ' . DB_PREFIX . "mundane WHERE mundane_id = {$a['mundane_id']}")->fetchColumn();
        $this->assertSame('2001-02-03 04:05:06', $mod);
    }

    public function testLapsedPairReadsAsNotWaiveredAndRecomputeTidies(): void
    {
        $this->mode($this->kid, 'manual', 365);
        $p = $this->fx->createPlayer($this->park, 'lapsed', 1, $this->days(-2));
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'waiver (mundane_id, kingdom_id, park_id, source, status, confirm_method, signed_at, expires_on, created_at, updated_at)'
            . " VALUES (?, ?, 0, 'manual', 'active', 'officer', NULL, ?, NOW(), NOW())")->execute([$p['mundane_id'], $this->kid, $this->days(-2)]);
        $s = Waiver::statusFor($p['mundane_id']);
        $this->assertSame(0, $s['Waivered']);
        $this->assertSame('expired', $s['State']);
        $this->assertSame(1, $this->fx->flag($p['mundane_id']), 'raw bit untouched by a plain read');
        $this->assertSame(0, Waiver::recompute($p['mundane_id']));
        $this->assertSame(0, $this->fx->flag($p['mundane_id']));
        $this->assertNull($this->fx->waiverExpires($p['mundane_id']));
        // SQL predicate agrees before and after.
        $n = (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'mundane m WHERE m.mundane_id = ' . $p['mundane_id'] . ' AND ' . Waiver::activeSql('m'))->fetchColumn();
        $this->assertSame(0, $n);
    }

    public function testStatusRepairFixesAStalePair(): void
    {
        $this->mode($this->kid, 'manual', 365);
        $a = $this->fx->createPlayer($this->park, 'a');
        Waiver::recordManual($this->officer['mundane_id'], $a['mundane_id'], 'officer');
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "mundane SET waiver_expires = '2001-01-01' WHERE mundane_id = {$a['mundane_id']}");
        $this->assertSame(0, Waiver::statusFor($a['mundane_id'])['Waivered']);
        $this->assertSame(1, Waiver::statusFor($a['mundane_id'], true)['Waivered']);
        $this->assertSame($this->days(365), $this->fx->waiverExpires($a['mundane_id']));
    }

    public function testExpireWaiversClearsBothAndNotifyAddsOneBellPerPlayer(): void
    {
        $this->mode($this->kid, 'manual', 365);
        $a = $this->fx->createPlayer($this->park, 'a');
        $id = Waiver::recordManual($this->officer['mundane_id'], $a['mundane_id'], 'officer');
        $r = Waiver::expireWaivers([$id], 1, 'bulk_expire', true);
        $this->assertSame(1, $r['Count']);
        $this->assertSame(0, $this->fx->flag($a['mundane_id']));
        $this->assertNull($this->fx->waiverExpires($a['mundane_id']));
        $n = (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . "notification WHERE mundane_id = {$a['mundane_id']} AND type = 'waiver_expired'")->fetchColumn();
        $this->assertSame(1, $n);
    }

    public function testDatingUndatedRowsSetsWaiverExpiresOnlyForThoseSignedPlayers(): void
    {
        $dated = $this->fx->createPlayer($this->park, 'dated', 1);
        $none = $this->fx->createPlayer($this->park, 'none', 0);
        Waiver::recompute($dated['mundane_id']);  // legacy undated row
        $this->assertNull($this->fx->waiverExpires($dated['mundane_id']));
        $r = Waiver::saveConfig($this->officer['mundane_id'], $this->kid, ['Mode' => 'manual', 'ExpireDays' => 30]);
        $this->assertSame(0, $r['Status']);
        $this->assertSame($this->days(30), $this->fx->waiverExpires($dated['mundane_id']));
        $this->assertNull($this->fx->waiverExpires($none['mundane_id']));
        $this->assertSame(1, $this->fx->flag($dated['mundane_id']));
    }

    public function testBackfillSqlIsRerunnable(): void
    {
        $this->mode($this->kid, 'manual', 365);
        $a = $this->fx->createPlayer($this->park, 'a');
        Waiver::recordManual($this->officer['mundane_id'], $a['mundane_id'], 'officer');
        $b = $this->fx->createPlayer($this->park, 'b');
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "mundane SET waivered = 1 WHERE mundane_id = {$b['mundane_id']}");
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'waiver (mundane_id, kingdom_id, park_id, source, status, confirm_method, signed_at, expires_on, created_at, updated_at)'
            . " VALUES (?, ?, 0, 'legacy', 'active', 'legacy', NULL, NULL, NOW(), NOW())")->execute([$b['mundane_id'], $this->kid]);
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "mundane SET waiver_expires = NULL WHERE mundane_id = {$a['mundane_id']}");
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/db-migrations/2026-12-21d-digital-waivers-expiry-backfill.sql');
        for ($i = 0; $i < 2; $i++) {
            $this->pdo->exec($sql);
            $this->assertSame($this->days(365), $this->fx->waiverExpires($a['mundane_id']));
            $this->assertNull($this->fx->waiverExpires($b['mundane_id']));
        }
    }
}

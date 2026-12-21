<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Support/WaiverFixture.php';
require_once __DIR__ . '/../Support/FakeWaiverProvider.php';

/** Waiver::reconcileAll: the optional, manually run provider reconcile across both pull modes. */
final class WaiverSweepTest extends TestCase
{
    private WaiverFixture $fx;
    private PDO $pdo;
    private int $kid = 0;
    private int $park = 0;
    private array $officer = [];
    private FakeWaiverProvider $sw;
    private FakeWaiverForeverProvider $wf;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        unset($_SESSION['is_authorized_mundane_id']);
        Legend::clearMemo();
        WaiverProviders::reset();
        $this->sw = new FakeWaiverProvider();
        $this->wf = new FakeWaiverForeverProvider();
        WaiverProviders::override('smartwaiver', $this->sw);
        WaiverProviders::override('waiverforever', $this->wf);
        $this->fx = WaiverFixture::create();
        $this->pdo = $this->fx->pdo();
        $this->kid = $this->fx->createKingdom('sw');
        $this->park = $this->fx->createPark($this->kid, 'a');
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

    private function configure(string $mode): void
    {
        $r = Waiver::saveConfig($this->officer['mundane_id'], $this->kid, [
            'Mode' => $mode, 'ExpireDays' => 365, 'Settings' => ['api_key' => 'key-ABCDEF123456', 'template_id' => 'tpl1'],
        ]);
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
    }

    private function mine(array $report): ?array
    {
        foreach ($report as $r) {
            if ($r['KingdomId'] === $this->kid) {
                return $r;
            }
        }

        return null;
    }

    public function testThereIsNoExpirySweepAnyMore(): void
    {
        $this->assertFalse(method_exists(Waiver::class, 'sweepExpiry'));
        $this->assertFalse(method_exists('WaiverNotice', 'stageFor'));
    }

    public function testReconcileCoversBothPullModes(): void
    {
        $this->configure('smartwaiver');
        $r = $this->mine(Waiver::reconcileAll(time()));
        $this->assertSame('smartwaiver', $r['Mode']);
        $this->assertNull($r['Error']);
        $this->assertNotEmpty(array_filter($this->sw->calls, static fn ($c) => $c[0] === 'listSince'));

        $this->configure('waiverforever');
        $this->pdo->exec('UPDATE ' . DB_PREFIX . 'waiver_config SET last_sync_at = NULL WHERE kingdom_id = ' . $this->kid);
        $r = $this->mine(Waiver::reconcileAll(time()));
        $this->assertSame('waiverforever', $r['Mode']);
        $this->assertNotEmpty(array_filter($this->wf->calls, static fn ($c) => $c[0] === 'listSince'));
    }

    public function testNonPullModesAreSkipped(): void
    {
        Waiver::saveConfig($this->officer['mundane_id'], $this->kid, ['Mode' => 'manual']);
        $this->assertNull($this->mine(Waiver::reconcileAll(time())));
    }

    public function testProviderErrorIsReportedAndRecorded(): void
    {
        $this->configure('waiverforever');
        $this->wf->throwOnList = new RuntimeException('provider down');
        $r = $this->mine(Waiver::reconcileAll(time()));
        $this->assertSame('provider down', $r['Error']);
        $this->assertSame('provider down', Waiver::getConfig($this->kid)['LastError']);
    }

    public function testSuccessStampsLastSync(): void
    {
        $this->configure('waiverforever');
        Waiver::reconcileAll(time());
        $this->assertNotNull(Waiver::getConfig($this->kid)['LastSyncAt']);
    }

    public function testNoBellsOrFlagFlipsFromExpiry(): void
    {
        $p = $this->fx->createPlayer($this->park, 'lapsed', 1, date('Y-m-d', strtotime('-3 days')));
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'waiver (mundane_id, kingdom_id, park_id, source, status, confirm_method, signed_at, expires_on, created_at, updated_at)'
            . " VALUES (?, ?, 0, 'manual', 'active', 'officer', NULL, ?, NOW(), NOW())")->execute([$p['mundane_id'], $this->kid, date('Y-m-d', strtotime('-3 days'))]);
        Waiver::reconcileAll(time());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . "notification WHERE mundane_id = {$p['mundane_id']}")->fetchColumn());
        $this->assertSame(0, Waiver::statusFor($p['mundane_id'])['Waivered'], 'read-time expiry needs no job');
    }
}

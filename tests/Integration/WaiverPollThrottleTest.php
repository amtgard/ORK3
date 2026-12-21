<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Support/WaiverFixture.php';
require_once __DIR__ . '/../Support/FakeWaiverProvider.php';

/** Waiver::checkPending: DB-backed per-player and per-kingdom-key poll throttling, and the renewal waiver id. */
final class WaiverPollThrottleTest extends TestCase
{
    private WaiverFixture $fx;
    private PDO $pdo;
    private FakeWaiverProvider $fake;
    private int $kid = 0;
    private int $park = 0;
    private array $officer = [];
    private int $seq = 0;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        unset($_SESSION['is_authorized_mundane_id']);
        Legend::clearMemo();
        WaiverProviders::reset();
        $this->fake = new FakeWaiverProvider();
        WaiverProviders::override('smartwaiver', $this->fake);
        $this->fx = WaiverFixture::create();
        $this->pdo = $this->fx->pdo();
        Waiver::$pollThrottleSeconds = 25;  // the fixture turns it off for other suites
        $this->kid = $this->fx->createKingdom('pt');
        $this->park = $this->fx->createPark($this->kid, 'a');
        $this->officer = $this->fx->createKingdomOfficer($this->kid, 'ko');
        $r = Waiver::saveConfig($this->officer['mundane_id'], $this->kid, [
            'Mode' => 'smartwaiver', 'ExpireDays' => 365, 'Settings' => ['api_key' => 'key-ABCDEF123456', 'template_id' => 'tpl1'],
        ]);
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "waiver_rate WHERE scope_key LIKE 'k:{$this->kid}:%'");
    }

    protected function tearDown(): void
    {
        Waiver::$pollThrottleSeconds = 0;
        WaiverProviders::reset();
        if (isset($this->fx)) {
            Legend::clearMemo();
            $this->fx->cleanup();
        }
    }

    private function finds(): int
    {
        return count(array_filter($this->fake->calls, static fn ($c) => $c[0] === 'findByReference'));
    }

    private function player(string $s): array
    {
        $p = $this->fx->createPlayer($this->park, $s);
        $this->assertSame(0, Waiver::beginSigning($p['mundane_id'], 'profile')['Status']);

        return $p;
    }

    public function testAPlayerIsCheckedAtMostOncePerWindowAcrossRequests(): void
    {
        $p = $this->player('a');
        Waiver::checkPending($p['mundane_id']);
        Waiver::checkPending($p['mundane_id']);
        Waiver::checkPending($p['mundane_id']);
        $this->assertSame(1, $this->finds(), 'three polls inside one window reach the provider once');
        // Still answers from stored state while throttled.
        $this->assertSame('none', Waiver::checkPending($p['mundane_id'])['State']);
    }

    public function testManualCheckHasAShorterWindowButIsStillLimited(): void
    {
        $p = $this->player('m');
        Waiver::checkPending($p['mundane_id']);
        $this->assertSame(1, $this->finds());
        // A person pressing "check now" uses the 5s window: its own bucket start may or may not roll over,
        // but repeated manual presses in the same instant are collapsed.
        Waiver::checkPending($p['mundane_id'], true);
        Waiver::checkPending($p['mundane_id'], true);
        Waiver::checkPending($p['mundane_id'], true);
        $this->assertLessThanOrEqual(3, $this->finds());
        $this->assertGreaterThanOrEqual(1, $this->finds());
    }

    public function testKingdomKeyBudgetCapsProviderRequestsPerMinute(): void
    {
        $budget = 20;  // SmartWaiver poll budget per minute
        $players = [];
        for ($i = 0; $i < $budget + 15; $i++) {
            $players[] = $this->player('b' . $i);
        }
        foreach ($players as $p) {
            Waiver::checkPending($p['mundane_id']);
        }
        $this->assertSame($budget, $this->finds(), 'players are distinct (own windows), the shared key window stops at the budget');
        $hits = (int) $this->pdo->query('SELECT hits FROM ' . DB_PREFIX . "waiver_rate WHERE scope_key = 'k:{$this->kid}:smartwaiver'")->fetchColumn();
        $this->assertGreaterThanOrEqual($budget, $hits);
    }

    public function testRenewalReportsTheNewWaiverId(): void
    {
        $p = $this->player('r');
        $ref = (string) end(array_values(array_filter($this->fake->calls, static fn ($c) => $c[0] === 'beginSigning')))[1][3]['Reference'];
        $old = Waiver::recordManual($this->officer['mundane_id'], $p['mundane_id'], 'officer');
        $this->assertSame($old, Waiver::checkPending($p['mundane_id'])['WaiverId'], 'the current waiver id is reported');
        Waiver::$pollThrottleSeconds = 0;
        $this->fake->findResult = new SignedWaiver(providerWaiverId: 'REN1', templateId: 'tpl1', reference: $ref, signedAt: date('Y-m-d H:i:s'));
        $r = Waiver::checkPending($p['mundane_id']);
        $this->assertSame(1, $r['Ingested']);
        $this->assertSame('active', $r['State']);
        $this->assertNotSame($old, $r['WaiverId'], 'a renewal shows a different waiver id than the one already active');
    }

    public function testSignPagePollsGentlyAndOnlyCountsANewWaiver(): void
    {
        $tpl = (string) file_get_contents(DIR_UI . 'template/revised-frontend/Waiver_sign.tpl');
        $this->assertStringContainsString('}, 15000);', $tpl);
        $this->assertStringContainsString('> 300000', $tpl);
        $this->assertStringContainsString("j.state === 'active' && (j.ingested > 0 || (j.waiver_id > 0 && j.waiver_id !== baseWaiverId))", $tpl);
        $this->assertStringNotContainsString("if (j.state === 'active') { success", $tpl);
    }
}

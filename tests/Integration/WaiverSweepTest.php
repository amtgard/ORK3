<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Support/WaiverFixture.php';
require_once __DIR__ . '/../Support/FakeWaiverProvider.php';

/** Waiver::sweepExpiry and reconcileAll: the nightly expiry flip and the one-per-stage bell. */
final class WaiverSweepTest extends TestCase
{
    private WaiverFixture $fx;
    private PDO $pdo;
    private int $kid = 0;
    private int $park = 0;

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
        $this->kid = $this->fx->createKingdom('sw');
        $this->park = $this->fx->createPark($this->kid, 'a');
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

    private function mode(string $mode, int $warn = 30): void
    {
        $this->pdo->exec('INSERT INTO ' . DB_PREFIX . "waiver_config (kingdom_id, mode, warn_days, created_at, updated_at) VALUES ({$this->kid}, '$mode', $warn, NOW(), NOW())");
    }

    private function active(int $mid, ?string $expires): int
    {
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'waiver (mundane_id, kingdom_id, park_id, source, status, confirm_method, signed_at, expires_on, created_at, updated_at)
             VALUES (?, ?, 0, \'manual\', \'active\', \'officer\', NULL, ?, NOW(), NOW())'
        )->execute([$mid, $this->kid, $expires]);

        return (int) $this->pdo->lastInsertId();
    }

    /** @return list<array<string,mixed>> */
    private function bells(int $mid): array
    {
        return $this->pdo->query('SELECT type, message, link FROM ' . DB_PREFIX . "notification WHERE mundane_id = $mid ORDER BY notification_id")->fetchAll(PDO::FETCH_ASSOC);
    }

    public function testSweepFlipsExpiredAndClearsFlag(): void
    {
        $p = $this->fx->createPlayer($this->park, 'a', 1);
        $stale = $this->active($p['mundane_id'], $this->days(-1));
        $keep = $this->fx->createPlayer($this->park, 'b', 1);
        $this->active($keep['mundane_id'], $this->days(5));
        $never = $this->fx->createPlayer($this->park, 'c', 1);
        $this->active($never['mundane_id'], null);

        $r = Waiver::sweepExpiry(date('Y-m-d'));
        $this->assertSame(1, $r['Expired']);
        $this->assertSame(1, $r['Recomputed']);
        $row = $this->fx->waiverRows($p['mundane_id'])[0];
        $this->assertSame($stale, (int) $row['waiver_id']);
        $this->assertSame('expired', $row['status']);
        $this->assertSame(0, $this->fx->flag($p['mundane_id']));
        $this->assertSame(1, $this->fx->flag($keep['mundane_id']));
        $this->assertSame(1, $this->fx->flag($never['mundane_id']));
        $this->assertSame('active', $this->fx->waiverRows($never['mundane_id'])[0]['status']);
        // Re-running changes nothing.
        $this->assertSame(['Expired' => 0, 'Notified' => 0, 'Recomputed' => 0], Waiver::sweepExpiry(date('Y-m-d')));
    }

    public function testSweepNotifiesStageOnceEach(): void
    {
        $this->mode('manual', 30);
        $p = $this->fx->createPlayer($this->park, 'st', 1);
        $mid = $p['mundane_id'];
        $wid = $this->active($mid, $this->days(20));

        $this->assertSame(1, Waiver::sweepExpiry(date('Y-m-d'))['Notified']);
        $this->assertSame(0, Waiver::sweepExpiry(date('Y-m-d'))['Notified'], 'stage 1 only once');
        $b = $this->bells($mid);
        $this->assertCount(1, $b);
        $this->assertSame('waiver_expiring', $b[0]['type']);
        $this->assertSame('Your waiver expires in 20 days. Renew it from your profile.', $b[0]['message']);
        $this->assertStringContainsString('Player/profile/' . $mid, $b[0]['link']);

        // Seven days before the end.
        $today = $this->days(13);
        $this->assertSame(1, Waiver::sweepExpiry($today)['Notified']);
        $this->assertSame(0, Waiver::sweepExpiry($today)['Notified']);
        $this->assertSame('Your waiver expires in 7 days. Renew it from your profile.', $this->bells($mid)[1]['message']);

        // After the date: the row flips and the expired bell is sent once.
        $after = $this->days(21);
        $r = Waiver::sweepExpiry($after);
        $this->assertSame(1, $r['Expired']);
        $this->assertSame(1, $r['Notified']);
        $this->assertSame(0, Waiver::sweepExpiry($after)['Notified']);
        $b = $this->bells($mid);
        $this->assertCount(3, $b);
        $this->assertSame('waiver_expired', $b[2]['type']);
        $this->assertSame('Your waiver has expired. Sign a new one from your profile.', $b[2]['message']);
        $this->assertSame(3, (int) $this->pdo->query('SELECT notified_stage FROM ' . DB_PREFIX . "waiver WHERE waiver_id = $wid")->fetchColumn());
    }

    public function testSweepSkipsLegends(): void
    {
        $this->mode('manual', 30);
        $p = $this->fx->createPlayer($this->park, 'lg', 1);
        $this->active($p['mundane_id'], $this->days(-3));
        $q = $this->fx->createPlayer($this->park, 'lg2', 1);
        $this->active($q['mundane_id'], $this->days(3));
        $this->fx->setLegend($p['mundane_id']);
        $this->fx->setLegend($q['mundane_id']);
        Legend::clearMemo();
        $r = Waiver::sweepExpiry(date('Y-m-d'));
        $this->assertSame(['Expired' => 0, 'Notified' => 0, 'Recomputed' => 0], $r);
        $this->assertSame('active', $this->fx->waiverRows($p['mundane_id'])[0]['status']);
        $this->assertSame(1, $this->fx->flag($p['mundane_id']));
        $this->assertSame([], $this->bells($p['mundane_id']));
        $this->assertSame([], $this->bells($q['mundane_id']));
    }

    public function testSweepSkipsModeNoneNotifications(): void
    {
        // No config row at all, then an explicit mode-none row: rows still flip, no bells.
        $p = $this->fx->createPlayer($this->park, 'mn', 1);
        $this->active($p['mundane_id'], $this->days(-2));
        $q = $this->fx->createPlayer($this->park, 'mn2', 1);
        $this->active($q['mundane_id'], $this->days(2));
        $r = Waiver::sweepExpiry(date('Y-m-d'));
        $this->assertSame(1, $r['Expired']);
        $this->assertSame(0, $r['Notified']);
        $this->mode('none');
        $this->assertSame(0, Waiver::sweepExpiry(date('Y-m-d'))['Notified']);
        $this->assertSame([], $this->bells($p['mundane_id']));
        $this->assertSame([], $this->bells($q['mundane_id']));
    }

    public function testSweepDoesNotNotifyBulkExpiredRows(): void
    {
        $this->mode('manual', 30);
        $quiet = $this->fx->createPlayer($this->park, 'bq');
        $loud = $this->fx->createPlayer($this->park, 'bl');
        $wq = Waiver::recordManual(1, $quiet['mundane_id'], 'officer');
        $wl = Waiver::recordManual(1, $loud['mundane_id'], 'officer');
        Waiver::expireWaivers([$wq], 1, 'bulk_expire', false);
        Waiver::expireWaivers([$wl], 1, 'bulk_expire', true);

        $r = Waiver::sweepExpiry(date('Y-m-d'));
        $this->assertSame(1, $r['Notified']);
        $this->assertSame([], $this->bells($quiet['mundane_id']));
        $b = $this->bells($loud['mundane_id']);
        $this->assertCount(1, $b);
        $this->assertSame('waiver_expired', $b[0]['type']);
        $this->assertSame(0, Waiver::sweepExpiry(date('Y-m-d'))['Notified']);
    }

    public function testSweepIgnoresSupersededHistoryOfRenewedPlayers(): void
    {
        $this->mode('manual', 30);
        $p = $this->fx->createPlayer($this->park, 'rn');
        $old = Waiver::recordManual(1, $p['mundane_id'], 'officer');
        Waiver::expireWaivers([$old], 1, 'bulk_expire', true);   // an old expired row that would still notify...
        Waiver::recordManual(1, $p['mundane_id'], 'officer');     // ...but the player has renewed.
        $this->assertSame(0, Waiver::sweepExpiry(date('Y-m-d'))['Notified']);
        $this->assertSame([], $this->bells($p['mundane_id']));
    }

    public function testReconcileAllIngestsListedWaiversAndRecordsSync(): void
    {
        $fake = new FakeWaiverProvider();
        WaiverProviders::override('smartwaiver', $fake);
        $officer = $this->fx->createKingdomOfficer($this->kid, 'ko');
        $r = Waiver::saveConfig($officer['mundane_id'], $this->kid, [
            'Mode' => 'smartwaiver', 'ExpireDays' => 365, 'Settings' => ['api_key' => 'sw-key-abcdef', 'template_id' => 'tpl1'],
        ]);
        $this->assertSame(0, $r['Status']);
        $p = $this->fx->createPlayer($this->park, 'rc');
        $this->assertSame(0, Waiver::beginSigning($p['mundane_id'], 'profile')['Status']);
        $ref = (string) $this->pdo->query('SELECT CONCAT(\'ork_\', mundane_id, \'_\', nonce) FROM ' . DB_PREFIX . "waiver_intent WHERE mundane_id = {$p['mundane_id']}")->fetchColumn();
        $listed = new SignedWaiver('LIST1', 'tpl1', $ref, date('Y-m-d H:i:s'));
        $foreign = new SignedWaiver('LIST2', 'tpl1', null, date('Y-m-d H:i:s'));
        $fake->listResult = ['Waivers' => [$listed, $foreign], 'More' => false];
        $fake->fetchResult = $listed;

        $now = time();
        $out = Waiver::reconcileAll($now);
        $mine = array_values(array_filter($out, fn ($r) => $r['KingdomId'] === $this->kid));
        $this->assertCount(1, $mine);
        $this->assertSame(2, $mine[0]['Fetched']);
        $this->assertSame(1, $mine[0]['Created']);
        $this->assertNull($mine[0]['Error']);
        $this->assertSame(1, $this->fx->flag($p['mundane_id']));
        $cfg = Waiver::getConfig($this->kid);
        $this->assertNotNull($cfg['LastSyncAt']);
        $this->assertNull($cfg['LastError']);
        // fromDts is at least an hour back from the current hour boundary.
        $list = array_values(array_filter($fake->calls, static fn ($c) => $c[0] === 'listSince'))[0][1];
        $this->assertLessThanOrEqual(intdiv($now, 3600) * 3600 - 3600, strtotime($list[0]));
        $this->assertSame(0, $list[1]);
    }

    public function testReconcileAllRecordsProviderError(): void
    {
        $fake = new FakeWaiverProvider();
        $fake->throwOnList = new RuntimeException('HTTP 500');
        WaiverProviders::override('smartwaiver', $fake);
        $officer = $this->fx->createKingdomOfficer($this->kid, 'ko');
        Waiver::saveConfig($officer['mundane_id'], $this->kid, [
            'Mode' => 'smartwaiver', 'Settings' => ['api_key' => 'sw-key-abcdef', 'template_id' => 'tpl1'],
        ]);
        $out = array_values(array_filter(Waiver::reconcileAll(time()), fn ($r) => $r['KingdomId'] === $this->kid));
        $this->assertSame('HTTP 500', $out[0]['Error']);
        $this->assertSame('HTTP 500', Waiver::getConfig($this->kid)['LastError']);
    }

    public function testRosterAndCounts(): void
    {
        $this->mode('manual', 30);
        $officer = $this->fx->createKingdomOfficer($this->kid, 'ko');
        $soon = $this->fx->createPlayer($this->park, 'soon');
        $this->active($soon['mundane_id'], $this->days(10));
        $far = $this->fx->createPlayer($this->park, 'far');
        $this->active($far['mundane_id'], $this->days(200));
        $gone = $this->fx->createPlayer($this->park, 'gone');
        $this->active($gone['mundane_id'], $this->days(-4));
        $renewed = $this->fx->createPlayer($this->park, 'renewed');
        Waiver::recordManual(1, $renewed['mundane_id'], 'officer');
        $uid = $officer['mundane_id'];

        $exp = Waiver::roster($uid, $this->kid, 'expiring');
        $this->assertSame(0, $exp['Status']);
        $this->assertSame([$soon['mundane_id']], array_column($exp['Rows'], 'MundaneId'));
        $this->assertSame('expiring', $exp['Rows'][0]['State']);
        $this->assertSame($this->days(10), $exp['Rows'][0]['ExpiresOn']);
        $gone_ = Waiver::roster($uid, $this->kid, 'expired');
        $this->assertSame([$gone['mundane_id']], array_column($gone_['Rows'], 'MundaneId'));
        $this->assertSame([], Waiver::roster($uid, $this->kid, 'expired', $this->park + 99999)['Rows']);
        $this->assertSame(1, Waiver::roster($uid, $this->kid, 'bogus')['Status']);
        $this->assertSame(3, Waiver::roster($far['mundane_id'], $this->kid, 'expired')['Status']);
        $this->assertSame(3, Waiver::pendingForKingdom($far['mundane_id'], $this->kid)['Status']);
        $this->assertSame(['Pending' => 0, 'Expiring' => 1, 'Expired' => 1], Waiver::counts($this->kid));
    }
}

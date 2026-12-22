<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Support/WaiverFixture.php';
require_once __DIR__ . '/../Support/FakeWaiverProvider.php';

/** Provider-side changes reaching ORK, Sync now, and the optional reconcile. */
final class WaiverProviderStateTest extends TestCase
{
    private WaiverFixture $fx;
    private PDO $pdo;
    private int $kid = 0;
    private int $park = 0;
    private array $officer = [];
    private array $player = [];
    private FakeWaiverForeverProvider $wf;
    private int $seq = 0;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        unset($_SESSION['is_authorized_mundane_id']);
        Legend::clearMemo();
        WaiverProviders::reset();
        $this->wf = new FakeWaiverForeverProvider();
        WaiverProviders::override('waiverforever', $this->wf);
        $this->fx = WaiverFixture::create();
        $this->pdo = $this->fx->pdo();
        $this->kid = $this->fx->createKingdom('ps');
        $this->park = $this->fx->createPark($this->kid, 'a');
        $this->officer = $this->fx->createKingdomOfficer($this->kid, 'ko');
        $this->player = $this->fx->createPlayer($this->park, 'signer');
        $r = Waiver::saveConfig($this->officer['mundane_id'], $this->kid, [
            'Mode' => 'waiverforever', 'ExpireDays' => 365, 'Settings' => ['api_key' => 'key-ABCDEF123456', 'template_id' => 'tpl1'],
        ]);
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
    }

    protected function tearDown(): void
    {
        WaiverProviders::reset();
        if (isset($this->fx)) {
            Legend::clearMemo();
            $this->fx->cleanup();
        }
    }

    private function sw(?string $ref, array $o = []): SignedWaiver
    {
        $this->seq++;

        return new SignedWaiver(
            providerWaiverId: $o['id'] ?? ('PS' . $this->seq . bin2hex(random_bytes(3))),
            templateId: 'tpl1',
            reference: $ref,
            signedAt: date('Y-m-d H:i:s'),
            providerExpiresOn: $o['pexp'] ?? null,
            providerExpired: $o['pexpired'] ?? false,
            signerName: $o['name'] ?? '',
            state: $o['state'] ?? SignedWaiver::ACCEPTED,
            templateVersion: $o['ver'] ?? null,
        );
    }

    /** Sign a player in through the provider and return the stored waiver id. */
    private function signed(array $player, string $pid, string $ref): int
    {
        $this->wf->beginResult['ProviderReference'] = $ref;
        Waiver::beginSigning($player['mundane_id'], 'profile');
        $r = Waiver::ingest($this->kid, $this->sw($ref, ['id' => $pid]), 'webhook');
        $this->assertSame('created', $r['Result']);

        return (int) $r['WaiverId'];
    }

    private function row(int $wid): array
    {
        return $this->pdo->query('SELECT * FROM ' . DB_PREFIX . 'waiver WHERE waiver_id = ' . $wid)->fetch(PDO::FETCH_ASSOC);
    }

    public function testRevokedAtTheProviderRevokesTheRow(): void
    {
        $wid = $this->signed($this->player, 'PW1', 'trkR1');
        $this->assertSame(1, $this->fx->flag($this->player['mundane_id']));
        $r = Waiver::ingest($this->kid, $this->sw('trkR1', ['id' => 'PW1', 'state' => SignedWaiver::REVOKED]), 'sweep');
        $this->assertSame('revoked', $r['Result']);
        $row = $this->row($wid);
        $this->assertSame('revoked', $row['status']);
        $this->assertSame('provider_revoked', $row['status_reason']);
        $this->assertSame('revoked', $row['provider_status']);
        $this->assertSame(0, $this->fx->flag($this->player['mundane_id']));
        $this->assertNull($this->fx->waiverExpires($this->player['mundane_id']));
    }

    public function testProviderExpiredExpiresTheRow(): void
    {
        $wid = $this->signed($this->player, 'PW2', 'trkE1');
        $this->assertSame('expired', Waiver::ingest($this->kid, $this->sw('trkE1', ['id' => 'PW2', 'pexpired' => true]), 'sweep')['Result']);
        $this->assertSame('provider_expired', $this->row($wid)['status_reason']);
        $this->assertSame(0, $this->fx->flag($this->player['mundane_id']));
    }

    public function testMissingAtTheProviderChangesNothingButTheStamp(): void
    {
        $wid = $this->signed($this->player, 'PW3', 'trkM1');
        $this->wf->fetchById['PW3'] = null;
        $s = Waiver::syncPlayer($this->officer['mundane_id'], $this->player['mundane_id']);
        $this->assertSame(0, $s['Status']);
        $this->assertSame(1, $s['Rechecked']);
        $row = $this->row($wid);
        $this->assertSame('active', $row['status']);
        $this->assertSame('missing', $row['provider_status']);
        $this->assertSame(1, $this->fx->flag($this->player['mundane_id']));
    }

    public function testEarlierProviderDateLowersExpiry(): void
    {
        $wid = $this->signed($this->player, 'PW4', 'trkD1');
        $early = date('Y-m-d', strtotime('+10 days'));
        Waiver::ingest($this->kid, $this->sw('trkD1', ['id' => 'PW4', 'pexp' => $early, 'name' => 'Late Name', 'ver' => 'v9']), 'sweep');
        $row = $this->row($wid);
        $this->assertSame($early, $row['expires_on']);
        $this->assertSame($early, $this->fx->waiverExpires($this->player['mundane_id']));
        $this->assertSame('Late Name', $row['signer_name']);
        $this->assertSame('v9', $row['template_version']);
    }

    public function testPendingNotStoredThenAcceptedStored(): void
    {
        $this->wf->beginResult['ProviderReference'] = 'trkPd';
        Waiver::beginSigning($this->player['mundane_id'], 'profile');
        $this->assertSame('pending', Waiver::ingest($this->kid, $this->sw('trkPd', ['id' => 'PW5', 'state' => SignedWaiver::PENDING]), 'webhook')['Result']);
        $this->assertSame([], $this->fx->waiverRows($this->player['mundane_id']));
        $this->assertSame('created', Waiver::ingest($this->kid, $this->sw('trkPd', ['id' => 'PW5']), 'webhook')['Result']);
    }

    public function testSyncPlayerAuthorizationAndIngest(): void
    {
        $other = $this->fx->createPlayer($this->park, 'other');
        $this->assertSame(3, Waiver::syncPlayer($other['mundane_id'], $this->player['mundane_id'])['Status']);
        $po = $this->fx->createParkOfficer($this->park, 'po');
        $this->wf->beginResult['ProviderReference'] = 'trkSy';
        Waiver::beginSigning($this->player['mundane_id'], 'profile');
        $this->wf->findByRef['trkSy'] = $this->sw('trkSy', ['id' => 'PW6']);
        $r = Waiver::syncPlayer($po['mundane_id'], $this->player['mundane_id']);
        $this->assertSame(0, $r['Status']);
        $this->assertSame(1, $r['Ingested']);
        $this->assertSame('active', $r['State']);
        $this->assertNotEmpty($r['Changes']);
        $this->assertSame('sync', $this->fx->waiverRows($this->player['mundane_id'])[0]['ingest_via']);
    }

    public function testSyncKingdomCooldownAndAuthorization(): void
    {
        $this->assertSame(3, Waiver::syncKingdom($this->player['mundane_id'], $this->kid)['Status']);
        $r = Waiver::syncKingdom($this->officer['mundane_id'], $this->kid);
        $this->assertSame(0, $r['Status']);
        $this->assertSame('waiverforever', $r['Report']['Mode']);
        $again = Waiver::syncKingdom($this->officer['mundane_id'], $this->kid);
        $this->assertSame(1, $again['Status']);
        $this->assertSame(Waiver::MSG_SYNC_COOLDOWN, $again['Error']);
    }

    public function testSyncKingdomRefusedWhenNotPullMode(): void
    {
        Waiver::saveConfig($this->officer['mundane_id'], $this->kid, ['Mode' => 'manual']);
        $r = Waiver::syncKingdom($this->officer['mundane_id'], $this->kid);
        $this->assertSame(1, $r['Status']);
        $this->assertSame(Waiver::MSG_NOT_PULL, $r['Error']);
    }

    public function testReconcileRechecksAtMost25OldestFirstAndSkipsWalkIns(): void
    {
        $ids = [];
        for ($i = 0; $i < 27; $i++) {
            $p = $this->fx->createPlayer($this->park, 'm' . $i);
            $ids[$i] = $this->signed($p, 'RC' . $i, 'trkRc' . $i);
        }
        // Make rows 0..1 the most recently checked, the rest older.
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "waiver SET provider_checked_at = '2020-01-01 00:00:00' WHERE waiver_id IN (" . implode(',', array_slice($ids, 2)) . ')');
        $this->wf->calls = [];
        $this->wf->listResult = ['Waivers' => [$this->sw('walkin12345', ['id' => 'WALK1'])], 'More' => false];
        $rep = Waiver::reconcileAll(time());
        $mine = array_values(array_filter($rep, fn ($r) => $r['KingdomId'] === $this->kid))[0];
        $this->assertSame(25, $mine['Rechecked']);
        $this->assertSame(1, $mine['Fetched']);
        $this->assertSame(0, $mine['Created']);
        $fetched = array_map(static fn ($c) => $c[1][0], array_values(array_filter($this->wf->calls, static fn ($c) => $c[0] === 'fetchWaiver')));
        $this->assertNotContains('WALK1', $fetched, 'walk-in waivers are not fetched');
        $this->assertNotContains('RC0', $fetched);
        $this->assertNotContains('RC1', $fetched);
    }

    public function testReconcileSurvivesARowThatErrorsAndStampsIt(): void
    {
        $a = $this->signed($this->fx->createPlayer($this->park, 'e0'), 'ER0', 'trkEr0');
        $b = $this->signed($this->fx->createPlayer($this->park, 'e1'), 'ER1', 'trkEr1');
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "waiver SET provider_checked_at = '2020-01-01 00:00:00' WHERE waiver_id = $a");
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "waiver SET provider_checked_at = '2020-01-02 00:00:00' WHERE waiver_id = $b");
        $this->wf->throwOnFetchId['ER0'] = new RuntimeException('boom 500');
        $this->wf->fetchById['ER1'] = $this->sw('trkEr1', ['id' => 'ER1', 'state' => SignedWaiver::REVOKED]);
        $rep = Waiver::reconcileAll(time());
        $mine = array_values(array_filter($rep, fn ($r) => $r['KingdomId'] === $this->kid))[0];
        $this->assertNull($mine['Error']);
        $this->assertSame(1, $mine['Errors']);
        $this->assertSame(2, $mine['Rechecked']);
        $this->assertSame(1, $mine['Revoked'], 'the row after the failing one is still processed');
        $ra = $this->row($a);
        $this->assertSame('error', $ra['provider_status']);
        $this->assertGreaterThan('2020-01-02', (string) $ra['provider_checked_at'], 'stamped so it no longer heads the queue');
        $this->assertSame('active', $ra['status']);
        $this->assertNotNull(Waiver::getConfig($this->kid)['LastSyncAt']);
    }

    public function testReconcileWalksEveryPageOf700Records(): void
    {
        $pages = [];
        $this->wf->listFn = function (int $page) use (&$pages): array {
            $pages[] = $page;
            $n = $page < 2 ? 300 : 100;  // 700 records in SmartWaiver-size pages
            $w = [];
            for ($i = 0; $i < $n; $i++) {
                $w[] = $this->sw(null, ['id' => 'BULK' . $page . '_' . $i]);
            }

            return ['Waivers' => $w, 'More' => $n === 300];
        };
        $rep = Waiver::reconcileAll(time());
        $mine = array_values(array_filter($rep, fn ($r) => $r['KingdomId'] === $this->kid))[0];
        $this->assertSame([0, 1, 2], $pages);
        $this->assertSame(700, $mine['Fetched']);
    }

    public function testReconcileIngestsAMissedWebhookAndCountsRevocations(): void
    {
        $p = $this->fx->createPlayer($this->park, 'rv');
        $this->signed($p, 'RV1', 'trkRv1');
        $this->wf->fetchById['RV1'] = $this->sw('trkRv1', ['id' => 'RV1', 'state' => SignedWaiver::REVOKED]);
        $q = $this->fx->createPlayer($this->park, 'mi');
        $this->wf->beginResult['ProviderReference'] = 'trkMiss';
        Waiver::beginSigning($q['mundane_id'], 'profile');
        $this->wf->listResult = ['Waivers' => [$this->sw('trkMiss', ['id' => 'MISS1'])], 'More' => false];
        $this->wf->fetchById['MISS1'] = $this->sw('trkMiss', ['id' => 'MISS1']);
        $mine = array_values(array_filter(Waiver::reconcileAll(time()), fn ($r) => $r['KingdomId'] === $this->kid))[0];
        $this->assertSame(1, $mine['Created']);
        $this->assertSame(1, $mine['Revoked']);
        $this->assertSame(0, $this->fx->flag($p['mundane_id']));
        $this->assertSame(1, $this->fx->flag($q['mundane_id']));
        $this->assertSame('sweep', $this->fx->waiverRows($q['mundane_id'])[0]['ingest_via']);
    }
}

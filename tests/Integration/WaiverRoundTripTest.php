<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Support/WaiverFixture.php';
require_once __DIR__ . '/../Support/FakeWaiverProvider.php';

/** The persona round trip: ORK intent -> provider reference -> signed waiver -> the right player. */
final class WaiverRoundTripTest extends TestCase
{
    private WaiverFixture $fx;
    private PDO $pdo;
    private int $kid = 0;
    private int $kid2 = 0;
    private int $park = 0;
    private array $officer = [];
    private array $player = [];
    private FakeWaiverForeverProvider $wf;
    private FakeWaiverProvider $sw;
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
        $this->sw = new FakeWaiverProvider();
        WaiverProviders::override('waiverforever', $this->wf);
        WaiverProviders::override('smartwaiver', $this->sw);
        $this->fx = WaiverFixture::create();
        $this->pdo = $this->fx->pdo();
        $this->kid = $this->fx->createKingdom('rt');
        $this->kid2 = $this->fx->createKingdom('r2');
        $this->park = $this->fx->createPark($this->kid, 'a');
        $this->officer = $this->fx->createKingdomOfficer($this->kid, 'ko');
        $this->player = $this->fx->createPlayer($this->park, 'signer');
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

    private function signed(?string $ref, array $o = []): SignedWaiver
    {
        $this->seq++;

        return new SignedWaiver(
            providerWaiverId: $o['id'] ?? ('RT' . $this->seq . bin2hex(random_bytes(3))),
            templateId: $o['tpl'] ?? 'tpl1',
            reference: $ref,
            signedAt: date('Y-m-d H:i:s'),
            signerName: 'Pat Signer',
            templateVersion: $o['ver'] ?? 'v3',
        );
    }

    public function testBeginSigningStoresProviderRefAndCheckPendingAsksForIt(): void
    {
        $this->configure('waiverforever');
        $this->wf->beginResult = ['Url' => 'https://app.waiverforever.com/pending/x', 'ExpiresAt' => null, 'ConfirmKind' => 'provider', 'ProviderReference' => 'trkAAA1'];
        $r = Waiver::beginSigning($this->player['mundane_id'], 'profile');
        $this->assertSame(0, $r['Status']);
        $this->assertSame('trkAAA1', $this->pdo->query('SELECT provider_ref FROM ' . DB_PREFIX . 'waiver_intent')->fetchColumn());
        $this->assertFalse(Waiver::statusFor($this->player['mundane_id'])['State'] === 'active');
        $this->assertTrue(Waiver::statusFor($this->player['mundane_id'])['OpenIntent']);

        $this->wf->findByRef['trkAAA1'] = $this->signed('trkAAA1', ['id' => 'WFW1']);
        $c = Waiver::checkPending($this->player['mundane_id']);
        $this->assertSame(1, $c['Ingested']);
        $find = array_values(array_filter($this->wf->calls, static fn ($x) => $x[0] === 'findByReference'));
        $this->assertSame('trkAAA1', $find[0][1][0]);
        $row = $this->fx->waiverRows($this->player['mundane_id'])[0];
        $this->assertSame('waiverforever', $row['source']);
        $this->assertSame('tpl1', $row['template_id']);
        $this->assertSame('v3', $row['template_version']);
        $this->assertSame('Pat Signer', $row['signer_name']);
        $this->assertSame('poll', $row['ingest_via']);
        $this->assertSame('accepted', $row['provider_status']);
        $this->assertNotNull($row['provider_checked_at']);
        $this->assertFalse(Waiver::statusFor($this->player['mundane_id'])['OpenIntent']);
    }

    public function testIngestByTrackingRefMatchesTheRightPlayerOnly(): void
    {
        $this->configure('waiverforever');
        $other = $this->fx->createPlayer($this->park, 'other');
        $this->wf->beginResult['ProviderReference'] = 'trkP1';
        Waiver::beginSigning($this->player['mundane_id'], 'profile');
        $this->wf->beginResult['ProviderReference'] = 'trkP2';
        Waiver::beginSigning($other['mundane_id'], 'profile');
        $res = Waiver::ingest($this->kid, $this->signed('trkP2'), 'webhook');
        $this->assertSame('created', $res['Result']);
        $this->assertSame([], $this->fx->waiverRows($this->player['mundane_id']));
        $this->assertCount(1, $this->fx->waiverRows($other['mundane_id']));
        $this->assertSame('unmatched', Waiver::ingest($this->kid, $this->signed('nope999'), 'webhook')['Result']);
        $this->assertSame('unmatched', Waiver::ingest($this->kid, $this->signed(null), 'webhook')['Result']);
    }

    public function testReferenceOfAnotherKingdomsIntentIsRejected(): void
    {
        $this->configure('waiverforever');
        $officer2 = $this->fx->createKingdomOfficer($this->kid2, 'k2');
        Waiver::saveConfig($officer2['mundane_id'], $this->kid2, ['Mode' => 'waiverforever', 'Settings' => ['api_key' => 'key-2222222222', 'template_id' => 'tpl1']]);
        $this->wf->beginResult['ProviderReference'] = 'trkK1';
        Waiver::beginSigning($this->player['mundane_id'], 'profile');
        $res = Waiver::ingest($this->kid2, $this->signed('trkK1'), 'webhook');
        $this->assertSame('rejected', $res['Result']);
        $this->assertSame('kingdom', $res['Reason']);
    }

    public function testSmartWaiverOrkRefStillWorksAndStoresTemplateAndSigner(): void
    {
        $this->configure('smartwaiver');
        Waiver::beginSigning($this->player['mundane_id'], 'profile');
        $calls = array_values(array_filter($this->sw->calls, static fn ($c) => $c[0] === 'beginSigning'));
        $ref = (string) $calls[0][1][3]['Reference'];
        $this->assertNull($this->pdo->query('SELECT provider_ref FROM ' . DB_PREFIX . 'waiver_intent')->fetchColumn());
        $this->assertSame('created', Waiver::ingest($this->kid, $this->signed($ref), 'sweep')['Result']);
        $row = $this->fx->waiverRows($this->player['mundane_id'])[0];
        $this->assertSame('tpl1', $row['template_id']);
        $this->assertSame('Pat Signer', $row['signer_name']);
        $this->assertSame('sweep', $row['ingest_via']);
    }

    public function testBadIngestViaIsStoredAsPoll(): void
    {
        $this->configure('smartwaiver');
        Waiver::beginSigning($this->player['mundane_id'], 'profile');
        $ref = (string) array_values(array_filter($this->sw->calls, static fn ($c) => $c[0] === 'beginSigning'))[0][1][3]['Reference'];
        Waiver::ingest($this->kid, $this->signed($ref), 'profile');
        $this->assertSame('poll', $this->fx->waiverRows($this->player['mundane_id'])[0]['ingest_via']);
    }

    public function testSignerNameOnlyForOfficers(): void
    {
        $this->configure('waiverforever');
        $this->wf->beginResult['ProviderReference'] = 'trkS1';
        Waiver::beginSigning($this->player['mundane_id'], 'profile');
        Waiver::ingest($this->kid, $this->signed('trkS1', ['id' => 'WFS1']), 'webhook');
        $s = Waiver::statusFor($this->player['mundane_id']);
        $this->assertArrayNotHasKey('SignerName', $s);
        $this->assertStringNotContainsString('Pat Signer', json_encode($s));
        $o = Waiver::officerView($this->officer['mundane_id'], $this->player['mundane_id']);
        $this->assertSame('Pat Signer', $o['SignerName']);
        $this->assertSame('tpl1', $o['TemplateId']);
        $this->assertSame('v3', $o['TemplateVersion']);
        $this->assertSame('webhook', $o['IngestVia']);
        $this->assertSame('accepted', $o['ProviderStatus']);
        $this->assertSame('WFS1', $o['ProviderWaiverId']);
        $this->assertSame('Pat Signer', $o['History'][0]['SignerName']);
    }

    public function testNoNoteIsEverWritten(): void
    {
        $this->configure('waiverforever');
        $this->wf->beginResult['ProviderReference'] = 'trkN1';
        Waiver::beginSigning($this->player['mundane_id'], 'profile');
        Waiver::ingest($this->kid, $this->signed('trkN1'), 'webhook');
        $this->assertSame([], array_filter($this->wf->calls, static fn ($c) => str_contains($c[0], 'nnotate')));
    }

    public function testInvalidProviderReferenceRefusesTheLink(): void
    {
        $this->configure('waiverforever');
        $this->wf->beginResult['ProviderReference'] = 'bad ref!';
        $r = Waiver::beginSigning($this->player['mundane_id'], 'profile');
        $this->assertSame(1, $r['Status']);
        $this->assertSame(Waiver::MSG_PROVIDER_DOWN, $r['Error']);
    }

    public function testPendingIsNotStoredThenAcceptedIs(): void
    {
        $this->configure('waiverforever');
        $this->wf->beginResult['ProviderReference'] = 'trkQ1';
        Waiver::beginSigning($this->player['mundane_id'], 'profile');
        $w = new SignedWaiver('WFQ1', 'tpl1', 'trkQ1', date('Y-m-d H:i:s'), state: SignedWaiver::PENDING);
        $this->assertSame('pending', Waiver::ingest($this->kid, $w, 'webhook')['Result']);
        $this->assertSame([], $this->fx->waiverRows($this->player['mundane_id']));
        $this->assertSame('created', Waiver::ingest($this->kid, $this->signed('trkQ1', ['id' => 'WFQ1']), 'webhook')['Result']);
    }

    public function testWebhookRoundTripForWaiverForever(): void
    {
        $this->configure('waiverforever');
        $this->wf->beginResult['ProviderReference'] = 'trkW1';
        Waiver::beginSigning($this->player['mundane_id'], 'profile');
        $this->wf->webhookResult = ['Id' => 'WFW9', 'Verified' => null, 'Waiver' => null];
        $this->wf->fetchById['WFW9'] = $this->signed('trkW1', ['id' => 'WFW9']);
        $tok = Waiver::webhookToken('waiverforever', $this->kid, 1);
        $this->assertSame('created', Waiver::handleWebhook('waiverforever', $this->kid, $tok, '{}', [], ['x-waiverforever-signature' => 'zz'])['Result']);
        $this->assertSame('webhook', $this->fx->waiverRows($this->player['mundane_id'])[0]['ingest_via']);
        $this->assertSame(1, $this->fx->flag($this->player['mundane_id']));
        $hdr = array_values(array_filter($this->wf->calls, static fn ($c) => $c[0] === 'parseWebhook'))[0][1][2];
        $this->assertSame(['x-waiverforever-signature' => 'zz'], $hdr);
    }
}

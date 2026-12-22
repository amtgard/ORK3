<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Support/WaiverFixture.php';
require_once __DIR__ . '/../Support/FakeWaiverProvider.php';

/** Waiver signing orchestration: intents, ingest rules, webhook, polling, link attestation, tokens. */
final class WaiverIngestTest extends TestCase
{
    private WaiverFixture $fx;
    private PDO $pdo;
    private int $kid = 0;
    private int $park = 0;
    private array $officer = [];
    private array $player = [];
    private FakeWaiverProvider $fake;
    private FakeWaiverProvider $link;
    private int $wseq = 0;

    private const KEY = 'sw-live-key-ABCDEF123456';

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        unset($_SESSION['is_authorized_mundane_id']);
        Legend::clearMemo();
        WaiverProviders::reset();
        $this->fake = new FakeWaiverProvider();
        $this->link = new FakeWaiverProvider('link', 'Link');
        $this->link->schema = [
            ['Key' => 'url_template', 'Label' => 'URL', 'Type' => 'url', 'Required' => true, 'Default' => '', 'Help' => ''],
            ['Key' => 'confirm', 'Label' => 'Confirm', 'Type' => 'select', 'Required' => false, 'Default' => 'officer', 'Help' => ''],
        ];
        $this->link->pull = false;
        $this->link->beginResult = ['Url' => 'https://forms.example.test/x', 'ExpiresAt' => null, 'ConfirmKind' => 'link', 'ProviderReference' => null];
        WaiverProviders::override('smartwaiver', $this->fake);
        WaiverProviders::override('link', $this->link);
        $this->fx = WaiverFixture::create();
        $this->pdo = $this->fx->pdo();
        $this->kid = $this->fx->createKingdom('ig');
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

    private function configureSmartWaiver(array $over = [], array $settings = []): void
    {
        $r = Waiver::saveConfig($this->officer['mundane_id'], $this->kid, $over + [
            'Mode' => 'smartwaiver', 'ExpireDays' => 365, 'ParkMovePolicy' => 'keep',
            'Settings' => $settings + ['api_key' => self::KEY, 'template_id' => 'tpl1'],
        ]);
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
    }

    private function configureLink(): void
    {
        $r = Waiver::saveConfig($this->officer['mundane_id'], $this->kid, [
            'Mode' => 'link', 'ExpireDays' => 365, 'Settings' => ['url_template' => 'https://forms.example.test/x?id={mundane_id}'],
        ]);
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
    }

    private function days(int $n): string
    {
        return date('Y-m-d', strtotime('+' . $n . ' days'));
    }

    /** Begin signing and return the reference the provider was given. */
    private function reference(int $mid): string
    {
        $r = Waiver::beginSigning($mid, 'profile');
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        $calls = array_values(array_filter($this->fake->calls, static fn ($c) => $c[0] === 'beginSigning'));

        return (string) end($calls)[1][3]['Reference'];
    }

    private function sw(?string $ref, array $o = []): SignedWaiver
    {
        $this->wseq++;

        return new SignedWaiver(
            providerWaiverId: $o['id'] ?? ('W' . $this->wseq . bin2hex(random_bytes(3))),
            templateId: $o['tpl'] ?? 'tpl1',
            reference: $ref,
            signedAt: $o['signed'] ?? date('Y-m-d H:i:s'),
            providerExpiresOn: $o['pexp'] ?? null,
            providerExpired: $o['pexpired'] ?? false,
            verified: $o['verified'] ?? true,
            signerName: 'Test Signer',
        );
    }

    public function testBeginSigningCreatesIntentAndReusesLiveOne(): void
    {
        $this->configureSmartWaiver();
        $this->fake->beginResult = ['Url' => 'https://sw.example.test/p/1', 'ExpiresAt' => date('Y-m-d H:i:s', time() + 86400), 'ConfirmKind' => 'provider', 'ProviderReference' => null];
        $this->fake->disclosureResult = ['SendsName' => true, 'SendsEmail' => false];
        $r = Waiver::beginSigning($this->player['mundane_id'], 'profile');
        $this->assertSame(0, $r['Status']);
        $this->assertSame('redirect', $r['Kind']);
        $this->assertSame('https://sw.example.test/p/1', $r['Url']);
        $this->assertSame('provider', $r['ConfirmKind']);
        $this->assertSame('smartwaiver', $r['Mode']);
        $this->assertSame('none', $r['State']);
        $this->assertTrue($r['SendsName']);
        $this->assertFalse($r['SendsEmail']);
        $this->assertSame($this->player['mundane_id'], (int) $this->pdo->query('SELECT mundane_id FROM ' . DB_PREFIX . 'waiver_intent')->fetchColumn());

        $call = array_values(array_filter($this->fake->calls, static fn ($c) => $c[0] === 'beginSigning'))[0][1];
        $this->assertSame(self::KEY, $call[1]['api_key']);
        $this->assertSame('tpl1', $call[0]['template_id']);
        $this->assertMatchesRegularExpression('/^ork_' . $this->player['mundane_id'] . '_[0-9a-f]{16}$/', $call[3]['Reference']);
        $this->assertStringContainsString('Waiver/done', $call[3]['ReturnUrl']);
        $this->assertSame($this->player['mundane_id'], $call[2]['MundaneId']);

        $again = Waiver::beginSigning($this->player['mundane_id'], 'profile');
        $this->assertSame('https://sw.example.test/p/1', $again['Url']);
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'waiver_intent')->fetchColumn());
        $this->assertCount(1, array_filter($this->fake->calls, static fn ($c) => $c[0] === 'beginSigning'));
    }

    public function testBeginSigningInfoWhenNoFlow(): void
    {
        $r = Waiver::beginSigning($this->player['mundane_id'], 'profile');
        $this->assertSame(0, $r['Status']);
        $this->assertSame('info', $r['Kind']);
        $this->assertNull($r['Url']);
        $this->assertSame('none', $r['Mode']);
        $this->assertSame(1, Waiver::beginSigning(99999999, 'profile')['Status']);
        // Provider mode that is not Ready (no template) is info too.
        $this->pdo->exec('INSERT INTO ' . DB_PREFIX . "waiver_config (kingdom_id, mode, created_at, updated_at) VALUES ({$this->kid}, 'smartwaiver', NOW(), NOW())");
        $this->assertSame('info', Waiver::beginSigning($this->player['mundane_id'], 'profile')['Kind']);
    }

    public function testCooldownRefusesSecondIntentWithinMinute(): void
    {
        $this->configureSmartWaiver();
        // A link with under 10 minutes left is not reused.
        $this->fake->beginResult = ['Url' => 'https://sw.example.test/p/2', 'ExpiresAt' => date('Y-m-d H:i:s', time() + 300), 'ConfirmKind' => 'provider'];
        $this->assertSame(0, Waiver::beginSigning($this->player['mundane_id'], 'profile')['Status']);
        $r = Waiver::beginSigning($this->player['mundane_id'], 'profile');
        $this->assertSame(1, $r['Status']);
        $this->assertSame(Waiver::MSG_COOLDOWN, $r['Error']);
        // Once the first intent is a minute old a fresh one is allowed.
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "waiver_intent SET created_at = '" . date('Y-m-d H:i:s', time() - 120) . "' WHERE mundane_id = {$this->player['mundane_id']}");
        $this->assertSame(0, Waiver::beginSigning($this->player['mundane_id'], 'profile')['Status']);
        $this->assertSame(2, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'waiver_intent')->fetchColumn());
    }

    public function testProviderExceptionGivesFriendlyMessageAndLastError(): void
    {
        $this->configureSmartWaiver();
        $this->fake->throwOnBegin = new RuntimeException('HTTP 500 while using key ' . self::KEY);
        $r = Waiver::beginSigning($this->player['mundane_id'], 'profile');
        $this->assertSame(1, $r['Status']);
        $this->assertSame(Waiver::MSG_PROVIDER_DOWN, $r['Error']);
        $cfg = Waiver::getConfig($this->kid);
        $this->assertNotNull($cfg['LastError']);
        $this->assertNotNull($cfg['LastErrorAt']);
        $this->assertStringContainsString('HTTP 500', $cfg['LastError']);
        $this->assertStringNotContainsString(self::KEY, $cfg['LastError']);
        $this->assertLessThanOrEqual(255, strlen($cfg['LastError']));
    }

    public function testIngestCreatesActiveRowAndNotification(): void
    {
        $this->configureSmartWaiver();
        $ref = $this->reference($this->player['mundane_id']);
        $signed = date('Y-m-d H:i:s');
        $res = Waiver::ingest($this->kid, $this->sw($ref, ['id' => 'WID1', 'signed' => $signed]), 'webhook');
        $this->assertSame('created', $res['Result']);
        $rows = $this->fx->waiverRows($this->player['mundane_id']);
        $this->assertCount(1, $rows);
        $row = $rows[0];
        $this->assertSame('active', $row['status']);
        $this->assertSame('smartwaiver', $row['source']);
        $this->assertSame('provider', $row['confirm_method']);
        $this->assertSame('WID1', $row['provider_waiver_id']);
        $this->assertSame($ref, $row['reference']);
        $this->assertSame($this->days(365), $row['expires_on']);
        $this->assertNull($row['guardian_name']);
        $this->assertSame(0, (int) $row['is_minor']);
        $this->assertSame($res['WaiverId'], (int) $row['waiver_id']);
        $this->assertSame(1, $this->fx->flag($this->player['mundane_id']));
        $this->assertSame((int) $row['waiver_id'], (int) $this->pdo->query('SELECT completed_waiver_id FROM ' . DB_PREFIX . 'waiver_intent')->fetchColumn());

        $n = $this->pdo->query('SELECT type, message, link FROM ' . DB_PREFIX . "notification WHERE mundane_id = {$this->player['mundane_id']}")->fetchAll(PDO::FETCH_ASSOC);
        $this->assertCount(1, $n);
        $this->assertSame('waiver_received', $n[0]['type']);
        $this->assertSame('Your waiver was received. It is valid until ' . date('M j, Y', strtotime($this->days(365))) . '.', $n[0]['message']);
        $this->assertStringContainsString('Player/profile/' . $this->player['mundane_id'], $n[0]['link']);
    }

    public function testIngestNeverExpiresMessage(): void
    {
        $this->configureSmartWaiver(['ExpireDays' => null]);
        $ref = $this->reference($this->player['mundane_id']);
        Waiver::ingest($this->kid, $this->sw($ref), 'webhook');
        $this->assertNull($this->fx->waiverRows($this->player['mundane_id'])[0]['expires_on']);
        $msg = (string) $this->pdo->query('SELECT message FROM ' . DB_PREFIX . "notification WHERE mundane_id = {$this->player['mundane_id']}")->fetchColumn();
        $this->assertSame('Your waiver was received. It does not expire.', $msg);
    }

    public function testIngestIdempotent(): void
    {
        $this->configureSmartWaiver();
        $ref = $this->reference($this->player['mundane_id']);
        $w = $this->sw($ref, ['id' => 'DUP1']);
        $first = Waiver::ingest($this->kid, $w, 'webhook');
        $second = Waiver::ingest($this->kid, $w, 'sweep');
        $this->assertSame('created', $first['Result']);
        $this->assertSame('duplicate', $second['Result']);
        $this->assertSame($first['WaiverId'], $second['WaiverId']);
        $this->assertCount(1, $this->fx->waiverRows($this->player['mundane_id']));
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . "notification WHERE mundane_id = {$this->player['mundane_id']}")->fetchColumn());
    }

    public function testIngestRejectsWrongTemplate(): void
    {
        $this->configureSmartWaiver();
        $ref = $this->reference($this->player['mundane_id']);
        $r = Waiver::ingest($this->kid, $this->sw($ref, ['tpl' => 'other-template']), 'webhook');
        $this->assertSame('rejected', $r['Result']);
        $this->assertSame([], $this->fx->waiverRows($this->player['mundane_id']));
    }

    public function testIngestUnmatchedWithoutReference(): void
    {
        $this->configureSmartWaiver();
        $this->assertSame('unmatched', Waiver::ingest($this->kid, $this->sw(null), 'webhook')['Result']);
        $this->assertSame('unmatched', Waiver::ingest($this->kid, $this->sw('not-an-ork-ref'), 'webhook')['Result']);
        $this->assertSame('unmatched', Waiver::ingest($this->kid, $this->sw('ork_' . $this->player['mundane_id'] . '_0123456789abcdef'), 'webhook')['Result']);
        $this->assertSame([], $this->fx->waiverRows($this->player['mundane_id']));
    }

    public function testIngestRejectsNonceOfOtherPlayer(): void
    {
        $this->configureSmartWaiver();
        $other = $this->fx->createPlayer($this->park, 'victim');
        $ref = $this->reference($this->player['mundane_id']);
        $nonce = substr($ref, strrpos($ref, '_') + 1);
        $forged = 'ork_' . $other['mundane_id'] . '_' . $nonce;
        $r = Waiver::ingest($this->kid, $this->sw($forged), 'webhook');
        $this->assertSame('rejected', $r['Result']);
        $this->assertSame([], $this->fx->waiverRows($other['mundane_id']));
        $this->assertSame([], $this->fx->waiverRows($this->player['mundane_id']));
    }

    public function testIngestRejectsIntentOfAnotherKingdom(): void
    {
        $this->configureSmartWaiver();
        $ref = $this->reference($this->player['mundane_id']);
        $other = $this->fx->createKingdom('elsewhere');
        $this->pdo->exec('INSERT INTO ' . DB_PREFIX . "waiver_config (kingdom_id, mode, settings_json, created_at, updated_at) VALUES ($other, 'smartwaiver', '{\"template_id\":\"tpl1\"}', NOW(), NOW())");
        $this->assertSame('rejected', Waiver::ingest($other, $this->sw($ref), 'webhook')['Result']);
    }

    public function testIngestRejectsUnverifiedWhenConfigured(): void
    {
        $this->configureSmartWaiver([], ['accept_unverified_email' => false]);
        $ref = $this->reference($this->player['mundane_id']);
        $r = Waiver::ingest($this->kid, $this->sw($ref, ['verified' => false]), 'webhook');
        $this->assertSame('rejected', $r['Result']);
        $this->assertSame('unverified', $r['Reason']);
        $this->assertSame('created', Waiver::ingest($this->kid, $this->sw($ref, ['verified' => true]), 'webhook')['Result']);
    }

    public function testUnverifiedAcceptedByDefault(): void
    {
        $this->configureSmartWaiver();
        $ref = $this->reference($this->player['mundane_id']);
        $this->assertSame('created', Waiver::ingest($this->kid, $this->sw($ref, ['verified' => false]), 'webhook')['Result']);
    }

    public function testMinorFlagsDoNotExpireTheWaiver(): void
    {
        // One waiver per player: a provider's minor flags are not even carried into SignedWaiver, so the row is a normal active one.
        $this->configureSmartWaiver();
        $ref = $this->reference($this->player['mundane_id']);
        $r = Waiver::ingest($this->kid, $this->sw($ref, []), 'webhook');
        $this->assertSame('created', $r['Result']);
        $row = $this->fx->waiverRows($this->player['mundane_id'])[0];
        $this->assertSame('active', $row['status']);
        $this->assertNull($row['status_reason']);
        $this->assertSame(1, $this->fx->flag($this->player['mundane_id']));
        $this->assertSame('active', Waiver::statusFor($this->player['mundane_id'])['State']);
    }

    public function testProviderExpiryCapsOrkExpiry(): void
    {
        $this->configureSmartWaiver();
        $ref = $this->reference($this->player['mundane_id']);
        Waiver::ingest($this->kid, $this->sw($ref, ['pexp' => $this->days(30)]), 'webhook');
        $this->assertSame($this->days(30), $this->fx->waiverRows($this->player['mundane_id'])[0]['expires_on']);

        // A later provider date does not extend ORK's own limit.
        $p2 = $this->fx->createPlayer($this->park, 'cap2');
        $ref2 = $this->reference($p2['mundane_id']);
        Waiver::ingest($this->kid, $this->sw($ref2, ['pexp' => $this->days(900)]), 'webhook');
        $this->assertSame($this->days(365), $this->fx->waiverRows($p2['mundane_id'])[0]['expires_on']);
    }

    public function testNewSigningSupersedesOlderActive(): void
    {
        $this->configureSmartWaiver();
        $old = Waiver::recordManual(1, $this->player['mundane_id'], 'officer');
        $ref = $this->reference($this->player['mundane_id']);
        Waiver::ingest($this->kid, $this->sw($ref), 'webhook');
        $rows = $this->fx->waiverRows($this->player['mundane_id']);
        $this->assertSame('superseded', array_values(array_filter($rows, static fn ($r) => (int) $r['waiver_id'] === $old))[0]['status']);
        $this->assertCount(1, array_filter($rows, static fn ($r) => $r['status'] === 'active'));
    }

    public function testHandleWebhookBadTokenIgnored(): void
    {
        $this->configureSmartWaiver();
        $this->fake->webhookResult = ['Id' => 'WH1', 'Verified' => null, 'Waiver' => null];
        $this->fake->fetchResult = $this->sw($this->reference($this->player['mundane_id']), ['id' => 'WH1']);
        $this->assertSame('ignored', Waiver::handleWebhook('smartwaiver', $this->kid, str_repeat('0', 40), '{}', [])['Result']);
        $this->assertSame('ignored', Waiver::handleWebhook('smartwaiver', $this->kid, '', '{}', [])['Result']);
        $good = Waiver::webhookToken('smartwaiver', $this->kid, 1);
        $this->assertSame('ignored', Waiver::handleWebhook('link', $this->kid, $good, '{}', [])['Result']);
        $this->assertSame('ignored', Waiver::handleWebhook('smartwaiver', $this->kid + 9999, $good, '{}', [])['Result']);
        $this->assertSame([], $this->fx->waiverRows($this->player['mundane_id']));
        $this->assertSame([], array_filter($this->fake->calls, static fn ($c) => $c[0] === 'fetchWaiver'));
        // A rotated URL kills the old token.
        Waiver::rotateWebhook($this->officer['mundane_id'], $this->kid);
        $this->assertSame('ignored', Waiver::handleWebhook('smartwaiver', $this->kid, $good, '{}', [])['Result']);
    }

    public function testHandleWebhookRefetchesAndIngests(): void
    {
        $this->configureSmartWaiver();
        $ref = $this->reference($this->player['mundane_id']);
        $this->fake->webhookResult = ['Id' => 'WH2', 'Verified' => null, 'Waiver' => null];
        // The body claims one thing; only fetchResult is trusted.
        $this->fake->fetchResult = $this->sw($ref, ['id' => 'WH2']);
        $token = Waiver::webhookToken('smartwaiver', $this->kid, 1);
        $res = Waiver::handleWebhook('smartwaiver', $this->kid, $token, '{"unique_id":"EVIL","reference":"ork_1_aaaaaaaaaaaaaaaa"}', ['unique_id' => 'EVIL']);
        $this->assertSame('created', $res['Result']);
        $this->assertSame('WH2', $this->fx->waiverRows($this->player['mundane_id'])[0]['provider_waiver_id']);
        $fetch = array_values(array_filter($this->fake->calls, static fn ($c) => $c[0] === 'fetchWaiver'));
        $this->assertSame(['WH2'], $fetch[0][1]);
        // Same webhook again: duplicate without another fetch.
        $this->assertSame('duplicate', Waiver::handleWebhook('smartwaiver', $this->kid, $token, '{}', [])['Result']);
        $this->assertCount(1, array_filter($this->fake->calls, static fn ($c) => $c[0] === 'fetchWaiver'));
        // Nothing to parse is ignored.
        $this->fake->webhookResult = null;
        $this->assertSame('ignored', Waiver::handleWebhook('smartwaiver', $this->kid, $token, '{}', [])['Result']);
    }

    public function testWebhookUnverifiedSignatureIsIgnoredWithoutFetch(): void
    {
        $this->configureSmartWaiver();
        $ref = $this->reference($this->player['mundane_id']);
        $this->fake->webhookResult = ['Id' => 'WH3', 'Verified' => false, 'Waiver' => null];
        $this->fake->fetchResult = $this->sw($ref, ['id' => 'WH3']);
        $token = Waiver::webhookToken('smartwaiver', $this->kid, 1);
        $this->assertSame('ignored', Waiver::handleWebhook('smartwaiver', $this->kid, $token, '{}', [], ['x-sig' => 'bad'])['Result']);
        $this->assertSame([], array_filter($this->fake->calls, static fn ($c) => $c[0] === 'fetchWaiver'));
        $this->assertSame([], $this->fx->waiverRows($this->player['mundane_id']));
        $this->assertStringContainsString('signature did not match', (string) Waiver::getConfig($this->kid)['LastError']);
        $this->assertSame('failed', Waiver::getConfig($this->kid)['Webhook']['LastSignature']);
    }

    public function testWebhookVerifiedBodyIngestedWhenFetchThrows(): void
    {
        $this->configureSmartWaiver();
        $ref = $this->reference($this->player['mundane_id']);
        $this->fake->webhookResult = ['Id' => 'WH4', 'Verified' => true, 'Waiver' => $this->sw($ref, ['id' => 'WH4'])];
        $this->fake->throwOnFetch = new RuntimeException('429');
        $token = Waiver::webhookToken('smartwaiver', $this->kid, 1);
        $this->assertSame('created', Waiver::handleWebhook('smartwaiver', $this->kid, $token, '{}', [])['Result']);
        $row = $this->fx->waiverRows($this->player['mundane_id'])[0];
        $this->assertSame('webhook', $row['ingest_via']);
        $this->assertSame('verified', Waiver::getConfig($this->kid)['Webhook']['LastSignature']);
    }

    public function testWebhookUnverifiedBodyNotTrustedWhenFetchThrows(): void
    {
        $this->configureSmartWaiver();
        $ref = $this->reference($this->player['mundane_id']);
        $this->fake->webhookResult = ['Id' => 'WH5', 'Verified' => null, 'Waiver' => $this->sw($ref, ['id' => 'WH5'])];
        $this->fake->throwOnFetch = new RuntimeException('boom');
        $token = Waiver::webhookToken('smartwaiver', $this->kid, 1);
        $this->assertSame('error', Waiver::handleWebhook('smartwaiver', $this->kid, $token, '{}', [])['Result']);
        $this->assertSame([], $this->fx->waiverRows($this->player['mundane_id']));
        $this->assertSame('unchecked', Waiver::getConfig($this->kid)['Webhook']['LastSignature']);
    }

    public function testWebhookPassesLowercasedHeadersAndSecrets(): void
    {
        $this->configureSmartWaiver();
        $this->fake->webhookResult = null;
        $token = Waiver::webhookToken('smartwaiver', $this->kid, 1);
        Waiver::handleWebhook('smartwaiver', $this->kid, $token, 'raw', [], ['X-Test-Header' => 'v']);
        $call = array_values(array_filter($this->fake->calls, static fn ($c) => $c[0] === 'parseWebhook'))[0][1];
        $this->assertSame('raw', $call[0]);
        $this->assertSame(['x-test-header' => 'v'], $call[2]);
        $this->assertSame(self::KEY, $call[3]['api_key']);
    }

    public function testCheckPendingIngestsViaFindByReference(): void
    {
        $this->configureSmartWaiver();
        $ref = $this->reference($this->player['mundane_id']);
        $r0 = Waiver::checkPending($this->player['mundane_id']);
        $this->assertSame(0, $r0['Ingested']);
        $this->assertSame('none', $r0['State']);
        $this->fake->findResult = $this->sw($ref, ['id' => 'POLL1']);
        $r = Waiver::checkPending($this->player['mundane_id']);
        $this->assertSame(1, $r['Ingested']);
        $this->assertSame('active', $r['State']);
        $this->assertSame($this->days(365), $r['ExpiresOn']);
        $find = array_values(array_filter($this->fake->calls, static fn ($c) => $c[0] === 'findByReference'));
        $this->assertSame($ref, $find[count($find) - 1][1][0]);
        // The intent is complete now, so a repeat does not look again.
        $this->assertSame(0, Waiver::checkPending($this->player['mundane_id'])['Ingested']);
    }

    public function testCheckPendingSwallowsProviderErrors(): void
    {
        $this->configureSmartWaiver();
        $this->reference($this->player['mundane_id']);
        $this->fake->throwOnFind = new RuntimeException('boom');
        $r = Waiver::checkPending($this->player['mundane_id']);
        $this->assertSame(0, $r['Status']);
        $this->assertSame(0, $r['Ingested']);
    }

    public function testLinkModeNeverRecordsAWaiver(): void
    {
        $this->configureLink();
        $mid = $this->player['mundane_id'];
        $this->assertFalse(method_exists(Waiver::class, 'attest'));
        $this->assertFalse(method_exists(Waiver::class, 'approve'));
        $r = Waiver::beginSigning($mid, 'profile');
        $this->assertSame(0, $r['Status']);
        $this->assertSame('redirect', $r['Kind']);
        $this->assertSame('link', $r['ConfirmKind']);
        $this->assertNotSame('', (string) $r['Url']);
        $this->assertSame([], $this->fx->waiverRows($mid), 'clicking out records nothing');
        $this->assertSame(0, $this->fx->flag($mid));
        $this->assertSame('none', Waiver::statusFor($mid)['State']);
        $this->assertSame(0, Waiver::checkPending($mid)['Ingested']);
    }

    public function testIssueAndVerifySignToken(): void
    {
        $this->configureSmartWaiver();
        $mid = $this->player['mundane_id'];

        $self = Waiver::issueSignToken($mid, $mid);
        $this->assertSame(0, $self['Status']);
        $this->assertEqualsWithDelta(time() + Waiver::TOKEN_TTL_SELF, strtotime($self['ExpiresAt']), 5);
        $this->assertStringContainsString('Waiver/t/' . $self['Token'], $self['Url']);
        $this->assertSame($mid, Waiver::verifySignToken($self['Token'])['MundaneId']);
        $this->assertSame($mid, Waiver::verifySignToken(strtoupper($self['Token']))['MundaneId'], 'cleaned before parsing');

        $off = Waiver::issueSignToken($this->officer['mundane_id'], $mid);
        $this->assertSame(0, $off['Status']);
        $this->assertEqualsWithDelta(time() + Waiver::TOKEN_TTL_OFFICER, strtotime($off['ExpiresAt']), 5);

        $otherK = $this->fx->createKingdom('rival');
        $stranger = $this->fx->createKingdomOfficer($otherK, 'stranger');
        $this->assertSame(3, Waiver::issueSignToken($stranger['mundane_id'], $mid)['Status']);
        $this->assertSame(3, Waiver::issueSignToken(0, $mid)['Status']);

        $this->assertNull(Waiver::verifySignToken('garbage'));
        $this->assertNull(Waiver::verifySignToken(preg_replace('/.$/', $self['Token'][-1] === 'a' ? 'b' : 'a', $self['Token'])));

        // After a move to another kingdom the token no longer opens the player.
        $otherPark = $this->fx->createPark($otherK, 'moved');
        $this->fx->movePlayer($mid, $otherPark);
        $this->assertNull(Waiver::verifySignToken($self['Token']));
    }

    public function testIssueSignTokenNeedsSigningAvailable(): void
    {
        $mid = $this->player['mundane_id'];
        $r = Waiver::issueSignToken($mid, $mid);
        $this->assertSame(1, $r['Status'], 'mode none');
    }
}

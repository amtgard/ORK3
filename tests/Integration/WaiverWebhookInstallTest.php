<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Support/WaiverFixture.php';
require_once __DIR__ . '/../Support/FakeWaiverProvider.php';

/** Waiver::installWebhook / removeWebhook for a provider with WaiverWebhookInstaller. */
final class WaiverWebhookInstallTest extends TestCase
{
    private WaiverFixture $fx;
    private PDO $pdo;
    private int $kid = 0;
    private int $park = 0;
    private array $officer = [];
    private array $player = [];
    private FakeWaiverForeverProvider $wf;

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
        $this->kid = $this->fx->createKingdom('wi');
        $this->park = $this->fx->createPark($this->kid, 'a');
        $this->officer = $this->fx->createKingdomOfficer($this->kid, 'ko');
        $this->player = $this->fx->createPlayer($this->park, 'p');
        $this->save();
    }

    protected function tearDown(): void
    {
        WaiverProviders::reset();
        if (isset($this->fx)) {
            Legend::clearMemo();
            $this->fx->cleanup();
        }
    }

    private function save(array $settings = []): void
    {
        $r = Waiver::saveConfig($this->officer['mundane_id'], $this->kid, [
            'Mode' => 'waiverforever', 'ExpireDays' => 365, 'Settings' => $settings + ['api_key' => 'key-ABCDEF123456', 'template_id' => 'tpl1'],
        ]);
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
    }

    private function secret(): string
    {
        $row = $this->pdo->query('SELECT secrets_enc FROM ' . DB_PREFIX . 'waiver_config WHERE kingdom_id = ' . $this->kid)->fetch(PDO::FETCH_ASSOC);

        return (string) (json_decode((string) SecretBox::decrypt((string) $row['secrets_enc'], 'kingdom:' . $this->kid), true)['webhook_secret'] ?? '');
    }

    public function testInstallSubscribesBothEventsOnceAndIsIdempotent(): void
    {
        $this->assertTrue(Waiver::getConfig($this->kid)['Webhook']['CanInstall']);
        $r = Waiver::installWebhook($this->officer['mundane_id'], $this->kid);
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        $this->assertSame(['new_waiver_submitted', 'new_waiver_accepted'], array_column($r['Subscriptions'], 'Event'));
        $this->assertCount(2, $this->wf->subscriptions);
        $again = Waiver::installWebhook($this->officer['mundane_id'], $this->kid);
        $this->assertSame(0, $again['Status']);
        $this->assertCount(2, $this->wf->subscriptions);
        $cfg = Waiver::getConfig($this->kid)['Webhook'];
        $this->assertCount(2, $cfg['Subscriptions']);
        $this->assertFalse($cfg['Stale']);
        $this->assertTrue($cfg['Subscriptions'][0]['Current']);
    }

    public function testRotateMakesItStaleAndReinstallUnsubscribesOldOnes(): void
    {
        Waiver::installWebhook($this->officer['mundane_id'], $this->kid);
        $old = array_column($this->wf->subscriptions, 'Id');
        Waiver::rotateWebhook($this->officer['mundane_id'], $this->kid);
        $this->assertTrue(Waiver::getConfig($this->kid)['Webhook']['Stale']);
        Waiver::installWebhook($this->officer['mundane_id'], $this->kid);
        $now = array_column($this->wf->subscriptions, 'Id');
        $this->assertCount(2, $now);
        $this->assertSame([], array_intersect($old, $now));
        $this->assertFalse(Waiver::getConfig($this->kid)['Webhook']['Stale']);
    }

    public function testSecretCapturedOnlyWhenIdenticalAndEmpty(): void
    {
        $this->wf->secretKey = 'app-secret-123';
        $r = Waiver::installWebhook($this->officer['mundane_id'], $this->kid);
        $this->assertTrue($r['SecretCaptured']);
        $this->assertSame('app-secret-123', $this->secret());
        $this->assertTrue(Waiver::getConfig($this->kid)['Webhook']['HasSecret']);
        // A differing key later does not replace it, and warns.
        Waiver::rotateWebhook($this->officer['mundane_id'], $this->kid);
        $this->wf->secretKey = 'other-secret';
        $r2 = Waiver::installWebhook($this->officer['mundane_id'], $this->kid);
        $this->assertFalse($r2['SecretCaptured']);
        $this->assertSame('app-secret-123', $this->secret());
        $this->assertNotEmpty($r2['Warnings']);
    }

    public function testNoKeyWarnsToCopyTheSecret(): void
    {
        $r = Waiver::installWebhook($this->officer['mundane_id'], $this->kid);
        $this->assertFalse($r['SecretCaptured']);
        $this->assertStringContainsString('Webhook secret', implode(' ', $r['Warnings']));
    }

    public function testRemoveClearsAndBothAreAuditedWithoutSecrets(): void
    {
        $this->wf->secretKey = 'app-secret-xyz';
        Waiver::installWebhook($this->officer['mundane_id'], $this->kid);
        $r = Waiver::removeWebhook($this->officer['mundane_id'], $this->kid);
        $this->assertSame(0, $r['Status']);
        $this->assertSame(2, $r['Removed']);
        $this->assertSame([], $this->wf->subscriptions);
        $this->assertSame([], Waiver::getConfig($this->kid)['Webhook']['Subscriptions']);
        $rows = $this->pdo->query("SELECT * FROM " . DB_PREFIX . "danger_audit WHERE method_call IN ('Waiver::InstallWebhook','Waiver::RemoveWebhook') ORDER BY danger_audit_id DESC LIMIT 2")->fetchAll(PDO::FETCH_ASSOC);
        $this->assertCount(2, $rows);
        $blob = json_encode($rows);
        $this->assertStringNotContainsString('app-secret-xyz', $blob);
        $this->assertStringNotContainsString('key-ABCDEF123456', $blob);
        $this->assertStringNotContainsString('Waiver/webhook', $blob);
    }

    public function testNonEditorRefused(): void
    {
        $this->assertSame(3, Waiver::installWebhook($this->player['mundane_id'], $this->kid)['Status']);
        $this->assertSame(3, Waiver::removeWebhook($this->player['mundane_id'], $this->kid)['Status']);
        $this->assertSame([], $this->wf->subscriptions);
    }

    public function testSmartWaiverModeRefused(): void
    {
        WaiverProviders::override('smartwaiver', new FakeWaiverProvider());
        Waiver::saveConfig($this->officer['mundane_id'], $this->kid, [
            'Mode' => 'smartwaiver', 'Settings' => ['api_key' => 'key-ABCDEF123456', 'template_id' => 'tpl1'],
        ]);
        $this->assertSame(1, Waiver::installWebhook($this->officer['mundane_id'], $this->kid)['Status']);
        $this->assertFalse(Waiver::getConfig($this->kid)['Webhook']['CanInstall']);
    }

    public function testTestConnectionPassesWebhookUrlForTheModeUnderTest(): void
    {
        Waiver::testConnection($this->officer['mundane_id'], $this->kid, ['Mode' => 'waiverforever', 'Settings' => []]);
        $c = array_values(array_filter($this->wf->calls, static fn ($x) => $x[0] === 'testConnection'))[0][1][2];
        $this->assertStringContainsString('Waiver/webhook/waiverforever/' . $this->kid . '/', (string) $c['WebhookUrl']);
        $this->assertArrayNotHasKey('WarnDays', $c);
    }
}

<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Support/WaiverFixture.php';
require_once __DIR__ . '/../Support/FakeWaiverProvider.php';

/** Waiver::getConfig / saveConfig / testConnection / rotateWebhook: authorization, secrets, D1/D2, audit. */
final class WaiverConfigTest extends TestCase
{
    private WaiverFixture $fx;
    private PDO $pdo;
    private int $kid = 0;
    private int $park = 0;
    private array $officer = [];
    private FakeWaiverProvider $fake;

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
        WaiverProviders::override('smartwaiver', $this->fake);
        $this->fx = WaiverFixture::create();
        $this->pdo = $this->fx->pdo();
        $this->kid = $this->fx->createKingdom('cf');
        $this->park = $this->fx->createPark($this->kid, 'a');
        $this->officer = $this->fx->createKingdomOfficer($this->kid, 'kofficer');
    }

    protected function tearDown(): void
    {
        WaiverProviders::reset();
        if (isset($this->fx)) {
            Legend::clearMemo();
            $this->fx->cleanup();
        }
    }

    private function save(array $over = [], ?int $uid = null, ?int $kid = null): array
    {
        return Waiver::saveConfig($uid ?? $this->officer['mundane_id'], $kid ?? $this->kid, $over + [
            'Mode' => 'smartwaiver', 'ExpireDays' => 365, 'WarnDays' => 30, 'ParkMovePolicy' => 'keep',
            'Instructions' => 'Sign it.', 'Settings' => ['api_key' => self::KEY, 'template_id' => 'tpl1'],
        ]);
    }

    private function days(int $n): string
    {
        return date('Y-m-d', strtotime('+' . $n . ' days'));
    }

    public function testOnlyKingdomEditMaySave(): void
    {
        $po = $this->fx->createParkOfficer($this->park, 'parkofficer');
        $r = $this->save([], $po['mundane_id']);
        $this->assertSame(3, $r['Status']);
        $this->assertFalse(Waiver::canConfigure($po['mundane_id'], $this->kid));
        $this->assertTrue(Waiver::canConfigure($this->officer['mundane_id'], $this->kid));
        $this->assertSame(0, $this->save()['Status']);
        $this->assertSame(3, Waiver::testConnection($po['mundane_id'], $this->kid, [])['Status']);
        $this->assertSame(3, Waiver::rotateWebhook($po['mundane_id'], $this->kid)['Status']);
    }

    public function testParkMovePolicyDefaultsToKeepAndMapsFromCheckbox(): void
    {
        $r = Waiver::saveConfig($this->officer['mundane_id'], $this->kid, [
            'Mode' => 'manual', 'ExpireDays' => 365, 'WarnDays' => 30,
        ]);
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        $this->assertSame('keep', Waiver::getConfig($this->kid)['ParkMovePolicy']);
        $this->assertSame(0, $this->save(['ParkMovePolicy' => 'clear'])['Status']);
        $this->assertSame('clear', Waiver::getConfig($this->kid)['ParkMovePolicy']);
        $this->assertSame(0, $this->save(['ParkMovePolicy' => 'keep'])['Status']);
        $this->assertSame('keep', Waiver::getConfig($this->kid)['ParkMovePolicy']);
    }

    public function testDefaultsWhenNoRow(): void
    {
        $c = Waiver::getConfig($this->kid);
        $this->assertSame('none', $c['Mode']);
        $this->assertSame(365, $c['ExpireDays']);
        $this->assertSame(15, $c['WarnDays']);
        $this->assertSame(['Subscriptions' => [], 'LastAt' => null, 'LastSignature' => null, 'CanInstall' => false, 'HasSecret' => false, 'Stale' => false], $c['Webhook']);
        $this->assertSame('keep', $c['ParkMovePolicy']);
        $this->assertFalse($c['HasRow']);
        $this->assertFalse($c['Ready']);
        $this->assertFalse($c['Inherited']);
        $this->assertSame($this->kid, $c['OwnerKingdomId']);
        $this->assertNull($c['WebhookUrl']);
        $this->assertTrue($c['SecretKeyConfigured']);
        $this->assertFalse(Waiver::signingAvailable($this->kid));
    }

    public function testPrincipalityInheritsParent(): void
    {
        $prin = $this->fx->createKingdom('prin', $this->kid);
        $this->assertSame(0, $this->save()['Status']);
        $c = Waiver::getConfig($prin);
        $this->assertSame('smartwaiver', $c['Mode']);
        $this->assertTrue($c['Inherited']);
        $this->assertSame($this->kid, $c['OwnerKingdomId']);
        $this->assertTrue($c['Ready']);
        $this->assertTrue(Waiver::signingAvailable($prin));
        // Saving on the principality (here by an admin-equivalent officer of the parent) gives it its own row.
        $r = $this->save(['Mode' => 'manual', 'Settings' => []], $this->officer['mundane_id'], $prin);
        $this->assertSame(0, $r['Status']);
        $own = Waiver::getConfig($prin);
        $this->assertFalse($own['Inherited']);
        $this->assertSame('manual', $own['Mode']);
        $this->assertSame('smartwaiver', Waiver::getConfig($this->kid)['Mode']);
    }

    public function testSecretEncryptedNeverReturned(): void
    {
        $r = $this->save();
        $this->assertSame(0, $r['Status']);
        $enc = (string) $this->pdo->query('SELECT secrets_enc FROM ' . DB_PREFIX . "waiver_config WHERE kingdom_id = {$this->kid}")->fetchColumn();
        $this->assertNotSame('', $enc);
        $this->assertStringNotContainsString(self::KEY, $enc);
        $settingsJson = (string) $this->pdo->query('SELECT settings_json FROM ' . DB_PREFIX . "waiver_config WHERE kingdom_id = {$this->kid}")->fetchColumn();
        $this->assertStringNotContainsString(self::KEY, $settingsJson);
        $this->assertStringContainsString('tpl1', $settingsJson);

        $c = $r['Config'];
        $this->assertSame(['api_key' => '••••3456'], $c['SecretMasks']);
        $this->assertStringNotContainsString(self::KEY, json_encode($c));
        $this->assertArrayNotHasKey('api_key', $c['Settings']);
        $this->assertTrue($c['Ready']);
        $this->assertNotNull($c['WebhookUrl']);

        $audit = $this->pdo->query('SELECT parameters, prior_state, post_state FROM ' . DB_PREFIX . "danger_audit WHERE method_call = 'Waiver::SaveConfig' AND entity_id = {$this->kid}")->fetchAll(PDO::FETCH_ASSOC);
        $this->assertCount(1, $audit);
        $blob = json_encode($audit);
        $this->assertStringNotContainsString(self::KEY, $blob);
        $this->assertStringNotContainsString('3456', $blob);
        $this->assertStringContainsString('SecretsChanged', $blob);
        $this->assertStringContainsString('api_key', $blob);
        $this->assertStringNotContainsString('/Waiver/webhook/', str_replace('\\/', '/', $blob));
    }

    public function testBlankSecretKeepsStored(): void
    {
        $this->save();
        $r = $this->save(['Settings' => ['api_key' => '', 'template_id' => 'tpl2']]);
        $this->assertSame(0, $r['Status']);
        $this->assertSame(['api_key' => '••••3456'], $r['Config']['SecretMasks']);
        $this->assertSame('tpl2', $r['Config']['Settings']['template_id']);
        $this->assertTrue($r['Config']['Ready']);
        // The kept secret is what the provider sees on validation.
        $last = array_values(array_filter($this->fake->calls, static fn ($c) => $c[0] === 'validateSettings'));
        $this->assertSame(self::KEY, end($last)[1][1]['api_key']);
        // Replacing it changes the mask.
        $r2 = $this->save(['Settings' => ['api_key' => 'brand-new-key-9999', 'template_id' => 'tpl2']]);
        $this->assertSame(['api_key' => '••••9999'], $r2['Config']['SecretMasks']);
    }

    public function testValidationErrorsRefuse(): void
    {
        $this->fake->errors = ['Template is required.'];
        $r = $this->save();
        $this->assertSame(1, $r['Status']);
        $this->assertStringContainsString('Template is required.', $r['Error']);
        $this->fake->errors = [];
        $this->assertSame(1, $this->save(['ExpireDays' => 0])['Status']);
        $this->assertSame(1, $this->save(['ExpireDays' => 3651])['Status']);
        $this->assertSame(1, $this->save(['Mode' => 'bogus'])['Status']);
        $this->assertSame(1, $this->save(['ParkMovePolicy' => 'x'])['Status']);
        $this->assertFalse(Waiver::getConfig($this->kid)['HasRow']);
        // Never-expires and tags stripped.
        $ok = $this->save(['ExpireDays' => null, 'Instructions' => '<b>Hi</b> there']);
        $this->assertNull($ok['Config']['ExpireDays']);
        $this->assertSame('Hi there', $ok['Config']['Instructions']);
    }

    public function testLegacyRowsDatedFromTodayOnFirstExpiryEnable(): void
    {
        $a = $this->fx->createPlayer($this->park, 'l1', 1);
        $b = $this->fx->createPlayer($this->park, 'l2', 1);
        Waiver::recompute($a['mundane_id']);
        Waiver::recompute($b['mundane_id']);
        $r = $this->save();
        $this->assertSame(0, $r['Status']);
        $this->assertSame(2, $r['LegacyDated']);
        foreach ([$a, $b] as $p) {
            $row = $this->fx->waiverRows($p['mundane_id'])[0];
            $this->assertSame($this->days(365), $row['expires_on']);
            $this->assertNull($row['signed_at']);
            $this->assertSame('active', $row['status']);
            $this->assertSame(1, $this->fx->flag($p['mundane_id']));
        }
        $this->assertNotNull($r['Config']['LegacyDatedAt']);
        // A second save dates nothing, even for a new undated row.
        $c = $this->fx->createPlayer($this->park, 'l3', 1);
        Waiver::recompute($c['mundane_id']);
        $r2 = $this->save(['ExpireDays' => 100]);
        $this->assertSame(0, $r2['LegacyDated']);
        $this->assertNull($this->fx->waiverRows($c['mundane_id'])[0]['expires_on']);
    }

    public function testModeNoneDoesNotDate(): void
    {
        $a = $this->fx->createPlayer($this->park, 'n1', 1);
        Waiver::recompute($a['mundane_id']);
        $r = $this->save(['Mode' => 'none']);
        $this->assertSame(0, $r['Status']);
        $this->assertSame(0, $r['LegacyDated']);
        $this->assertNull($this->fx->waiverRows($a['mundane_id'])[0]['expires_on']);
        $this->assertNull($r['Config']['LegacyDatedAt']);
        // Never-expires does not date either.
        $r2 = $this->save(['Mode' => 'manual', 'ExpireDays' => null]);
        $this->assertSame(0, $r2['LegacyDated']);
        $this->assertNull($this->fx->waiverRows($a['mundane_id'])[0]['expires_on']);
    }

    public function testWebhookUrlRotates(): void
    {
        $this->assertSame(1, Waiver::rotateWebhook($this->officer['mundane_id'], $this->kid)['Status'], 'no row yet');
        $url1 = $this->save()['Config']['WebhookUrl'];
        $this->assertMatchesRegularExpression('#Waiver/webhook/smartwaiver/' . $this->kid . '/[0-9a-f]{40}$#', $url1);
        $r = Waiver::rotateWebhook($this->officer['mundane_id'], $this->kid);
        $this->assertSame(0, $r['Status']);
        $this->assertNotSame($url1, $r['WebhookUrl']);
        $this->assertSame($r['WebhookUrl'], Waiver::getConfig($this->kid)['WebhookUrl']);
        $n = (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . "danger_audit WHERE method_call = 'Waiver::RotateWebhook' AND entity_id = {$this->kid}")->fetchColumn();
        $this->assertSame(1, $n);
        $this->assertSame(
            Waiver::webhookToken('smartwaiver', $this->kid, 2),
            substr($r['WebhookUrl'], -40)
        );
    }

    public function testTestConnectionUsesStoredSecretWhenBlank(): void
    {
        $this->save();
        $this->fake->testResult = ['Ok' => true, 'Message' => 'Connected.', 'Templates' => [['Id' => 'tpl1', 'Title' => 'Main']], 'Warnings' => ['w']];
        $r = Waiver::testConnection($this->officer['mundane_id'], $this->kid, ['Mode' => 'smartwaiver', 'Settings' => ['api_key' => '', 'template_id' => 'tpl1']]);
        $this->assertSame(0, $r['Status']);
        $this->assertTrue($r['Ok']);
        $this->assertSame([['Id' => 'tpl1', 'Title' => 'Main']], $r['Templates']);
        $this->assertSame(['w'], $r['Warnings']);
        $calls = array_values(array_filter($this->fake->calls, static fn ($c) => $c[0] === 'testConnection'));
        $this->assertSame(self::KEY, $calls[0][1][1]['api_key']);
    }

    public function testWarnDaysInputIgnoredAndAlwaysFifteen(): void
    {
        $r = $this->save(['WarnDays' => 99]);
        $this->assertSame(0, $r['Status']);
        $this->assertSame(15, $r['Config']['WarnDays']);
        $this->assertSame(30, (int) $this->pdo->query('SELECT warn_days FROM ' . DB_PREFIX . 'waiver_config WHERE kingdom_id = ' . $this->kid)->fetchColumn(), 'column untouched by saves');
        $this->assertSame(15, Waiver::statusFor(0)['WarnDays']);
    }

    public function testModesForUiListsProviderSchemas(): void
    {
        $modes = Waiver::modesForUi();
        $this->assertSame(['none', 'manual', 'link', 'smartwaiver', 'waiverforever'], array_column($modes, 'Id'));
        $sw = array_values(array_filter($modes, static fn ($m) => $m['Id'] === 'smartwaiver'))[0];
        $this->assertSame('Fake Provider', $sw['Label']);
        $this->assertNotEmpty($sw['Schema']);
        $this->assertSame([], $modes[0]['Schema']);
    }
}

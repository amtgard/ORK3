<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_ORK3 . 'waiver/WaiverProviders.php';
require_once DIR_ORK3 . 'waiver/WaiverForeverClient.php';
require_once DIR_ORK3 . 'waiver/WaiverForeverSignature.php';
require_once DIR_ORK3 . 'waiver/WaiverForeverProvider.php';
require_once dirname(__DIR__) . '/Support/FakeWaiverTransport.php';

/** WaiverForeverProvider against FakeWaiverTransport and the docs-derived fixtures; no sockets. */
final class WaiverForeverProviderTest extends TestCase
{
    private const BASE = 'https://api.waiverforever.com/openapi/v1/';
    private const KEY = 'sekret-key-123';
    private const SECRETS = ['api_key' => self::KEY];
    private const TPL = 'oBrbmWnp7X1446531274';
    private const SETTINGS = ['template_id' => self::TPL];
    private const HOOK = 'https://ork.example.org/orkui/index.php?Route=Waiver/webhook/waiverforever/7/exampletoken';

    protected function setUp(): void
    {
        WaiverForeverClient::resetThrottle();
        WaiverProviders::reset();
    }

    private function fx(string $name): string
    {
        return (string) file_get_contents(dirname(__DIR__) . '/fixtures/waiverforever/' . $name);
    }

    private function p(?FakeWaiverTransport $t = null): WaiverForeverProvider
    {
        return new WaiverForeverProvider($t ?? new FakeWaiverTransport());
    }

    private function cfg(?string $hook = self::HOOK): array
    {
        return ['KingdomId' => 7, 'Mode' => 'waiverforever', 'ExpireDays' => 365, 'WebhookUrl' => $hook];
    }

    private function signer(): array
    {
        return ['MundaneId' => 123, 'KingdomId' => 7, 'ParkId' => 9, 'Persona' => 'Sir Lancelot', 'GivenName' => 'Lance',
            'Surname' => 'Lot', 'Email' => 'l@example.com', 'KingdomName' => 'Crystal Groves', 'ParkName' => 'Oaks'];
    }

    public function testSchemaAndIdentity(): void
    {
        $p = $this->p();
        $this->assertSame('waiverforever', $p->id());
        $this->assertSame('WaiverForever', $p->label());
        $this->assertTrue($p->supportsPull());
        $by = [];
        foreach ($p->settingsSchema() as $f) {
            $by[$f['Key']] = $f;
        }
        $this->assertSame(['api_key', 'template_id', 'api_base_url', 'webhook_secret'], array_keys($by));
        $this->assertSame('secret', $by['api_key']['Type']);
        $this->assertTrue($by['api_key']['Required']);
        $this->assertTrue($by['template_id']['Required']);
        $this->assertSame('url', $by['api_base_url']['Type']);
        $this->assertSame('https://api.waiverforever.com', $by['api_base_url']['Default']);
        $this->assertSame('secret', $by['webhook_secret']['Type']);
        $this->assertFalse($by['webhook_secret']['Required']);
        $this->assertSame('Optional. Copy the app secret from WaiverForever → Webhooks. When set, ORK ignores webhook calls whose signature does not match.', $by['webhook_secret']['Help']);
        $this->assertNull($p->consoleUrl('abc'));
        $this->assertSame(['SendsName' => false, 'SendsEmail' => false], $p->disclosure(self::SETTINGS, $this->signer()));
        $this->assertFalse($p instanceof WaiverAnnotator);   // D31 (note write-back) dropped by the owner
    }

    public function testValidateSettings(): void
    {
        $p = $this->p();
        $this->assertSame([], $p->validateSettings(self::SETTINGS, self::SECRETS));
        $this->assertSame([], $p->validateSettings(self::SETTINGS + ['api_base_url' => 'https://api.waiverforever.com'], self::SECRETS));
        $this->assertCount(2, $p->validateSettings([], []));
        $this->assertCount(1, $p->validateSettings(['template_id' => 'a b'], self::SECRETS));
        $this->assertCount(1, $p->validateSettings(self::SETTINGS + ['api_base_url' => 'https://evil.test'], self::SECRETS));
        $this->assertCount(1, $p->validateSettings(self::SETTINGS, ['api_key' => '  ']));
    }

    private function connectQueue(): FakeWaiverTransport
    {
        return (new FakeWaiverTransport())
            ->queue('GET', self::BASE . 'auth/userInfo', 200, $this->fx('userinfo.json'))
            ->queue('GET', self::BASE . 'templates', 200, $this->fx('templates.json'))
            ->queue('GET', self::BASE . 'webhooks/', 200, $this->fx('webhooks.json'));
    }

    public function testTestConnectionOkWithSecretAndWebhook(): void
    {
        $r = $this->p($this->connectQueue())->testConnection(self::SETTINGS, self::SECRETS + ['webhook_secret' => 's'], $this->cfg());
        $this->assertTrue($r['Ok']);
        $this->assertSame('Connected to WaiverForever as demo@example.com.', $r['Message']);
        $this->assertSame(self::TPL, $r['Templates'][0]['Id']);
        $this->assertSame('Retired Waiver (disabled)', $r['Templates'][1]['Title']);
        $this->assertSame([], $r['Warnings']);
    }

    public function testTestConnectionWarnsWithoutWebhookOrSecret(): void
    {
        $r = $this->p($this->connectQueue())->testConnection(self::SETTINGS, self::SECRETS, $this->cfg('https://other.example.org/hook'));
        $this->assertTrue($r['Ok']);
        $this->assertCount(2, $r['Warnings']);
        $this->assertStringContainsString('no webhook', $r['Warnings'][0]);
        $this->assertStringContainsString('webhook secret', $r['Warnings'][1]);
    }

    public function testTestConnectionDisabledTemplateWarning(): void
    {
        $r = $this->p($this->connectQueue())->testConnection(['template_id' => 'kQ9sTnLp3Z1500000000'], self::SECRETS + ['webhook_secret' => 's'], $this->cfg());
        $this->assertTrue($r['Ok']);
        $this->assertStringContainsString('disabled', $r['Warnings'][0]);
    }

    public function testTestConnectionMissingTemplate(): void
    {
        $t = (new FakeWaiverTransport())
            ->queue('GET', self::BASE . 'auth/userInfo', 200, $this->fx('userinfo.json'))
            ->queue('GET', self::BASE . 'templates', 200, $this->fx('templates.json'));
        $r = $this->p($t)->testConnection(['template_id' => 'nope'], self::SECRETS, $this->cfg());
        $this->assertFalse($r['Ok']);
        $this->assertSame('Template not found in this WaiverForever account.', $r['Message']);
        $this->assertCount(2, $r['Templates']);
    }

    public function testTestConnectionBadKeyAndTransport(): void
    {
        $t = (new FakeWaiverTransport())->queue('GET', self::BASE . 'auth/userInfo', 403, '{"result":false,"msg":"x"}');
        $r = $this->p($t)->testConnection(self::SETTINGS, self::SECRETS, $this->cfg());
        $this->assertFalse($r['Ok']);
        $this->assertSame('WaiverForever rejected the API key.', $r['Message']);
        $t = (new FakeWaiverTransport())->queue('GET', self::BASE, 0, '', [], 'timeout ' . self::KEY);
        $r = $this->p($t)->testConnection(self::SETTINGS, self::SECRETS, $this->cfg());
        $this->assertFalse($r['Ok']);
        $this->assertStringNotContainsString(self::KEY, $r['Message']);
        $this->assertFalse($this->p()->testConnection(self::SETTINGS, [], $this->cfg())['Ok']);
    }

    public function testTestConnectionWebhookReadFailureIsOnlyAWarning(): void
    {
        $t = (new FakeWaiverTransport())
            ->queue('GET', self::BASE . 'auth/userInfo', 200, $this->fx('userinfo.json'))
            ->queue('GET', self::BASE . 'templates', 200, $this->fx('templates.json'))
            ->queue('GET', self::BASE . 'webhooks/', 500, '{}');
        $r = $this->p($t)->testConnection(self::SETTINGS, self::SECRETS + ['webhook_secret' => 's'], $this->cfg());
        $this->assertTrue($r['Ok']);
        $this->assertCount(1, $r['Warnings']);
    }

    public function testBeginSigning(): void
    {
        $t = (new FakeWaiverTransport())->queue('GET', self::BASE . 'template/' . self::TPL . '/requestWaiver?ttl=86400', 200, $this->fx('request_waiver.json'));
        $before = time();
        $r = $this->p($t)->beginSigning(self::SETTINGS, self::SECRETS, $this->signer(), ['IntentId' => 5, 'Nonce' => '0123456789abcdef', 'Reference' => 'ork_123_0123456789abcdef', 'ReturnUrl' => 'https://ork.test/']);
        $this->assertSame('https://app.waiverforever.com/pending/D6RkEV1yUK1512568456', $r['Url']);
        $this->assertSame('D6RkEV1yUK1512568456', $r['ProviderReference']);
        $this->assertSame('provider', $r['ConfirmKind']);
        $exp = strtotime($r['ExpiresAt']);
        $this->assertGreaterThanOrEqual($before + 86400, $exp);
        $this->assertLessThanOrEqual(time() + 86400, $exp);
        $this->assertCount(1, $t->requests);   // nothing about the player is sent
        $this->assertNull($t->requests[0]['body']);
        $this->assertStringNotContainsString('Lance', $t->requests[0]['url']);
        $this->assertStringNotContainsString('ork_', $t->requests[0]['url']);
    }

    public function testBeginSigningRejectsForeignHostAndBadTracking(): void
    {
        foreach ([
            '{"result":true,"msg":"success","data":{"tracking_id":"abc","request_waiver_url":"https://evil.example.com/pending/abc","ttl":86400}}',
            '{"result":true,"msg":"success","data":{"tracking_id":"abc","request_waiver_url":"http://app.waiverforever.com/pending/abc","ttl":86400}}',
            '{"result":true,"msg":"success","data":{"tracking_id":"a b","request_waiver_url":"https://app.waiverforever.com/pending/abc","ttl":86400}}',
            '{"result":true,"msg":"success","data":{"tracking_id":"abc","request_waiver_url":"<request_waiver_url>","ttl":86400}}',
        ] as $body) {
            $t = (new FakeWaiverTransport())->queue('GET', self::BASE . 'template/', 200, $body);
            try {
                $this->p($t)->beginSigning(self::SETTINGS, self::SECRETS, $this->signer(), []);
                $this->fail('expected RuntimeException');
            } catch (RuntimeException $e) {
                $this->assertStringNotContainsString(self::KEY, $e->getMessage());
            }
        }
    }

    public function testFetchWaiverMapsDocsExample(): void
    {
        $t = (new FakeWaiverTransport())->queue('GET', self::BASE . 'waiver/zZ613txA741510127626', 200, $this->fx('waiver.json'));
        $w = $this->p($t)->fetchWaiver(self::SETTINGS, self::SECRETS, 'zZ613txA741510127626');
        $this->assertSame('zZ613txA741510127626', $w->providerWaiverId);
        $this->assertSame('JwIvKHHfW81493594388', $w->templateId);
        $this->assertSame('D6RkEV1yUK1512568456', $w->reference);
        $this->assertSame('D6RkEV1yUK1512568456', $w->templateVersion);
        $this->assertSame('2017-11-08 01:53:35', $w->signedAt);   // 1510127615 UTC -> America/Chicago
        $this->assertNull($w->providerExpiresOn);
        $this->assertFalse($w->providerExpired);
        $this->assertTrue($w->verified);
        $this->assertSame(SignedWaiver::ACCEPTED, $w->state);
        $this->assertSame('first m last', $w->signerName);   // the adult's name, not the minor's
    }

    public function testFetchWaiverEnvelopedAndStates(): void
    {
        $t = (new FakeWaiverTransport())
            ->queue('GET', self::BASE . 'waiver/', 200, $this->fx('waiver_enveloped.json'))
            ->queue('GET', self::BASE . 'waiver/', 200, $this->fx('waiver_pending.json'))
            ->queue('GET', self::BASE . 'waiver/', 200, $this->fx('waiver_revoked.json'));
        $p = $this->p($t);
        $this->assertSame(SignedWaiver::ACCEPTED, $p->fetchWaiver(self::SETTINGS, self::SECRETS, 'aaa')->state);
        $this->assertSame(SignedWaiver::PENDING, $p->fetchWaiver(self::SETTINGS, self::SECRETS, 'bbb')->state);
        $this->assertSame(SignedWaiver::REVOKED, $p->fetchWaiver(self::SETTINGS, self::SECRETS, 'ccc')->state);
    }

    public function testFetchWaiver404IsNullOtherErrorsThrow(): void
    {
        $t = (new FakeWaiverTransport())
            ->queue('GET', self::BASE . 'waiver/', 404, '{"result":false,"msg":"Template not found"}')
            ->queue('GET', self::BASE . 'waiver/', 500, '{}');
        $p = $this->p($t);
        $this->assertNull($p->fetchWaiver(self::SETTINGS, self::SECRETS, 'abc'));
        $this->expectException(WaiverForeverException::class);
        $p->fetchWaiver(self::SETTINGS, self::SECRETS, 'abc');
    }

    public function testMappingEdgeCases(): void
    {
        $base = json_decode($this->fx('waiver.json'), true);
        unset($base['_source']);
        $cases = [
            'received_at fallback' => [['signed_at' => 0, 'received_at' => 1510127625], 'signedAt', '2017-11-08 01:53:45'],
            'no timestamps' => [['signed_at' => 0, 'received_at' => 0], 'signedAt', ''],
            'empty tracking' => [['tracking_id' => ''], 'reference', null],
            'empty version' => [['template_version' => ''], 'templateVersion', null],
            'unknown status' => [['status' => 'weird'], 'state', SignedWaiver::PENDING],
        ];
        foreach ($cases as $label => [$over, $prop, $expect]) {
            $t = (new FakeWaiverTransport())->queue('GET', self::BASE . 'waiver/', 200, json_encode($over + $base));
            $this->assertSame($expect, $this->p($t)->fetchWaiver(self::SETTINGS, self::SECRETS, 'abc')->$prop, $label);
        }
        $data = [['type' => 'email_field', 'value' => 'x@y.z'], ['type' => 'name_field', 'value' => '', 'first_name' => 'Ada', 'last_name' => 'Byron']];
        $t = (new FakeWaiverTransport())->queue('GET', self::BASE . 'waiver/', 200, json_encode(['data' => $data] + $base));
        $this->assertSame('Ada Byron', $this->p($t)->fetchWaiver(self::SETTINGS, self::SECRETS, 'abc')->signerName);
        $t = (new FakeWaiverTransport())->queue('GET', self::BASE . 'waiver/', 200, json_encode(['data' => [['type' => 'name_field', 'value' => str_repeat('x', 150)]]] + $base));
        $this->assertSame(100, strlen($this->p($t)->fetchWaiver(self::SETTINGS, self::SECRETS, 'abc')->signerName));
        $t = (new FakeWaiverTransport())->queue('GET', self::BASE . 'waiver/', 200, json_encode(['data' => []] + $base));
        $this->assertSame('', $this->p($t)->fetchWaiver(self::SETTINGS, self::SECRETS, 'abc')->signerName);
    }

    public function testFindByReference(): void
    {
        $t = (new FakeWaiverTransport())
            ->queue('GET', self::BASE . 'waiver/tracking/D6RkEV1yUK1512568456', 200, $this->fx('waiver.json'))
            ->queue('GET', self::BASE . 'waiver/tracking/unsigned1', 404, '{"result":false,"msg":"x"}');
        $p = $this->p($t);
        $this->assertSame('zZ613txA741510127626', $p->findByReference(self::SETTINGS, self::SECRETS, 'D6RkEV1yUK1512568456')->providerWaiverId);
        $this->assertNull($p->findByReference(self::SETTINGS, self::SECRETS, 'unsigned1'));
        $this->assertNull($p->findByReference(self::SETTINGS, self::SECRETS, 'ork_123_0123456789abcdef'));
        $this->assertNull($p->findByReference(self::SETTINGS, self::SECRETS, 'a b'));
        $this->assertCount(2, $t->requests);
    }

    public function testListSincePaging(): void
    {
        $t = (new FakeWaiverTransport())
            ->queue('POST', self::BASE . 'waiver/search', 200, $this->fx('search_page1.json'))
            ->queue('POST', self::BASE . 'waiver/search', 200, str_replace('"page": 1', '"page": 2', $this->fx('search_page1.json')));
        $p = $this->p($t);
        $from = '2026-12-01T00:00:00+00:00';
        $r1 = $p->listSince(self::SETTINGS, self::SECRETS, $from, 0);
        $this->assertCount(2, $r1['Waivers']);
        $this->assertTrue($r1['More']);
        $this->assertNull($r1['Waivers'][0]->reference);
        $this->assertSame('srchTrack0000000002', $r1['Waivers'][1]->reference);
        $this->assertFalse($p->listSince(self::SETTINGS, self::SECRETS, $from, 1)['More']);
        $this->assertSame(['start_timestamp' => strtotime($from), 'page' => 1, 'per_page' => 100, 'template_ids' => [self::TPL]], json_decode((string) $t->requests[0]['body'], true));
        $this->assertSame(2, json_decode((string) $t->requests[1]['body'], true)['page']);
    }

    public function testListSinceStopsOnAnEmptyPage(): void
    {
        $t = (new FakeWaiverTransport())->queue('POST', self::BASE . 'waiver/search', 200, '{"result":true,"msg":"success","data":{"waivers":[],"per_page":100,"page":1,"total":500}}');
        $this->assertFalse($this->p($t)->listSince(self::SETTINGS, self::SECRETS, '2026-12-01T00:00:00+00:00', 0)['More']);
    }

    private function eventBody(array $over = []): string
    {
        $e = json_decode($this->fx('event_pdf_generated.json'), true);
        unset($e['_source']);
        return json_encode($over + $e);
    }

    private function sign(string $body, string $secret, ?int $t = null): array
    {
        $t ??= time();
        return [WaiverForeverSignature::HEADER => 't=' . $t . ',signature=' . WaiverForeverSignature::expected($t, $body, $secret)];
    }

    public function testParseWebhookAcceptedTypes(): void
    {
        foreach (['new_waiver_submitted', 'new_waiver_accepted', 'pdf_generated', 'new_waiver_signed'] as $type) {
            $this->assertSame(['Id' => 'zZ613txA741510127626', 'Verified' => null, 'Waiver' => null], $this->p()->parseWebhook($this->eventBody(['type' => $type]), [], [], []), $type);
        }
    }

    public function testParseWebhookIgnores(): void
    {
        $p = $this->p();
        $this->assertNull($p->parseWebhook($this->eventBody(['type' => 'waiver_checkin']), [], [], []));
        $this->assertNull($p->parseWebhook($this->eventBody(['content_type' => 'template']), [], [], []));
        $this->assertNull($p->parseWebhook('not json', [], [], []));
        $this->assertNull($p->parseWebhook('', [], [], []));
        $this->assertNull($p->parseWebhook($this->eventBody(['content' => ['id' => '../x']]), [], [], []));
        $this->assertNull($p->parseWebhook($this->eventBody(['content' => 'str']), [], [], []));
        $this->assertNull($p->parseWebhook('{"unique_id":"abc","event":"new-waiver"}', ['unique_id' => 'abc'], [], []));
    }

    public function testParseWebhookSignatureVerified(): void
    {
        $body = $this->eventBody();
        $r = $this->p()->parseWebhook($body, [], $this->sign($body, 'app-secret'), ['webhook_secret' => 'app-secret']);
        $this->assertTrue($r['Verified']);
        $this->assertSame('zZ613txA741510127626', $r['Waiver']->providerWaiverId);
        $this->assertSame('D6RkEV1yUK1512568456', $r['Waiver']->reference);
        $this->assertSame(SignedWaiver::ACCEPTED, $r['Waiver']->state);
    }

    public function testParseWebhookSignatureFailed(): void
    {
        $body = $this->eventBody();
        foreach ([$this->sign($body, 'wrong-secret'), $this->sign($body . ' ', 'app-secret'), $this->sign($body, 'app-secret', time() - 3600), []] as $headers) {
            $r = $this->p()->parseWebhook($body, [], $headers, ['webhook_secret' => 'app-secret']);
            $this->assertSame('zZ613txA741510127626', $r['Id']);
            $this->assertFalse($r['Verified']);
            $this->assertNull($r['Waiver']);
        }
    }

    public function testInstallMethods(): void
    {
        $t = (new FakeWaiverTransport())
            ->queue('GET', self::BASE . 'webhooks/', 200, $this->fx('webhooks.json'))
            ->queue('POST', self::BASE . 'webhooks/', 200, $this->fx('subscribe_with_secret.json'))
            ->queue('POST', self::BASE . 'webhooks/', 200, $this->fx('subscribe.json'))
            ->queue('DELETE', self::BASE . 'webhooks/sub_demo_1/', 200, '{"result":true,"msg":"success"}');
        $p = $this->p($t);
        $this->assertInstanceOf(WaiverWebhookInstaller::class, $p);
        $this->assertSame(['new_waiver_submitted', 'new_waiver_accepted'], $p->webhookEvents());
        $this->assertSame([['Id' => 'sub_demo_1', 'Event' => 'new_waiver_accepted', 'TemplateId' => self::TPL, 'TargetUrl' => self::HOOK]], $p->listWebhooks(self::SETTINGS, self::SECRETS));
        $s = $p->subscribeWebhook(self::SETTINGS, self::SECRETS, 'new_waiver_submitted', self::HOOK);
        $this->assertSame(['Id' => 'sub_new_1', 'Event' => 'new_waiver_submitted', 'TemplateId' => self::TPL, 'SecretKey' => 'whsec_exampleSecretKey123'], $s);
        $this->assertSame(['event' => 'new_waiver_submitted', 'target_url' => self::HOOK, 'template_id' => self::TPL], json_decode((string) $t->requests[1]['body'], true));
        $this->assertNull($p->subscribeWebhook(self::SETTINGS, self::SECRETS, 'new_waiver_accepted', self::HOOK)['SecretKey']);
        $p->unsubscribeWebhook(self::SETTINGS, self::SECRETS, 'sub_demo_1');
        $this->assertSame(0, $t->pending());
    }

    public function testSubscribeRejectsBadInput(): void
    {
        foreach ([['evil_event', self::HOOK], ['new_waiver_accepted', 'http://ork.example.org/hook']] as [$ev, $url]) {
            try {
                $this->p()->subscribeWebhook(self::SETTINGS, self::SECRETS, $ev, $url);
                $this->fail('expected an exception');
            } catch (InvalidArgumentException | RuntimeException $e) {
                $this->assertTrue(true);
            }
        }
        $t = (new FakeWaiverTransport())->queue('POST', self::BASE . 'webhooks/', 200, '{"result":true,"msg":"success","data":{"id":"has space"}}');
        $this->expectException(RuntimeException::class);
        $this->p($t)->subscribeWebhook(self::SETTINGS, self::SECRETS, 'new_waiver_accepted', self::HOOK);
    }

    public function testRegistryReturnsThisClass(): void
    {
        $this->assertInstanceOf(WaiverForeverProvider::class, WaiverProviders::get('waiverforever'));
        $this->assertTrue(array_column(WaiverProviders::modes(), 'HasProvider', 'Id')['waiverforever']);
    }
}

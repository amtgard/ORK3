<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_ORK3 . 'waiver/WaiverProviders.php';
require_once DIR_ORK3 . 'waiver/SmartWaiverClient.php';
require_once DIR_ORK3 . 'waiver/SmartWaiverProvider.php';
require_once dirname(__DIR__) . '/Support/FakeWaiverTransport.php';

/** SmartWaiverProvider against FakeWaiverTransport and the docs-derived fixtures; no sockets. */
final class SmartWaiverProviderTest extends TestCase
{
    private const BASE = 'https://api.smartwaiver.com';
    private const KEY = 'sekret-key-123';
    private const SECRETS = ['api_key' => self::KEY];
    private const SETTINGS = ['template_id' => 'sprswrvh2keeh'];

    protected function setUp(): void
    {
        SmartWaiverClient::resetThrottle();
    }

    private function provider(FakeWaiverTransport $t): SmartWaiverProvider
    {
        return new SmartWaiverProvider($t);
    }

    private function signer(array $o = []): array
    {
        return $o + ['MundaneId' => 123, 'KingdomId' => 7, 'ParkId' => 9, 'Persona' => 'Sir Lancelot', 'GivenName' => 'Lance',
            'Surname' => 'Lot', 'Email' => 'l@example.com', 'KingdomName' => 'Crystal Groves', 'ParkName' => 'Oaks'];
    }

    private function intent(): array
    {
        return ['IntentId' => 5, 'Nonce' => '0123456789abcdef', 'Reference' => 'ork_123_0123456789abcdef', 'ReturnUrl' => 'https://ork.test/'];
    }

    public function testSchema(): void
    {
        $p = new SmartWaiverProvider(new FakeWaiverTransport());
        $this->assertSame('smartwaiver', $p->id());
        $this->assertSame('SmartWaiver', $p->label());
        $by = [];
        foreach ($p->settingsSchema() as $f) {
            $by[$f['Key']] = $f;
        }
        $this->assertSame(['api_key', 'template_id', 'api_base_url', 'lock_prefill', 'accept_unverified_email', 'prefill_email'], array_keys($by));
        $this->assertSame('secret', $by['api_key']['Type']);
        $this->assertTrue($by['api_key']['Required']);
        $this->assertTrue($by['template_id']['Required']);
        $this->assertSame('url', $by['api_base_url']['Type']);
        $this->assertSame(SmartWaiverClient::DEFAULT_BASE_URL, $by['api_base_url']['Default']);
        $this->assertSame(true, $by['lock_prefill']['Default']);
        $this->assertSame(true, $by['accept_unverified_email']['Default']);
        $this->assertSame(false, $by['prefill_email']['Default']);
        $this->assertTrue($p->supportsPull());
    }

    public function testValidateSettings(): void
    {
        $p = new SmartWaiverProvider(new FakeWaiverTransport());
        $this->assertSame([], $p->validateSettings(self::SETTINGS, self::SECRETS));
        $this->assertCount(2, $p->validateSettings([], []));
        $this->assertCount(1, $p->validateSettings(['template_id' => 'bad id!'], self::SECRETS));
        $this->assertCount(1, $p->validateSettings(self::SETTINGS + ['api_base_url' => 'https://evil.com'], self::SECRETS));
        $this->assertSame([], $p->validateSettings(self::SETTINGS + ['api_base_url' => ''], self::SECRETS));
    }

    public function testTestConnectionFound(): void
    {
        $t = (new FakeWaiverTransport())
            ->queueFixture('GET', self::BASE . '/v4/templates', 'templates.json')
            ->queueFixture('GET', self::BASE . '/v4/settings', 'settings.json');
        $r = $this->provider($t)->testConnection(self::SETTINGS, self::SECRETS, ['ExpireDays' => 365]);
        $this->assertTrue($r['Ok']);
        $this->assertSame([['Id' => 'sprswrvh2keeh', 'Title' => 'Demo Waiver']], $r['Templates']);
        $this->assertSame([], $r['Warnings']);
    }

    public function testTestConnectionTemplateNotFound(): void
    {
        $t = (new FakeWaiverTransport())->queueFixture('GET', self::BASE . '/v4/templates', 'templates.json');
        $r = $this->provider($t)->testConnection(['template_id' => 'nope123'], self::SECRETS, ['ExpireDays' => 365]);
        $this->assertFalse($r['Ok']);
        $this->assertStringContainsString('Template not found', $r['Message']);
        $this->assertCount(1, $r['Templates']);
    }

    public function testTestConnectionAuthFailureNeverShowsKey(): void
    {
        $t = (new FakeWaiverTransport())->queue('GET', self::BASE . '/v4/templates', 401, '{"type":"auth_error","message":"Unauthorized ' . self::KEY . '"}');
        $r = $this->provider($t)->testConnection(self::SETTINGS, self::SECRETS, []);
        $this->assertFalse($r['Ok']);
        $this->assertStringNotContainsString(self::KEY, $r['Message']);
    }

    public function testRollingExpiryWarning(): void
    {
        $mk = function (int|null $days, string $rolling): array {
            $t = (new FakeWaiverTransport())
                ->queueFixture('GET', self::BASE . '/v4/templates', 'templates.json')
                ->queue('GET', self::BASE . '/v4/settings', 200, json_encode(['settings' => ['console' => ['rollingExpiration' => $rolling]]]));
            return $this->provider($t)->testConnection(self::SETTINGS, self::SECRETS, ['ExpireDays' => $days]);
        };
        $this->assertSame([], $mk(365, '365D')['Warnings']);
        $this->assertSame([], $mk(360, '12M')['Warnings']);
        $this->assertCount(1, $mk(300, '365D')['Warnings']);
        $this->assertTrue($mk(300, '365D')['Ok']);
        $this->assertSame([], $mk(300, 'never')['Warnings']);
        $this->assertSame([], $mk(null, 'never')['Warnings']);
        $this->assertCount(1, $mk(null, '365D')['Warnings']);
    }

    public function testSettingsFailureIsOnlyAWarning(): void
    {
        $t = (new FakeWaiverTransport())
            ->queueFixture('GET', self::BASE . '/v4/templates', 'templates.json')
            ->queue('GET', self::BASE . '/v4/settings', 500, 'boom');
        $r = $this->provider($t)->testConnection(self::SETTINGS, self::SECRETS, ['ExpireDays' => 365]);
        $this->assertTrue($r['Ok']);
        $this->assertCount(1, $r['Warnings']);
    }

    public function testBeginSigningExactBody(): void
    {
        $t = (new FakeWaiverTransport())->queueFixture('POST', self::BASE . '/v4/templates/sprswrvh2keeh/prefill', 'prefill.json');
        $before = time();
        $r = $this->provider($t)->beginSigning(self::SETTINGS, self::SECRETS, $this->signer(), $this->intent());
        $this->assertSame('https://waiver.smartwaiver.com/p/a0256461ca244278b4/', $r['Url']);
        $this->assertSame('provider', $r['ConfirmKind']);
        $this->assertEqualsWithDelta($before + 86400, strtotime($r['ExpiresAt']), 5);
        $this->assertSame([
            'expiration' => 86400,
            'lockdownPrefill' => true,
            'anyoneElseHidden' => false,
            'participants' => [['firstName' => 'Lance', 'lastName' => 'Lot']],
            'externalId' => 'ork_123_0123456789abcdef',
        ], json_decode((string) $t->requests[0]['body'], true));
        $this->assertStringNotContainsString('l@example.com', (string) $t->requests[0]['body']);
    }

    public function testBeginSigningOmitsParticipantsWithoutNames(): void
    {
        $t = (new FakeWaiverTransport())->queueFixture('POST', self::BASE . '/v4/templates/', 'prefill.json');
        $this->provider($t)->beginSigning(self::SETTINGS, self::SECRETS, $this->signer(['GivenName' => '', 'Surname' => 'Lot']), $this->intent());
        $body = json_decode((string) $t->requests[0]['body'], true);
        $this->assertArrayNotHasKey('participants', $body);
        $this->assertFalse($body['lockdownPrefill']);
    }

    public function testBeginSigningEmailAndLockSettings(): void
    {
        $t = (new FakeWaiverTransport())->queueFixture('POST', self::BASE . '/v4/templates/', 'prefill.json');
        $this->provider($t)->beginSigning(self::SETTINGS + ['prefill_email' => true, 'lock_prefill' => false], self::SECRETS, $this->signer(), $this->intent());
        $body = json_decode((string) $t->requests[0]['body'], true);
        $this->assertSame('l@example.com', $body['email']);
        $this->assertFalse($body['lockdownPrefill']);
    }

    public function testBeginSigningRefusesForeignPrefillUrl(): void
    {
        foreach (['https://evil.com/p/x/', 'http://waiver.smartwaiver.com/p/x/', 'https://waiver.smartwaiver.com.evil.com/p/', ''] as $bad) {
            $t = (new FakeWaiverTransport())->queue('POST', self::BASE, 200, json_encode(['prefill' => ['url' => $bad]]));
            try {
                $this->provider($t)->beginSigning(self::SETTINGS, self::SECRETS, $this->signer(), $this->intent());
                $this->fail('expected exception for ' . $bad);
            } catch (RuntimeException $e) {
                $this->assertStringNotContainsString(self::KEY, $e->getMessage());
            }
        }
    }

    public function testBeginSigningRefusesBadReferenceAndMissingKey(): void
    {
        $t = new FakeWaiverTransport();
        $p = $this->provider($t);
        try {
            $p->beginSigning(self::SETTINGS, self::SECRETS, $this->signer(), ['Reference' => 'ork 1&x'] + $this->intent());
            $this->fail('expected exception');
        } catch (RuntimeException $e) {
            $this->assertTrue(true);
        }
        $this->expectException(RuntimeException::class);
        $p->beginSigning(self::SETTINGS, [], $this->signer(), $this->intent());
    }

    public function testFetchWaiverMapping(): void
    {
        $t = (new FakeWaiverTransport())->queueFixture('GET', self::BASE . '/v4/waivers/6jebdfxzvrdkd', 'waiver.json');
        $w = $this->provider($t)->fetchWaiver(self::SETTINGS, self::SECRETS, '6jebdfxzvrdkd');
        $this->assertSame('6jebdfxzvrdkd', $w->providerWaiverId);
        $this->assertSame('sprswrvh2keeh', $w->templateId);
        $this->assertSame('ork_123_0123456789abcdef', $w->reference);
        $this->assertSame('2017-01-24 07:12:29', $w->signedAt);   // 13:12:29 UTC -> CST
        $this->assertSame('2018-01-24', $w->providerExpiresOn);
        $this->assertFalse($w->providerExpired);
        $this->assertTrue($w->verified);
        $this->assertSame('Kyle Smith II', $w->signerName);
    }

    public function testFetchWaiverMinorFlagsAreIgnored(): void
    {
        $t = (new FakeWaiverTransport())->queueFixture('GET', self::BASE . '/v4/waivers/6jebdfxzvrdkd', 'waiver-minor.json');
        $w = $this->provider($t)->fetchWaiver(self::SETTINGS, self::SECRETS, '6jebdfxzvrdkd');
        // One waiver per player: minorExpired / guardian details never change what ORK stores.
        $this->assertFalse($w->providerExpired);
        $this->assertNull($w->providerExpiresOn);
        $this->assertSame('Kyle Smith II', $w->signerName);
    }

    public function testSummerTimeConversion(): void
    {
        $body = json_encode(['waiver' => ['waiverId' => 'abc', 'templateId' => 't1', 'createdOn' => '2026-07-04 03:30:00', 'firstName' => 'A', 'lastName' => 'B']]);
        $t = (new FakeWaiverTransport())->queue('GET', self::BASE . '/v4/waivers/abc', 200, $body);
        $w = $this->provider($t)->fetchWaiver(self::SETTINGS, self::SECRETS, 'abc');
        $this->assertSame('2026-07-03 22:30:00', $w->signedAt);   // CDT, previous day
        $this->assertNull($w->reference);
    }

    public function testFetchWaiverNotFoundIsNull(): void
    {
        $t = (new FakeWaiverTransport())->queueFixture('GET', self::BASE . '/v4/waivers/', 'error-404.json', 404);
        $this->assertNull($this->provider($t)->fetchWaiver(self::SETTINGS, self::SECRETS, 'gone1'));
    }

    public function testFindByReferenceTakesNewestAndFetchesIt(): void
    {
        $t = (new FakeWaiverTransport())
            ->queueFixture('GET', self::BASE . '/v4/waivers?externalId=ork_123_0123456789abcdef&limit=5', 'waivers-list.json')
            ->queueFixture('GET', self::BASE . '/v4/waivers/7kfcegyseswle?pdf=false', 'waiver.json');
        $w = $this->provider($t)->findByReference(self::SETTINGS, self::SECRETS, 'ork_123_0123456789abcdef');
        $this->assertNotNull($w);
        $this->assertSame(0, $t->pending());
    }

    public function testFindByReferenceNoMatch(): void
    {
        $t = (new FakeWaiverTransport())->queue('GET', self::BASE . '/v4/waivers?', 200, '{"waivers":[]}');
        $this->assertNull($this->provider($t)->findByReference(self::SETTINGS, self::SECRETS, 'ork_1_abc'));
    }

    public function testListSince(): void
    {
        $t = (new FakeWaiverTransport())->queueFixture('GET', self::BASE . '/v4/waivers?', 'waivers-list.json');
        $r = $this->provider($t)->listSince(self::SETTINGS, self::SECRETS, '2026-12-01T10:00:00+00:00', 2);
        $this->assertSame(
            self::BASE . '/v4/waivers?templateId=sprswrvh2keeh&fromDts=2026-12-01T10%3A00%3A00%2B00%3A00&limit=300&offset=2',
            $t->requests[0]['url']
        );
        $this->assertCount(2, $r['Waivers']);
        $this->assertFalse($r['More']);
        $this->assertSame('ork_123_0123456789abcdef', $r['Waivers'][0]->reference);
        $this->assertFalse($r['Waivers'][1]->verified);
        $this->assertTrue($r['Waivers'][1]->providerExpired);
        $this->assertSame('2018-02-01', $r['Waivers'][1]->providerExpiresOn);
    }

    public function testListSinceMoreWhenAFullPage(): void
    {
        $items = [];
        for ($i = 0; $i < 300; $i++) {
            $items[] = ['waiverId' => 'w' . $i, 'templateId' => 'sprswrvh2keeh', 'createdOn' => '2026-12-01 10:00:00', 'firstName' => 'A', 'lastName' => 'B'];
        }
        $t = (new FakeWaiverTransport())->queue('GET', self::BASE . '/v4/waivers?', 200, json_encode(['waivers' => $items]));
        $r = $this->provider($t)->listSince(self::SETTINGS, self::SECRETS, '2026-12-01T00:00:00+00:00', 0);
        $this->assertTrue($r['More']);
        $this->assertCount(300, $r['Waivers']);
    }

    public function testListSincePagesThrough700RecordsByPageIndex(): void
    {
        $transport = new class implements WaiverHttpTransport {
            /** @var list<int> */
            public array $offsets = [];

            public function request(string $method, string $url, array $headers, ?string $body): array
            {
                parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
                $limit = (int) $q['limit'];
                $page = (int) $q['offset'];          // documented: a page index, "Based on the limit"
                $this->offsets[] = $page;
                $items = [];
                for ($i = $page * $limit; $i < min(700, ($page + 1) * $limit); $i++) {
                    $items[] = ['waiverId' => 'w' . $i, 'templateId' => 'sprswrvh2keeh', 'createdOn' => '2026-12-01 10:00:00', 'firstName' => 'A', 'lastName' => 'B'];
                }

                return ['Status' => 200, 'Headers' => [], 'Body' => json_encode(['waivers' => $items]), 'Error' => null];
            }
        };
        $p = new SmartWaiverProvider($transport);
        $seen = [];
        for ($page = 0; $page < 10; $page++) {
            $r = $p->listSince(self::SETTINGS, self::SECRETS, '2026-12-01T00:00:00+00:00', $page);
            foreach ($r['Waivers'] as $w) {
                $seen[$w->providerWaiverId] = true;
            }
            if (!$r['More']) {
                break;
            }
        }
        $this->assertSame([0, 1, 2], $transport->offsets);
        $this->assertCount(700, $seen);
    }

    public function testParseWebhook(): void
    {
        $p = new SmartWaiverProvider(new FakeWaiverTransport());
        $dir = dirname(__DIR__) . '/fixtures/smartwaiver/';
        $id = static fn (?array $r) => $r === null ? null : $r['Id'];
        $form = (string) file_get_contents($dir . 'webhook-form.txt');
        parse_str($form, $post);
        $this->assertSame('6jebdfxzvrdkd', $id($p->parseWebhook($form, $post, [], [])));
        $this->assertSame('6jebdfxzvrdkd', $id($p->parseWebhook($form, [], [], [])));
        $this->assertSame('6jebdfxzvrdkd', $id($p->parseWebhook((string) file_get_contents($dir . 'webhook.json'), [], [], [])));
        $this->assertSame('6jebdfxzvrdkd', $id($p->parseWebhook('{"payload":{"unique_id":"6jebdfxzvrdkd","event":"new-waiver"}}', [], [], [])));
        $this->assertSame('abc123', $id($p->parseWebhook('', ['unique_id' => 'abc123'], [], [])));
        $this->assertSame(['Id' => 'abc123', 'Verified' => null, 'Waiver' => null], $p->parseWebhook('', ['unique_id' => 'abc123'], [], []));
        $this->assertNull($p->parseWebhook('unique_id=6jebdfxzvrdkd&event=other', [], [], []));
        $this->assertNull($p->parseWebhook('unique_id=../../etc&event=new-waiver', [], [], []));
        $this->assertNull($p->parseWebhook('', ['unique_id' => 'a b'], [], []));
        $this->assertNull($p->parseWebhook('', ['unique_id' => ['x']], [], []));
        $this->assertNull($p->parseWebhook('', [], [], []));
        $this->assertNull($p->parseWebhook('not json or form', [], [], []));
    }

    public function testDisclosure(): void
    {
        $p = new SmartWaiverProvider(new FakeWaiverTransport());
        $named = ['GivenName' => 'Ann', 'Surname' => 'Lee', 'Email' => 'a@x.test'];
        $this->assertSame(['SendsName' => true, 'SendsEmail' => false], $p->disclosure([], $named));
        $this->assertSame(['SendsName' => true, 'SendsEmail' => true], $p->disclosure(['prefill_email' => true], $named));
        $this->assertSame(['SendsName' => false, 'SendsEmail' => false], $p->disclosure(['prefill_email' => true], ['GivenName' => 'Ann', 'Surname' => '', 'Email' => '']));
    }

    public function testConsoleUrl(): void
    {
        $p = new SmartWaiverProvider(new FakeWaiverTransport());
        $this->assertSame('https://app.smartwaiver.com/console?id=6jebdfxzvrdkd', $p->consoleUrl('6jebdfxzvrdkd'));
        $this->assertNull($p->consoleUrl('bad id&x=1'));
        $this->assertNull($p->consoleUrl(''));
    }

    public function testCustomBaseUrlIsGuarded(): void
    {
        $p = new SmartWaiverProvider(new FakeWaiverTransport());
        $this->expectException(RuntimeException::class);
        $p->fetchWaiver(self::SETTINGS + ['api_base_url' => 'https://evil.com'], self::SECRETS, 'abc');
    }
}

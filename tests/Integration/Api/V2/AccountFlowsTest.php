<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/W23WriteFixture.php';

/**
 * W-23.1: GET /v2/usernames/{username}/availability. Run `php tools/api-spec/build.php` first: assertBoundary reads the built spec.
 */
final class AccountFlowsTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['account']];

    private W23WriteFixture $w;

    protected function setUp(): void
    {
        parent::setUp();
        $this->w = new W23WriteFixture($this->pdo);
    }

    protected function tearDown(): void
    {
        if (isset($this->w)) {
            $this->w->cleanup();
        }
        unset($this->w);
        parent::tearDown();
    }

    private function check(string $name, ?int $actor = null, string $ip = '198.51.100.7', array $key = self::KEY): \Ork\Api\Kernel\Response
    {
        return $this->call('GET', '/v2/usernames/' . rawurlencode($name) . '/availability', ['key' => $key, 'actor' => $actor ?? $this->w->stranger, 'ip' => $ip]);
    }

    private function hourCount(string $bucket, string $id): int
    {
        return (int) ($this->store->get('rl:' . $bucket . ':' . $id . ':h' . gmdate('YmdH')) ?? 0);
    }

    public function testBoundary(): void
    {
        $this->assertBoundary('getUsernameAvailability', ['username' => 'someone-' . $this->w->tag]);
    }

    public function testATakenNameIsUnavailableWhateverItsCaseAndTrailingSpaces(): void
    {
        $taken = (string) $this->w->column($this->w->creator, 'username');
        $r = $this->check($taken);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'UsernameAvailability');
        $this->assertSame(['available' => false], $this->json($r)['data'], 'the name is not echoed');
        $this->assertFalse($this->json($this->check(strtolower($taken) . '  ', null, '198.51.100.8'))['data']['available']);
        $this->assertTrue($this->json($this->check('free-' . $this->w->tag . '-name', null, '198.51.100.9'))['data']['available']);
    }

    public function testYourOwnNameReadsAsAvailableToYou(): void
    {
        $own = (string) $this->w->column($this->w->creator, 'username');
        $this->assertTrue($this->json($this->check($own, $this->w->creator))['data']['available']);
    }

    public function testThePathIsDecodedOnceSoSlashesAndSpacesWork(): void
    {
        $this->w->fx->updatePlayer($this->w->editor, ['username' => "a/b name {$this->w->tag}"]);
        $r = $this->check("a/b name {$this->w->tag}");
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertFalse($this->json($r)['data']['available']);
        // %252F decodes once to the literal text "%2F", a different (free) name.
        $r = $this->call('GET', '/v2/usernames/a%252Fb%20name%20' . $this->w->tag . '/availability', ['key' => self::KEY, 'actor' => $this->w->stranger, 'ip' => '198.51.100.10']);
        $this->assertTrue($this->json($r)['data']['available']);
    }

    public function testInvalidNamesAre422AndStillSpendTheAllowance(): void
    {
        $ip = '198.51.100.20';
        foreach (['abc', "bad\x01name", "\u{200B}\u{200B}\u{200B}\u{200B}", str_repeat('n', 201)] as $bad) {
            $r = $this->check($bad, null, $ip);
            $this->assertProblem($r, 422, 'validation_failed');
            $this->assertSame('path.username', $this->json($r)['errors'][0]['field'] ?? null, (string) $r->body);
        }
        $this->assertSame(4, $this->hourCount('username_avail_ip', $ip), 'every probe that reached the handler was counted');
    }

    public function testFiveChecksAnHourPerAddressThen429(): void
    {
        $ip = '198.51.100.30';
        for ($i = 0; $i < \Ork\Api\RateLimit\Limits::USERNAME_AVAILABILITY_IP_PER_HOUR; $i++) {
            $this->assertSame(200, $this->check('probe-' . $i . '-' . $this->w->tag, null, $ip)->status);
        }
        $r = $this->check('probe-last-' . $this->w->tag, null, $ip);
        $this->assertProblem($r, 429, 'rate_limited');
        $this->assertNotSame('', $this->header($r, 'Retry-After'));
        // Another address is unaffected (the per-player bucket of 30 is not reached yet).
        $this->assertSame(200, $this->check('probe-other-' . $this->w->tag, null, '198.51.100.31')->status);
    }

    public function testThirtyChecksAnHourPerPlayerAcrossAddresses(): void
    {
        $actor = (string) $this->w->stranger;
        $this->store->set('rl:username_avail:' . $actor . ':h' . gmdate('YmdH'), \Ork\Api\RateLimit\Limits::USERNAME_AVAILABILITY_ACTOR_PER_HOUR, 3600);
        $this->assertProblem($this->check('probe-actor-' . $this->w->tag, null, '198.51.100.40'), 429, 'rate_limited');
        $this->assertSame(0, $this->hourCount('username_avail_ip', '198.51.100.40'), 'the refused probe gives the address its unit back');
    }

    public function testTheCheckFailsClosedWhenTheLimiterStoreIsDown(): void
    {
        $this->kernelOverrides['store'] = new W23DownForBucketsStore($this->store, ['rl:username_avail']);
        $r = $this->check('probe-down-' . $this->w->tag);
        $this->assertProblem($r, 503, 'unavailable');
    }

    public function testActingKeyChecksAsItsOwner(): void
    {
        $key = ['key_type' => 'secret', 'scopes' => ['account'], 'acts_as_owner' => 1, 'owner_mundane_id' => $this->w->creator];
        $own = (string) $this->w->column($this->w->creator, 'username');
        $r = $this->call('GET', '/v2/usernames/' . rawurlencode($own) . '/availability', ['key' => $key, 'ip' => '198.51.100.50']);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertTrue($this->json($r)['data']['available'], 'the owner is the excluded player');
        $this->assertSame(1, $this->hourCount('username_avail', (string) $this->w->creator));
    }
}

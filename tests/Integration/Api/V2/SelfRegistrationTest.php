<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/W23WriteFixture.php';

/**
 * W-23.2: park self-registration links and keyless self-registration. Run `php tools/api-spec/build.php` first:
 * assertBoundary reads the built spec. Link secrets and passwords are never put in failure messages. Every address
 * is under example.invalid; SelfRegister sends no mail.
 */
final class SelfRegistrationTest extends ApiTestCase
{
    private const LINK_KEY = ['key_type' => 'secret', 'scopes' => ['players:write']];
    private const PASSWORD = 'correct horse battery';

    private W23WriteFixture $w;
    private int $n = 0;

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

    // ---- helpers ------------------------------------------------------------------------------------------------------

    private function createLink(int $park, ?int $actor, array $key = self::LINK_KEY): \Ork\Api\Kernel\Response
    {
        return $this->call('POST', "/v2/parks/$park/self-registration-links", ['key' => $key] + ($actor !== null ? ['actor' => $actor] : []));
    }

    /** A live link of the fixture park, made by its creating officer through the API. */
    private function liveToken(): string
    {
        $r = $this->createLink($this->w->park, $this->w->creator);
        $this->assertSame(201, $r->status, 'link was not created: ' . $r->status);
        return (string) $this->json($r)['data']['link_token'];
    }

    /** A valid, unique registration body. */
    private function body(array $over = []): array
    {
        $n = ++$this->n;
        return $over + [
            'persona' => "Wren {$this->w->tag} $n",
            'email' => "w23-{$this->w->tag}-$n@example.invalid",
            'username' => "w23{$this->w->tag}n$n",
            'password' => self::PASSWORD,
            'given_name' => 'Jenny',
            'surname' => 'Wren',
        ];
    }

    private function idemKey(): string
    {
        $k = 'w23-' . bin2hex(random_bytes(8));
        $this->w->trackIdempotency($k);
        return $k;
    }

    /** POST …/registrations, keyless unless a key is given. */
    private function register(string $token, array $body, array $opts = []): \Ork\Api\Kernel\Response
    {
        $headers = ($opts['headers'] ?? []) + ['Idempotency-Key' => $opts['idem'] ?? $this->idemKey()];
        unset($opts['headers'], $opts['idem']);
        $r = $this->call('POST', "/v2/self-registration-links/$token/registrations", ['body' => $body, 'headers' => $headers, 'ip' => $opts['ip'] ?? '203.0.113.' . (10 + $this->n)] + $opts);
        if ($r->status === 201) {
            $id = (int) $this->json($r)['data']['player_id'];
            $this->w->trackPlayer($id);
            $this->w->trackCredential($id, $body['password']);
        }
        return $r;
    }

    private function writeRows(string $requestId): array
    {
        return array_values(array_filter($this->auditRows($requestId), static fn (array $a): bool => $a['event'] === 'request.write'));
    }

    // ---- generic boundary ---------------------------------------------------------------------------------------------

    public function testBoundaryCases(): void
    {
        $token = $this->liveToken();
        $this->assertBoundary('createParkSelfRegistrationLink', ['park_id' => $this->w->park]);
        $this->assertBoundary('getSelfRegistrationLink', ['link_token' => $token]);
        $this->assertBoundary('createSelfRegistration', ['link_token' => $token], $this->body(), null, ['Idempotency-Key' => $this->idemKey()]);
        $this->assertSame([], $this->w->registeredIds(), 'no boundary case registered anyone');
    }

    // ---- POST /parks/{park_id}/self-registration-links ----------------------------------------------------------------

    public function testAParkCreatorMakesALinkAndTheSecretIsEmittedOnce(): void
    {
        $r = $this->createLink($this->w->park, $this->w->creator);
        $this->assertSame(201, $r->status, (string) $r->status);
        $this->assertMatchesSchema($r, 'SelfRegistrationLink');
        $d = $this->json($r)['data'];
        $token = (string) $d['link_token'];
        $this->assertMatchesRegularExpression('/^[0-9a-f]{48}$/', $token);
        $this->assertSame($this->w->park, $d['park_id']);
        $this->assertSame("/api/v2/parks/{$this->w->park}", $this->header($r, 'Location'));
        foreach ($r->headers as $name => $value) {
            $this->assertFalse(str_contains((string) $value, $token), "the secret is in header $name");
        }
        $this->assertStringContainsString('no-store', $this->header($r, 'Cache-Control'));
        $row = $this->w->linkRow($token);
        $this->assertNotNull($row);
        $this->assertSame((string) $this->w->creator, (string) $row['created_by']);
        $this->assertNull($row['used_by']);
        $ttl = strtotime((string) $d['expires_at']) - time();
        $this->assertGreaterThan(14 * 60, $ttl);
        $this->assertLessThanOrEqual(15 * 60 + 5, $ttl);
        $audit = $this->writeRows($this->lastRequest->requestId);
        $this->assertCount(1, $audit);
        $this->assertSame((string) $this->w->creator, (string) $audit[0]['actor_mundane_id']);
        $this->assertSame([], $this->w->canaryRows($token), 'the secret reached an audit or idempotency row');
    }

    /**
     * CL-P3D (W-23 review minor 4): on a database whose clock runs behind PHP's, the domain's reuse check (`expires_at > NOW()`)
     * hands back a link PHP already counts as expired. The wrapper retires that stale link (never one PHP counts as live) and
     * asks once more, so the officer gets a fresh link instead of a 500.
     */
    public function testALinkExpiredOnPhpsClockIsNeverHandedOutAgain(): void
    {
        global $DB;
        $stale = $this->w->link($this->w->park, $this->w->creator, date('Y-m-d H:i:s', time() - 3600));
        $DB->Clear();
        $DB->Execute("SET time_zone = '-12:00'"); // twelve hours behind UTC: well behind PHP's America/Chicago
        try {
            $r = $this->createLink($this->w->park, $this->w->creator);
        } finally {
            $DB->Clear();
            $DB->Execute("SET time_zone = 'SYSTEM'");
        }
        $this->assertSame(201, $r->status, (string) $r->body);
        $token = (string) $this->json($r)['data']['link_token'];
        $this->assertNotSame($stale, $token, 'the stale link is not handed out');
        $this->assertGreaterThan(14 * 60, strtotime((string) $this->json($r)['data']['expires_at']) - time());
        $this->assertNull($this->w->linkRow($stale)['used_by'], 'the stale link is retired, not spent');
        $this->assertLessThan(time(), strtotime((string) $this->w->linkRow($stale)['expires_at']));
    }

    public function testOfficersWithoutCreateAuthorityOverTheParkAreRefusedAndNothingIsMade(): void
    {
        $this->assertProblem($this->createLink($this->w->park, $this->w->farCreator), 403, 'forbidden');
        $this->assertProblem($this->createLink($this->w->park, $this->w->editor), 403, 'forbidden');
        $this->assertProblem($this->createLink($this->w->park, $this->w->stranger), 403, 'forbidden');
        // An ORK admin whose only authority is the global grant needs a secret key with admin:write (U-P3-2).
        $this->assertProblem($this->createLink($this->w->park, $this->w->admin), 403, 'insufficient_scope');
        $this->assertSame(0, $this->w->linkCount());
        $this->assertProblem($this->createLink(2147000000, $this->w->creator), 404, 'not_found');
        $adminKey = ['key_type' => 'secret', 'scopes' => ['players:write', 'admin:write'], 'owner_mundane_id' => $this->w->admin];
        $this->assertSame(201, $this->createLink($this->w->park, $this->w->admin, $adminKey)->status);
        $this->assertSame(1, $this->w->linkCount());
    }

    public function testARetiredParkTakesNoLink(): void
    {
        $this->assertProblem($this->createLink($this->w->retiredPark, $this->w->retiredCreator), 409, 'conflict');
        $this->assertSame(0, $this->w->linkCount());
    }

    public function testActingKeyMakesALinkAsItsOwner(): void
    {
        $key = ['key_type' => 'secret', 'scopes' => ['players:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $this->w->creator];
        $r = $this->createLink($this->w->park, null, $key);
        $this->assertSame(201, $r->status, (string) $r->body);
        $row = $this->w->linkRow((string) $this->json($r)['data']['link_token']);
        $this->assertSame((string) $this->w->creator, (string) $row['created_by']);
        $audit = $this->writeRows($this->lastRequest->requestId);
        $this->assertCount(1, $audit);
        $this->assertSame((string) $this->w->creator, (string) $audit[0]['actor_mundane_id']);
    }

    // ---- GET /self-registration-links/{link_token} --------------------------------------------------------------------

    public function testALiveLinkSaysWhereItRegistersWithOrWithoutAKey(): void
    {
        $token = $this->liveToken();
        foreach ([[], ['key' => ['key_type' => 'publishable', 'scopes' => ['players:read']]]] as $opts) {
            $r = $this->call('GET', "/v2/self-registration-links/$token", $opts);
            $this->assertSame(200, $r->status, (string) $r->body);
            $this->assertMatchesSchema($r, 'SelfRegistrationLinkInfo');
            $d = $this->json($r)['data'];
            $this->assertSame($this->w->park, $d['park_id']);
            $this->assertSame($this->w->kingdom, $d['kingdom_id']);
            $this->assertSame("W23P{$this->w->tag}", $d['park_name']);
            $this->assertFalse(str_contains((string) $r->body, $token), 'the token is never returned');
        }
    }

    public function testEveryDeadLinkIsTheSame404(): void
    {
        $live = $this->liveToken();
        $past = date('Y-m-d H:i:s', time() - 60);
        $future = date('Y-m-d H:i:s', time() + 600);
        $dead = [
            'unknown' => bin2hex(random_bytes(24)),
            'upper case' => strtoupper($live),
            'short' => substr($live, 0, 47),
            'dashed' => substr($live, 0, 8) . '-' . substr($live, 8),
            'expired' => $this->w->link($this->w->park, $this->w->creator, $past),
            'used' => $this->w->link($this->w->park, $this->w->creator, $future, $this->w->stranger),
            'retired park' => $this->w->link($this->w->retiredPark, $this->w->retiredCreator, $future),
        ];
        $bodies = [];
        foreach ($dead as $case => $token) {
            $r = $this->call('GET', "/v2/self-registration-links/$token");
            $this->assertProblem($r, 404, 'not_found');
            $j = $this->json($r);
            unset($j['request_id']);
            $bodies[$case] = $j;
            $reg = $this->register($token, $this->body());
            $this->assertProblem($reg, 404, 'not_found');
            $j = $this->json($reg);
            unset($j['request_id']);
            $bodies[$case . ' (register)'] = $j;
        }
        $this->assertCount(1, array_unique(array_map('json_encode', $bodies)), 'one answer for every dead link: ' . json_encode(array_keys($bodies)));
        $this->assertSame([], $this->w->registeredIds());
    }

    // ---- POST /self-registration-links/{link_token}/registrations -----------------------------------------------------

    public function testAKeylessNewcomerRegistersIntoTheLinksParkWithNothingTheyCouldChoose(): void
    {
        $token = $this->liveToken();
        $body = $this->body();
        $r = $this->register($token, $body);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'SelfRegistration');
        $d = $this->json($r)['data'];
        $id = (int) $d['player_id'];
        $this->assertSame(['player_id', 'username', 'park_id', 'kingdom_id'], array_keys($d), 'no session token, nothing else');
        $this->assertSame($body['username'], $d['username']);
        $this->assertSame([$this->w->park, $this->w->kingdom], [$d['park_id'], $d['kingdom_id']]);
        $this->assertSame("/api/v2/players/$id", $this->header($r, 'Location'));
        $this->assertStringNotContainsString(self::PASSWORD, (string) $r->body);

        $row = $this->w->rows('mundane', 'mundane_id', $id)[0];
        $this->assertSame([(string) $this->w->park, (string) $this->w->kingdom], [(string) $row['park_id'], (string) $row['kingdom_id']]);
        $this->assertSame($body['persona'], $row['persona']);
        $this->assertSame($body['email'], $row['email']);
        foreach (['active' => '1', 'restricted' => '0', 'penalty_box' => '0', 'is_legend' => '0', 'waivered' => '0', 'suspended' => '0'] as $col => $want) {
            $this->assertSame($want, (string) $row[$col], "column $col");
        }
        $this->assertSame([], $this->w->rows('authorization', 'mundane_id', $id), 'no grant');
        $this->assertSame(0, $this->w->sessionCount($id), 'the domain\'s auto-login session is destroyed');
        $this->assertSame('', (string) $row['token'], 'and so is its pointer on the player row');
        $this->assertTrue((new ApiDataAccount())->verify_password($id, self::PASSWORD), 'the player can sign in with the password');
        $this->assertSame((string) $id, (string) $this->w->linkRow($token)['used_by'], 'the link is spent');
        $attendance = $this->w->rows('attendance', 'mundane_id', $id);
        $this->assertCount(1, $attendance, 'the domain\'s welcome credit');
        $this->assertSame((string) $this->w->park, (string) $attendance[0]['park_id']);
    }

    public function testTheKeylessWriteAuditsItselfWithTheTokenRedacted(): void
    {
        $token = $this->liveToken();
        $refused = $this->register($token, $this->body(['password' => '   123456789   ']));
        $this->assertProblem($refused, 422, 'validation_failed');
        $rows = $this->writeRows($this->lastRequest->requestId);
        $this->assertCount(1, $rows, 'a refused attempt is recorded too');
        $this->assertSame('422', (string) $rows[0]['status']);

        $body = $this->body();
        $r = $this->register($token, $body);
        $this->assertSame(201, $r->status, (string) $r->body);
        $id = (int) $this->json($r)['data']['player_id'];
        $rows = $this->writeRows($this->lastRequest->requestId);
        $this->assertCount(1, $rows);
        $a = $rows[0];
        $this->assertSame(['0', '0', '201', 'createSelfRegistration', "player_id=$id"], [(string) $a['api_key_id'], (string) $a['actor_mundane_id'], (string) $a['status'], $a['operation'], $a['target']]);
        $detail = json_decode((string) $a['detail'], true);
        $this->assertSame('POST', $detail['method']);
        $this->assertSame('/v2/self-registration-links/{link_token}/registrations', $detail['path']);
        foreach ([$token, self::PASSWORD, $body['email'], $body['username']] as $secret) {
            $this->assertFalse(str_contains((string) $a['detail'] . $a['target'], $secret), 'the audit row holds a secret or the body');
        }
        $this->assertSame([], $this->w->canaryRows($token, false), 'the token reached an API audit or idempotency row');
        $this->assertSame([], $this->w->canaryRows(self::PASSWORD), 'the password reached an audit or idempotency row');
    }

    public function testARequestWithAKeyIsAuditedOnceByTheKernel(): void
    {
        $token = $this->liveToken();
        $r = $this->register($token, $this->body(), ['key' => ['key_type' => 'publishable', 'scopes' => ['players:read']]]);
        $this->assertSame(201, $r->status, (string) $r->body);
        $rows = $this->writeRows($this->lastRequest->requestId);
        $this->assertCount(1, $rows, 'never audited twice');
        $this->assertNotSame('0', (string) $rows[0]['api_key_id']);
    }

    public function testTheLinkRegistersOnePlayerOnly(): void
    {
        $token = $this->liveToken();
        $this->assertSame(201, $this->register($token, $this->body())->status);
        $this->assertProblem($this->register($token, $this->body()), 404, 'not_found');
        $this->assertCount(1, $this->w->registeredIds());
    }

    public function testAReplayWithTheSameKeyReturnsTheFirstAnswerAndMakesOnePlayer(): void
    {
        $token = $this->liveToken();
        $key = $this->idemKey();
        $body = $this->body();
        $first = $this->register($token, $body, ['idem' => $key]);
        $this->assertSame(201, $first->status, (string) $first->body);
        $again = $this->register($token, $body, ['idem' => $key]);
        $this->assertSame(201, $again->status, (string) $again->body);
        $this->assertSame('true', $this->header($again, 'Idempotent-Replayed'));
        $this->assertSame($this->json($first)['data'], $this->json($again)['data']);
        $this->assertCount(1, $this->w->registeredIds());
        $this->assertSame([], $this->w->canaryRows(self::PASSWORD), 'the stored record holds no password');
        // Without the header the route refuses before anything happens.
        $r = $this->call('POST', "/v2/self-registration-links/$token/registrations", ['body' => $this->body()]);
        $this->assertProblem($r, 400, 'idempotency_key_required');
    }

    public function testNothingButTheNewcomersOwnFieldsCanBeSent(): void
    {
        $token = $this->liveToken();
        foreach (['park_id' => $this->w->farPark, 'kingdom_id' => $this->w->farKingdom, 'restricted' => 0, 'active' => 1, 'is_legend' => 1,
            'role' => 'admin', 'client' => 'my-app', 'player_id' => $this->w->creator, 'waivered' => true] as $field => $value) {
            $r = $this->register($token, $this->body([$field => $value]));
            $this->assertProblem($r, 422, 'validation_failed');
            $this->assertContains("body.$field", array_column($this->json($r)['errors'] ?? [], 'field'), $field);
        }
        $this->assertSame([], $this->w->registeredIds());
        $this->assertNull($this->w->linkRow($token)['used_by']);
    }

    public function testASignedInCallerIsRefused(): void
    {
        $token = $this->liveToken();
        $r = $this->register($token, $this->body(), ['key' => ['key_type' => 'secret', 'scopes' => ['players:read']], 'actor' => $this->w->stranger]);
        $this->assertProblem($r, 409, 'conflict');
        $this->assertSame([], $this->w->registeredIds());
        $this->assertNull($this->w->linkRow($token)['used_by']);
    }

    public function testInputRulesAreCheckedBeforeTheLinkIsSpent(): void
    {
        $token = $this->liveToken();
        $cases = [
            'password' => $this->body(['password' => '   123456789   ']),
            'persona' => $this->body(['persona' => 'Sir Fucker']),
            'email' => $this->body(['email' => 'not-an-address']),
            'username' => $this->body(['username' => "\u{200B}\u{200B}\u{200B}\u{200B}"]),
        ];
        foreach ($cases as $field => $body) {
            $r = $this->register($token, $body);
            $this->assertProblem($r, 422, 'validation_failed');
            $this->assertContains("body.$field", array_column($this->json($r)['errors'] ?? [], 'field'), (string) $r->body);
        }
        $this->assertProblem($this->register($token, $this->body(['persona' => str_repeat('p', 101)])), 422, 'validation_failed');
        $this->assertSame([], $this->w->registeredIds());
        $this->assertNull($this->w->linkRow($token)['used_by']);
    }

    public function testAnEmailThatHasAnAccountIs409AndKeepsTheLinkAlive(): void
    {
        $token = $this->liveToken();
        $this->assertProblem($this->register($token, $this->body(['email' => (string) $this->w->column($this->w->creator, 'email')])), 409, 'conflict');
        $this->assertNull($this->w->linkRow($token)['used_by']);
        $this->assertSame(201, $this->register($token, $this->body())->status);
    }

    public function testATakenUsernameGetsASuffix(): void
    {
        $token = $this->liveToken();
        $taken = (string) $this->w->column($this->w->creator, 'username');
        $r = $this->register($token, $this->body(['username' => $taken]));
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertMatchesRegularExpression('/^' . preg_quote($taken, '/') . '-[0-9a-f]{5}$/', $this->json($r)['data']['username']);
    }

    public function testFiveAttemptsAnHourPerAddressThenRefusedWithTheLinkUnspent(): void
    {
        $token = $this->liveToken();
        $ip = '203.0.113.200';
        $this->store->set('rl:register:' . $ip . ':h' . gmdate('YmdH'), \Ork\Api\RateLimit\Limits::REGISTER_IP_PER_HOUR, 3600);
        $r = $this->register($token, $this->body(), ['ip' => $ip]);
        $this->assertProblem($r, 429, 'rate_limited');
        $this->assertNotSame('', $this->header($r, 'Retry-After'));
        $this->assertSame('429', (string) $this->writeRows($this->lastRequest->requestId)[0]['status'], 'a refused attempt is audited');
        $this->assertNull($this->w->linkRow($token)['used_by']);
        // Every attempt counts, the invalid ones too.
        $ip2 = '203.0.113.201';
        $this->register($token, $this->body(['password' => '   123456789   ']), ['ip' => $ip2]);
        $this->assertSame(1, (int) $this->store->get('rl:register:' . $ip2 . ':h' . gmdate('YmdH')));
    }

    public function testRegistrationFailsClosedWhenTheLimiterStoreIsDown(): void
    {
        $token = $this->liveToken();
        $this->kernelOverrides['store'] = new W23DownForBucketsStore($this->store, ['rl:register']);
        $this->assertProblem($this->register($token, $this->body()), 503, 'unavailable');
        $this->assertSame([], $this->w->registeredIds());
    }
}

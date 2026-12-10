<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Kernel\Middleware;

use Ork\Api\Auth\Principal;
use Ork\Api\Kernel\Middleware\Idempotency;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Response;
use Ork\Api\Kernel\SensitiveName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Records everything the middleware hands the store, so a test can search it for plaintext. */
final class RecordingIdemStore
{
    /** @var array<string,array> */
    public array $rows = [];
    /** @var string[] every argument the store received, flattened */
    public array $seen = [];
    private int $next = 1;

    public function begin_request(int $key_id, int $actor_id, string $operation, string $idem_key, string $request_hash): array
    {
        $this->seen[] = $request_hash;
        $k = "$key_id|$actor_id|$operation|$idem_key";
        if (!isset($this->rows[$k])) {
            $this->rows[$k] = ['id' => $this->next++, 'hash' => $request_hash, 'state' => 'in_progress', 'status' => 0, 'body' => '', 'headers' => []];
            return ['state' => 'new', 'id' => $this->rows[$k]['id'], 'status' => 0, 'body' => '', 'headers' => []];
        }
        $r = $this->rows[$k];
        $state = $r['hash'] !== $request_hash ? 'mismatch' : ($r['state'] === 'done' ? 'replay' : 'in_progress');
        return ['state' => $state, 'id' => $r['id'], 'status' => $r['status'], 'body' => $r['body'], 'headers' => $r['headers']];
    }

    public function complete_request(int $id, int $status, string $body, array $headers): void
    {
        $this->seen[] = $body;
        $this->seen[] = json_encode($headers);
        foreach ($this->rows as $k => $r) {
            if ($r['id'] === $id) {
                $this->rows[$k] = array_merge($r, ['state' => 'done', 'status' => $status, 'body' => $body, 'headers' => $headers]);
            }
        }
    }

    public function abandon_request(int $id): void
    {
        foreach ($this->rows as $k => $r) {
            if ($r['id'] === $id) {
                unset($this->rows[$k]);
            }
        }
    }
}

/**
 * CL-IDEM: the stored request hash is an HMAC under ORK_API_IDEMPOTENCY_SECRET, credential-named body fields are
 * replaced by a keyed digest before hashing, a response that carries a credential is stored without its body, and
 * outside DEV/TEST a missing, short or dev-default secret stops idempotent writes with 503.
 */
final class IdempotencyKeyedHashTest extends TestCase
{
    private const PASSWORD = 'hunter2-Correct-Horse';
    private ?string $env;
    private string|false $prevLog = false;
    private string $log = '';

    protected function setUp(): void
    {
        $this->log = (string) tempnam(sys_get_temp_dir(), 'clidem');
        $this->prevLog = ini_set('error_log', $this->log);
        $e = getenv('ENVIRONMENT');
        $this->env = $e === false ? null : $e;
        putenv('ENVIRONMENT=TEST');
        $this->secret(null);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->prevLog === false ? '' : $this->prevLog);
        if (is_file($this->log)) {
            unlink($this->log);
        }
        $this->env === null ? putenv('ENVIRONMENT') : putenv('ENVIRONMENT=' . $this->env);
        $this->secret(null);
    }

    /** Test seam, as CursorTest: null falls back to the ORK_API_IDEMPOTENCY_SECRET constant; also clears the log-once flag. */
    private function secret(?string $v): void
    {
        $p = new \ReflectionProperty(Idempotency::class, 'secretOverride');
        $p->setValue(null, $v);
        $l = new \ReflectionProperty(Idempotency::class, 'secretLogged');
        $l->setValue(null, false);
    }

    private static function req(array $body, string $idemKey = 'idem-key-0001', string $path = '/v2/players'): Request
    {
        $r = new Request('POST', $path, [], ['content-type' => 'application/json', 'idempotency-key' => $idemKey], json_encode($body), [], '127.0.0.1', '01HZZZZZZZZZZZZZZZZZZZZZZZ');
        $r->route = ['id' => 'createPlayer', 'idempotency' => 'required'];
        $r->input = ['query' => [], 'body' => $body];
        $r->principal = new Principal(['api_key_id' => 5], 9, 'session', null, []);
        return $r;
    }

    private static function player(string $password = self::PASSWORD): array
    {
        return ['persona' => 'Sir Test', 'username' => 'stest', 'password' => $password, 'park_id' => 12];
    }

    private static function unkeyed(Request $r): string
    {
        return hash('sha256', $r->method . "\n" . $r->path . "\n" . json_encode(self::sortKeys($r->input['body']), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION));
    }

    private static function sortKeys(array $a): array
    {
        ksort($a, SORT_STRING);
        return $a;
    }

    public function testHashIsKeyedBySecret(): void
    {
        $r = self::req(self::player());
        $mw = new Idempotency();
        $dev = $mw->requestHash($r);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $dev, 'still fits request_hash CHAR(64)');
        $this->assertSame($dev, $mw->requestHash(self::req(self::player())), 'deterministic under one secret');

        $this->secret(str_repeat('A', 40));
        $a = $mw->requestHash($r);
        $this->secret(str_repeat('B', 40));
        $b = $mw->requestHash($r);
        $this->assertNotSame($a, $b, 'the same body under a different secret hashes differently');
        $this->assertNotSame($dev, $a);
    }

    public function testGuessedPasswordShaNoLongerMatches(): void
    {
        $r = self::req(self::player());
        $stored = (new Idempotency())->requestHash($r);
        // The pre-CL-IDEM oracle: sha256(method, path, canonical body) with the guessed password filled in.
        $this->assertNotSame(self::unkeyed($r), $stored);
        // Even a holder of the secret cannot test a guess against the HMAC of the plaintext body: the password was
        // replaced by a keyed digest before hashing.
        $plainHmac = hash_hmac('sha256', "POST\n/v2/players\n" . json_encode(self::sortKeys(self::player()), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ORK_API_IDEMPOTENCY_SECRET);
        $this->assertNotSame($plainHmac, $stored);
    }

    public function testHashInputCarriesNoPlaintextOrUnkeyedHashOfASecret(): void
    {
        $body = self::player() + ['profile' => ['api_token' => 'tok-PLAINTEXT-123', 'nested' => [['new_password' => 'nested-PLAINTEXT']]], 'client_secret' => 'cs-PLAINTEXT'];
        $input = (new Idempotency())->hashInput(self::req($body));
        foreach ([self::PASSWORD, 'tok-PLAINTEXT-123', 'nested-PLAINTEXT', 'cs-PLAINTEXT'] as $secret) {
            $this->assertStringNotContainsString($secret, $input);
            foreach (['sha256', 'sha1', 'md5'] as $algo) {
                $this->assertStringNotContainsString(hash($algo, $secret), $input, "no unkeyed $algo of a secret");
            }
        }
        $this->assertStringContainsString('Sir Test', $input, 'ordinary fields are hashed as before');
    }

    /**
     * CL-P3D: a route's `redact` list (x-ork-redact) digests one-time secrets no name rule knows. The IdP claim routes, read
     * from the compiled table, declare `send_nonce` and `code`; neither value reaches the signed text, and two values still differ.
     */
    public function testARoutesRedactListKeepsItsSecretsOutOfTheHash(): void
    {
        $routes = require dirname(__DIR__, 5) . '/orkservice/Api/generated/routes.v2.php';
        $byId = array_column($routes['ops'], null, 'id');
        $cases = [
            'createIdpClaim' => ['send_nonce' => 'NONCE-PLAINTEXT-42'],
            'verifyIdpClaim' => ['idp_user_id' => 'idp-user-1', 'player_id' => 12, 'code' => 'CODEPLAINTEXT987'],
        ];
        foreach ($cases as $op => $body) {
            $this->assertArrayHasKey('redact', $byId[$op], "$op declares x-ork-redact");
            $r = self::req($body, 'idem-key-0003', '/v2/idp/claims');
            $r->route = $byId[$op];
            $mw = new Idempotency();
            $input = $mw->hashInput($r);
            foreach ($byId[$op]['redact'] as $name) {
                $this->assertStringNotContainsString((string) $body[$name], $input, "$op $name");
                $this->assertStringNotContainsString(hash('sha256', (string) $body[$name]), $input);
            }
            if ($op === 'verifyIdpClaim') {
                $this->assertStringContainsString('idp-user-1', $input, 'fields off the list are hashed as before');
            }
            $other = self::req(array_map(static fn ($v) => is_string($v) ? $v . 'X' : $v, $body), 'idem-key-0003', '/v2/idp/claims');
            $other->route = $byId[$op];
            $this->assertNotSame($mw->requestHash($r), $mw->requestHash($other), 'a different secret is still a different request');
        }
        // A route without the list hashes the same field name in the plain, as before (no name rule matches `code`).
        $plain = self::req(['code' => 'CODEPLAINTEXT987']);
        $this->assertStringContainsString('CODEPLAINTEXT987', (new Idempotency())->hashInput($plain));
    }

    public function testMultipartSensitiveFieldsAreRedactedToo(): void
    {
        $r = new Request('POST', '/v2/up', [], ['content-type' => 'multipart/form-data; boundary=x', 'idempotency-key' => 'idem-key-0002'], '', [], '127.0.0.1', '01HZZZZZZZZZZZZZZZZZZZZZZZ', ['password' => self::PASSWORD, 'name' => 'n']);
        $mw = new Idempotency();
        $input = $mw->hashInput($r);
        $this->assertStringNotContainsString(self::PASSWORD, $input);
        $this->assertStringNotContainsString(hash('sha256', self::PASSWORD), $input);
        $other = new Request('POST', '/v2/up', [], ['content-type' => 'multipart/form-data; boundary=x'], '', [], '127.0.0.1', '01HZZZZZZZZZZZZZZZZZZZZZZZ', ['password' => 'different', 'name' => 'n']);
        $this->assertNotSame($mw->requestHash($r), $mw->requestHash($other), 'redaction still tells two values apart');
    }

    public function testReplaySameBodySameResponse(): void
    {
        $store = new RecordingIdemStore();
        $mw = new Idempotency($store);
        $calls = 0;
        $handler = function () use (&$calls) {
            $calls++;
            return Response::json(['player_id' => 77, 'persona' => 'Sir Test'], 201, ['Location' => '/v2/players/77']);
        };
        $first = $mw->handle(self::req(self::player()), $handler);
        $again = $mw->handle(self::req(self::player()), $handler);
        $this->assertSame(1, $calls);
        $this->assertSame(201, $again->status);
        $this->assertSame($first->body, $again->body);
        $this->assertSame('/v2/players/77', $again->headers['Location']);
        $this->assertSame('true', $again->headers['Idempotent-Replayed']);
    }

    public function testKeyReuseWithDifferentBodyIs422EvenWhenOnlyThePasswordDiffers(): void
    {
        $mw = new Idempotency(new RecordingIdemStore());
        $ok = fn () => Response::json(['player_id' => 77], 201);
        $mw->handle(self::req(self::player()), $ok);
        try {
            $mw->handle(self::req(self::player('another-password')), $ok);
            $this->fail('expected 422');
        } catch (Problem $p) {
            $this->assertSame(422, $p->status);
            $this->assertSame('idempotency_key_reuse', $p->errorCode);
        }
        try {
            $mw->handle(self::req(['persona' => 'Other'] + self::player()), $ok);
            $this->fail('expected 422');
        } catch (Problem $p) {
            $this->assertSame(422, $p->status);
        }
    }

    public function testSensitiveFieldNeverReachesTheStore(): void
    {
        $store = new RecordingIdemStore();
        $mw = new Idempotency($store);
        // A handler that (wrongly) echoes credentials in its response.
        $leaky = fn () => Response::json(['player_id' => 77, 'password' => self::PASSWORD, 'profile' => ['api_token' => 'tok-PLAINTEXT-123']], 201, ['Location' => '/v2/players/77']);
        $live = $mw->handle(self::req(self::player()), $leaky);
        $this->assertStringContainsString(self::PASSWORD, (string) $live->body, 'the live response is the handler\'s own');

        $everything = implode("\n", $store->seen) . serialize($store->rows);
        foreach ([self::PASSWORD, 'tok-PLAINTEXT-123'] as $secret) {
            $this->assertStringNotContainsString($secret, $everything);
            $this->assertStringNotContainsString(hash('sha256', $secret), $everything);
        }
        // The record is still kept (status and Location), so a retry replays instead of creating a second player.
        $row = array_values($store->rows)[0];
        $this->assertSame('done', $row['state']);
        $this->assertSame(201, $row['status']);
        $this->assertSame('', $row['body']);
        $replay = $mw->handle(self::req(self::player()), fn () => $this->fail('replay must not run the handler'));
        $this->assertSame(201, $replay->status);
        $this->assertSame('/v2/players/77', $replay->headers['Location']);
    }

    public function testStoredProblemBodyIsGuardedToo(): void
    {
        $store = new RecordingIdemStore();
        $mw = new Idempotency($store);
        try {
            $mw->handle(self::req(self::player()), function () {
                throw new Problem(422, 'validation_failed', 'Invalid', 'bad', [['field' => 'password', 'password' => self::PASSWORD]]);
            });
        } catch (Problem $p) {
        }
        $this->assertStringNotContainsString(self::PASSWORD, implode("\n", $store->seen));
    }

    public function testNonCredentialResponseFieldsAreStoredUnchanged(): void
    {
        $store = new RecordingIdemStore();
        $mw = new Idempotency($store);
        $body = ['player_id' => 1, 'ping_url' => 'https://x', 'has_heraldry' => true, 'session_count' => 2, 'password_set' => true, 'token' => null];
        $mw->handle(self::req(self::player()), fn () => Response::json($body, 201));
        $this->assertSame(json_decode((string) array_values($store->rows)[0]['body'], true), $body, 'flags, ids and nulls are not secrets');
    }

    /** @return array<string,array{0:?string}> */
    public static function badSecrets(): array
    {
        return [
            'empty' => [''],
            'short' => [str_repeat('s', 31)],
            'dev default' => [ORK_API_DEV_IDEMPOTENCY_SECRET],
        ];
    }

    #[DataProvider('badSecrets')]
    public function testFailsClosedOutsideDevTest(string $secret): void
    {
        putenv('ENVIRONMENT');
        $this->secret($secret);
        $store = new RecordingIdemStore();
        $mw = new Idempotency($store);
        $ran = false;
        try {
            $mw->handle(self::req(self::player()), function () use (&$ran) {
                $ran = true;
                return new Response(201);
            });
            $this->fail('expected 503');
        } catch (Problem $p) {
            $this->assertSame(503, $p->status);
            $this->assertSame('unavailable', $p->errorCode);
        }
        $this->assertFalse($ran, 'the write does not run');
        $this->assertSame([], $store->rows);
        $this->assertSame([], $store->seen);
    }

    public function testFailClosedLogsOnce(): void
    {
        putenv('ENVIRONMENT=PROD');
        $this->secret('');
        $mw = new Idempotency(new RecordingIdemStore());
        for ($i = 0; $i < 3; $i++) {
            try {
                $mw->handle(self::req(self::player()), fn () => new Response(201));
            } catch (Problem $p) {
            }
        }
        $text = (string) file_get_contents($this->log);
        $this->assertSame(1, substr_count($text, 'ORK_API_IDEMPOTENCY_SECRET'));
    }

    public function testStrongSecretWorksOutsideDevTestAndDevDefaultWorksInTest(): void
    {
        putenv('ENVIRONMENT=PROD');
        $this->secret(str_repeat('z', 32));
        $mw = new Idempotency(new RecordingIdemStore());
        $this->assertSame(201, $mw->handle(self::req(self::player()), fn () => new Response(201))->status);

        putenv('ENVIRONMENT=TEST');
        $this->secret(ORK_API_DEV_IDEMPOTENCY_SECRET);
        $mw = new Idempotency(new RecordingIdemStore());
        $this->assertSame(201, $mw->handle(self::req(self::player()), fn () => new Response(201))->status);
    }

    public function testRequestsWithoutAKeyDoNotNeedTheSecret(): void
    {
        putenv('ENVIRONMENT');
        $this->secret('');
        $r = new Request('POST', '/v2/players', [], ['content-type' => 'application/json'], '{}', [], '127.0.0.1', '01HZZZZZZZZZZZZZZZZZZZZZZZ');
        $r->route = ['id' => 'createPlayer', 'idempotency' => 'optional'];
        $r->input = ['query' => [], 'body' => self::player()];
        $this->assertSame(201, (new Idempotency(new RecordingIdemStore()))->handle($r, fn () => new Response(201))->status);
    }

    public function testSharedSensitiveRule(): void
    {
        foreach (['password', 'new_password', 'Password-Confirm', 'api_token', 'client_secret', 'x-ork-key', 'idempotency_key', 'session_id'] as $n) {
            $this->assertTrue(SensitiveName::matches($n), $n);
        }
        foreach (['persona', 'park_id', 'given_name'] as $n) {
            $this->assertFalse(SensitiveName::matches($n), $n);
        }
        foreach (['password', 'api_token', 'link_token', 'client_secret', 'csrf'] as $n) {
            $this->assertTrue(SensitiveName::isCredential($n), $n);
        }
        foreach (['ping_url', 'has_heraldry', 'session_id', 'authorization_id', 'footprint'] as $n) {
            $this->assertFalse(SensitiveName::isCredential($n), $n);
        }
    }
}

<?php

declare(strict_types=1);

use Ork\Api\Kernel\Response;
use Ork\Api\RateLimit\Limiter;

/**
 * F-24.2: login, rotate and logout through the real kernel. Run in a clean worktree: the main checkout may carry
 * the local password bypass in class.Authorization.php, which would make every login succeed.
 */
final class SessionsTest extends ApiTestCase
{
    private ?ApiFactsFixture $fx = null;
    /** @var list<int> */
    private array $players = [];
    /** @var list<string> */
    private array $credentialKeys = [];

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            foreach ($this->players as $id) {
                $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'session WHERE mundane_id = ?')->execute([$id]);
            }
            foreach ($this->credentialKeys as $k) {
                $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'credential WHERE `key` = ?')->execute([$k]);
            }
        }
        $this->fx?->cleanup();
        $this->fx = null;
        parent::tearDown();
    }

    /** @return array{0:int,1:string} player id, username */
    private function player(string $password, bool $legacy = false, array $overrides = []): array
    {
        $this->fx ??= new ApiFactsFixture($this->pdo);
        $id = $this->fx->player($overrides);
        $this->players[] = $id;
        $user = (string) $this->pdo->query('SELECT username FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ' . $id)->fetchColumn();
        $salt = bin2hex(random_bytes(8));
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'mundane SET password_salt = ? WHERE mundane_id = ?')->execute([$salt, $id]);
        $plain = $legacy ? $password : strtoupper($user) . $password;
        Authorization::SaltPassword($salt, $plain, date('Y-m-d H:i:s', time() + 86400));
        $this->credentialKeys[] = Authorization::CryptStrip512(trim($salt) . trim($plain), $salt);
        return [$id, $user];
    }

    private function login(array $body, array $opts = []): Response
    {
        return $this->call('POST', '/v2/sessions', $opts + ['key' => ['scopes' => ['account']], 'body' => $body]);
    }

    private function sessionCount(int $id): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'session WHERE mundane_id = ' . $id)->fetchColumn();
    }

    /** @return array<string,mixed> the problem body without the per-request id */
    private function stable(Response $r): array
    {
        $b = $this->json($r);
        unset($b['request_id']);
        return $b;
    }

    public function testLoginSucceedsAndReturnsTheTokenOnceWithNoStore(): void
    {
        [$id, $user] = $this->player('Correct horse 1');
        $r = $this->login(['username' => $user, 'password' => 'Correct horse 1', 'client' => 'ork-cli 1.2']);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertSame('/api/v2/me/sessions/current', $this->header($r, 'Location'));
        $this->assertSame('no-store', $this->header($r, 'Cache-Control'));
        $this->assertMatchesSchema($r, 'Session');
        $data = $this->json($r)['data'];
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $data['token']);
        $this->assertSame($id, $data['player_id']);
        $this->assertNotNull($data['absolute_expires_at']);

        $row = $this->pdo->query('SELECT token, user_agent FROM ' . DB_PREFIX . 'session WHERE mundane_id = ' . $id)->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(SessionTokenDigest::digest_token($data['token']), $row['token'], 'stored by digest only');
        $this->assertMatchesRegularExpression('/^ork-cli 1\.2 via [A-Za-z0-9]{12}$/', $row['user_agent']);
        // the token works on the very next call
        $this->assertSame(200, $this->call('POST', '/v2/me/sessions/current/rotate', [
            'key' => ['scopes' => ['account']], 'headers' => ['Authorization' => 'Bearer ' . $data['token']],
        ])->status);
    }

    public function testLegacyPasswordFormLogsIn(): void
    {
        [, $user] = $this->player('Legacy pass 2', true);
        $this->assertSame(201, $this->login(['username' => '  ' . $user . ' ', 'password' => ' Legacy pass 2'])->status);
    }

    public function testEveryFailureIsTheSameGeneric401(): void
    {
        [, $user] = $this->player('Right pass 3');
        [$susp, $suspUser] = $this->player('Right pass 3', false, ['suspended' => 1]);
        [, $boxUser] = $this->player('Right pass 3', false, ['penalty_box' => 1]);
        $started = microtime(true);
        $unknown = $this->login(['username' => 'no-such-user-' . bin2hex(random_bytes(4)), 'password' => 'Right pass 3']);
        $this->assertGreaterThanOrEqual(0.29, microtime(true) - $started, 'padded to the 300 ms floor');
        $wrong = $this->login(['username' => $user, 'password' => 'Wrong pass']);
        $restricted = $this->login(['username' => $suspUser, 'password' => 'Right pass 3']);
        $boxed = $this->login(['username' => $boxUser, 'password' => 'Right pass 3']);
        foreach ([$unknown, $wrong, $restricted, $boxed] as $r) {
            $this->assertProblem($r, 401, 'invalid_credentials');
        }
        $this->assertSame($this->stable($unknown), $this->stable($wrong));
        $this->assertSame($this->stable($unknown), $this->stable($restricted));
        $this->assertSame($this->stable($unknown), $this->stable($boxed));
        $this->assertSame(0, $this->sessionCount($susp), 'a restricted account never gets a session');
        $this->assertStringNotContainsString('Right pass 3', (string) $restricted->body);
    }

    public function testLockoutAfterFiveFailuresWithUsernameVariants(): void
    {
        [$id, $user] = $this->player('Right pass 4');
        for ($i = 0; $i < 5; $i++) {
            $this->assertProblem($this->login(['username' => $user, 'password' => 'nope ' . $i]), 401, 'invalid_credentials');
        }
        $before = $this->sessionCount($id);
        $locked = $this->login(['username' => $user, 'password' => 'Right pass 4']);
        $this->assertProblem($locked, 429, 'rate_limited');
        $this->assertNotSame('', $this->header($locked, 'Retry-After'));
        // case and whitespace variants resolve to the same player, so the same bucket
        $this->assertProblem($this->login(['username' => '  ' . strtolower($user) . '  ', 'password' => 'Right pass 4']), 429, 'rate_limited');
        $this->assertProblem($this->login(['username' => strtoupper($user), 'password' => 'Right pass 4']), 429, 'rate_limited');
        $this->assertSame($before, $this->sessionCount($id), 'a refused attempt never reaches the credential check');
    }

    public function testUnknownUsernameVariantsShareOneBucket(): void
    {
        $name = 'ghost-' . bin2hex(random_bytes(4));
        for ($i = 0; $i < 5; $i++) {
            $this->assertProblem($this->login(['username' => ($i % 2 ? strtoupper($name) : $name) . ($i > 2 ? ' ' : ''), 'password' => 'x' . $i]), 401, 'invalid_credentials');
        }
        $this->assertProblem($this->login(['username' => ucfirst($name), 'password' => 'x']), 429, 'rate_limited');
    }

    public function testReservedClientLabelIs422(): void
    {
        [, $user] = $this->player('Right pass 5');
        $r = $this->login(['username' => $user, 'password' => 'Right pass 5', 'client' => 'ApiKey/abcd']);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertSame('body.client', $this->json($r)['errors'][0]['field']);
    }

    public function testLoginNeedsKeyAndAccountScopeAndAStrictBody(): void
    {
        $body = ['username' => 'someone', 'password' => 'x'];
        $this->assertProblem($this->call('POST', '/v2/sessions', ['body' => $body]), 401, 'key_required');
        $this->assertProblem($this->call('POST', '/v2/sessions', ['key' => ['scopes' => ['players:read']], 'body' => $body]), 403, 'insufficient_scope');
        $this->assertProblem($this->login($body + ['extra' => 1]), 422, 'validation_failed');
        $this->assertProblem($this->login(['username' => 'someone']), 422, 'validation_failed');
    }

    public function testRotateReplacesTheTokenAndKeepsTheSessionAge(): void
    {
        [$id, $user] = $this->player('Right pass 6');
        $old = $this->json($this->login(['username' => $user, 'password' => 'Right pass 6']))['data'];
        $key = ['scopes' => ['account']];
        $r = $this->call('POST', '/v2/me/sessions/current/rotate', ['key' => $key, 'headers' => ['Authorization' => 'Bearer ' . $old['token']]]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertStringContainsString('no-store', $this->header($r, 'Cache-Control'));
        $new = $this->json($r)['data'];
        $this->assertNotSame($old['token'], $new['token']);
        $this->assertSame($old['absolute_expires_at'], $new['absolute_expires_at']);
        $this->assertSame($id, $new['player_id']);
        $this->assertProblem($this->call('POST', '/v2/me/sessions/current/rotate', ['key' => $key, 'headers' => ['Authorization' => 'Bearer ' . $old['token']]]), 401, 'invalid_token');
        $this->assertSame(1, $this->sessionCount($id));
    }

    public function testRotateAndLogoutNeedActorAndScope(): void
    {
        $this->assertProblem($this->call('POST', '/v2/me/sessions/current/rotate', ['key' => ['scopes' => ['account']]]), 401, 'actor_required');
        $this->assertProblem($this->call('DELETE', '/v2/me/sessions/current', ['key' => ['scopes' => ['account']]]), 401, 'actor_required');
        $this->fx ??= new ApiFactsFixture($this->pdo);
        $p = $this->fx->player();
        $this->assertProblem($this->call('POST', '/v2/me/sessions/current/rotate', ['key' => ['scopes' => ['players:read']], 'actor' => $p]), 403, 'insufficient_scope');
        $this->assertProblem($this->call('DELETE', '/v2/me/sessions/current', ['key' => ['scopes' => ['players:read']], 'actor' => $p]), 403, 'insufficient_scope');
    }

    public function testLogoutEndsOnlyTheCurrentSession(): void
    {
        [$id, $user] = $this->player('Right pass 7');
        $a = $this->json($this->login(['username' => $user, 'password' => 'Right pass 7', 'client' => 'device a']))['data']['token'];
        $b = $this->json($this->login(['username' => $user, 'password' => 'Right pass 7', 'client' => 'device b']))['data']['token'];
        $key = ['scopes' => ['account']];
        $r = $this->call('DELETE', '/v2/me/sessions/current', ['key' => $key, 'headers' => ['Authorization' => 'Bearer ' . $a]]);
        $this->assertSame(204, $r->status);
        $this->assertProblem($this->call('DELETE', '/v2/me/sessions/current', ['key' => $key, 'headers' => ['Authorization' => 'Bearer ' . $a]]), 401, 'invalid_token');
        $this->assertSame(204, $this->call('DELETE', '/v2/me/sessions/current', ['key' => $key, 'headers' => ['Authorization' => 'Bearer ' . $b]])->status);
        $this->assertSame(0, $this->sessionCount($id));
    }

    /** Sends five failed logins as $name, then returns the status of one more with a correct-or-not password as $probe. */
    private function lockThenProbe(string $name, string $probe): int
    {
        $ip = '198.51.100.' . random_int(1, 250); // each scenario its own address: the per-IP bucket must not bind
        for ($i = 0; $i < 5; $i++) {
            $this->login(['username' => $name, 'password' => 'nope ' . $i], ['ip' => $ip]);
        }
        return $this->login(['username' => $probe, 'password' => 'nope probe'], ['ip' => $ip])->status;
    }

    public function testLockoutKeyDoesNotRevealWhetherAnAccountExists(): void
    {
        $tag = bin2hex(random_bytes(3));
        [$id] = $this->player('Right pass 8');
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'mundane SET username = ? WHERE mundane_id = ?')->execute(["O'Brien$tag", $id]);
        // the old fold keyed "o~brien" and "O'Brien" together for an unknown name but not for a real one
        $existing = $this->lockThenProbe("o~brien$tag", "O'Brien$tag");
        $ghost = $this->lockThenProbe("g~host$tag", "G'host$tag");
        $this->assertSame($existing, $ghost, 'the same answer whether or not the account exists');
        $this->assertSame(401, $existing, 'the database treats the quote and the tilde as different names');
    }

    public function testNamesTheDatabaseTreatsAsOneShareABucket(): void
    {
        $tag = bin2hex(random_bytes(3));
        [$id] = $this->player('Right pass 9');
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'mundane SET username = ? WHERE mundane_id = ?')->execute(["Zo\u{e9}$tag", $id]);
        $this->assertSame(429, $this->lockThenProbe("ZOE$tag", "zo\u{e9}$tag "), 'case and accents fold in the collation');
        // and the same for a name that does not exist
        $this->assertSame(429, $this->lockThenProbe("Nob\u{e9}$tag", "NOBE$tag"));
    }

    public function testBlankUsernameIs422AndNeverReachesTheDomain(): void
    {
        $r = $this->login(['username' => "   \t", 'password' => 'x']);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertSame('body.username', $this->json($r)['errors'][0]['field']);
    }

    public function testAddressRefusalIsIndependentOfTheUsername(): void
    {
        // Frozen clock: the per-minute bucket is a fixed window, so a real minute rollover mid-test split the counts (F-30 N-5).
        $t = 1_900_000_020;
        $this->kernelOverrides['limiter'] = new Limiter($this->store, null, fn () => $t);
        $ip = '203.0.113.' . random_int(1, 250);
        for ($i = 0; $i < 10; $i++) {
            $this->login(['username' => 'spray' . $i . bin2hex(random_bytes(2)), 'password' => 'x'], ['ip' => $ip]);
        }
        // an eleventh attempt from the address is refused whatever the name; another address is untouched
        $this->assertProblem($this->login(['username' => 'spray-final', 'password' => 'x'], ['ip' => $ip]), 429, 'rate_limited');
        $this->assertProblem($this->login(['username' => 'spray-final', 'password' => 'x'], ['ip' => '198.51.100.9']), 401, 'invalid_credentials');
    }

    public function testAnActingKeyCannotRotateOrLogOut(): void
    {
        [$owner] = $this->player('Right pass 10');
        $acting = ['key_type' => 'secret', 'acts_as_owner' => 1, 'owner_mundane_id' => $owner, 'scopes' => ['account']];
        $this->assertProblem($this->call('POST', '/v2/me/sessions/current/rotate', ['key' => $acting]), 403, 'forbidden');
        $this->assertProblem($this->call('DELETE', '/v2/me/sessions/current', ['key' => $acting]), 403, 'forbidden');
    }

    public function testTrailingSpaceVariantsOfOneNameShareABucket(): void
    {
        $tag = bin2hex(random_bytes(3));
        [$id] = $this->player('Right pass 11');
        $name = "Space$tag";
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'mundane SET username = ? WHERE mundane_id = ?')->execute([$name, $id]);
        $ip = '198.51.100.' . random_int(1, 250);
        $variants = [$name, $name . "\u{a0}", $name . "\u{3000}\u{3000}", $name . ' '];
        foreach ([0, 1, 2, 3, 0] as $i => $v) {
            $this->assertSame(401, $this->login(['username' => $variants[$v], 'password' => 'nope ' . $i], ['ip' => $ip])->status);
        }
        // five attempts spent across the variants: every spelling is now locked
        foreach ($variants as $v) {
            $this->assertSame(429, $this->login(['username' => $v, 'password' => 'Right pass 11'], ['ip' => '203.0.113.' . random_int(1, 250)])->status);
        }
    }

    public function testInvisibleOnlyUsernameIs422(): void
    {
        foreach (["\u{200b}", "\u{200b}\u{200b}", "\x01", "\u{a0}", "\u{3000}"] as $name) {
            $this->assertProblem($this->login(['username' => $name, 'password' => 'x']), 422, 'validation_failed');
        }
    }
}

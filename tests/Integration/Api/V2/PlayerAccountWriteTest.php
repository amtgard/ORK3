<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/W01WriteFixture.php';

/**
 * W-01.2: PUT /v2/players/{player_id}/credentials, PUT /v2/me/email and PUT /v2/players/{player_id}/dietary-preferences
 * through the real kernel and the compiled routes (run `php tools/api-spec/build.php` first). The login throttle lives
 * in the test's own ArrayStore, so buckets never leak between tests. No route here sends email.
 */
final class PlayerAccountWriteTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['players:read', 'players:write', 'players:sensitive', 'account']];
    private const OLD = 'Old-canary-pw-41d2';
    private const NEW = 'New-canary-pw-9be0';

    private W01WriteFixture $w;
    private string $username;

    protected function setUp(): void
    {
        parent::setUp();
        $this->w = new W01WriteFixture($this->pdo);
        $this->username = $this->w->setPassword($this->w->target, self::OLD);
    }

    protected function tearDown(): void
    {
        if (isset($this->w)) {
            $this->w->cleanup();
            unset($this->w);
        }
        parent::tearDown();
    }

    private function credentials(int $player, array $body, array $opts): \Ork\Api\Kernel\Response
    {
        return $this->call('PUT', '/v2/players/' . $player . '/credentials', $opts + ['body' => $body]);
    }

    private function verify(int $player, string $password): bool
    {
        return (new ApiDataAccount())->verify_password($player, $password);
    }

    public function testBoundaryCases(): void
    {
        $this->assertBoundary('setPlayerCredentials', ['player_id' => $this->w->target], ['password' => self::NEW, 'current_password' => self::OLD]);
        $this->assertBoundary('setMyEmail', [], ['email' => 'x@example.org', 'current_password' => self::OLD]);
        $this->assertBoundary('setPlayerDietaryPreferences', ['player_id' => $this->w->target], ['is_anonymous' => true]);
        $this->assertTrue($this->verify($this->w->target, self::OLD), 'no boundary case changed the password');
        $this->assertNull($this->w->dietary($this->w->target));
    }

    public function testSelfChangesTheirPasswordWithTheCurrentOneAndOtherSessionsEnd(): void
    {
        $this->sessions->seedSession($this->w->target);
        $this->sessions->seedSession($this->w->target);

        $r = $this->credentials($this->w->target, ['password' => self::NEW], ['key' => self::KEY, 'actor' => $this->w->target]);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertSame(['body.current_password'], array_column($this->json($r)['errors'], 'field'));

        $before = $this->w->sessionCount($this->w->target);
        $r = $this->credentials($this->w->target, ['password' => self::NEW, 'current_password' => 'not-the-password'], ['key' => self::KEY, 'actor' => $this->w->target]);
        $this->assertProblem($r, 403, 'forbidden');
        $this->assertSame(['body.current_password'], array_column($this->json($r)['errors'], 'field'));
        $this->assertTrue($this->verify($this->w->target, self::OLD));
        $this->assertSame($before + 1, $this->w->sessionCount($this->w->target), 'nothing ended on a refusal (the call itself added one)');

        $r = $this->credentials($this->w->target, ['password' => '  ' . self::NEW . '  ', 'current_password' => self::OLD], ['key' => self::KEY, 'actor' => $this->w->target]);
        $this->assertSame(204, $r->status, (string) $r->body);
        $this->assertSame('', (string) $r->body);
        $this->w->trackCredential($this->w->target, self::NEW);
        $this->assertTrue($this->verify($this->w->target, self::NEW), 'surrounding spaces are not stored');
        $this->assertFalse($this->verify($this->w->target, self::OLD));
        $this->assertSame(1, $this->w->sessionCount($this->w->target), 'every other session ended; the current one stays');

        // Leak canaries: neither password is in any audit row.
        $this->assertSame([], $this->w->canaryRows(self::NEW));
        $this->assertSame([], $this->w->canaryRows(self::OLD));
        $this->assertSame(['request.write'], array_column($this->auditRows($this->lastRequest->requestId), 'event'));
    }

    public function testSelfRenameAloneReSaltsWithTheCurrentPassword(): void
    {
        $new = 'w01u' . bin2hex(random_bytes(4));
        $r = $this->credentials($this->w->target, ['username' => $new, 'current_password' => self::OLD], ['key' => self::KEY, 'actor' => $this->w->target]);
        $this->assertSame(204, $r->status, (string) $r->body);
        $this->assertSame($new, $this->w->column($this->w->target, 'username'));
        $this->w->trackCredential($this->w->target, self::OLD);
        $this->assertTrue($this->verify($this->w->target, self::OLD), 'the password still works under the new username (no lockout)');
    }

    public function testWrongCurrentPasswordsShareTheSignInLimit(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $r = $this->credentials($this->w->target, ['password' => self::NEW, 'current_password' => 'wrong-' . $i], ['key' => self::KEY, 'actor' => $this->w->target]);
            $this->assertProblem($r, 403, 'forbidden');
        }
        // the bucket is spent: even the right password is refused, on this route and on PUT /me/email
        $this->assertProblem($this->credentials($this->w->target, ['password' => self::NEW, 'current_password' => self::OLD], ['key' => self::KEY, 'actor' => $this->w->target]), 429, 'rate_limited');
        $r = $this->call('PUT', '/v2/me/email', ['key' => self::KEY, 'actor' => $this->w->target, 'body' => ['email' => 'locked@example.org', 'current_password' => self::OLD]]);
        $this->assertProblem($r, 429, 'rate_limited');
        // and sign-in for that username is locked too: one bucket
        $r = $this->call('POST', '/v2/sessions', ['key' => ['key_type' => 'secret', 'scopes' => ['account']], 'body' => ['username' => $this->username, 'password' => self::OLD]]);
        $this->assertProblem($r, 429, 'rate_limited');
        $this->assertTrue($this->verify($this->w->target, self::OLD));
        $this->assertSame('w01@example.org', $this->w->column($this->w->target, 'email'));
    }

    public function testAnOfficerSetsAnotherPlayersPasswordAndEveryOneOfTheirSessionsEnds(): void
    {
        $this->sessions->seedSession($this->w->target);
        $this->sessions->seedSession($this->w->target);
        $new = 'w01o' . bin2hex(random_bytes(4));
        $r = $this->credentials($this->w->target, ['username' => $new], ['key' => self::KEY, 'actor' => $this->w->officer]);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertSame(['body.password'], array_column($this->json($r)['errors'], 'field'), 'a rename by an officer needs a new password');

        $r = $this->credentials($this->w->target, ['username' => $new, 'password' => self::NEW], ['key' => self::KEY, 'actor' => $this->w->officer]);
        $this->assertSame(204, $r->status, (string) $r->body);
        $this->assertSame($new, $this->w->column($this->w->target, 'username'));
        $this->w->trackCredential($this->w->target, self::NEW);
        $this->assertTrue($this->verify($this->w->target, self::NEW));
        $this->assertSame(0, $this->w->sessionCount($this->w->target), 'all of the player\'s sessions ended');
        $this->assertSame([], $this->w->canaryRows(self::NEW));
        $this->assertSame([$this->w->officer], $this->w->dangerAuditActors($this->w->target, 'Player::UpdatePlayer'), 'the domain audit names the officer');
    }

    public function testATakenUsernameIs409AndChangesNothing(): void
    {
        $taken = (string) $this->w->column($this->w->stranger, 'username');
        $r = $this->credentials($this->w->target, ['username' => $taken, 'password' => self::NEW], ['key' => self::KEY, 'actor' => $this->w->officer]);
        $this->assertProblem($r, 409, 'conflict');
        $this->assertSame(['body.username'], array_column($this->json($r)['errors'], 'field'));
        $this->assertSame($this->username, $this->w->column($this->w->target, 'username'));
        $this->assertTrue($this->verify($this->w->target, self::OLD));
    }

    public function testRefusedCallersChangeNothing(): void
    {
        $body = ['password' => self::NEW];
        foreach ([$this->w->farOfficer, $this->w->stranger] as $actor) {
            $this->assertProblem($this->credentials($this->w->target, $body, ['key' => self::KEY, 'actor' => $actor]), 403, 'forbidden');
        }
        $this->assertProblem($this->credentials($this->w->target, $body, ['key' => self::KEY, 'actor' => $this->w->admin]), 403, 'insufficient_scope');
        // the home-park officer may not touch an ORK admin's login (UpdatePlayer would die()), nor may a masked admin
        $this->assertProblem($this->credentials($this->w->adminTarget, $body, ['key' => self::KEY, 'actor' => $this->w->officer]), 403, 'forbidden');
        $this->assertProblem($this->credentials($this->w->adminTarget, $body, ['key' => self::KEY, 'actor' => $this->w->adminWithPark]), 403, 'forbidden');
        $this->assertTrue($this->verify($this->w->target, self::OLD));
        $this->assertProblem($this->credentials(2147000000, $body, ['key' => self::KEY, 'actor' => $this->w->officer]), 404, 'not_found');
        $r = $this->credentials($this->w->target, ['password' => 'short'], ['key' => self::KEY, 'actor' => $this->w->officer]);
        $this->assertProblem($r, 422, 'validation_failed');
        $r = $this->credentials($this->w->target, [], ['key' => self::KEY, 'actor' => $this->w->officer]);
        $this->assertProblem($r, 422, 'validation_failed');
    }

    public function testSetMyEmailNeedsTheCurrentPassword(): void
    {
        $opts = ['key' => self::KEY, 'actor' => $this->w->target];
        $r = $this->call('PUT', '/v2/me/email', $opts + ['body' => ['email' => 'thief@example.org', 'current_password' => 'stolen-token-guess']]);
        $this->assertProblem($r, 403, 'forbidden');
        $this->assertSame(['body.current_password'], array_column($this->json($r)['errors'], 'field'));
        $this->assertProblem($this->call('PUT', '/v2/me/email', $opts + ['body' => ['email' => 'thief@example.org']]), 422, 'validation_failed');
        $this->assertProblem($this->call('PUT', '/v2/me/email', $opts + ['body' => ['email' => 'not-an-email', 'current_password' => self::OLD]]), 422, 'validation_failed');
        $this->assertSame('w01@example.org', $this->w->column($this->w->target, 'email'));

        $r = $this->call('PUT', '/v2/me/email', $opts + ['body' => ['email' => 'mine@example.org', 'current_password' => self::OLD]]);
        $this->assertSame(204, $r->status, (string) $r->body);
        $this->assertSame('mine@example.org', $this->w->column($this->w->target, 'email'));
        $this->assertSame([], $this->w->canaryRows(self::OLD));
        $audit = $this->auditRows($this->lastRequest->requestId);
        $this->assertSame(['request.write'], array_column($audit, 'event'));
        $this->assertSame((string) $this->w->target, (string) $audit[0]['actor_mundane_id']);
    }

    public function testDietaryPreferencesAreTheCallersOwnAndReplacedWhole(): void
    {
        $path = '/v2/players/' . $this->w->target . '/dietary-preferences';
        $r = $this->call('PUT', $path, ['key' => self::KEY, 'actor' => $this->w->target, 'body' => ['is_anonymous' => false, 'diet_vegan' => true, 'allergen_peanuts' => 'severe']]);
        $this->assertSame(204, $r->status, (string) $r->body);
        $row = $this->w->dietary($this->w->target);
        $this->assertSame([0, 1, 2, 0], [(int) $row['is_anonymous'], (int) $row['diet_vegan'], (int) $row['allergen_peanuts'], (int) $row['allergen_milk']]);
        $read = $this->json($this->call('GET', $path, ['key' => self::KEY, 'actor' => $this->w->target]))['data'];
        $this->assertSame([false, true, 'severe'], [$read['is_anonymous'], $read['diet_vegan'], $read['allergen_peanuts']]);

        // replaced whole: what is left out goes back to false / none
        $this->assertSame(204, $this->call('PUT', $path, ['key' => self::KEY, 'actor' => $this->w->target, 'body' => ['is_anonymous' => true]])->status);
        $row = $this->w->dietary($this->w->target);
        $this->assertSame([1, 0, 0], [(int) $row['is_anonymous'], (int) $row['diet_vegan'], (int) $row['allergen_peanuts']]);

        // nobody else, officers and admins included
        foreach ([$this->w->officer, $this->w->stranger] as $actor) {
            $this->assertProblem($this->call('PUT', $path, ['key' => self::KEY, 'actor' => $actor, 'body' => ['is_anonymous' => false]]), 403, 'forbidden');
        }
        $this->assertProblem($this->call('PUT', $path, ['key' => $this->adminWriteKey(), 'actor' => $this->w->admin, 'body' => ['is_anonymous' => false]]), 403, 'forbidden');
        $this->assertSame(1, (int) $this->w->dietary($this->w->target)['is_anonymous']);
        $this->assertNull($this->w->dietary($this->w->officer), 'no row was written for the refused caller either');
        $this->assertProblem($this->call('PUT', $path, ['key' => self::KEY, 'actor' => $this->w->target, 'body' => ['diet_vegan' => true]]), 422, 'validation_failed');
        $this->assertProblem($this->call('PUT', $path, ['key' => self::KEY, 'actor' => $this->w->target, 'body' => ['is_anonymous' => true, 'allergen_milk' => 'deadly']]), 422, 'validation_failed');
    }

    public function testAnActingKeySavesItsOwnersPreferences(): void
    {
        $acting = ['key_type' => 'secret', 'acts_as_owner' => 1, 'owner_mundane_id' => $this->w->target, 'scopes' => ['players:write'],
            'owner_confirmed_at' => gmdate('Y-m-d H:i:s')];
        $r = $this->call('PUT', '/v2/players/' . $this->w->target . '/dietary-preferences', ['key' => $acting, 'body' => ['is_anonymous' => false]]);
        $this->assertSame(204, $r->status, (string) $r->body);
        $this->assertSame(0, (int) $this->w->dietary($this->w->target)['is_anonymous']);
        $audit = $this->auditRows($this->lastRequest->requestId);
        $this->assertSame((string) $this->w->target, (string) $audit[0]['actor_mundane_id'], 'the owner is the actor');
    }

    private function adminWriteKey(): array
    {
        return ['key_type' => 'secret', 'scopes' => ['players:read', 'players:write', 'admin:write'], 'owner_mundane_id' => $this->w->admin];
    }

    // ---- fix round 1 ------------------------------------------------------------------------------------------------

    /** I-2: a park officer cannot take over a kingdom officer homed in their park; a kingdom officer can reset them. */
    public function testCredentialsOfAPlayerWithGrantsNeedCoverForEachGrant(): void
    {
        $monarch = $this->w->officerHomedInPark(['kingdom_id' => $this->w->kingdom]);
        $this->w->setPassword($monarch, self::OLD);
        $kingdomOfficer = $this->w->officerHomedInPark(['kingdom_id' => $this->w->kingdom]);
        $this->sessions->seedSession($monarch);
        $r = $this->credentials($monarch, ['password' => self::NEW], ['key' => self::KEY, 'actor' => $this->w->officer]);
        $this->assertProblem($r, 403, 'forbidden');
        $this->assertNotSame('', (string) ($this->json($r)['detail'] ?? ''));
        $this->assertTrue($this->verify($monarch, self::OLD));
        $this->assertSame(1, $this->w->sessionCount($monarch), 'nothing ended on the refusal');
        // a park grant holder homed in the park is covered by the park officer
        $parkClerk = $this->w->officerHomedInPark(['park_id' => $this->w->park]);
        $this->assertSame(204, $this->credentials($parkClerk, ['password' => self::NEW], ['key' => self::KEY, 'actor' => $this->w->officer])->status);
        $this->w->trackCredential($parkClerk, self::NEW);
        // a park `create` grant is not covered by an `edit` officer
        $parkMonarch = $this->w->officerHomedInPark(['park_id' => $this->w->park], 'create');
        $this->assertProblem($this->credentials($parkMonarch, ['password' => self::NEW], ['key' => self::KEY, 'actor' => $this->w->officer]), 403, 'forbidden');

        $r = $this->credentials($monarch, ['password' => self::NEW], ['key' => self::KEY, 'actor' => $kingdomOfficer]);
        $this->assertSame(204, $r->status, (string) $r->body);
        $this->w->trackCredential($monarch, self::NEW);
        $this->assertTrue($this->verify($monarch, self::NEW));
        $this->assertSame(0, $this->w->sessionCount($monarch));
    }

    /** M-1: an acts_as_owner key never changes credentials or the email, not even its owner's own with the password. */
    public function testAnActingKeyCannotChangeCredentialsOrEmail(): void
    {
        $acting = ['key_type' => 'secret', 'acts_as_owner' => 1, 'owner_mundane_id' => $this->w->target, 'scopes' => ['players:write', 'account'],
            'owner_confirmed_at' => gmdate('Y-m-d H:i:s')];
        $r = $this->credentials($this->w->target, ['password' => self::NEW, 'current_password' => self::OLD], ['key' => $acting]);
        $this->assertProblem($r, 403, 'forbidden');
        $r = $this->call('PUT', '/v2/me/email', ['key' => $acting, 'body' => ['email' => 'bot@example.org', 'current_password' => self::OLD]]);
        $this->assertProblem($r, 403, 'forbidden');
        $officerActing = ['owner_mundane_id' => $this->w->officer] + $acting;
        $this->assertProblem($this->credentials($this->w->target, ['password' => self::NEW], ['key' => $officerActing]), 403, 'forbidden');
        $this->assertTrue($this->verify($this->w->target, self::OLD));
        $this->assertSame('w01@example.org', $this->w->column($this->w->target, 'email'));
    }

    /** M-4: a correct current password that ends in a refusal (taken username) does not reset the attempt bucket. */
    public function testTheBucketClearsOnlyWhenTheWholeChangeSucceeds(): void
    {
        $taken = (string) $this->w->column($this->w->stranger, 'username');
        for ($i = 0; $i < 4; $i++) {
            $this->assertProblem($this->credentials($this->w->target, ['username' => $taken, 'current_password' => self::OLD], ['key' => self::KEY, 'actor' => $this->w->target]), 409, 'conflict');
        }
        $this->assertProblem($this->credentials($this->w->target, ['password' => self::NEW, 'current_password' => 'wrong'], ['key' => self::KEY, 'actor' => $this->w->target]), 403, 'forbidden');
        $this->assertProblem($this->credentials($this->w->target, ['password' => self::NEW, 'current_password' => self::OLD], ['key' => self::KEY, 'actor' => $this->w->target]), 429, 'rate_limited');
        $this->assertTrue($this->verify($this->w->target, self::OLD));
    }

    /** M-7: a username with no comparable characters (invisible only) is refused. */
    public function testAnInvisibleUsernameIs422(): void
    {
        $r = $this->credentials($this->w->target, ['username' => "\u{200B}\u{200B}\u{200B}\u{200B}", 'password' => self::NEW], ['key' => self::KEY, 'actor' => $this->w->officer]);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertSame(['body.username'], array_column($this->json($r)['errors'], 'field'));
        $this->assertSame($this->username, $this->w->column($this->w->target, 'username'));
    }

    /** M-2: a step-up failure that crosses the per-key or site-wide hourly line writes the threshold rows, as sign-in does. */
    public function testStepUpFailuresWriteTheThresholdRows(): void
    {
        $key = $this->seedKey(self::KEY);
        $keyId = (int) $key['row']['api_key_id'];
        $hour = gmdate('YmdH');
        $this->store->set('rl:login_key:' . $keyId . ':' . $hour, \Ork\Api\RateLimit\Limits::LOGIN_KEY_FAILURES_PER_HOUR - 1, 7200);
        $this->store->set('rl:login_site:' . $hour, \Ork\Api\RateLimit\Limits::LOGIN_SITE_FAILURES_PER_HOUR - 1, 7200);
        // auth.login_failed is a burst event that ApiAudit aggregates in memcached; the host test stub forgets every set(),
        // so a small recording store stands in for this one request.
        $cache = Ork3::$Lib->ghettocache;
        $real = $cache->memcache;
        $cache->memcache = $recorder = new class () {
            public array $data = [];
            public function get(string $k): mixed
            {
                return $this->data[$k] ?? false;
            }
            public function set(string $k, mixed $v, int $ttl = 0): bool
            {
                $this->data[$k] = $v;
                return true;
            }
            public function add(string $k, mixed $v, int $ttl = 0): bool
            {
                if (isset($this->data[$k])) {
                    return false;
                } $this->data[$k] = $v;
                return true;
            }
            public function increment(string $k, int $by = 1): int|false
            {
                if (!isset($this->data[$k])) {
                    return false;
                } return $this->data[$k] = (int) $this->data[$k] + $by;
            }
            public function delete(string $k): bool
            {
                unset($this->data[$k]);
                return true;
            }
        };
        try {
            $r = $this->credentials($this->w->target, ['password' => self::NEW, 'current_password' => 'wrong'], ['key' => $key['key'], 'actor' => $this->w->target]);
        } finally {
            $cache->memcache = $real;
        }
        $this->assertProblem($r, 403, 'forbidden');
        $thresholds = [];
        foreach ($recorder->data as $k => $v) {
            $meta = is_string($v) && str_contains((string) $k, '.apiaudit.meta.') ? json_decode($v, true) : null;
            $row = is_array($meta['row'] ?? null) ? $meta['row'] : null;
            if ($row !== null && $row['event'] === 'auth.login_failed' && (int) $row['api_key_id'] === $keyId && isset($row['detail']['threshold'])) {
                $thresholds[] = $row['detail']['threshold'];
            }
        }
        $this->assertEqualsCanonicalizing(['key', 'site'], $thresholds);
    }

    /** M-5: a Legend's login never changes; the refusal says why and no session ends. */
    public function testALegendsLoginCannotBeChanged(): void
    {
        $legend = $this->w->officerHomedInPark([], 'edit', ['is_legend' => 1, 'legend_year' => 2020]);
        $this->w->setPassword($legend, self::OLD);
        $kingdomOfficer = $this->w->officerHomedInPark(['kingdom_id' => $this->w->kingdom]);
        $user = $this->w->column($legend, 'username');
        $this->sessions->seedSession($legend);
        foreach ([$this->w->officer, $kingdomOfficer] as $actor) {
            foreach ([['password' => self::NEW], ['username' => 'legend' . bin2hex(random_bytes(3)), 'password' => self::NEW]] as $body) {
                $r = $this->credentials($legend, $body, ['key' => self::KEY, 'actor' => $actor]);
                $this->assertProblem($r, 403, 'forbidden');
                $this->assertStringContainsString('Legend', (string) ($this->json($r)['detail'] ?? ''));
            }
        }
        $this->assertTrue($this->verify($legend, self::OLD));
        $this->assertSame($user, $this->w->column($legend, 'username'));
        $this->assertSame(1, $this->w->sessionCount($legend));
    }

    /** M-8: the credential rows a test causes are removed. */
    public function testCredentialRowsAreCleanedUp(): void
    {
        $keys = $this->w->credentialKeys();
        $count = function () use ($keys): int {
            $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'credential WHERE `key` IN (' . implode(',', array_fill(0, count($keys), '?')) . ')');
            $st->execute($keys);
            return (int) $st->fetchColumn();
        };
        $this->assertCount(1, $keys);
        $this->assertSame(1, $count(), 'setUp stored one row and the fixture computed its key');
        $this->w->cleanup();
        $this->assertSame(0, $count());
        $this->w = new W01WriteFixture($this->pdo);
    }

    // ---- fix round 2: the STRICT cover set for credentials and email ---------------------------------------------

    /**
     * Targets homed in the fixture park whose only authority is outside the park officer's reach: event staff of another
     * kingdom's event, the owner of another kingdom's event, a unit leader. The coverer is a home-park officer who also
     * holds those event and unit grants.
     *
     * @return array{staff:int,owner:int,leader:int,coverer:int}
     */
    private function strictTargets(): array
    {
        $fx = $this->w->fx;
        $farEvent = $fx->insert('event', ['kingdom_id' => $this->w->farKingdom, 'park_id' => $this->w->farPark, 'mundane_id' => $this->w->farOfficer, 'unit_id' => 0, 'name' => 'W01 far event']);
        $unit = $fx->insert('unit', ['name' => 'W01 unit ' . bin2hex(random_bytes(3)), 'type' => 'Company', 'description' => '', 'history' => '', 'url' => '']);
        $staff = $this->w->officerHomedInPark([]);
        $this->w->grant($staff, ['event_id' => $farEvent], 'edit');
        $owner = $this->w->officerHomedInPark([]);
        $fx->insert('event', ['kingdom_id' => $this->w->farKingdom, 'park_id' => $this->w->farPark, 'mundane_id' => $owner, 'unit_id' => 0, 'name' => 'W01 owned event']);
        $ownedEvent = (int) $this->pdo->query('SELECT event_id FROM ' . DB_PREFIX . 'event WHERE mundane_id = ' . $owner)->fetchColumn();
        $leader = $this->w->officerHomedInPark([]);
        $this->w->grant($leader, ['unit_id' => $unit], 'edit');
        $coverer = $this->w->officerHomedInPark(['park_id' => $this->w->park]);
        $this->w->grant($coverer, ['event_id' => $farEvent], 'edit');
        $this->w->grant($coverer, ['event_id' => $ownedEvent], 'edit');
        $this->w->grant($coverer, ['unit_id' => $unit], 'edit');
        return ['staff' => $staff, 'owner' => $owner, 'leader' => $leader, 'coverer' => $coverer];
    }

    /** Credentials hand the whole account over: event staff, event owners and unit leaders count (strict set). */
    public function testCredentialsUseTheStrictCoverSet(): void
    {
        $t = $this->strictTargets();
        foreach (['staff', 'owner', 'leader'] as $who) {
            $this->w->setPassword($t[$who], self::OLD);
            $r = $this->credentials($t[$who], ['password' => self::NEW], ['key' => self::KEY, 'actor' => $this->w->officer]);
            $this->assertProblem($r, 403, 'forbidden');
            $this->assertTrue($this->verify($t[$who], self::OLD), "$who unchanged");
            $r = $this->credentials($t[$who], ['password' => self::NEW], ['key' => self::KEY, 'actor' => $t['coverer']]);
            $this->assertSame(204, $r->status, "$who by the coverer: " . $r->body);
            $this->w->trackCredential($t[$who], self::NEW);
            $this->assertTrue($this->verify($t[$who], self::NEW));
        }
    }

    /** The same strict set guards another player's email (PATCH). */
    public function testEmailUsesTheStrictCoverSet(): void
    {
        $t = $this->strictTargets();
        foreach (['staff', 'owner', 'leader'] as $who) {
            $r = $this->call('PATCH', '/v2/players/' . $t[$who], ['key' => self::KEY, 'actor' => $this->w->officer, 'body' => ['email' => 'takeover@example.org']]);
            $this->assertProblem($r, 403, 'forbidden');
            $this->assertSame('officer@example.org', $this->w->column($t[$who], 'email'), "$who unchanged");
            $r = $this->call('PATCH', '/v2/players/' . $t[$who], ['key' => self::KEY, 'actor' => $t['coverer'], 'body' => ['email' => 'covered@example.org']]);
            $this->assertSame(200, $r->status, "$who by the coverer: " . $r->body);
            $this->assertSame('covered@example.org', $this->w->column($t[$who], 'email'));
        }
    }

    /** Moderation keeps the lenient set: the same targets are covered there by the park officer. */
    public function testModerationKeepsTheLenientSet(): void
    {
        $t = $this->strictTargets();
        $m = new ApiDataPlayerModeration();
        foreach (['staff', 'owner', 'leader'] as $who) {
            $this->assertTrue($m->authority_covered($this->w->officer, $t[$who]), "$who lenient");
            $this->assertFalse($m->authority_covered($this->w->officer, $t[$who], true), "$who strict");
            $this->assertTrue($m->authority_covered($t['coverer'], $t[$who], true), "$who strict, coverer");
        }
    }
}

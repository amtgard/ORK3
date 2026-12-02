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
}

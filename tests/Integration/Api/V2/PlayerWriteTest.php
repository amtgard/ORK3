<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/W01WriteFixture.php';

/**
 * W-01.1: POST /v2/players and PATCH /v2/players/{player_id} through the real kernel and the compiled routes (run
 * `php tools/api-spec/build.php` first). Players are created through the domain and removed in tearDown; every count
 * is scoped to this test's fixture ids or its unique usernames (parallel worktrees share the sandbox).
 */
final class PlayerWriteTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['players:read', 'players:write']];
    private const PASSWORD = 'Canary-pw-7f3a9c2e';

    private W01WriteFixture $w;

    protected function setUp(): void
    {
        parent::setUp();
        $this->w = new W01WriteFixture($this->pdo);
    }

    protected function tearDown(): void
    {
        if (isset($this->w)) {
            $this->w->cleanup();
            unset($this->w);
        }
        parent::tearDown();
    }

    private function adminWriteKey(int $owner): array
    {
        return ['key_type' => 'secret', 'scopes' => ['players:read', 'players:write', 'admin:write'], 'owner_mundane_id' => $owner];
    }

    private function createBody(string $username): array
    {
        return ['park_id' => $this->w->park, 'username' => $username, 'persona' => 'Fresh Recruit', 'password' => self::PASSWORD,
            'given_name' => 'Fresh', 'surname' => 'Recruit', 'email' => 'fresh@example.org', 'waivered' => true];
    }

    private function create(array $body, array $opts): \Ork\Api\Kernel\Response
    {
        $opts['headers'] = ($opts['headers'] ?? []) + ['Idempotency-Key' => 'w01-' . bin2hex(random_bytes(8))];
        $this->w->trackIdempotency($opts['headers']['Idempotency-Key']);
        $r = $this->call('POST', '/v2/players', $opts + ['body' => $body]);
        if ($r->status === 201) {
            $id = (int) $this->json($r)['data']['player']['player_id'];
            $this->w->trackPlayer($id);
            $this->w->trackCredential($id, (string) ($body['password'] ?? ''));
        }
        return $r;
    }

    private function patch(int $player, array $body, array $opts): \Ork\Api\Kernel\Response
    {
        return $this->call('PATCH', '/v2/players/' . $player, $opts + ['body' => $body]);
    }

    public function testBoundaryCases(): void
    {
        $this->assertBoundary('updatePlayer', ['player_id' => $this->w->target], ['persona' => 'x']);
        // createPlayer requires an Idempotency-Key, which the precondition checks first, so its boundary cases carry one.
        $body = $this->createBody('w01b' . bin2hex(random_bytes(3)));
        $idem = ['Idempotency-Key' => 'w01-' . bin2hex(random_bytes(8))];
        $this->w->trackIdempotency($idem['Idempotency-Key']);
        $o = ['body' => $body, 'headers' => $idem];
        $this->assertProblem($this->call('POST', '/v2/players', $o), 401, 'key_required');
        $this->assertProblem($this->call('POST', '/v2/players', $o + ['key' => ['key_type' => 'secret', 'scopes' => ['players:read']], 'actor' => $this->w->creator]), 403, 'insufficient_scope');
        $this->assertProblem($this->call('POST', '/v2/players', $o + ['key' => self::KEY]), 401, 'actor_required');
        $this->assertProblem($this->call('POST', '/v2/players', $o + ['key' => self::KEY, 'actor' => $this->w->creator, 'query' => ['key' => 'ork_sk_in_the_url']]), 400, 'credentials_in_query');
        $r = $this->call('POST', '/v2/players', ['body' => $body + ['zz_not_a_property' => 1], 'headers' => $idem, 'key' => self::KEY, 'actor' => $this->w->creator]);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertContains('body.zz_not_a_property', array_column($this->json($r)['errors'], 'field'));
        $this->assertSame(0, $this->w->countUsernamesLike($body['username']));
        $this->assertSame('Target Persona', $this->w->column($this->w->target, 'persona'));
    }

    public function testCreateReturnsThePlayerAndTheFinalUsernameAndNeverThePassword(): void
    {
        $name = 'w01c' . bin2hex(random_bytes(4));
        $idem = 'w01-' . bin2hex(random_bytes(8));
        $r = $this->create($this->createBody($name), ['key' => self::KEY, 'actor' => $this->w->creator, 'headers' => ['Idempotency-Key' => $idem]]);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'PlayerCreated');
        $data = $this->json($r)['data'];
        $id = (int) $data['player']['player_id'];
        $this->assertSame('/api/v2/players/' . $id, $this->header($r, 'Location'));
        $this->assertSame($name, $data['username']);
        $this->assertSame('Fresh Recruit', $data['player']['persona']);
        $this->assertSame($this->w->park, $data['player']['park_id']);
        $this->assertSame($this->w->kingdom, $data['player']['kingdom_id'], 'the home kingdom is the park\'s');
        $this->assertTrue($data['player']['waivered']);
        $this->assertSame('fresh@example.org', $data['player']['email'], 'the home-park officer sees the email');
        $this->assertSame('Fresh', $data['player']['given_name']);

        // Leak canary: the password is in no response, no audit row and no DangerAudit row.
        $this->assertStringNotContainsString(self::PASSWORD, (string) $r->body);
        $this->assertStringNotContainsString('password', strtolower((string) $r->body));
        $this->assertSame([], $this->w->canaryRows(self::PASSWORD), 'not in audit, DangerAudit, nor the idempotency row (request hash, response)');
        $this->assertTrue((new ApiDataAccount())->verify_password($id, self::PASSWORD), 'the password was stored');
        $this->assertSame(0, (int) $this->w->column($id, 'restricted'));
        $this->assertSame(0, (int) $this->w->column($id, 'has_image'));

        // Replay: the same answer, one player.
        $again = $this->call('POST', '/v2/players', ['key' => self::KEY, 'actor' => $this->w->creator, 'body' => $this->createBody($name), 'headers' => ['Idempotency-Key' => $idem]]);
        $this->assertSame(201, $again->status);
        $this->assertSame('true', $this->header($again, 'Idempotent-Replayed'));
        $this->assertSame((string) $r->body, (string) $again->body);
        $this->assertSame(1, $this->w->countUsernamesLike($name));
    }

    public function testATakenUsernameIsSuffixedAndTheResponseSaysSo(): void
    {
        $name = $this->w->column($this->w->target, 'username');
        $r = $this->create($this->createBody($name), ['key' => self::KEY, 'actor' => $this->w->creator]);
        $this->assertSame(201, $r->status, (string) $r->body);
        $final = $this->json($r)['data']['username'];
        $this->assertMatchesRegularExpression('/^' . preg_quote($name, '/') . '-[0-9a-f]{5}$/', $final);
        $this->assertSame($final, $this->w->column((int) $this->json($r)['data']['player']['player_id'], 'username'));
    }

    public function testCreateIsRefusedOutsideTheParkAndForAMaskedAdmin(): void
    {
        $name = 'w01r' . bin2hex(random_bytes(4));
        // an `edit` grant does not include `create` (Authorization::HasAuthority), so the home-park edit officer is refused too
        foreach ([$this->w->officer, $this->w->farOfficer, $this->w->stranger, $this->w->target] as $actor) {
            $this->assertProblem($this->create($this->createBody($name), ['key' => self::KEY, 'actor' => $actor]), 403, 'forbidden');
        }
        $this->assertProblem($this->create($this->createBody($name), ['key' => self::KEY, 'actor' => $this->w->admin]), 403, 'insufficient_scope');
        $this->assertSame(0, $this->w->countUsernamesLike($name), 'no refused request created a player');
        $r = $this->create($this->createBody($name), ['key' => $this->adminWriteKey($this->w->admin), 'actor' => $this->w->admin]);
        $this->assertSame(201, $r->status, (string) $r->body);
    }

    public function testCreateValidatesTheBody(): void
    {
        $name = 'w01v' . bin2hex(random_bytes(4));
        $r = $this->call('POST', '/v2/players', ['key' => self::KEY, 'actor' => $this->w->creator, 'body' => $this->createBody($name)]);
        $this->assertProblem($r, 400, 'idempotency_key_required');

        $r = $this->create(['password' => '    short pw    '] + $this->createBody($name), ['key' => self::KEY, 'actor' => $this->w->creator]);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertSame(['body.password'], array_column($this->json($r)['errors'], 'field'), 'surrounding spaces do not count');

        $r = $this->create(['username' => 'abc', 'email' => 'not-an-email', 'restricted' => true] + $this->createBody($name), ['key' => self::KEY, 'actor' => $this->w->creator]);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertEqualsCanonicalizing(['body.username', 'body.email', 'body.restricted'], array_column($this->json($r)['errors'], 'field'));
        $this->assertSame(0, $this->w->countUsernamesLike($name));
    }

    public function testSelfChangesTheirOwnProfile(): void
    {
        $body = ['persona' => 'Renamed Persona', 'about_persona' => 'Now a knight.', 'show_email' => true, 'name_font' => 'im_fell_english',
            'milestone_config' => ['knight' => false], 'hero_gradient' => 'pride6', 'basic_fonts' => true];
        $r = $this->patch($this->w->target, $body, ['key' => self::KEY, 'actor' => $this->w->target]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'Player');
        $data = $this->json($r)['data'];
        $this->assertSame('Renamed Persona', $data['persona']);
        $this->assertSame('Now a knight.', $data['about_persona']);
        $this->assertSame('Renamed Persona', $this->w->column($this->w->target, 'persona'));
        $this->assertSame('1', (string) $this->w->design($this->w->target, 'show_email'));
        $this->assertSame('IM Fell English', $this->w->design($this->w->target, 'name_font'));
        $this->assertSame(['knight' => false], json_decode((string) $this->w->design($this->w->target, 'milestone_config'), true));
        $this->assertSame('1', (string) $this->w->column($this->w->target, 'basic_fonts'));
        $this->assertArrayNotHasKey('username', $data);

        // null clears a nullable text; an absent property is unchanged
        $r = $this->patch($this->w->target, ['about_persona' => null, 'name_font' => null], ['key' => self::KEY, 'actor' => $this->w->target]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertNull($this->json($r)['data']['about_persona']);
        $this->assertSame('', (string) $this->w->design($this->w->target, 'name_font'));
        $this->assertSame('Renamed Persona', $this->w->column($this->w->target, 'persona'));
    }

    public function testAFieldAboveTheCallersTierIs403NamingItAndChangesNothing(): void
    {
        // self may not change officer fields
        $r = $this->patch($this->w->target, ['persona' => 'Sneaky', 'given_name' => 'Forged', 'surname' => 'Forged'], ['key' => self::KEY, 'actor' => $this->w->target]);
        $this->assertProblem($r, 403, 'forbidden');
        $this->assertSame(['body.given_name'], array_column($this->json($r)['errors'], 'field'), 'the first field in tier-map order');
        // an officer may not change the player's design keys (the domain would silently ignore them)
        $r = $this->patch($this->w->target, ['given_name' => 'Officially', 'about_persona' => 'Officer text'], ['key' => self::KEY, 'actor' => $this->w->officer]);
        $this->assertProblem($r, 403, 'forbidden');
        $this->assertSame(['body.about_persona'], array_column($this->json($r)['errors'], 'field'));
        $this->assertSame('Target Persona', $this->w->column($this->w->target, 'persona'));
        $this->assertSame('Given', $this->w->column($this->w->target, 'given_name'));
    }

    public function testOfficerChangesOfficerFields(): void
    {
        $until = $this->dbDate(200);
        $r = $this->patch($this->w->target, ['given_name' => 'Officially', 'surname' => 'Renamed', 'email' => 'new@example.org',
            'park_member_since' => '2016-01-02', 'reeve_qualified' => true, 'reeve_qualified_until' => $until], ['key' => self::KEY, 'actor' => $this->w->officer]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $data = $this->json($r)['data'];
        $this->assertSame('Officially', $data['given_name']);
        $this->assertSame('new@example.org', $data['email']);
        $this->assertTrue($data['active'], 'PATCH never retires a player (wave 3A fix: only PUT …/active does)');
        $this->assertSame('2016-01-02', $data['park_member_since']);
        $this->assertSame('1', (string) $this->w->column($this->w->target, 'reeve_qualified'));
        $this->assertSame($until, (string) $this->w->column($this->w->target, 'reeve_qualified_until'));
        $audit = $this->auditRows($this->lastRequest->requestId);
        $this->assertSame(['request.write'], array_column($audit, 'event'));
        $this->assertSame((string) $this->w->officer, (string) $audit[0]['actor_mundane_id']);
    }

    public function testCrossTenantAndStrangersAreRefusedAndNothingChanges(): void
    {
        foreach ([$this->w->farOfficer, $this->w->stranger] as $actor) {
            $this->assertProblem($this->patch($this->w->target, ['given_name' => 'Hijack'], ['key' => self::KEY, 'actor' => $actor]), 403, 'forbidden');
            $this->assertProblem($this->patch($this->w->target, ['persona' => 'Hijack'], ['key' => self::KEY, 'actor' => $actor]), 403, 'forbidden');
        }
        $this->assertProblem($this->patch(2147000000, ['persona' => 'x'], ['key' => self::KEY, 'actor' => $this->w->officer]), 404, 'not_found');
        // an admin acting only through the admin grant needs admin:write (U-P3-2)
        $this->assertProblem($this->patch($this->w->target, ['given_name' => 'Hijack'], ['key' => self::KEY, 'actor' => $this->w->admin]), 403, 'insufficient_scope');
        $this->assertSame('Given', $this->w->column($this->w->target, 'given_name'));
        $this->assertSame('Target Persona', $this->w->column($this->w->target, 'persona'));

        $r = $this->patch($this->w->target, ['given_name' => 'AdminSet', 'about_persona' => 'Moderated.'], ['key' => $this->adminWriteKey($this->w->admin), 'actor' => $this->w->admin]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame('AdminSet', $this->w->column($this->w->target, 'given_name'));
        $this->assertSame('Moderated.', $this->w->design($this->w->target, 'about_persona'), 'an admin with admin:write passes the self tier');
    }

    public function testOnlyAnAdminMayChangeAnAdminAndNoPathReachesTheDomainDie(): void
    {
        // The home-park officer passes self_or_officer for the admin target; UpdatePlayer would die(): refused first.
        $r = $this->patch($this->w->adminTarget, ['given_name' => 'Demoted'], ['key' => self::KEY, 'actor' => $this->w->officer]);
        $this->assertProblem($r, 403, 'forbidden');
        // A masked admin (publishable-style key without admin:write) who holds a real park grant passes the policy,
        // but under the mask counts as a non-admin: refused, never the die().
        $r = $this->patch($this->w->adminTarget, ['given_name' => 'Demoted'], ['key' => self::KEY, 'actor' => $this->w->adminWithPark]);
        $this->assertProblem($r, 403, 'forbidden');
        $this->assertSame('AdminGiven', $this->w->column($this->w->adminTarget, 'given_name'));
        // The same admin with admin:write is an admin for the write.
        $r = $this->patch($this->w->adminTarget, ['given_name' => 'Kept'], ['key' => $this->adminWriteKey($this->w->adminWithPark), 'actor' => $this->w->adminWithPark]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame('Kept', $this->w->column($this->w->adminTarget, 'given_name'));
        // An admin changing themself on a masked key is not an "admin target" refusal.
        $r = $this->patch($this->w->adminWithPark, ['persona' => 'Self Admin'], ['key' => self::KEY, 'actor' => $this->w->adminWithPark]);
        $this->assertSame(200, $r->status, (string) $r->body);
    }

    public function testDomainRefusalsMapToTheField(): void
    {
        $r = $this->patch($this->w->target, ['persona' => 'bollocks'], ['key' => self::KEY, 'actor' => $this->w->target]);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertSame(['body.persona'], array_column($this->json($r)['errors'], 'field'));
        $r = $this->patch($this->w->target, ['hero_gradient' => 'no_such_flag'], ['key' => self::KEY, 'actor' => $this->w->target]);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertSame(['body.hero_gradient'], array_column($this->json($r)['errors'], 'field'));
        $r = $this->patch($this->w->target, ['pronoun_id' => 2147000000], ['key' => self::KEY, 'actor' => $this->w->target]);
        $this->assertSame(['body.pronoun_id'], array_column($this->json($r)['errors'], 'field'));
        $this->assertSame('Target Persona', $this->w->column($this->w->target, 'persona'));
    }

    public function testAnActingKeyWritesAsItsOwner(): void
    {
        $acting = ['key_type' => 'secret', 'acts_as_owner' => 1, 'owner_mundane_id' => $this->w->target, 'scopes' => ['players:read', 'players:write'],
            'owner_confirmed_at' => gmdate('Y-m-d H:i:s')];
        $r = $this->patch($this->w->target, ['persona' => 'Acting Persona'], ['key' => $acting]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $audit = $this->auditRows($this->lastRequest->requestId);
        $this->assertSame(['request.write'], array_column($audit, 'event'));
        $this->assertSame((string) $this->w->target, (string) $audit[0]['actor_mundane_id'], 'the owner is the actor');
        $this->assertSame([$this->w->target], $this->w->dangerAuditActors($this->w->target, 'Player::UpdatePlayer'), 'the domain audit names the owner');
    }

    // ---- fix round 1 ------------------------------------------------------------------------------------------------

    public function testCreateRefusesAnUnknownPronounSetAndAnInvisibleUsername(): void
    {
        $name = 'w01x' . bin2hex(random_bytes(4));
        $r = $this->create(['pronoun_id' => 2147000000] + $this->createBody($name), ['key' => self::KEY, 'actor' => $this->w->creator]);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertSame(['body.pronoun_id'], array_column($this->json($r)['errors'], 'field'));
        // zero-width spaces only: no comparable characters under the login collation (the sign-in bucket helper)
        $r = $this->create(['username' => "\u{200B}\u{200B}\u{200B}\u{200B}"] + $this->createBody($name), ['key' => self::KEY, 'actor' => $this->w->creator]);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertSame(['body.username'], array_column($this->json($r)['errors'], 'field'));
        $this->assertSame(0, $this->w->countUsernamesLike($name));
    }

    /** C-1: your own email changes only through PUT /v2/me/email (password step-up), whatever your tier. */
    public function testYourOwnEmailIsNeverChangedThroughPatch(): void
    {
        $adminKey = ['key_type' => 'secret', 'scopes' => ['players:read', 'players:write', 'admin:read', 'admin:write'], 'owner_mundane_id' => $this->w->adminWithPark];
        foreach ([[$this->w->officer, self::KEY], [$this->w->adminWithPark, $adminKey]] as [$actor, $key]) {
            $r = $this->patch($actor, ['email' => 'self-takeover@example.org'], ['key' => $key, 'actor' => $actor]);
            $this->assertProblem($r, 403, 'forbidden');
            $this->assertSame(['body.email'], array_column($this->json($r)['errors'], 'field'));
            $this->assertStringContainsString('/v2/me/email', (string) $this->json($r)['detail']);
            $this->assertSame('w01@example.org', $this->w->column($actor, 'email'));
        }
    }

    /** I-2: another player's email needs authority covering every grant they hold. */
    public function testAnotherPlayersEmailNeedsCoverForTheirGrants(): void
    {
        $monarch = $this->w->officerHomedInPark(['kingdom_id' => $this->w->kingdom]);
        $kingdomOfficer = $this->w->officerHomedInPark(['kingdom_id' => $this->w->kingdom]);
        $r = $this->patch($monarch, ['email' => 'takeover@example.org'], ['key' => self::KEY, 'actor' => $this->w->officer]);
        $this->assertProblem($r, 403, 'forbidden');
        $this->assertSame(['body.email'], array_column($this->json($r)['errors'], 'field'));
        $this->assertSame('officer@example.org', $this->w->column($monarch, 'email'));
        // wave 3A fix: the park officer may not change the kingdom officer's other officer fields either (lenient cover)
        $this->assertProblem($this->patch($monarch, ['given_name' => 'Still'], ['key' => self::KEY, 'actor' => $this->w->officer]), 403, 'forbidden');
        // a kingdom officer covers a kingdom edit grant
        $r = $this->patch($monarch, ['email' => 'new-monarch@example.org'], ['key' => self::KEY, 'actor' => $kingdomOfficer]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame('new-monarch@example.org', $this->w->column($monarch, 'email'));
    }

    /** M-1: automation (an acts_as_owner key) never changes an email. */
    public function testAnActingKeyCannotChangeAnEmail(): void
    {
        $acting = ['key_type' => 'secret', 'acts_as_owner' => 1, 'owner_mundane_id' => $this->w->officer, 'scopes' => ['players:read', 'players:write'],
            'owner_confirmed_at' => gmdate('Y-m-d H:i:s')];
        $r = $this->patch($this->w->target, ['email' => 'bot@example.org'], ['key' => $acting]);
        $this->assertProblem($r, 403, 'forbidden');
        $this->assertSame(['body.email'], array_column($this->json($r)['errors'], 'field'));
        $this->assertSame('w01@example.org', $this->w->column($this->w->target, 'email'));
        $this->assertSame(200, $this->patch($this->w->target, ['given_name' => 'Bot Set'], ['key' => $acting])->status, 'other officer fields are fine');
    }

    /** M-5: Legend targets. A park officer is refused with a reason; a kingdom officer may edit the profile, never the email. */
    public function testLegendTargets(): void
    {
        $legend = $this->w->officerHomedInPark([], 'edit', ['is_legend' => 1, 'legend_year' => 2020, 'email' => 'legend@example.org']);
        $kingdomOfficer = $this->w->officerHomedInPark(['kingdom_id' => $this->w->kingdom]);
        $r = $this->patch($legend, ['given_name' => 'Changed'], ['key' => self::KEY, 'actor' => $this->w->officer]);
        $this->assertProblem($r, 403, 'forbidden');
        $this->assertStringContainsString('Legend', (string) ($this->json($r)['detail'] ?? ''));
        $r = $this->patch($legend, ['email' => 'evil@example.org'], ['key' => self::KEY, 'actor' => $kingdomOfficer]);
        $this->assertProblem($r, 403, 'forbidden');
        $this->assertStringContainsString('Legend', (string) ($this->json($r)['detail'] ?? ''));
        $r = $this->patch($legend, ['given_name' => 'Remembered'], ['key' => self::KEY, 'actor' => $kingdomOfficer]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame('legend@example.org', $this->w->column($legend, 'email'));
        $this->assertSame('Remembered', $this->w->column($legend, 'given_name'));
    }

    // ---- wave 3A fix ----------------------------------------------------------------------------------------------

    /** `active` is not a profile field: deactivation is PUT …/active only (W-02's set_active and its cover guard). */
    public function testActiveIsNotAPatchField(): void
    {
        foreach ([$this->w->officer, $this->w->target] as $actor) {
            $r = $this->patch($this->w->target, ['active' => false], ['key' => self::KEY, 'actor' => $actor]);
            $this->assertProblem($r, 422, 'validation_failed');
            $this->assertSame(['body.active'], array_column($this->json($r)['errors'], 'field'));
        }
        $this->assertSame('1', $this->w->column($this->w->target, 'active'));
    }

    /** Officer-tier fields on another player need the lenient cover of their grants and seats (as moderation does). */
    public function testOfficerFieldsOnAnotherPlayerNeedCoverOfTheirAuthority(): void
    {
        $monarch = $this->w->officerHomedInPark(['kingdom_id' => $this->w->kingdom]);
        $this->w->fx->insert('officer', ['kingdom_id' => $this->w->kingdom, 'park_id' => 0, 'mundane_id' => $monarch, 'role' => 'Monarch', 'system' => 0, 'authorization_id' => 0]);
        $parkCreator = $this->w->officerHomedInPark(['park_id' => $this->w->park], 'create');
        foreach ([$monarch, $parkCreator] as $target) {
            foreach ([['given_name' => 'Renamed'], ['surname' => 'Renamed'], ['reeve_qualified' => true], ['park_member_since' => '2010-01-01']] as $body) {
                $r = $this->patch($target, $body, ['key' => self::KEY, 'actor' => $this->w->officer]);
                $this->assertProblem($r, 403, 'forbidden');
                $this->assertSame(['body.' . array_key_first($body)], array_column($this->json($r)['errors'], 'field'));
            }
            $this->assertSame('Given', $this->w->column($target, 'given_name'));
            $this->assertSame('0', $this->w->column($target, 'reeve_qualified'));
        }
        // a plain player homed in the park: the park officer is fine
        $r = $this->patch($this->w->target, ['given_name' => 'Plain', 'reeve_qualified' => true], ['key' => self::KEY, 'actor' => $this->w->officer]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame('Plain', $this->w->column($this->w->target, 'given_name'));
        // a kingdom officer covers the Monarch's kingdom grant and seat (Monarch seat needs create: give it)
        $crown = $this->w->officerHomedInPark(['kingdom_id' => $this->w->kingdom], 'create');
        $this->assertSame(200, $this->patch($monarch, ['given_name' => 'Crowned'], ['key' => self::KEY, 'actor' => $crown])->status);
        $this->assertSame('Crowned', $this->w->column($monarch, 'given_name'));
        // self PATCH is unchanged: the Monarch edits their own self-tier fields
        $this->assertSame(200, $this->patch($monarch, ['persona' => 'Monarch Self'], ['key' => self::KEY, 'actor' => $monarch])->status);
    }
}

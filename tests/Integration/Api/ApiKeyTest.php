<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** ApiKey whose writes can be intercepted: the hook returns 'fail' to make the statement fail. */
final class ApiKeyFaultInjecting extends ApiKey
{
    /** @var callable|null fn(string $sql): ?string */
    public $hook;

    protected function write(string $sql, array $params): int
    {
        if ($this->hook !== null && ($this->hook)($sql) === 'fail') {
            return -1;
        }
        return parent::write($sql, $params);
    }
}

final class ApiKeyTest extends TestCase
{
    use ApiReleasesConnections;

    private ApiKeyFixture $kf;
    private ApiFactsFixture $pf;
    private PDO $pdo;
    private int $offset = 0;
    private int $owner;
    private int $admin;
    private array $admins = [];
    private ApiKey $api;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->kf = ApiKeyFixture::create();
        $this->pf = ApiFactsFixture::create();
        $this->pdo = new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8', DB_HOSTNAME, DB_PORT, DB_DATABASE),
            DB_USERNAME,
            DB_PASSWORD,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $this->owner = $this->pf->player();
        $this->admin = $this->pf->player();
        $this->admins = [$this->admin];
        $this->api = $this->makeApi();
    }

    protected function tearDown(): void
    {
        ApiKey::override_config_(null);
        if (isset($this->kf)) {
            $this->kf->cleanup();
            $this->pf->cleanup();
        }
    }

    private function makeApi(): ApiKey
    {
        return new ApiKey(
            fn () => time() + $this->offset,
            fn (int $id) => in_array($id, $this->admins, true)
        );
    }

    private function now(): int
    {
        return time() + $this->offset;
    }

    private function spec(array $o = []): array
    {
        return $o + [
            'name' => 'Test key', 'owner_mundane_id' => $this->owner, 'key_type' => 'secret', 'environment' => 'live',
            'scopes' => ['players:read'],
        ];
    }

    private function actingSpec(array $o = []): array
    {
        return $o + $this->spec([
            'allowed_ips' => ['203.0.113.0/24'],
            'expires_at' => gmdate('Y-m-d H:i:s', $this->now() + 30 * 86400),
        ]);
    }

    /** @return array issue result, tracked for cleanup */
    private function issue(array $o = []): array
    {
        $r = $this->api->issue_key($this->spec($o), $this->admin);
        $this->assertTrue($r['ok'], json_encode($r));
        $this->kf->track($r['record']['api_key_id']);
        return $r;
    }

    private function request(array $o = []): array
    {
        $r = $this->api->request_owner_key($this->actingSpec($o), $this->admin);
        if ($r['ok']) {
            $this->kf->track($r['record']['api_key_id']);
        }
        return $r;
    }

    private function rawRow(int $id): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'api_key WHERE api_key_id = ?');
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC);
    }

    private function events(int $keyId): array
    {
        $st = $this->pdo->prepare('SELECT event FROM ' . DB_PREFIX . 'api_audit WHERE api_key_id = ? ORDER BY api_audit_id');
        $st->execute([$keyId]);
        return $st->fetchAll(PDO::FETCH_COLUMN);
    }

    // ---- format, hashing, pepper ------------------------------------------

    public function testGenerateAndParseKeyFormat(): void
    {
        $g = ApiKey::generate_key('publishable', 'test');
        $this->assertMatchesRegularExpression('/^ork_pk_test_[0-9A-Za-z]{12}_[0-9A-Za-z]{32}$/', $g['key']);
        $this->assertSame(['type' => 'publishable', 'env' => 'test', 'prefix' => $g['prefix']], ApiKey::parse_key($g['key']));
        $s = ApiKey::generate_key('secret', 'live');
        $this->assertStringStartsWith('ork_sk_live_', $s['key']);
        $this->assertNotSame($g['prefix'], $s['prefix']);
        foreach (['', 'ork_xk_live_aaaaaaaaaaaa_' . str_repeat('a', 32), 'ork_sk_live_short_' . str_repeat('a', 32), $g['key'] . 'x'] as $bad) {
            $this->assertNull(ApiKey::parse_key($bad));
        }
    }

    public function testHashKeyIsHmacWithPepperByVersion(): void
    {
        $k = 'ork_sk_live_aaaaaaaaaaaa_' . str_repeat('b', 32);
        $this->assertSame(hash_hmac('sha256', $k, ORK_API_KEY_PEPPER), ApiKey::hash_key($k));
        ApiKey::override_config_(['version' => 3, 'pepper' => str_repeat('c', 40), 'previous' => str_repeat('p', 40)]);
        $this->assertSame(hash_hmac('sha256', $k, str_repeat('c', 40)), ApiKey::hash_key($k, 3));
        $this->assertSame(hash_hmac('sha256', $k, str_repeat('p', 40)), ApiKey::hash_key($k, 2));
        $this->expectException(\InvalidArgumentException::class);
        ApiKey::hash_key($k, 1);
    }

    public function testPepperOk(): void
    {
        $good = str_repeat('x', 40);
        ApiKey::override_config_(['environment' => 'PROD', 'pepper' => $good]);
        $this->assertTrue(ApiKey::pepper_ok());
        foreach (['', 'short', ORK_API_DEV_PEPPER] as $bad) {
            ApiKey::override_config_(['environment' => 'PROD', 'pepper' => $bad]);
            $this->assertFalse(ApiKey::pepper_ok(), 'pepper "' . $bad . '"');
        }
        ApiKey::override_config_(['environment' => 'DEV', 'pepper' => ORK_API_DEV_PEPPER]);
        $this->assertTrue(ApiKey::pepper_ok());
        ApiKey::override_config_(['environment' => 'TEST', 'pepper' => '']);
        $this->assertTrue(ApiKey::pepper_ok());
    }

    public function testDevPepperWithEnvironmentUnsetRefusesVerificationAndIssue(): void
    {
        $seed = $this->kf->seedApiKey(['owner_mundane_id' => $this->owner]);
        $this->assertNotNull($this->api->verify_key($seed['key']));
        ApiKey::override_config_(['environment' => '', 'pepper' => ORK_API_DEV_PEPPER]);
        $this->assertFalse(ApiKey::pepper_ok());
        $this->assertNull($this->api->verify_key($seed['key']));
        $r = $this->api->issue_key($this->spec(), $this->admin);
        $this->assertFalse($r['ok']);
        $this->assertSame('pepper_unavailable', $r['error']);
    }

    // ---- issue and verify -------------------------------------------------

    public function testIssuedKeyIsNeverStoredInPlain(): void
    {
        $r = $this->issue();
        $key = $r['key'];
        $secret = substr($key, -32);
        $row = $this->rawRow($r['record']['api_key_id']);
        foreach ($row as $col => $val) {
            $this->assertStringNotContainsString($secret, (string)$val, "column $col holds the secret");
        }
        $this->assertSame(ApiKey::hash_key($key), $row['secret_hash']);
        $this->assertSame(ORK_API_KEY_PEPPER_VERSION, (int)$row['hash_version']);
        $this->assertArrayNotHasKey('secret_hash', $r['record']);
        $this->assertArrayNotHasKey('key', $r['record']);
        $this->assertSame(['key.issued'], $this->events($r['record']['api_key_id']));
        $audit = $this->pdo->query('SELECT detail FROM ' . DB_PREFIX . 'api_audit WHERE api_key_id = ' . (int)$r['record']['api_key_id'])->fetchColumn();
        $this->assertStringNotContainsString($secret, (string)$audit);
        $this->assertStringNotContainsString($row['secret_hash'], (string)$audit);
    }

    public function testVerifyReturnsRecordWithStateAndNoHash(): void
    {
        $r = $this->issue();
        $v = $this->api->verify_key($r['key']);
        $this->assertSame('active', $v['state']);
        $this->assertSame($r['record']['api_key_id'], $v['api_key_id']);
        $this->assertArrayNotHasKey('secret_hash', $v);
        $this->assertSame($r['record']['api_key_id'], $this->api->find_by_prefix($r['record']['key_prefix'])['api_key_id']);
        $this->assertSame($r['record']['name'], $this->api->find_by_id($r['record']['api_key_id'])['name']);
        $this->assertNull($this->api->find_by_id(999999999));
    }

    public function testWrongSecretWithRightPrefixFailsIdenticallyForRevokedKey(): void
    {
        $r = $this->issue();
        $parsed = ApiKey::parse_key($r['key']);
        $wrong = 'ork_sk_live_' . $parsed['prefix'] . '_' . str_repeat('Z', 32);
        $this->assertNull($this->api->verify_key($wrong));
        $this->assertTrue($this->api->set_status($r['record']['api_key_id'], 'revoked', 'test', $this->admin)['ok']);
        $this->assertNull($this->api->verify_key($wrong));
        $this->assertNull($this->api->verify_key('ork_sk_live_' . $parsed['prefix'] . '_' . str_repeat('Y', 32)));
        // right secret on a revoked key reports revoked
        $this->assertSame('revoked', $this->api->verify_key($r['key'])['state']);
    }

    public function testStatePrecedenceRevokedSuspendedExpiredActive(): void
    {
        $exp = $this->kf->seedApiKey(['owner_mundane_id' => $this->owner, 'expires_at' => gmdate('Y-m-d H:i:s', time() - 60)]);
        $this->assertSame('expired', $this->api->verify_key($exp['key'])['state']);
        $susp = $this->kf->seedApiKey(['owner_mundane_id' => $this->owner, 'status' => 'suspended', 'expires_at' => gmdate('Y-m-d H:i:s', time() - 60)]);
        $this->assertSame('suspended', $this->api->verify_key($susp['key'])['state']);
        $rev = $this->kf->seedApiKey(['owner_mundane_id' => $this->owner, 'status' => 'revoked', 'expires_at' => gmdate('Y-m-d H:i:s', time() - 60)]);
        $this->assertSame('revoked', $this->api->verify_key($rev['key'])['state']);
        $ok = $this->kf->seedApiKey(['owner_mundane_id' => $this->owner, 'expires_at' => gmdate('Y-m-d H:i:s', time() + 600)]);
        $this->assertSame('active', $this->api->verify_key($ok['key'])['state']);
    }

    public function testFixtureKeyVerifiesThroughVerifyKey(): void
    {
        $s = $this->kf->seedApiKey(['owner_mundane_id' => $this->owner, 'key_type' => 'publishable', 'environment' => 'test', 'scopes' => ['players:read', 'account']]);
        $v = $this->api->verify_key($s['key']);
        $this->assertNotNull($v);
        $this->assertSame('publishable', $v['key_type']);
        $this->assertSame(['players:read', 'account'], $v['scopes']);
        $this->assertSame(ORK_API_KEY_PEPPER_VERSION, $s['row']['hash_version']);
        $this->assertNull($this->api->verify_key(substr($s['key'], 0, -1) . (substr($s['key'], -1) === 'a' ? 'b' : 'a')));
    }

    public function testKeyOfTheWrongTypeOrEnvironmentForItsPrefixIsRejected(): void
    {
        $r = $this->issue();
        $p = ApiKey::parse_key($r['key'])['prefix'];
        $this->assertNull($this->api->verify_key('ork_pk_live_' . $p . '_' . substr($r['key'], -32)));
        $this->assertNull($this->api->verify_key('ork_sk_test_' . $p . '_' . substr($r['key'], -32)));
    }

    public function testPreviousVersionRowVerifiesOnceAndIsRehashed(): void
    {
        ApiKey::override_config_(['version' => 2, 'pepper' => str_repeat('n', 40), 'previous' => str_repeat('o', 40)]);
        $s = $this->kf->seedApiKey(['owner_mundane_id' => $this->owner, 'hash_version' => 1]);
        $id = $s['row']['api_key_id'];
        $this->assertSame(1, (int)$this->rawRow($id)['hash_version']);
        $this->assertNotNull($this->api->verify_key($s['key']));
        $row = $this->rawRow($id);
        $this->assertSame(2, (int)$row['hash_version']);
        $this->assertSame(hash_hmac('sha256', $s['key'], str_repeat('n', 40)), $row['secret_hash']);
        $this->assertNotNull($this->api->verify_key($s['key']), 'still verifies at the current version');
    }

    public function testRowTwoVersionsOldDoesNotVerify(): void
    {
        ApiKey::override_config_(['version' => 3, 'pepper' => str_repeat('n', 40), 'previous' => str_repeat('o', 40)]);
        $s = $this->kf->seedApiKey(['owner_mundane_id' => $this->owner, 'hash_version' => 3]);
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'api_key SET hash_version = 1 WHERE api_key_id = ?')->execute([$s['row']['api_key_id']]);
        $this->assertNull($this->api->verify_key($s['key']));
        $row = $this->rawRow($s['row']['api_key_id']);
        $this->assertSame(1, (int)$row['hash_version'], 'not re-hashed');
    }

    public function testNewRowCarriesCurrentHashVersion(): void
    {
        ApiKey::override_config_(['version' => 4, 'pepper' => str_repeat('n', 40), 'previous' => str_repeat('o', 40)]);
        $r = $this->issue();
        $this->assertSame(4, $r['record']['hash_version']);
        $this->assertSame(4, (int)$this->rawRow($r['record']['api_key_id'])['hash_version']);
    }

    public function testTouchLastUsedWritesOncePerMinute(): void
    {
        $r = $this->issue();
        $id = $r['record']['api_key_id'];
        $this->api->touch_last_used($id, 'client-a');
        $first = $this->rawRow($id);
        $this->assertSame('client-a', $first['last_client']);
        $this->assertNotNull($first['last_used_at']);
        $this->offset = 30;
        $this->api->touch_last_used($id, 'client-b');
        $this->assertSame('client-a', $this->rawRow($id)['last_client'], 'second touch within 60 s writes nothing');
        $this->assertSame($first['last_used_at'], $this->rawRow($id)['last_used_at']);
        $this->offset = 61;
        $this->api->touch_last_used($id, str_repeat('c', 60));
        $third = $this->rawRow($id);
        $this->assertSame(str_repeat('c', 40), $third['last_client']);
        $this->assertNotSame($first['last_used_at'], $third['last_used_at']);
    }

    public function testIssueValidatesScopesAndRules(): void
    {
        $cases = [
            'public scope' => [['scopes' => ['public']], 'scopes'],
            'unknown scope' => [['scopes' => ['nope:read']], 'scopes'],
            'publishable admin:read' => [['key_type' => 'publishable', 'scopes' => ['admin:read']], 'scopes'],
            'publishable idp' => [['key_type' => 'publishable', 'scopes' => ['idp:integration']], 'scopes'],
            'admin scope, non-admin owner' => [['scopes' => ['admin:read']], 'scopes'],
            'no owner' => [['owner_mundane_id' => 0], 'owner_mundane_id'],
            'unknown owner' => [['owner_mundane_id' => 2000000000], 'owner_mundane_id'],
            'no name' => [['name' => ' '], 'name'],
            'bad type' => [['key_type' => 'master'], 'key_type'],
            'bad ip' => [['allowed_ips' => ['300.1.1.1']], 'allowed_ips'],
            'past expiry' => [['expires_at' => '2001-01-01 00:00:00'], 'expires_at'],
        ];
        foreach ($cases as $label => [$o, $field]) {
            $r = $this->api->issue_key($this->spec($o), $this->admin);
            $this->assertFalse($r['ok'], $label);
            $this->assertSame($field, $r['field'] ?? null, $label);
        }
        $this->assertFalse($this->api->issue_key($this->spec(['acts_as_owner' => true, 'allowed_ips' => ['10.0.0.0/8'], 'expires_at' => gmdate('Y-m-d H:i:s', time() + 3600)]), $this->admin)['ok']);
    }

    /**
     * CL-P3D item 4 (W-24 gate note): an idp:integration key links players to IdP accounts, so it needs an ORK admin owner and
     * at least one allowed IP range, at creation and for as long as it holds the scope.
     */
    public function testAnIdpIntegrationKeyNeedsAnAdminOwnerAndAllowedIps(): void
    {
        $idp = ['scopes' => ['idp:integration'], 'allowed_ips' => ['203.0.113.0/24']];
        $r = $this->api->issue_key($this->spec(['owner_mundane_id' => $this->owner] + $idp), $this->admin);
        $this->assertFalse($r['ok'], 'a non-admin owner');
        $this->assertSame('scopes', $r['field'] ?? null);
        $r = $this->api->issue_key($this->spec(['owner_mundane_id' => $this->admin, 'scopes' => ['idp:integration']]), $this->admin);
        $this->assertFalse($r['ok'], 'no allowed IPs');
        $this->assertSame('allowed_ips', $r['field'] ?? null);

        $ok = $this->issue(['owner_mundane_id' => $this->admin] + $idp);
        $id = (int) $ok['record']['api_key_id'];
        $u = $this->api->update_key($id, ['allowed_ips' => []], $this->admin);
        $this->assertFalse($u['ok'], 'the IP restriction cannot be removed while the key holds the scope');
        $this->assertSame('allowed_ips', $u['field'] ?? null);
        $this->assertTrue($this->api->update_key($id, ['allowed_ips' => ['203.0.113.0/25']], $this->admin)['ok'], 'narrowing is fine');
        // An ordinary key of a non-admin owner cannot gain the scope either.
        $plain = $this->issue();
        $g = $this->api->update_key((int) $plain['record']['api_key_id'], ['scopes' => ['players:read', 'idp:integration'], 'allowed_ips' => ['203.0.113.0/24']], $this->admin);
        $this->assertFalse($g['ok']);
        $this->assertSame('scopes', $g['field'] ?? null);
        // Rotation keeps the rule (the successor is validated as a new key of the same owner).
        $rot = $this->api->rotate_key($id, 0, $this->admin);
        $this->assertTrue($rot['ok'], json_encode($rot));
        $this->kf->track($rot['record']['api_key_id']);
    }

    /**
     * "at least one allowed IP range" is not met by a range that covers the internet. An idp:integration key's
     * every range must be no wider than ApiKey::IDP_MIN_PREFIX_V4 (IPv4) / IDP_MIN_PREFIX_V6 (IPv6).
     */
    public function testAnIdpIntegrationKeyRefusesOverWideIpRanges(): void
    {
        foreach (['0.0.0.0/0', '::/0', '10.0.0.0/8', '172.16.0.0/15', '2001:db8::/32', '2001:db8::/47'] as $wide) {
            $r = $this->api->issue_key($this->spec(['owner_mundane_id' => $this->admin, 'scopes' => ['idp:integration'], 'allowed_ips' => ['203.0.113.0/24', $wide]]), $this->admin);
            $this->assertFalse($r['ok'], $wide);
            $this->assertSame('allowed_ips', $r['field'] ?? null, $wide);
        }
        $ok = $this->issue(['owner_mundane_id' => $this->admin, 'scopes' => ['idp:integration'], 'allowed_ips' => ['172.16.0.0/16', '2001:db8::/48', '203.0.113.7']]);
        $id = (int) $ok['record']['api_key_id'];
        $u = $this->api->update_key($id, ['allowed_ips' => ['0.0.0.0/0']], $this->admin);
        $this->assertFalse($u['ok'], 'cannot widen to the internet on update');
        $this->assertSame('allowed_ips', $u['field'] ?? null);
        // A key without the scope may still use a wide range.
        $this->issue(['allowed_ips' => ['0.0.0.0/0']]);
        // The request-time rule (PrincipalFactory) names the same scope.
        $this->assertSame(ApiKey::IDP_SCOPE, \Ork\Api\Auth\PrincipalFactory::IDP_SCOPE);
    }

    public function testAdminScopeNeedsAdminOwner(): void
    {
        $r = $this->api->issue_key($this->spec(['owner_mundane_id' => $this->admin, 'scopes' => ['admin:read', 'admin:write']]), $this->admin);
        $this->assertTrue($r['ok'], json_encode($r));
        $this->kf->track($r['record']['api_key_id']);
    }

    public function testRealAuthorizationGateRefusesNonAdminOwner(): void
    {
        $real = new ApiKey(fn () => time());
        $r = $real->issue_key($this->spec(['scopes' => ['admin:read']]), $this->admin);
        $this->assertFalse($r['ok']);
        $this->assertSame('scopes', $r['field']);
    }

    public function testRestrictedOwnerCannotBeIssuedAKey(): void
    {
        foreach ([['penalty_box' => 1], ['suspended' => 1, 'suspended_until' => null], ['is_legend' => 1]] as $state) {
            $p = $this->pf->player($state);
            $r = $this->api->issue_key($this->spec(['owner_mundane_id' => $p]), $this->admin);
            $this->assertFalse($r['ok'], json_encode($state));
            $this->assertSame('owner_restricted', $r['error']);
        }
    }

    public function testListKeysFiltersAndPages(): void
    {
        $tag = bin2hex(random_bytes(4)); // unique: the `q` search below is global, and aborted runs can leave rows behind
        $a = $this->issue(['name' => "LK one $tag"]);
        $b = $this->issue(['name' => "LK two $tag", 'key_type' => 'publishable']);
        $all = $this->api->list_keys(['owner_id' => $this->owner], 10, 0);
        $this->assertSame([$a['record']['api_key_id'], $b['record']['api_key_id']], array_column($all, 'api_key_id'));
        $this->assertSame('active', $all[0]['state']);
        $this->assertArrayNotHasKey('secret_hash', $all[0]);
        $page = $this->api->list_keys(['owner_id' => $this->owner], 10, $a['record']['api_key_id']);
        $this->assertSame([$b['record']['api_key_id']], array_column($page, 'api_key_id'));
        $pub = $this->api->list_keys(['owner_id' => $this->owner, 'key_type' => 'publishable'], 10, 0);
        $this->assertSame([$b['record']['api_key_id']], array_column($pub, 'api_key_id'));
        $this->assertCount(1, $this->api->list_keys(['q' => "LK two $tag"], 10, 0));
    }

    // ---- acting keys ------------------------------------------------------

    public function testRequestCreatesPendingRowWithoutSecret(): void
    {
        $r = $this->request();
        $this->assertTrue($r['ok'], json_encode($r));
        $this->assertArrayNotHasKey('key', $r);
        $this->assertSame('pending', $r['record']['status']);
        $this->assertTrue($r['record']['acts_as_owner']);
        $id = $r['record']['api_key_id'];
        $row = $this->rawRow($id);
        $this->assertSame('', $row['secret_hash']);
        $this->assertSame(ORK_API_KEY_PEPPER_VERSION, (int)$row['hash_version']);
        $this->assertSame($this->admin, (int)$row['created_by']);
        $this->assertSame(['key.requested'], $this->events($id));
        // nothing presented for its prefix verifies
        $p = $r['record']['key_prefix'];
        $this->assertNull($this->api->verify_key('ork_sk_live_' . $p . '_' . str_repeat('a', 32)));
        $this->assertNull($this->api->verify_key('ork_sk_live_' . $p . '_' . hash('sha256', '')));
    }

    public function testRequestValidation(): void
    {
        $in30 = gmdate('Y-m-d H:i:s', $this->now() + 30 * 86400);
        $cases = [
            'publishable' => [['key_type' => 'publishable'], 'key_type'],
            'no ips' => [['allowed_ips' => []], 'allowed_ips'],
            'no expiry' => [['expires_at' => null], 'expires_at'],
            'expiry beyond 365 days' => [['expires_at' => gmdate('Y-m-d H:i:s', $this->now() + 366 * 86400)], 'expires_at'],
            'admin:write' => [['owner_mundane_id' => $this->admin, 'scopes' => ['admin:write'], 'expires_at' => $in30], 'scopes'],
        ];
        foreach ($cases as $label => [$o, $field]) {
            $r = $this->request($o);
            $this->assertFalse($r['ok'], $label);
            $this->assertSame($field, $r['field'] ?? null, $label);
        }
        $ok = $this->request(['expires_at' => gmdate('Y-m-d H:i:s', $this->now() + 365 * 86400 - 60)]);
        $this->assertTrue($ok['ok'], json_encode($ok));
    }

    public function testOnlyTheOwnerConfirmsAndGetsTheKeyOnce(): void
    {
        $id = $this->request()['record']['api_key_id'];
        foreach ([$this->admin, 0, $this->pf->player()] as $other) {
            $r = $this->api->confirm_owner_key($id, $other);
            $this->assertFalse($r['ok']);
            $this->assertSame('forbidden', $r['error']);
        }
        $this->assertSame('pending', $this->api->find_by_id($id)['status']);

        $r = $this->api->confirm_owner_key($id, $this->owner);
        $this->assertTrue($r['ok'], json_encode($r));
        $this->assertSame('active', $r['record']['status']);
        $this->assertNotNull($r['record']['owner_confirmed_at']);
        $this->assertStringStartsWith('ork_sk_live_' . $r['record']['key_prefix'] . '_', $r['key']);
        $this->assertSame(['key.requested', 'key.owner_confirmed'], $this->events($id));
        $v = $this->api->verify_key($r['key']);
        $this->assertSame('active', $v['state']);
        $this->assertTrue($v['acts_as_owner']);
        $this->assertSame(ApiKey::hash_key($r['key']), $this->rawRow($id)['secret_hash']);
        // a second confirmation is refused and mints nothing
        $again = $this->api->confirm_owner_key($id, $this->owner);
        $this->assertFalse($again['ok']);
        $this->assertArrayNotHasKey('key', $again);
        $this->assertSame(ApiKey::hash_key($r['key']), $this->rawRow($id)['secret_hash']);
    }

    public function testConfirmationAfterSevenDaysFails(): void
    {
        $id = $this->request()['record']['api_key_id'];
        $this->offset = 6 * 86400 + 3600;
        $this->assertTrue($this->makeApi()->confirm_owner_key($id, $this->owner)['ok'], 'day 6 still confirms');

        $this->offset = 0;
        $id2 = $this->request()['record']['api_key_id'];
        $this->offset = 8 * 86400;
        $api = $this->makeApi();
        $r = $api->confirm_owner_key($id2, $this->owner);
        $this->assertFalse($r['ok']);
        $this->assertSame('', $this->rawRow($id2)['secret_hash']);
    }

    public function testConfirmationByRestrictedOwnerFails(): void
    {
        $owner = $this->pf->player();
        $id = $this->request(['owner_mundane_id' => $owner])['record']['api_key_id'];
        $this->pf->updatePlayer($owner, ['penalty_box' => 1]);
        $r = $this->api->confirm_owner_key($id, $owner);
        $this->assertFalse($r['ok']);
        $this->assertSame('owner_restricted', $r['error']);
        $this->assertSame('pending', $this->api->find_by_id($id)['status']);
        $this->assertSame('', $this->rawRow($id)['secret_hash']);
    }

    public function testDeclinedOrLapsedRequestsCanNeverBeConfirmed(): void
    {
        $id = $this->request()['record']['api_key_id'];
        $this->assertFalse($this->api->decline_owner_key($id, $this->admin, 'no')['ok'], 'only the owner declines');
        $d = $this->api->decline_owner_key($id, $this->owner, 'not mine');
        $this->assertTrue($d['ok']);
        $this->assertSame('revoked', $d['record']['status']);
        $this->assertSame('not mine', $d['record']['status_reason']);
        $this->assertSame($this->owner, $d['record']['revoked_by']);
        $this->assertFalse($this->api->confirm_owner_key($id, $this->owner)['ok']);
        $this->assertSame('', $this->rawRow($id)['secret_hash']);
        $this->assertSame(['key.requested', 'key.owner_declined'], $this->events($id));

        $lapsed = $this->request()['record']['api_key_id'];
        $this->offset = 8 * 86400;
        $api = $this->makeApi();
        $this->assertGreaterThanOrEqual(1, $api->expire_pending_requests(7));
        $row = $api->find_by_id($lapsed);
        $this->assertSame('revoked', $row['status']);
        $this->assertSame('request_expired', $row['status_reason']);
        $this->offset = 0;
        $this->assertFalse($this->makeApi()->confirm_owner_key($lapsed, $this->owner)['ok']);
        $this->assertContains('key.request_expired', $this->events($lapsed));
    }

    public function testExpirePendingLeavesYoungRequestsAndActiveKeys(): void
    {
        $young = $this->request()['record']['api_key_id'];
        $active = $this->issue()['record']['api_key_id'];
        $this->api->expire_pending_requests(7);
        $this->assertSame('pending', $this->api->find_by_id($young)['status']);
        $this->assertSame('active', $this->api->find_by_id($active)['status']);
    }

    public function testListOwnerKeysShowsPendingAndActiveActingKeysWithRequester(): void
    {
        $pending = $this->request()['record']['api_key_id'];
        $active = $this->request(['name' => 'second'])['record']['api_key_id'];
        $this->api->confirm_owner_key($active, $this->owner);
        $declined = $this->request(['name' => 'third'])['record']['api_key_id'];
        $this->api->decline_owner_key($declined, $this->owner, '');
        $this->issue(); // not acting
        $list = $this->api->list_owner_keys($this->owner);
        $this->assertSame([$pending, $active], array_column($list, 'api_key_id'));
        $this->assertSame($this->admin, $list[0]['created_by']);
        $persona = $this->pdo->query('SELECT persona FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ' . $this->admin)->fetchColumn();
        $this->assertSame($persona, $list[0]['created_by_persona']);
        $this->assertSame('pending', $list[0]['state']);
        $this->assertSame('active', $list[1]['state']);
        $this->assertArrayNotHasKey('secret_hash', $list[1]);
        $this->assertSame([], $this->api->list_owner_keys($this->admin));
    }

    // ---- update, status, rotation -----------------------------------------

    public function testActingKeyAcceptsOnlyNarrowingChanges(): void
    {
        $r = $this->request(['scopes' => ['players:read', 'attendance:read'], 'allowed_ips' => ['203.0.113.0/24', '198.51.100.0/24']]);
        $id = $r['record']['api_key_id'];
        $this->api->confirm_owner_key($id, $this->owner);
        $exp = $this->api->find_by_id($id)['expires_at'];

        $widen = [
            'more scopes' => ['scopes' => ['players:read', 'attendance:read', 'awards:write']],
            'more ips' => ['allowed_ips' => ['203.0.113.0/24', '198.51.100.0/24', '192.0.2.0/24']],
            'no ips' => ['allowed_ips' => []],
            'later expiry' => ['expires_at' => gmdate('Y-m-d H:i:s', $this->ts($exp) + 86400)],
            'no expiry' => ['expires_at' => null],
            'admin:write' => ['scopes' => ['admin:write']],
            'type' => ['key_type' => 'publishable'],
            'owner' => ['owner_mundane_id' => $this->admin],
        ];
        foreach ($widen as $label => $c) {
            $res = $this->api->update_key($id, $c, $this->admin);
            $this->assertFalse($res['ok'], $label);
        }
        $this->assertSame(['players:read', 'attendance:read'], $this->api->find_by_id($id)['scopes']);

        $narrow = $this->api->update_key($id, [
            'scopes' => ['players:read'], 'allowed_ips' => ['203.0.113.0/24'],
            'expires_at' => gmdate('Y-m-d H:i:s', $this->ts($exp) - 86400), 'name' => 'renamed',
        ], $this->admin);
        $this->assertTrue($narrow['ok'], json_encode($narrow));
        $this->assertSame(['players:read'], $narrow['record']['scopes']);
        $this->assertSame(['203.0.113.0/24'], $narrow['record']['allowed_ips']);
        $this->assertSame('renamed', $narrow['record']['name']);
        $this->assertContains('key.updated', $this->events($id));
    }

    public function testOrdinaryKeyUpdateAllowsWideningButValidates(): void
    {
        $r = $this->issue(['key_type' => 'publishable']);
        $id = $r['record']['api_key_id'];
        $u = $this->api->update_key($id, ['scopes' => ['players:read', 'account'], 'allowed_origins' => ['https://example.org'], 'expires_at' => gmdate('Y-m-d H:i:s', time() + 3600)], $this->admin);
        $this->assertTrue($u['ok'], json_encode($u));
        $this->assertSame(['https://example.org'], $u['record']['allowed_origins']);
        $this->assertFalse($this->api->update_key($id, ['scopes' => ['admin:read']], $this->admin)['ok'], 'publishable cannot hold admin:read');
        $this->assertFalse($this->api->update_key($id, ['scopes' => ['public']], $this->admin)['ok']);
        $this->assertFalse($this->api->update_key($id, ['status' => 'revoked'], $this->admin)['ok']);
        $this->assertFalse($this->api->update_key(2000000000, ['name' => 'x'], $this->admin)['ok']);
        // an unchanged update writes no audit row
        $n = count($this->events($id));
        $this->assertTrue($this->api->update_key($id, ['name' => $u['record']['name']], $this->admin)['ok']);
        $this->assertCount($n, $this->events($id));
    }

    private function ts(string $s): int
    {
        return (int)strtotime($s . ' UTC');
    }

    public function testSetStatusTransitionsAndAudit(): void
    {
        $r = $this->issue();
        $id = $r['record']['api_key_id'];
        $this->assertTrue($this->api->set_status($id, 'suspended', 'investigating', $this->admin)['ok']);
        $this->assertSame('suspended', $this->api->verify_key($r['key'])['state']);
        $this->assertTrue($this->api->set_status($id, 'active', 'cleared', $this->admin)['ok']);
        $this->assertSame('active', $this->api->verify_key($r['key'])['state']);
        $rev = $this->api->set_status($id, 'revoked', 'leaked', $this->owner);
        $this->assertTrue($rev['ok']);
        $this->assertSame('leaked', $rev['record']['status_reason']);
        $this->assertSame($this->owner, $rev['record']['revoked_by']);
        $this->assertNotNull($rev['record']['revoked_at']);
        $this->assertFalse($this->api->set_status($id, 'active', 'again', $this->admin)['ok'], 'revoked is final');
        $this->assertFalse($this->api->set_status($id, 'pending', '', $this->admin)['ok']);
        $this->assertSame(['key.issued', 'key.suspended', 'key.resumed', 'key.revoked'], $this->events($id));
        $detail = json_decode((string)$this->pdo->query('SELECT detail FROM ' . DB_PREFIX . 'api_audit WHERE event = \'key.revoked\' AND api_key_id = ' . $id)->fetchColumn(), true);
        $this->assertSame('owner', $detail['revoked_by_role']);
    }

    public function testPendingRequestCannotBeResumedOnlyRevoked(): void
    {
        $id = $this->request()['record']['api_key_id'];
        $this->assertFalse($this->api->set_status($id, 'active', '', $this->admin)['ok']);
        $this->assertTrue($this->api->set_status($id, 'revoked', 'withdrawn', $this->admin)['ok']);
    }

    public function testRotateRejectsGraceOutsideZeroToThirty(): void
    {
        $id = $this->issue()['record']['api_key_id'];
        foreach ([31, -1, 100] as $g) {
            $this->assertFalse($this->api->rotate_key($id, $g, $this->admin)['ok'], "grace $g");
        }
        $this->assertSame('active', $this->api->find_by_id($id)['status']);
        $this->assertNull($this->api->find_by_id($id)['expires_at']);
    }

    public function testRotateOrdinaryKeyCopiesSettingsAndGracesOldKey(): void
    {
        $old = $this->issue(['scopes' => ['players:read', 'account'], 'allowed_ips' => ['203.0.113.0/24'], 'rate_per_minute' => 42, 'name' => 'Rotator']);
        $oldId = $old['record']['api_key_id'];
        $new = $this->api->rotate_key($oldId, 7, $this->admin);
        $this->assertTrue($new['ok'], json_encode($new));
        $this->kf->track($new['record']['api_key_id']);
        $this->assertNotSame($old['key'], $new['key']);
        $this->assertSame($oldId, $new['record']['rotated_from_id']);
        $this->assertSame(['players:read', 'account'], $new['record']['scopes']);
        $this->assertSame(42, $new['record']['rate_per_minute']);
        $this->assertSame('Rotator', $new['record']['name']);
        $this->assertSame('active', $this->api->verify_key($new['key'])['state']);
        $prev = $this->api->find_by_id($oldId);
        $delta = $this->ts($prev['expires_at']) - time();
        $this->assertEqualsWithDelta(7 * 86400, $delta, 5);
        $this->assertSame('active', $this->api->verify_key($old['key'])['state'], 'old key works during grace');
        $this->offset = 8 * 86400;
        $this->assertSame('expired', $this->makeApi()->verify_key($old['key'])['state']);
        $this->assertContains('key.rotated', $this->events($oldId));
        $this->assertArrayNotHasKey('secret_hash', $new['record']);
    }

    public function testAKeyIsRotatedOnlyOnce(): void
    {
        $id = $this->issue()['record']['api_key_id'];
        $first = $this->api->rotate_key($id, 7, $this->admin);
        $this->kf->track($first['record']['api_key_id']);
        $this->assertNull($first['record']['expires_at']);
        $this->assertSame('conflict', $this->api->rotate_key($id, 7, $this->admin)['error']);
        $next = $this->api->rotate_key($first['record']['api_key_id'], 7, $this->admin);
        $this->assertTrue($next['ok'], json_encode($next));
        $this->kf->track($next['record']['api_key_id']);
        $this->assertNull($next['record']['expires_at'], 'the successor carries the real expiry on');
    }

    public function testRotateKeepsAnEarlierOldExpiry(): void
    {
        $soon = gmdate('Y-m-d H:i:s', time() + 3600);
        $old = $this->issue(['expires_at' => $soon]);
        $new = $this->api->rotate_key($old['record']['api_key_id'], 10, $this->admin);
        $this->kf->track($new['record']['api_key_id']);
        $this->assertSame($soon, $this->api->find_by_id($old['record']['api_key_id'])['expires_at']);
    }

    public function testAnExpiredOrdinaryKeyCannotBeRotated(): void
    {
        $id = $this->issue(['expires_at' => gmdate('Y-m-d H:i:s', time() + 3600)])['record']['api_key_id'];
        $this->offset = 7200;
        $r = $this->makeApi()->rotate_key($id, 0, $this->admin);
        $this->assertFalse($r['ok']);
        $this->assertSame('conflict', $r['error']);
        $n = $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'api_key WHERE rotated_from_id = ' . $id)->fetchColumn();
        $this->assertSame(0, (int)$n);
    }

    public function testRotatingAnActingKeyNearItsExpiryGivesTheSuccessorAFreshOne(): void
    {
        $r = $this->request(['expires_at' => gmdate('Y-m-d H:i:s', time() + 2 * 86400)]);
        $this->assertTrue($this->api->confirm_owner_key($r['record']['api_key_id'], $this->owner)['ok']);
        $rot = $this->api->rotate_key($r['record']['api_key_id'], 0, $this->admin);
        $this->assertTrue($rot['ok'], json_encode($rot));
        $this->kf->track($rot['record']['api_key_id']);
        $this->assertEqualsWithDelta(ApiKey::ACTING_MAX_DAYS * 86400, $this->ts($rot['record']['expires_at']) - time(), 5);
    }

    public function testARequestWhoseExpiryHasPassedCannotBeConfirmed(): void
    {
        $id = $this->request(['expires_at' => gmdate('Y-m-d H:i:s', time() + 3600)])['record']['api_key_id'];
        $this->offset = 7200;
        $r = $this->makeApi()->confirm_owner_key($id, $this->owner);
        $this->assertFalse($r['ok']);
        $this->assertSame('conflict', $r['error']);
        $this->assertSame('pending', $this->api->find_by_id($id)['status']);
    }

    public function testMergingTheOwnerMovesKeysAndRevokesActingOnes(): void
    {
        $plain = $this->issue();
        $acting = $this->request()['record']['api_key_id'];
        $this->assertTrue($this->api->confirm_owner_key($acting, $this->owner)['ok']);
        $this->api->merge_owner($this->owner, $this->admin, $this->admin);
        $kept = $this->api->find_by_id($plain['record']['api_key_id']);
        $this->assertSame([$this->admin, 'active'], [$kept['owner_mundane_id'], $kept['status']]);
        $this->assertSame('active', $this->makeApi()->verify_key($plain['key'])['state']);
        $gone = $this->api->find_by_id($acting);
        $this->assertSame([$this->admin, 'revoked'], [$gone['owner_mundane_id'], $gone['status']]);
    }

    public function testMergingTheOwnerRevokesAKeyWithAdminHeldScopes(): void
    {
        $k = $this->issue();
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'api_key SET scopes = ? WHERE api_key_id = ?')->execute(['["public","idp:integration"]', $k['record']['api_key_id']]);
        $this->api->merge_owner($this->owner, $this->admin, $this->admin);
        $this->assertSame('revoked', $this->api->find_by_id($k['record']['api_key_id'])['status']);
    }

    public function testAMergeStopsWhenAnActingKeyCannotBeRevoked(): void
    {
        $id = $this->request()['record']['api_key_id'];
        $this->assertTrue($this->api->confirm_owner_key($id, $this->owner)['ok']);
        $api = new class () extends ApiKey {
            public function set_status(int $id, string $status, string $reason, int $actor_id): array
            {
                return ['ok' => false, 'error' => 'conflict'];
            }
        };
        try {
            $api->merge_owner($this->owner, $this->admin, $this->admin);
            $this->fail('the merge went on');
        } catch (RuntimeException $e) {
            $this->assertSame($this->owner, $this->api->find_by_id($id)['owner_mundane_id']);
        }
    }

    public function testRotatingActingKeyLeavesOldWorkingUntilSuccessorConfirmed(): void
    {
        $r = $this->request();
        $oldId = $r['record']['api_key_id'];
        $oldKey = $this->api->confirm_owner_key($oldId, $this->owner)['key'];

        $rot = $this->api->rotate_key($oldId, 5, $this->admin);
        $this->assertTrue($rot['ok'], json_encode($rot));
        $this->assertArrayNotHasKey('key', $rot);
        $this->kf->track($rot['record']['api_key_id']);
        $succ = $rot['record'];
        $this->assertSame('pending', $succ['status']);
        $this->assertSame($oldId, $succ['rotated_from_id']);
        $this->assertSame(5, $succ['rotation_grace_days']);
        $this->assertSame('active', $this->api->verify_key($oldKey)['state']);
        $before = $this->api->find_by_id($oldId)['expires_at'];

        $this->assertFalse($this->api->rotate_key($oldId, 5, $this->admin)['ok'], 'one pending successor at a time');
        $this->assertSame($before, $this->api->find_by_id($oldId)['expires_at'], 'grace has not started');

        $conf = $this->api->confirm_owner_key($succ['api_key_id'], $this->owner);
        $this->assertTrue($conf['ok'], json_encode($conf));
        $prev = $this->api->find_by_id($oldId);
        $this->assertEqualsWithDelta(5 * 86400, $this->ts($prev['expires_at']) - time(), 5);
        $this->assertSame('active', $this->api->verify_key($oldKey)['state'], 'still within grace');
        $this->assertSame('active', $this->api->verify_key($conf['key'])['state']);
        $this->offset = 6 * 86400;
        $this->assertSame('expired', $this->makeApi()->verify_key($oldKey)['state']);
    }

    public function testRotateRefusesNonActiveKeys(): void
    {
        $id = $this->issue()['record']['api_key_id'];
        $this->api->set_status($id, 'revoked', 'x', $this->admin);
        $this->assertFalse($this->api->rotate_key($id, 0, $this->admin)['ok']);
        $this->assertFalse($this->api->rotate_key(2000000000, 0, $this->admin)['ok']);
    }

    // ---- guarded transitions, checked writes, transactions ------

    private function faulty(): ApiKeyFaultInjecting
    {
        return new ApiKeyFaultInjecting(fn () => time() + $this->offset, fn (int $id) => in_array($id, $this->admins, true));
    }

    public function testRevokedIsTerminalAndResumeConflicts(): void
    {
        $r = $this->issue();
        $id = $r['record']['api_key_id'];
        $this->assertTrue($this->api->set_status($id, 'revoked', 'leaked', $this->admin)['ok']);
        foreach (['active', 'suspended'] as $to) {
            $res = $this->api->set_status($id, $to, 'again', $this->admin);
            $this->assertFalse($res['ok']);
            $this->assertSame('conflict', $res['error']);
        }
        $this->assertSame('revoked', $this->api->verify_key($r['key'])['state']);
        $this->assertSame(['key.issued', 'key.revoked'], $this->events($id));
    }

    public function testSetStatusLosingARaceIsAConflictWithNoAuditRow(): void
    {
        $r = $this->issue();
        $id = $r['record']['api_key_id'];
        $this->api->set_status($id, 'suspended', 's', $this->admin);
        $api = $this->faulty();
        // between the read (suspended) and the write, another request revokes the key
        $api->hook = function (string $sql) use ($id) {
            $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'api_key SET status = \'revoked\' WHERE api_key_id = ?')->execute([$id]);
            return null;
        };
        $res = $api->set_status($id, 'active', 'resume', $this->admin);
        $this->assertFalse($res['ok']);
        $this->assertSame('conflict', $res['error']);
        $this->assertSame('revoked', $this->rawRow($id)['status'], 'a revoked key is not resurrected');
        $this->assertSame(['key.issued', 'key.suspended'], $this->events($id));
    }

    public function testFailedWritesReturnErrorsAndWriteNoAudit(): void
    {
        $r = $this->issue();
        $id = $r['record']['api_key_id'];
        $api = $this->faulty();
        $api->hook = fn (string $sql) => 'fail';
        $res = $api->set_status($id, 'revoked', 'x', $this->admin);
        $this->assertFalse($res['ok']);
        $this->assertSame('internal_error', $res['error']);
        $res = $api->update_key($id, ['name' => 'changed'], $this->admin);
        $this->assertFalse($res['ok']);
        $this->assertSame('internal_error', $res['error']);
        $this->assertSame('active', $this->rawRow($id)['status']);
        $this->assertSame(['key.issued'], $this->events($id));

        $req = $this->request()['record']['api_key_id'];
        $this->assertFalse($api->decline_owner_key($req, $this->owner, 'no')['ok']);
        $this->assertSame('pending', $this->rawRow($req)['status']);
        $this->assertSame(['key.requested'], $this->events($req));
    }

    public function testDeclineLosingToConfirmIsAConflict(): void
    {
        $id = $this->request()['record']['api_key_id'];
        $api = $this->faulty();
        $api->hook = function (string $sql) use ($id) {
            $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'api_key SET status = \'active\' WHERE api_key_id = ?')->execute([$id]);
            return null;
        };
        $res = $api->decline_owner_key($id, $this->owner, 'late');
        $this->assertFalse($res['ok']);
        $this->assertSame('conflict', $res['error']);
        $this->assertSame(['key.requested'], $this->events($id));
    }

    public function testConfirmRollsBackWhenPredecessorGraceFails(): void
    {
        $oldId = $this->request()['record']['api_key_id'];
        $this->api->confirm_owner_key($oldId, $this->owner);
        $succ = $this->api->rotate_key($oldId, 5, $this->admin)['record']['api_key_id'];
        $this->kf->track($succ);
        $oldExpiry = $this->rawRow($oldId)['expires_at'];

        $api = $this->faulty();
        $api->hook = fn (string $sql) => strpos($sql, 'SET expires_at') !== false ? 'fail' : null;
        $res = $api->confirm_owner_key($succ, $this->owner);
        $this->assertFalse($res['ok']);
        $this->assertArrayNotHasKey('key', $res);
        $row = $this->rawRow($succ);
        $this->assertSame('pending', $row['status'], 'successor activation rolled back');
        $this->assertSame('', $row['secret_hash']);
        $this->assertNull($row['owner_confirmed_at']);
        $this->assertSame($oldExpiry, $this->rawRow($oldId)['expires_at']);
        $this->assertNotContains('key.owner_confirmed', $this->events($succ));

        // and it succeeds once the failure is gone
        $this->assertTrue($this->api->confirm_owner_key($succ, $this->owner)['ok']);
    }

    public function testRotateRollsBackWhenOldKeyUpdateFails(): void
    {
        $old = $this->issue();
        $oldId = $old['record']['api_key_id'];
        $api = $this->faulty();
        $api->hook = fn (string $sql) => strpos($sql, 'SET expires_at') !== false ? 'fail' : null;
        $res = $api->rotate_key($oldId, 3, $this->admin);
        $this->assertFalse($res['ok']);
        $this->assertArrayNotHasKey('key', $res);
        $n = $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'api_key WHERE rotated_from_id = ' . $oldId)->fetchColumn();
        $this->assertSame(0, (int)$n, 'no successor row survives');
        $this->assertNull($this->rawRow($oldId)['expires_at']);
        $this->assertSame(['key.issued'], $this->events($oldId));
    }

    // ---- F-30 hardening: G-09 (to_record), G-10 to G-14 ----------------------------

    public function testParseKeyRefusesATrailingNewline(): void   // G-10
    {
        $g = ApiKey::generate_key('secret', 'test');
        $this->assertNotNull(ApiKey::parse_key($g['key']));
        $this->assertNull(ApiKey::parse_key($g['key'] . "\n"));
        $this->assertNull(ApiKey::parse_key($g['key'] . "\r\n"));
    }

    public function testGenerateKeyAcceptsAValidatedPrefixAndConfirmUsesIt(): void   // G-11
    {
        $g = ApiKey::generate_key('secret', 'live', 'abcdefABCDEF');
        $this->assertStringStartsWith('ork_sk_live_abcdefABCDEF_', $g['key']);
        $this->assertSame('abcdefABCDEF', $g['prefix']);
        foreach (['short', 'abcdefABCDE!', "abcdefABCDE\n", 'abcdefABCDEFG', ''] as $bad) {
            try {
                ApiKey::generate_key('secret', 'live', $bad);
                $this->fail('prefix "' . $bad . '" should be refused');
            } catch (\InvalidArgumentException $e) {
                $this->assertTrue(true);
            }
        }
        $r = $this->request();
        $c = $this->api->confirm_owner_key($r['record']['api_key_id'], $this->owner);
        $this->assertTrue($c['ok'], json_encode($c));
        $this->assertSame($r['record']['key_prefix'], ApiKey::parse_key($c['key'])['prefix']);
    }

    public function testRotatingAnActingKeyIsOneTransactionAndAConflictForTheSecondSubmit(): void   // G-12
    {
        $oldId = $this->request()['record']['api_key_id'];
        $this->api->confirm_owner_key($oldId, $this->owner);
        // a failed insert rolls the whole rotation back: no pending successor, old key untouched
        $api = $this->faulty();
        $api->hook = fn (string $sql) => strpos($sql, 'INSERT INTO') !== false ? 'fail' : null;
        $this->assertFalse($api->rotate_key($oldId, 3, $this->admin)['ok']);
        $n = $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'api_key WHERE rotated_from_id = ' . $oldId)->fetchColumn();
        $this->assertSame(0, (int)$n);
        $first = $this->api->rotate_key($oldId, 3, $this->admin);
        $this->assertTrue($first['ok'], json_encode($first));
        $this->kf->track($first['record']['api_key_id']);
        $second = $this->api->rotate_key($oldId, 3, $this->admin);
        $this->assertSame('conflict', $second['error'] ?? null);
        $n = $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'api_key WHERE rotated_from_id = ' . $oldId . " AND status = 'pending'")->fetchColumn();
        $this->assertSame(1, (int)$n);
        $this->assertContains('key.rotated', $this->events($oldId));
    }

    public function testUpdateKeyLosingAConcurrentEditIsAConflict(): void   // G-13
    {
        $id = $this->request(['scopes' => ['players:read', 'attendance:read']])['record']['api_key_id'];
        $api = $this->faulty();
        $pdo = $this->pdo;
        $api->hook = function (string $sql) use ($pdo, $id) {
            if (strpos($sql, 'SET scopes') !== false) {
                $pdo->exec('UPDATE ' . DB_PREFIX . 'api_key SET scopes = \'["attendance:read"]\' WHERE api_key_id = ' . (int)$id);
            }
            return null;
        };
        $r = $api->update_key($id, ['scopes' => ['players:read']], $this->admin);
        $this->assertFalse($r['ok']);
        $this->assertSame('conflict', $r['error']);
        $this->assertSame('["attendance:read"]', $this->rawRow($id)['scopes'], 'the other edit stands; ours did not re-add anything');
        $this->assertNotContains('key.updated', $this->events($id));
        // and an unraced edit still works
        $ok = $this->api->update_key($id, ['scopes' => ['attendance:read']], $this->admin);
        $this->assertTrue($ok['ok'] ?? false, json_encode($ok));
    }

    public function testPreviousPepperIsValidatedOutsideDevAndTest(): void   // G-14
    {
        $dev = ORK_API_DEV_PEPPER;
        $good = str_repeat('n', 40);
        foreach ([$dev, 'short', str_repeat('p', 31)] as $bad) {
            ApiKey::override_config_(['environment' => 'PROD', 'version' => 2, 'pepper' => $good, 'previous' => $bad, 'dev_pepper' => $dev]);
            try {
                ApiKey::hash_key('x', 1);
                $this->fail('previous pepper "' . $bad . '" must be treated as absent');
            } catch (\InvalidArgumentException $e) {
                $this->assertTrue(true);
            }
        }
        ApiKey::override_config_(['environment' => 'PROD', 'version' => 2, 'pepper' => $good, 'previous' => str_repeat('o', 40), 'dev_pepper' => $dev]);
        $this->assertSame(hash_hmac('sha256', 'x', str_repeat('o', 40)), ApiKey::hash_key('x', 1));
        ApiKey::override_config_(['environment' => 'DEV', 'version' => 2, 'pepper' => $good, 'previous' => $dev, 'dev_pepper' => $dev]);
        $this->assertSame(hash_hmac('sha256', 'x', $dev), ApiKey::hash_key('x', 1), 'dev and test keep the old behaviour');
    }

    public function testUndecodableAllowedIpsMeansDenyAll(): void   // G-09 (to_record half)
    {
        $id = $this->request()['record']['api_key_id'];
        foreach (['not json', '', '{"a":', '"str"'] as $bad) {
            $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'api_key SET allowed_ips = ? WHERE api_key_id = ?')->execute([$bad, $id]);
            $ips = $this->api->find_by_id($id)['allowed_ips'];
            $this->assertNotSame([], $ips, 'undecodable "' . $bad . '" must not read as "any address"');
            $this->assertCount(1, $ips);
            // no client address, including the unspecified and mapped forms, can match the sentinel
            foreach (['0.0.0.0', '::ffff:0.0.0.0', '::ffff:0:0', '::', '203.0.113.9', '2001:db8::1'] as $client) {
                $this->assertFalse(\Ork\Api\Auth\KeyAuthenticator::ipInCidr($client, $ips[0]), $client . ' vs ' . $ips[0]);
            }
        }
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'api_key SET allowed_ips = ? WHERE api_key_id = ?')->execute(['[]', $id]);
        $this->assertSame([], $this->api->find_by_id($id)['allowed_ips'], 'a stored empty list is still an empty list');
    }

    public function testRotatingACorruptActingKeyIsRefusedByValidation(): void
    {
        $id = $this->request()['record']['api_key_id'];
        $this->api->confirm_owner_key($id, $this->owner);
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'api_key SET allowed_ips = ? WHERE api_key_id = ?')->execute(['corrupt', $id]);
        $r = $this->api->rotate_key($id, 3, $this->admin);
        $this->assertFalse($r['ok']);
        $this->assertSame('validation_failed', $r['error']);
        $n = $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'api_key WHERE rotated_from_id = ' . $id)->fetchColumn();
        $this->assertSame(0, (int)$n, 'the sentinel is not copied into a successor');
    }

    public function testRotateRollsBackAndRethrowsOnAnException(): void   // G-12
    {
        $oldId = $this->request()['record']['api_key_id'];
        $this->api->confirm_owner_key($oldId, $this->owner);
        $api = $this->faulty();
        $api->hook = function (string $sql) {
            if (strpos($sql, 'INSERT INTO') !== false) {
                throw new RuntimeException('lock wait timeout');
            }
            return null;
        };
        try {
            $api->rotate_key($oldId, 3, $this->admin);
            $this->fail('the exception must propagate');
        } catch (RuntimeException $e) {
            $this->assertSame('lock wait timeout', $e->getMessage());
        }
        // the transaction was rolled back: the row lock is gone and a normal rotate succeeds
        $ok = $this->api->rotate_key($oldId, 3, $this->admin);
        $this->assertTrue($ok['ok'], json_encode($ok));
        $this->kf->track($ok['record']['api_key_id']);
    }
}

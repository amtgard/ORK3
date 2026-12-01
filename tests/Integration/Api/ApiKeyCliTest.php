<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/bin/api-key';

/** bin/api-key (F-21), driven in-process through api_key_cli_run. */
final class ApiKeyCliTest extends TestCase
{
    use ApiReleasesConnections;

    private ApiFactsFixture $pf;
    private PDO $pdo;
    private int $owner;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->pf = ApiFactsFixture::create();
        $this->pdo = new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8', DB_HOSTNAME, DB_PORT, DB_DATABASE),
            DB_USERNAME,
            DB_PASSWORD,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $this->owner = $this->pf->player();
    }

    protected function tearDown(): void
    {
        ApiKey::override_config_(null);
        if (isset($this->pdo)) {
            $ids = $this->pdo->prepare('SELECT api_key_id FROM ' . DB_PREFIX . 'api_key WHERE owner_mundane_id = ?');
            $ids->execute([$this->owner]);
            foreach ($ids->fetchAll(PDO::FETCH_COLUMN) as $id) {
                $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'api_audit WHERE api_key_id = ?')->execute([$id]);
                $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'api_key WHERE api_key_id = ?')->execute([$id]);
            }
            $this->pf->cleanup();
        }
    }

    /** @return array{0:int,1:string,2:string} exit code, stdout, stderr */
    private function cli(array $argv): array
    {
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        $code = api_key_cli_run($argv, $out, $err);
        rewind($out);
        rewind($err);
        return [$code, (string)stream_get_contents($out), (string)stream_get_contents($err)];
    }

    private function keyFrom(string $out): string
    {
        $this->assertSame(1, preg_match('/^KEY (ork_[a-z]{2}_[a-z]+_[0-9A-Za-z]{12}_[0-9A-Za-z]{32})$/m', $out, $m), $out);
        return $m[1];
    }

    private function acting(array $extra = []): array
    {
        return array_merge([
            'request-acting', '--name', 'bot', '--type', 'secret', '--owner', (string)$this->owner,
            '--scopes', 'account', '--ips', '203.0.113.0/24', '--expires', gmdate('Y-m-d', time() + 30 * 86400),
        ], $extra);
    }

    public function testIssuePrintsKeyThatVerifies(): void
    {
        [$code, $out] = $this->cli(['issue', '--name', 'dev', '--type', 'secret', '--owner', (string)$this->owner, '--scopes', 'account']);
        $this->assertSame(0, $code, $out);
        $key = $this->keyFrom($out);
        $rec = (new ApiKey())->verify_key($key);
        $this->assertNotNull($rec);
        $this->assertSame('active', $rec['state']);
        $this->assertSame(['account'], $rec['scopes']);
        $this->assertSame($this->owner, $rec['owner_mundane_id']);
        $this->assertSame(1, substr_count($out, $key), 'key printed exactly once');
    }

    public function testPublicScopeIsRefused(): void
    {
        [$code, $out, $err] = $this->cli(['issue', '--name', 'dev', '--type', 'secret', '--owner', (string)$this->owner, '--scopes', 'public,account']);
        $this->assertSame(API_KEY_CLI_EXIT['validation_failed'], $code);
        $this->assertStringContainsString('public', $err);
        $this->assertStringNotContainsString('ork_sk_', $out . $err);
    }

    public function testUnknownScopeAndRestrictedOwnerMapToCodes(): void
    {
        [$code, , $err] = $this->cli(['issue', '--name', 'dev', '--type', 'secret', '--owner', (string)$this->owner, '--scopes', 'nope:read']);
        $this->assertSame(API_KEY_CLI_EXIT['validation_failed'], $code);
        $this->assertStringContainsString('Unknown scope', $err);
        [$code, , $err] = $this->cli(['issue', '--name', 'dev', '--type', 'secret', '--owner', '999999999', '--scopes', 'account']);
        $this->assertSame(API_KEY_CLI_EXIT['validation_failed'], $code);
        $this->assertStringContainsString('owner', $err);
    }

    public function testIssueRefusesActsAsOwner(): void
    {
        [$code, $out, $err] = $this->cli(['issue', '--name', 'dev', '--type', 'secret', '--owner', (string)$this->owner, '--scopes', 'account', '--acts-as-owner']);
        $this->assertSame(API_KEY_CLI_EXIT['usage'], $code);
        $this->assertStringContainsString('request-acting', $err);
        $this->assertSame('', $out);
    }

    public function testRequestActingPrintsNoSecretAndRowIsPending(): void
    {
        [$code, $out] = $this->cli($this->acting());
        $this->assertSame(0, $code, $out);
        $this->assertStringNotContainsString('ork_sk_', $out);
        $this->assertStringNotContainsString('KEY ', $out);
        $this->assertSame(1, preg_match('/^request_id (\d+)$/m', $out, $m));
        $this->assertSame(1, preg_match('/^prefix ([0-9A-Za-z]{12})$/m', $out, $p));
        $row = (new ApiKey())->find_by_id((int)$m[1]);
        $this->assertSame('pending', $row['status']);
        $this->assertTrue($row['acts_as_owner']);
        $this->assertSame($p[1], $row['key_prefix']);
        $this->assertSame('', (string)$this->pdo->query('SELECT secret_hash FROM ' . DB_PREFIX . 'api_key WHERE api_key_id = ' . (int)$m[1])->fetchColumn());
    }

    public function testListShowsKeysWithoutMaterial(): void
    {
        [, $out] = $this->cli(['issue', '--name', 'listed', '--type', 'secret', '--owner', (string)$this->owner, '--scopes', 'account']);
        $key = $this->keyFrom($out);
        [$code, $list] = $this->cli(['list', '--owner', (string)$this->owner]);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('listed', $list);
        $this->assertStringNotContainsString($key, $list);
        $this->assertStringNotContainsString(substr($key, -32), $list);
    }

    public function testRotateIssuesSuccessorAndValidatesGrace(): void
    {
        [, $out] = $this->cli(['issue', '--name', 'rot', '--type', 'secret', '--owner', (string)$this->owner, '--scopes', 'account']);
        $old = $this->keyFrom($out);
        $id = (int)(new ApiKey())->verify_key($old)['api_key_id'];

        [$code, , $err] = $this->cli(['rotate', (string)$id, '--grace-days', '31']);
        $this->assertSame(API_KEY_CLI_EXIT['usage'], $code);

        [$code, $out] = $this->cli(['rotate', (string)$id, '--grace-days', '3']);
        $this->assertSame(0, $code, $out);
        $new = $this->keyFrom($out);
        $this->assertNotSame($old, $new);
        $this->assertNotNull((new ApiKey())->verify_key($new));
        $oldRec = (new ApiKey())->find_by_id($id);
        $this->assertNotNull($oldRec['expires_at']);
        $this->assertLessThanOrEqual(time() + 3 * 86400 + 5, strtotime($oldRec['expires_at'] . ' UTC'));

        [$code, , $err] = $this->cli(['rotate', '999999999']);
        $this->assertSame(API_KEY_CLI_EXIT['not_found'], $code);
    }

    public function testRotateOfActingKeyNeverRevealsKeyMaterial(): void
    {
        $pf = ApiKeyFixture::create();
        $seed = $pf->seedApiKey([
            'owner_mundane_id' => $this->owner, 'acts_as_owner' => 1, 'status' => 'active', 'scopes' => ['account'],
            'allowed_ips' => ['203.0.113.0/24'], 'expires_at' => gmdate('Y-m-d H:i:s', time() + 30 * 86400),
        ]);
        $id = (int)$seed['row']['api_key_id'];
        [$code, $out, $err] = $this->cli(['rotate', (string)$id]);
        $this->assertSame(0, $code, $out . $err);
        $this->assertStringNotContainsString('ork_sk_', $out . $err);
        $this->assertStringNotContainsString('KEY ', $out);
        $this->assertStringContainsString('pending', $out);
        $pf->cleanup();
    }

    public function testRevoke(): void
    {
        [, $out] = $this->cli(['issue', '--name', 'gone', '--type', 'secret', '--owner', (string)$this->owner, '--scopes', 'account']);
        $key = $this->keyFrom($out);
        $id = (int)(new ApiKey())->verify_key($key)['api_key_id'];
        [$code] = $this->cli(['revoke', (string)$id, '--reason', 'test']);
        $this->assertSame(0, $code);
        $this->assertSame('revoked', (new ApiKey())->verify_key($key)['state']);
        [$code] = $this->cli(['revoke', (string)$id]);
        $this->assertSame(API_KEY_CLI_EXIT['conflict'], $code);
    }

    public function testUsageErrors(): void
    {
        $this->assertSame(API_KEY_CLI_EXIT['usage'], $this->cli([])[0]);
        $this->assertSame(API_KEY_CLI_EXIT['usage'], $this->cli(['bogus'])[0]);
        $this->assertSame(API_KEY_CLI_EXIT['usage'], $this->cli(['issue', '--name', 'x', '--wat', '1'])[0]);
        $this->assertSame(API_KEY_CLI_EXIT['usage'], $this->cli(['issue', '--name', 'x'])[0]);
        $this->assertSame(API_KEY_CLI_EXIT['usage'], $this->cli(['revoke'])[0]);
    }

    public function testRefusesWithDevPepperOutsideDevAndTest(): void
    {
        $before = (int)$this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'api_key')->fetchColumn();
        ApiKey::override_config_(['environment' => '', 'pepper' => ORK_API_DEV_PEPPER, 'dev_pepper' => ORK_API_DEV_PEPPER]);
        [$code, $out, $err] = $this->cli(['issue', '--name', 'dev', '--type', 'secret', '--owner', (string)$this->owner, '--scopes', 'account']);
        $this->assertSame(API_KEY_CLI_EXIT['pepper_unavailable'], $code);
        $this->assertStringContainsString('pepper', $err);
        $this->assertSame('', $out);
        $this->assertSame($before, (int)$this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'api_key')->fetchColumn());
    }
}

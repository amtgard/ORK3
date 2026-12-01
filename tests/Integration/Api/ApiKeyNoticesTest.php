<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * F-30 G-03 / G-04: the domain notifies the owner of an acting key (so the CLI and the web
 * share it), and an owner still sees and can revoke a key an admin suspended.
 */
final class ApiKeyNoticesTest extends TestCase
{
    use ApiReleasesConnections;

    private ApiKeyFixture $kf;
    private ApiFactsFixture $pf;
    private PDO $pdo;
    private int $offset = 0;
    private int $owner;
    private int $admin;
    private ApiKey $api;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->kf = ApiKeyFixture::create();
        $this->pf = ApiFactsFixture::create();
        $this->pdo = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8', DB_HOSTNAME, DB_PORT, DB_DATABASE), DB_USERNAME, DB_PASSWORD, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->owner = $this->pf->player();
        $this->admin = $this->pf->player();
        $this->api = new ApiKey(fn () => time() + $this->offset, fn (int $id) => $id === $this->admin);
    }

    protected function tearDown(): void
    {
        if (!isset($this->kf)) {
            return;
        }
        foreach ([$this->owner, $this->admin] as $p) {
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'notification WHERE mundane_id = ' . (int)$p);
        }
        $this->kf->cleanup();
        $this->pf->cleanup();
    }

    /** @return list<string> */
    private function types(int $player): array
    {
        $st = $this->pdo->prepare('SELECT type FROM ' . DB_PREFIX . 'notification WHERE mundane_id = ? ORDER BY notification_id');
        $st->execute([$player]);
        return $st->fetchAll(PDO::FETCH_COLUMN);
    }

    private function spec(array $o = []): array
    {
        return $o + [
            'name' => 'g03-key', 'owner_mundane_id' => $this->owner, 'key_type' => 'secret', 'environment' => 'test',
            'scopes' => ['players:read'], 'acts_as_owner' => true, 'allowed_ips' => ['203.0.113.0/24'],
            'expires_at' => gmdate('Y-m-d H:i:s', time() + 30 * 86400),
        ];
    }

    private function request(): int
    {
        $r = $this->api->request_owner_key($this->spec(), $this->admin);
        $this->assertTrue($r['ok'], json_encode($r));
        $this->kf->track($r['record']['api_key_id']);
        return (int)$r['record']['api_key_id'];
    }

    public function testActingLifecycleNotifiesTheOwnerFromTheDomain(): void
    {
        $id = $this->request();
        $this->assertSame(['api_key_request'], $this->types($this->owner));
        $c = $this->api->confirm_owner_key($id, $this->owner);
        $this->assertTrue($c['ok'], json_encode($c));
        $this->assertSame(['api_key_request', 'api_key_activated'], $this->types($this->owner));
        $this->assertTrue($this->api->set_status($id, 'suspended', 'abuse', $this->admin)['ok']);
        $this->assertTrue($this->api->set_status($id, 'active', 'ok', $this->admin)['ok']);
        $r = $this->api->rotate_key($id, 3, $this->admin);
        $this->assertTrue($r['ok'], json_encode($r));
        $this->kf->track($r['record']['api_key_id']);
        $this->assertTrue($this->api->set_status($id, 'revoked', 'gone', $this->admin)['ok']);
        $this->assertSame(
            ['api_key_request', 'api_key_activated', 'api_key_suspended', 'api_key_resumed', 'api_key_rotated', 'api_key_revoked'],
            $this->types($this->owner)
        );
    }

    public function testOwnerRevokeDoesNotNotifyTheOwner(): void
    {
        $id = $this->request();
        $this->api->confirm_owner_key($id, $this->owner);
        $before = count($this->types($this->owner));
        $this->assertTrue($this->api->set_status($id, 'revoked', 'mine', $this->owner)['ok']);
        $this->assertCount($before, $this->types($this->owner));
    }

    public function testExpiryNotifiesTheOwner(): void
    {
        $id = $this->request();
        $this->offset = 8 * 86400;
        $this->assertGreaterThanOrEqual(1, $this->api->expire_pending_requests(7));
        $this->assertSame(['api_key_request', 'api_key_request_expired'], $this->types($this->owner));
    }

    public function testOrdinaryKeysDoNotNotifyFromTheDomain(): void
    {
        $r = $this->api->issue_key(['name' => 'g03-plain', 'owner_mundane_id' => $this->owner, 'key_type' => 'secret', 'environment' => 'test', 'scopes' => ['players:read']], $this->admin);
        $this->assertTrue($r['ok'], json_encode($r));
        $this->kf->track($r['record']['api_key_id']);
        $this->api->set_status((int)$r['record']['api_key_id'], 'suspended', 'x', $this->admin);
        $this->assertSame([], $this->types($this->owner));
    }

    public function testOwnerListIncludesSuspendedKeys(): void
    {
        $id = $this->request();
        $this->api->confirm_owner_key($id, $this->owner);
        $this->api->set_status($id, 'suspended', 'abuse', $this->admin);
        $rows = $this->api->list_owner_keys($this->owner);
        $this->assertSame(['suspended'], array_column($rows, 'status'));
        $this->assertSame('suspended', $rows[0]['state']);
    }
}

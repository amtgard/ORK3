<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class ApiActorSessionTest extends TestCase
{
    use ApiReleasesConnections;

    private ApiFactsFixture $fx;
    private ApiSessionFixture $sessions;
    private PDO $pdo;
    private ApiActorSession $actor;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->fx = ApiFactsFixture::create();
        $this->sessions = ApiSessionFixture::create();
        $this->pdo = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8', DB_HOSTNAME, DB_PORT, DB_DATABASE), DB_USERNAME, DB_PASSWORD, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->actor = new ApiActorSession();
    }

    protected function tearDown(): void
    {
        if (isset($this->sessions)) {
            $this->sessions->cleanup();
            $this->fx->cleanup();
        }
    }

    private function key(int $owner, array $o = []): array
    {
        return $o + ['acts_as_owner' => 1, 'owner_mundane_id' => $owner, 'key_prefix' => 'ork_t_ab12cd'];
    }

    private function rows(int $owner): int
    {
        return (int)$this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'session WHERE mundane_id = ' . $owner)->fetchColumn();
    }

    public function testSeededSessionIsAuthorized(): void
    {
        $p = $this->fx->player();
        $t = $this->sessions->seedSession($p);
        $this->assertSame($p, (int)(new Authorization())->IsAuthorized($t));
    }

    public function testBeginStoresDigestAuthorizesAndEnds(): void
    {
        $p = $this->fx->player();
        $t = $this->actor->begin_actor_session($this->key($p));
        $this->assertSame(32, strlen($t));
        $row = $this->pdo->query('SELECT token, user_agent FROM ' . DB_PREFIX . 'session WHERE mundane_id = ' . $p)->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(SessionTokenDigest::digest_token($t), $row['token']);
        $this->assertNotSame($t, $row['token']);
        $this->assertSame('ApiKey/ork_t_ab12cd', $row['user_agent']);
        $this->assertSame($p, (int)(new Authorization())->IsAuthorized($t));
        $this->actor->end_actor_session($t);
        $this->assertSame(0, $this->rows($p));
        $this->assertSame(0, (int)(new Authorization())->ValidateSessionByToken($t));
    }

    public function testOwnerKeepsAllSixDeviceSessions(): void
    {
        $p = $this->fx->player();
        $dev = [];
        for ($i = 0; $i < 6; $i++) {
            $dev[] = $this->sessions->seedSession($p);
        }
        $t = $this->actor->begin_actor_session($this->key($p));
        $this->assertNotSame('', $t);
        $this->assertSame(7, $this->rows($p));
        $this->actor->end_actor_session($t);
        $this->assertSame(6, $this->rows($p));
        foreach ($dev as $d) {
            $this->assertSame($p, (int)(new Authorization())->ValidateSessionByToken($d));
        }
    }

    public function testRefusals(): void
    {
        $p = $this->fx->player();
        $this->assertSame('', $this->actor->begin_actor_session($this->key($p, ['acts_as_owner' => 0])));
        foreach ([['penalty_box' => 1], ['suspended' => 1], ['is_legend' => 1]] as $state) {
            $r = $this->fx->player($state);
            $this->assertSame('', $this->actor->begin_actor_session($this->key($r)));
            $this->assertSame(0, $this->rows($r));
        }
        $this->assertSame('', $this->actor->begin_actor_session($this->key(2147000000)));
        $this->assertSame(0, $this->rows($p));
    }

    public function testPurgeStaleOnlyRemovesExpiredActorRows(): void
    {
        $p = $this->fx->player();
        $keep = $this->actor->begin_actor_session($this->key($p));
        $dev = $this->sessions->seedSession($p);
        $stale = $this->actor->begin_actor_session($this->key($p));
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'session SET expires = NOW() - INTERVAL 1 HOUR WHERE token = ?')->execute([SessionTokenDigest::digest_token($stale)]);
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'session SET expires = NOW() - INTERVAL 1 HOUR WHERE token = ?')->execute([SessionTokenDigest::digest_token($dev)]);
        $this->assertGreaterThanOrEqual(1, $this->actor->purge_stale());
        $left = $this->pdo->query('SELECT token FROM ' . DB_PREFIX . 'session WHERE mundane_id = ' . $p)->fetchAll(PDO::FETCH_COLUMN);
        sort($left);
        $expect = [SessionTokenDigest::digest_token($keep), SessionTokenDigest::digest_token($dev)];
        sort($expect);
        $this->assertSame($expect, $left);
        $this->actor->end_actor_session($keep);
    }

    public function testPurgeRemovesSlidExpiryRowsByCreatedAge(): void
    {
        $p = $this->fx->player();
        $old = $this->actor->begin_actor_session($this->key($p));
        $fresh = $this->actor->begin_actor_session($this->key($p));
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'session SET created = NOW() - INTERVAL 10 MINUTE, expires = NOW() + INTERVAL 30 DAY WHERE token = ?')
            ->execute([SessionTokenDigest::digest_token($old)]);
        $this->assertGreaterThanOrEqual(1, $this->actor->purge_stale());
        $left = $this->pdo->query('SELECT token FROM ' . DB_PREFIX . 'session WHERE mundane_id = ' . $p)->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame([SessionTokenDigest::digest_token($fresh)], $left);
        $this->actor->end_actor_session($fresh);
    }

    public function testShutdownCleanupAndIdempotentEnd(): void
    {
        $p = $this->fx->player();
        $t = $this->actor->begin_actor_session($this->key($p));
        $prop = new ReflectionProperty(ApiActorSession::class, 'open_tokens');
        $this->assertArrayHasKey($t, $prop->getValue($this->actor));
        $this->assertTrue((new ReflectionProperty(ApiActorSession::class, 'shutdown_registered'))->getValue($this->actor));
        $this->actor->end_actor_session($t);
        $this->actor->end_actor_session($t);
        $this->assertSame([], $prop->getValue($this->actor));
        $t2 = $this->actor->begin_actor_session($this->key($p));
        $this->actor->run_shutdown_cleanup();
        $this->actor->run_shutdown_cleanup();
        $this->assertSame(0, $this->rows($p));
        $this->assertNotSame('', $t2);
    }

    public function testPurgeAndEndMatchExactPrefixOnly(): void
    {
        $p = $this->fx->player();
        $other = $this->sessions->seedSession($p);
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'session SET user_agent = ?, created = NOW() - INTERVAL 10 MINUTE WHERE token = ?')
            ->execute(["\u{00C0}piKey/x", SessionTokenDigest::digest_token($other)]);
        $genuine = $this->actor->begin_actor_session($this->key($p));
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'session SET created = NOW() - INTERVAL 10 MINUTE WHERE token = ?')
            ->execute([SessionTokenDigest::digest_token($genuine)]);
        $this->actor->end_actor_session($other);
        $this->assertSame(2, $this->rows($p));
        $this->assertSame(1, $this->actor->purge_stale());
        $left = $this->pdo->query('SELECT token FROM ' . DB_PREFIX . 'session WHERE mundane_id = ' . $p)->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame([SessionTokenDigest::digest_token($other)], $left);
    }
}

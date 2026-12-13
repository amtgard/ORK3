<?php

declare(strict_types=1);

/** F-24.3: /me, /me/sessions, /me/authorizations and /me/authorization-checks through the real kernel. */
final class MeTest extends ApiTestCase
{
    private ?ApiFactsFixture $fx = null;
    /** @var list<int> */
    private array $grants = [];

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            foreach ($this->grants as $id) {
                $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'authorization WHERE authorization_id = ?')->execute([$id]);
            }
        }
        $this->fx?->cleanup();
        $this->fx = null;
        parent::tearDown();
    }

    private function player(): int
    {
        $this->fx ??= new ApiFactsFixture($this->pdo);
        return $this->fx->player();
    }

    private function grant(int $player, int $parkId, string $role = 'create'): int
    {
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'authorization (mundane_id, park_id, kingdom_id, event_id, unit_id, role) VALUES (?, ?, 0, 0, 0, ?)')
            ->execute([$player, $parkId, $role]);
        return $this->grants[] = (int) $this->pdo->lastInsertId();
    }

    private function opts(int $actor, array $scopes = ['account']): array
    {
        return ['key' => ['scopes' => $scopes], 'actor' => $actor];
    }

    public function testGetMe(): void
    {
        $p = $this->player();
        $before = (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'session WHERE mundane_id = ' . $p)->fetchColumn();
        $r = $this->call('GET', '/v2/me', $this->opts($p));
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'Me');
        $d = $this->json($r)['data'];
        $this->assertSame($p, $d['player_id']);
        $this->assertSame('session', $d['acting_via']);
        $this->assertSame(['account'], $d['key_scopes']);
        $this->assertNotNull($d['session_expires_at']);
        $this->assertSame('private, no-store', $this->header($r, 'Cache-Control'));
        $this->assertArrayNotHasKey('token', $d);
        $this->assertArrayNotHasKey('username', $d);
        // never rotates: one session before (the seeded one), the same one after
        $this->assertSame($before + 1, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'session WHERE mundane_id = ' . $p)->fetchColumn());
    }

    public function testGetMeNeverRotatesTheToken(): void
    {
        $p = $this->player();
        $token = $this->sessions->seedSession($p);
        $h = ['key' => ['scopes' => ['account']], 'headers' => ['Authorization' => 'Bearer ' . $token]];
        $this->assertSame(200, $this->call('GET', '/v2/me', $h)->status);
        $this->assertSame(200, $this->call('GET', '/v2/me', $h)->status, 'the same token still works');
    }

    public function testMissingActorAndWrongScope(): void
    {
        $p = $this->player();
        foreach ([['GET', '/v2/me'], ['GET', '/v2/me/sessions'], ['DELETE', '/v2/me/sessions'], ['GET', '/v2/me/authorizations'], ['POST', '/v2/me/authorization-checks']] as [$m, $path]) {
            $body = $m === 'POST' ? ['body' => ['type' => 'admin', 'role' => 'edit']] : [];
            $this->assertProblem($this->call($m, $path, ['key' => ['scopes' => ['account']]] + $body), 401, 'actor_required');
            $this->assertProblem($this->call($m, $path, $this->opts($p, ['players:read']) + $body), 403, 'insufficient_scope');
        }
    }

    public function testListSessionsHasNoTokenAndMarksCurrent(): void
    {
        $p = $this->player();
        $this->sessions->seedSession($p); // a second device
        $r = $this->call('GET', '/v2/me/sessions', $this->opts($p));
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'SessionEntry');
        $body = $this->json($r);
        $this->assertSame(2, $body['meta']['count']);
        $this->assertCount(1, array_filter($body['data'], static fn (array $s): bool => $s['current']));
        $this->assertDoesNotMatchRegularExpression('/"token"|[0-9a-f]{32}/', (string) $r->body);
    }

    public function testDeleteSessionsExceptCurrentThenAll(): void
    {
        $p = $this->player();
        $this->sessions->seedSession($p);
        $this->sessions->seedSession($p);
        $count = fn (): int => (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'session WHERE mundane_id = ' . $p)->fetchColumn();
        $r = $this->call('DELETE', '/v2/me/sessions', $this->opts($p) + ['query' => ['except' => 'current']]);
        $this->assertSame(204, $r->status);
        $this->assertSame(1, $count(), 'only the calling session is left');
        $this->assertProblem($this->call('DELETE', '/v2/me/sessions', $this->opts($p) + ['query' => ['except' => 'all']]), 422, 'validation_failed');
        $this->assertSame(204, $this->call('DELETE', '/v2/me/sessions', $this->opts($p))->status);
        $this->assertSame(0, $count());
    }

    public function testListAuthorizationsAreOnlyMyOwnWithScopeNames(): void
    {
        $p = $this->player();
        $other = $this->player();
        $parkId = (int) $this->pdo->query('SELECT park_id FROM ' . DB_PREFIX . 'park ORDER BY park_id LIMIT 1')->fetchColumn();
        $parkName = (string) $this->pdo->query('SELECT name FROM ' . DB_PREFIX . 'park WHERE park_id = ' . $parkId)->fetchColumn();
        $mine = $this->grant($p, $parkId);
        $this->grant($other, $parkId, 'edit');
        $r = $this->call('GET', '/v2/me/authorizations', $this->opts($p));
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'Authorization');
        $data = $this->json($r)['data'];
        $this->assertCount(1, $data);
        $this->assertSame(['authorization_id' => $mine, 'role' => 'create', 'scope_type' => 'park', 'scope_id' => $parkId, 'scope_name' => $parkName], array_diff_key($data[0], ['modified' => 1]));
    }

    public function testAuthorizationCheckAsksAboutTheCallerOnly(): void
    {
        $p = $this->player();
        $parkId = (int) $this->pdo->query('SELECT park_id FROM ' . DB_PREFIX . 'park ORDER BY park_id LIMIT 1')->fetchColumn();
        $check = fn (array $b) => $this->call('POST', '/v2/me/authorization-checks', $this->opts($p) + ['body' => $b]);
        $no = $check(['type' => 'park', 'id' => $parkId, 'role' => 'edit']);
        $this->assertSame(200, $no->status, (string) $no->body);
        $this->assertMatchesSchema($no, 'AuthorizationCheck');
        $this->assertFalse($this->json($no)['data']['authorized']);
        $this->assertFalse($this->json($check(['type' => 'admin', 'role' => 'edit']))['data']['authorized']);

        $this->grant($p, $parkId);
        $this->assertTrue($this->json($check(['type' => 'park', 'id' => $parkId, 'role' => 'edit']))['data']['authorized']);

        $this->assertProblem($check(['type' => 'park', 'role' => 'edit']), 422, 'validation_failed');
        $this->assertProblem($check(['type' => 'park', 'id' => $parkId, 'role' => 'edit', 'player_id' => 1]), 422, 'validation_failed');
        $this->assertProblem($check(['type' => 'nope', 'id' => 1, 'role' => 'edit']), 422, 'validation_failed');
    }
}

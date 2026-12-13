<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/W01WriteFixture.php';

/**
 * W-01.3: custom milestone writes (POST/PATCH/DELETE /v2/players/{player_id}/milestones[/{milestone_id}]) through the
 * real kernel and the compiled routes (run `php tools/api-spec/build.php` first). Counts are scoped to fixture players.
 */
final class PlayerMilestonesWriteTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['players:read', 'players:write']];
    private const BODY = ['description' => 'Ran my first quest', 'milestone_date' => '2024-05-18', 'icon' => 'fa-dragon'];

    private W01WriteFixture $w;
    private int $milestone;      // the target's
    private int $otherMilestone; // the stranger's

    protected function setUp(): void
    {
        parent::setUp();
        $this->w = new W01WriteFixture($this->pdo);
        $this->milestone = $this->seed($this->w->target, 'Seeded milestone');
        $this->otherMilestone = $this->seed($this->w->stranger, 'Someone else\'s');
    }

    protected function tearDown(): void
    {
        if (isset($this->w)) {
            $this->w->cleanup();
            unset($this->w);
        }
        parent::tearDown();
    }

    private function seed(int $player, string $text): int
    {
        return $this->w->fx->insert('player_milestones', ['mundane_id' => $player, 'icon' => 'fa-star', 'description' => $text, 'milestone_date' => '2020-01-02']);
    }

    private function rows(int $player): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'player_milestones WHERE mundane_id = ?');
        $st->execute([$player]);
        return (int) $st->fetchColumn();
    }

    private function path(int $player, ?int $milestone = null): string
    {
        return '/v2/players/' . $player . '/milestones' . ($milestone !== null ? '/' . $milestone : '');
    }

    public function testBoundaryCases(): void
    {
        $p = ['player_id' => $this->w->target];
        $m = $p + ['milestone_id' => $this->milestone];
        $this->assertBoundary('createPlayerMilestone', $p, self::BODY);
        $this->assertBoundary('updatePlayerMilestone', $m, ['description' => 'x']);
        $this->assertBoundary('deletePlayerMilestone', $m);
        $this->assertSame(1, $this->rows($this->w->target));
    }

    public function testCreateUpdateDeleteMyMilestone(): void
    {
        $r = $this->call('POST', $this->path($this->w->target), ['key' => self::KEY, 'actor' => $this->w->target, 'body' => self::BODY]);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'PlayerMilestone');
        $m = $this->json($r)['data'];
        $this->assertSame(['type' => 'custom', 'date' => '2024-05-18', 'icon' => 'fa-dragon', 'description' => 'Ran my first quest'], array_diff_key($m, ['milestone_id' => 1]));
        $this->assertSame('/api/v2/players/' . $this->w->target . '/milestones/' . $m['milestone_id'], $this->header($r, 'Location'));
        $listed = array_column($this->json($this->call('GET', $this->path($this->w->target), ['key' => self::KEY]))['data'], 'milestone_id');
        $this->assertContains($m['milestone_id'], $listed, 'the list shows it');

        $r = $this->call('PATCH', $this->path($this->w->target, $m['milestone_id']), ['key' => self::KEY, 'actor' => $this->w->target, 'body' => ['description' => 'Ran my first quest as reeve']]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $after = $this->json($r)['data'];
        $this->assertSame('Ran my first quest as reeve', $after['description']);
        $this->assertSame(['2024-05-18', 'fa-dragon'], [$after['date'], $after['icon']], 'absent properties are unchanged');

        $this->assertSame(204, $this->call('DELETE', $this->path($this->w->target, $m['milestone_id']), ['key' => self::KEY, 'actor' => $this->w->target])->status);
        $this->assertSame(['request.write'], array_column($this->auditRows($this->lastRequest->requestId), 'event'));
        $this->assertSame(1, $this->rows($this->w->target));
    }

    public function testOnlyThePlayerThemself(): void
    {
        $routes = [
            ['POST', $this->path($this->w->target), self::BODY],
            ['PATCH', $this->path($this->w->target, $this->milestone), ['description' => 'Hijacked']],
            ['DELETE', $this->path($this->w->target, $this->milestone), null],
        ];
        foreach ($routes as [$method, $path, $body]) {
            $o = $body !== null ? ['body' => $body] : [];
            foreach ([$this->w->officer, $this->w->farOfficer, $this->w->stranger] as $actor) {
                $this->assertProblem($this->call($method, $path, $o + ['key' => self::KEY, 'actor' => $actor]), 403, 'forbidden');
            }
            $admin = ['key_type' => 'secret', 'scopes' => ['players:write', 'admin:write'], 'owner_mundane_id' => $this->w->admin];
            $this->assertProblem($this->call($method, $path, $o + ['key' => $admin, 'actor' => $this->w->admin]), 403, 'forbidden');
        }
        $this->assertSame(1, $this->rows($this->w->target));
        $st = $this->pdo->prepare('SELECT description FROM ' . DB_PREFIX . 'player_milestones WHERE milestone_id = ?');
        $st->execute([$this->milestone]);
        $this->assertSame('Seeded milestone', $st->fetchColumn());
    }

    public function testAnotherPlayersMilestoneIs404UnderMyPath(): void
    {
        foreach ([['PATCH', ['description' => 'Hijack']], ['DELETE', null]] as [$method, $body]) {
            $r = $this->call($method, $this->path($this->w->target, $this->otherMilestone), ['key' => self::KEY, 'actor' => $this->w->target] + ($body !== null ? ['body' => $body] : []));
            $this->assertProblem($r, 404, 'not_found');
        }
        $this->assertProblem($this->call('DELETE', $this->path($this->w->target, 2147000000), ['key' => self::KEY, 'actor' => $this->w->target]), 404, 'not_found');
        $this->assertSame(1, $this->rows($this->w->stranger));
    }

    public function testInvalidBodiesAre422(): void
    {
        $opts = ['key' => self::KEY, 'actor' => $this->w->target];
        $r = $this->call('POST', $this->path($this->w->target), $opts + ['body' => ['description' => '', 'milestone_date' => '2024-13-01', 'icon' => 'javascript:x']]);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertEqualsCanonicalizing(['body.description', 'body.milestone_date', 'body.icon'], array_column($this->json($r)['errors'], 'field'));
        $r = $this->call('POST', $this->path($this->w->target), $opts + ['body' => ['description' => 'bollocks', 'milestone_date' => '2024-01-01']]);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertSame(['body.description'], array_column($this->json($r)['errors'], 'field'), 'the profanity refusal names the field');
        $this->assertSame(1, $this->rows($this->w->target));
    }

    public function testCreateHonoursAnOptionalIdempotencyKey(): void
    {
        $idem = 'w01m-' . bin2hex(random_bytes(8));
        $this->w->trackIdempotency($idem);
        $opts = ['key' => self::KEY, 'actor' => $this->w->target, 'body' => self::BODY, 'headers' => ['Idempotency-Key' => $idem]];
        $first = $this->call('POST', $this->path($this->w->target), $opts);
        $this->assertSame(201, $first->status, (string) $first->body);
        $replay = $this->call('POST', $this->path($this->w->target), $opts);
        $this->assertSame('true', $this->header($replay, 'Idempotent-Replayed'));
        $this->assertSame((string) $first->body, (string) $replay->body);
        $this->assertSame(2, $this->rows($this->w->target), 'one new row, not two');
    }

    public function testAnActingKeyWritesAsItsOwner(): void
    {
        $acting = ['key_type' => 'secret', 'acts_as_owner' => 1, 'owner_mundane_id' => $this->w->target, 'scopes' => ['players:write'],
            'owner_confirmed_at' => gmdate('Y-m-d H:i:s')];
        $r = $this->call('POST', $this->path($this->w->target), ['key' => $acting, 'body' => self::BODY]);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertSame((string) $this->w->target, (string) $this->auditRows($this->lastRequest->requestId)[0]['actor_mundane_id']);
        $this->assertSame(2, $this->rows($this->w->target));
    }
}

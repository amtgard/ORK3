<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/W15WriteFixture.php';

/**
 * W-15.3: POST /recommendations/{id}/seconds, PATCH and DELETE /recommendations/{id}/seconds/{second_id} through the
 * real kernel and the compiled routes (run `php tools/api-spec/build.php` first). Every count is scoped to fixture ids.
 */
final class RecommendationSecondsWriteTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['recommendations:write']];

    private W15WriteFixture $w;
    private int $rec;

    protected function setUp(): void
    {
        parent::setUp();
        $this->w = new W15WriteFixture($this->pdo);
        $this->rec = $this->w->recommendation($this->w->recipient, $this->w->ladder, 2, $this->w->author);
    }

    protected function tearDown(): void
    {
        if (isset($this->w)) {
            $this->w->cleanup();
            unset($this->w);
        }
        parent::tearDown();
    }

    private function as(string $method, string $path, int $actor, ?array $body = null): \Ork\Api\Kernel\Response
    {
        return $this->call($method, $path, ['key' => self::KEY, 'actor' => $actor] + ($body !== null ? ['body' => $body] : []));
    }

    private function second(int $rec, int $actor, array $body = ['notes' => 'I agree.']): \Ork\Api\Kernel\Response
    {
        return $this->as('POST', "/v2/recommendations/$rec/seconds", $actor, $body);
    }

    private function live(int $rec): array
    {
        return array_values(array_filter($this->w->secondsOn($rec), static fn (array $s): bool => $s['deleted_at'] === null));
    }

    public function testBoundaryCases(): void
    {
        $sec = $this->w->second($this->rec, $this->w->author2);
        $this->assertBoundary('createRecommendationSecond', ['recommendation_id' => $this->rec], ['notes' => 'x']);
        $this->assertBoundary('updateRecommendationSecond', ['recommendation_id' => $this->rec, 'second_id' => $sec], ['notes' => 'x']);
        $this->assertBoundary('deleteRecommendationSecond', ['recommendation_id' => $this->rec, 'second_id' => $sec]);
        $this->assertSame(['seconded'], array_column($this->live($this->rec), 'notes'), 'no boundary case wrote');
    }

    // ---- POST -----------------------------------------------------------------------------------------------------

    public function testSecondingRecordsAndReturnsTheSecond(): void
    {
        $r = $this->second($this->rec, $this->w->author2, ['notes' => '  Saw it myself.  ']);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'RecommendationSecond');
        $rows = $this->live($this->rec);
        $this->assertCount(1, $rows);
        $id = (int) $rows[0]['recommendation_seconds_id'];
        $this->assertSame("/api/v2/recommendations/{$this->rec}/seconds/$id", $this->header($r, 'Location'));
        $d = $this->json($r)['data'];
        $this->assertSame([$id, $this->w->author2, 'Saw it myself.'], [$d['second_id'], $d['supporter_id'], $d['notes']]);
        $this->assertSame($this->w->author2, (int) $rows[0]['supporter_mundane_id']);

        // any signed-in player who can see it, from any kingdom
        $this->assertSame(201, $this->second($this->rec, $this->w->farPlayer, [])->status);
        $this->assertCount(2, $this->live($this->rec));
    }

    public function testOnePlayerSecondsOnce(): void
    {
        $this->assertSame(201, $this->second($this->rec, $this->w->author2)->status);
        $this->assertProblem($this->second($this->rec, $this->w->author2), 409, 'conflict');
        $this->assertProblem($this->second($this->rec, $this->w->author2, ['notes' => 'again, louder']), 409, 'conflict');
        $this->assertCount(1, $this->w->secondsOn($this->rec), 'one row per supporter, ever');

        // a withdrawn second comes back as the same row
        $id = (int) $this->w->secondsOn($this->rec)[0]['recommendation_seconds_id'];
        $this->assertSame(204, $this->as('DELETE', "/v2/recommendations/{$this->rec}/seconds/$id", $this->w->author2)->status);
        $r = $this->second($this->rec, $this->w->author2, ['notes' => 'back']);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertSame($id, $this->json($r)['data']['second_id']);
        $this->assertCount(1, $this->w->secondsOn($this->rec));
    }

    public function testWhoMayNotSecond(): void
    {
        $this->assertProblem($this->second($this->rec, $this->w->recipient), 403, 'forbidden');
        $this->assertProblem($this->second($this->rec, $this->w->author), 409, 'conflict');
        // author2's own recommendation for the same award and rank
        $this->w->recommendation($this->w->recipient, $this->w->ladder, 2, $this->w->author2);
        $this->assertProblem($this->second($this->rec, $this->w->author2), 409, 'conflict');
        $this->assertSame([], $this->w->secondsOn($this->rec));

        $hidden = $this->w->recommendation($this->w->recipient, $this->w->ladder, 3, $this->w->author, ['monarchy_only' => 1]);
        $private = $this->w->recommendation($this->w->privRecipient, $this->w->privAward, 2, $this->w->privAuthor);
        $dismissed = $this->w->recommendation($this->w->recipient, $this->w->ladder, 4, $this->w->author, ['deleted_at' => '2026-03-01 10:00:00', 'deleted_by' => $this->w->author]);
        foreach (['monarchy only' => [$hidden, $this->w->plain], 'private kingdom' => [$private, $this->w->plain], 'dismissed' => [$dismissed, $this->w->plain], 'unknown' => [2147000000, $this->w->plain]] as $name => [$rec, $actor]) {
            $this->assertProblem($this->second($rec, $actor), 404, 'not_found');
            if ($rec < 2147000000) {
                $this->assertSame([], $this->w->secondsOn($rec), $name);
            }
        }
        // the park officer the hide is meant for may second it
        $this->assertSame(201, $this->second($hidden, $this->w->parkOfficer)->status);
    }

    public function testAnActingKeySecondsAsItsOwner(): void
    {
        $acting = ['key_type' => 'secret', 'acts_as_owner' => 1, 'owner_mundane_id' => $this->w->author2, 'scopes' => ['recommendations:write'],
            'owner_confirmed_at' => gmdate('Y-m-d H:i:s')];
        $r = $this->call('POST', "/v2/recommendations/{$this->rec}/seconds", ['key' => $acting, 'body' => ['notes' => 'by key']]);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertSame($this->w->author2, (int) $this->live($this->rec)[0]['supporter_mundane_id']);
        $this->assertSame((string) $this->w->author2, (string) $this->auditRows($this->lastRequest->requestId)[0]['actor_mundane_id']);
    }

    // ---- PATCH ----------------------------------------------------------------------------------------------------

    public function testOnlyTheSupporterRewordsTheirSecond(): void
    {
        $sec = $this->w->second($this->rec, $this->w->author2, 'first words');
        $path = "/v2/recommendations/{$this->rec}/seconds/$sec";
        $this->assertProblem($this->as('PATCH', $path, $this->w->parkOfficer, ['notes' => 'officer words']), 403, 'forbidden');
        foreach (['plain' => $this->w->plain, 'recipient' => $this->w->recipient, 'author' => $this->w->author, 'far officer' => $this->w->farOfficer] as $who => $actor) {
            $this->assertProblem($this->as('PATCH', $path, $actor, ['notes' => 'hijack']), 404, 'not_found');
        }
        $this->assertSame('first words', $this->w->row('recommendation_seconds', 'recommendation_seconds_id', $sec)['notes']);

        $r = $this->as('PATCH', $path, $this->w->author2, ['notes' => 'better words']);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'RecommendationSecond');
        $this->assertSame('better words', $this->json($r)['data']['notes']);
        $r = $this->as('PATCH', $path, $this->w->author2, ['notes' => null]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertNull($this->json($r)['data']['notes']);
        $this->assertSame('', $this->w->row('recommendation_seconds', 'recommendation_seconds_id', $sec)['notes']);
    }

    public function testASecondUnderAnotherRecommendationIs404(): void
    {
        $other = $this->w->recommendation($this->w->recipient, $this->w->ladder, 3, $this->w->author);
        $sec = $this->w->second($other, $this->w->author2, 'kept');
        foreach (['supporter' => $this->w->author2, 'park officer' => $this->w->parkOfficer] as $who => $actor) {
            $this->assertProblem($this->as('PATCH', "/v2/recommendations/{$this->rec}/seconds/$sec", $actor, ['notes' => 'moved']), 404, 'not_found');
            $this->assertProblem($this->as('DELETE', "/v2/recommendations/{$this->rec}/seconds/$sec", $actor), 404, 'not_found');
        }
        $row = $this->w->row('recommendation_seconds', 'recommendation_seconds_id', $sec);
        $this->assertSame(['kept', null], [$row['notes'], $row['deleted_at']]);
    }

    // ---- DELETE ---------------------------------------------------------------------------------------------------

    public function testTheSupporterOrAParkOfficerWithdraws(): void
    {
        $a = $this->w->second($this->rec, $this->w->author2);
        $b = $this->w->second($this->rec, $this->w->plain);
        foreach (['recipient' => $this->w->recipient, 'author' => $this->w->author, 'far officer' => $this->w->farOfficer, 'other park officer' => $this->w->park2Officer, 'park edit officer' => $this->w->parkEditOfficer] as $who => $actor) {
            $this->assertProblem($this->as('DELETE', "/v2/recommendations/{$this->rec}/seconds/$a", $actor), 404, 'not_found');
        }
        $this->assertCount(2, $this->live($this->rec));
        $this->assertSame(204, $this->as('DELETE', "/v2/recommendations/{$this->rec}/seconds/$a", $this->w->author2)->status);
        $this->assertSame(204, $this->as('DELETE', "/v2/recommendations/{$this->rec}/seconds/$b", $this->w->parkOfficer)->status);
        $this->assertSame($this->w->parkOfficer, (int) $this->w->row('recommendation_seconds', 'recommendation_seconds_id', $b)['deleted_by']);
        $this->assertSame([], $this->live($this->rec));
        $this->assertProblem($this->as('DELETE', "/v2/recommendations/{$this->rec}/seconds/$a", $this->w->author2), 404, 'not_found');
        $this->assertProblem($this->as('PATCH', "/v2/recommendations/{$this->rec}/seconds/$a", $this->w->author2, ['notes' => 'x']), 404, 'not_found');
    }

    public function testSecondsOfAHiddenRecommendationAre404EvenToTheirSupporter(): void
    {
        $sec = $this->w->second($this->rec, $this->w->author2);
        $this->pdo->exec('UPDATE ' . DB_PREFIX . 'recommendations SET monarchy_only = 2 WHERE recommendations_id = ' . $this->rec);
        $this->assertProblem($this->as('PATCH', "/v2/recommendations/{$this->rec}/seconds/$sec", $this->w->author2, ['notes' => 'x']), 404, 'not_found');
        $this->assertProblem($this->as('DELETE', "/v2/recommendations/{$this->rec}/seconds/$sec", $this->w->author2), 404, 'not_found');
        $this->assertCount(1, $this->live($this->rec));
    }
}

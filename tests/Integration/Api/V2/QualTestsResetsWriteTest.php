<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/W20QualWriteFixture.php';

/**
 * W-20.4 (the clears: reports on a question, every player's retakes, one player's retakes). Every route needs `?confirm=true` and is
 * audited. Run `php tools/api-spec/build.php` first. The world is W20QualWriteFixture; counts are scoped to its kingdoms and players.
 */
final class QualTestsResetsWriteTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['qualtests:manage']];
    private const CONFIRM = ['query' => ['confirm' => 'true']];

    private ApiFactsFixture $fx;
    private W20QualWriteFixture $w;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx = new ApiFactsFixture($this->pdo);
        $this->w = new W20QualWriteFixture($this->fx, $this->pdo);
    }

    protected function tearDown(): void
    {
        if (isset($this->w)) {
            $this->w->cleanup();
            unset($this->w, $this->fx);
        }
        parent::tearDown();
    }

    private function base(?int $kingdom = null, string $type = 'reeve'): string
    {
        return '/v2/kingdoms/' . ($kingdom ?? $this->w->k) . "/qual-tests/$type";
    }

    private function del(string $path, ?int $actor, array $more = []): \Ork\Api\Kernel\Response
    {
        return $this->call('DELETE', $path, ['key' => self::KEY] + ($actor !== null ? ['actor' => $actor] : []) + $more);
    }

    private function retake(int $player, int $kingdom, string $type = 'reeve', int $count = 2): void
    {
        $this->fx->insert('qual_retake', ['player_id' => $player, 'kingdom_id' => $kingdom, 'test_type' => $type, 'retake_count' => $count]);
    }

    /** @return array<string,string> "player:kingdom:type" => count, over the fixture's two kingdoms */
    private function retakes(): array
    {
        $rows = $this->pdo->query('SELECT player_id, kingdom_id, test_type, retake_count FROM ' . DB_PREFIX . "qual_retake WHERE kingdom_id IN ({$this->w->k},{$this->w->k2})")->fetchAll(PDO::FETCH_ASSOC);
        $out = [];
        foreach ($rows as $r) {
            $out["{$r['player_id']}:{$r['kingdom_id']}:{$r['test_type']}"] = (string) $r['retake_count'];
        }
        ksort($out);
        return $out;
    }

    private function report(int $question, int $player, string $reason = 'wording'): void
    {
        $this->fx->insert('qual_report', ['qual_question_id' => $question, 'player_id' => $player, 'reason' => $reason]);
    }

    private function reportCount(int $question): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . "qual_report WHERE qual_question_id = $question")->fetchColumn();
    }

    private function seedRetakes(): void
    {
        $w = $this->w;
        $this->retake($w->target, $w->k);
        $this->retake($w->mgr, $w->k);
        $this->retake($w->target, $w->k, 'corpora');
        $this->retake($w->outsider, $w->k);          // took K's test from another kingdom
        $this->retake($w->farMgr, $w->k2);
    }

    public function testBoundaryCases(): void
    {
        $w = $this->w;
        $c = ['confirm' => 'true'];
        $this->assertBoundary('deleteQualQuestionReports', ['qual_question_id' => $w->q1], null, $c);
        $this->assertBoundary('deleteKingdomQualTestRetakes', ['kingdom_id' => $w->k, 'type' => 'reeve'], null, $c);
        $this->assertBoundary('deleteKingdomQualTestRetake', ['kingdom_id' => $w->k, 'type' => 'reeve', 'player_id' => $w->target], null, $c);
    }

    // ---- reports ----------------------------------------------------------------------------------------------------

    public function testClearingReportsNeedsConfirmAndRemovesThemAudited(): void
    {
        $w = $this->w;
        $this->report($w->q1, $w->target);
        $this->report($w->q1, $w->mgr, 'other');
        $this->report($w->q2, $w->target);
        $path = "/v2/qual-questions/{$w->q1}/reports";
        $this->assertProblem($this->del($path, $w->mgr), 422, 'validation_failed');
        $this->assertProblem($this->del($path, $w->mgr, ['query' => ['confirm' => 'false']]), 422, 'validation_failed');
        $this->assertSame(2, $this->reportCount($w->q1));
        $r = $this->del($path, $w->mgr, self::CONFIRM);
        $this->assertSame(204, $r->status, (string) $r->body);
        $this->assertSame(0, $this->reportCount($w->q1));
        $this->assertSame(1, $this->reportCount($w->q2), 'another question\'s reports stay');
        $audit = array_values(array_filter($this->auditRows((string) $this->lastRequest->requestId), static fn (array $a): bool => $a['event'] === 'request.write'));
        $this->assertCount(1, $audit);
        $this->assertSame((string) $w->mgr, (string) $audit[0]['actor_mundane_id']);
        $this->assertSame('deleteQualQuestionReports', $audit[0]['operation']);
        $this->assertSame(204, $this->del($path, $w->mgr, self::CONFIRM)->status, 'clearing none is fine');
    }

    public function testClearingReportsIsRefusedToTheConfusedDeputy(): void
    {
        $w = $this->w;
        // The website authorizes on a kingdom id the caller supplies and then clears ANY question id. Here the kingdom comes from the question.
        $this->report($w->k2q1, $w->target);
        $this->report($w->q1, $w->target);
        foreach ([$w->mgr, $w->stranger, $w->editor] as $actor) {
            $this->assertProblem($this->del("/v2/qual-questions/{$w->k2q1}/reports", $actor, self::CONFIRM), 404, 'not_found');
        }
        $this->assertProblem($this->del("/v2/qual-questions/{$w->q1}/reports", $w->farMgr, self::CONFIRM), 404, 'not_found');
        $this->assertProblem($this->del('/v2/qual-questions/2147000000/reports', $w->mgr, self::CONFIRM), 404, 'not_found');
        $this->assertSame(1, $this->reportCount($w->k2q1));
        $this->assertSame(1, $this->reportCount($w->q1));
    }

    // ---- reset all --------------------------------------------------------------------------------------------------

    public function testResetAllNeedsConfirmAndTouchesOnlyThisKingdomAndTest(): void
    {
        $w = $this->w;
        $this->seedRetakes();
        $before = $this->retakes();
        $path = $this->base() . '/retakes';
        $this->assertProblem($this->del($path, $w->mgr), 422, 'validation_failed');
        $this->assertProblem($this->del($path, $w->mgr, ['query' => ['confirm' => 'yes']]), 422, 'validation_failed');
        $this->assertSame($before, $this->retakes());
        $r = $this->del($path, $w->mgr, self::CONFIRM);
        $this->assertSame(204, $r->status, (string) $r->body);
        $expect = ["{$w->target}:{$w->k}:corpora" => '2', "{$w->farMgr}:{$w->k2}:reeve" => '2'];
        ksort($expect);
        $this->assertSame($expect, $this->retakes(), 'only the reeve counters of this kingdom are gone');
        $audit = array_values(array_filter($this->auditRows((string) $this->lastRequest->requestId), static fn (array $a): bool => $a['event'] === 'request.write'));
        $this->assertCount(1, $audit);
        $this->assertSame((string) $w->mgr, (string) $audit[0]['actor_mundane_id']);
        $this->assertSame('deleteKingdomQualTestRetakes', $audit[0]['operation']);
    }

    public function testResetAllRefusesOutsidersAndChangesNothing(): void
    {
        $w = $this->w;
        $this->seedRetakes();
        $before = $this->retakes();
        $path = $this->base() . '/retakes';
        $this->assertProblem($this->del($path, $w->stranger, self::CONFIRM), 403, 'forbidden');
        $this->assertProblem($this->del($path, $w->farMgr, self::CONFIRM), 403, 'forbidden');
        $this->assertProblem($this->del($this->base(2147000000) . '/retakes', $w->mgr, self::CONFIRM), 404, 'not_found');
        $this->assertSame($before, $this->retakes());
    }

    // ---- reset one --------------------------------------------------------------------------------------------------

    public function testResetOneNeedsConfirmAndTouchesOnlyThatPlayer(): void
    {
        $w = $this->w;
        $this->seedRetakes();
        $before = $this->retakes();
        $path = $this->base() . "/retakes/{$w->target}";
        $this->assertProblem($this->del($path, $w->mgr), 422, 'validation_failed');
        $this->assertSame($before, $this->retakes());
        $this->assertSame(204, $this->del($path, $w->mgr, self::CONFIRM)->status);
        $expect = $before;
        unset($expect["{$w->target}:{$w->k}:reeve"]);
        $this->assertSame($expect, $this->retakes(), 'the same player\'s corpora counter and everyone else\'s stay');
        $audit = array_values(array_filter($this->auditRows((string) $this->lastRequest->requestId), static fn (array $a): bool => $a['event'] === 'request.write'));
        $this->assertCount(1, $audit);
        $this->assertSame('deleteKingdomQualTestRetake', $audit[0]['operation']);
        $this->assertSame(204, $this->del($path, $w->mgr, self::CONFIRM)->status, 'a player with no counter is fine');
    }

    public function testResetOneRequiresTheHomeKingdomToBeInTheFamily(): void
    {
        $w = $this->w;
        $this->seedRetakes();
        $before = $this->retakes();
        // A player whose home kingdom is unrelated, and an unknown player, answer the same 404; nothing changes.
        $this->assertProblem($this->del($this->base() . "/retakes/{$w->outsider}", $w->mgr, self::CONFIRM), 404, 'not_found');
        $this->assertProblem($this->del($this->base() . '/retakes/2147000000', $w->mgr, self::CONFIRM), 404, 'not_found');
        $this->assertSame($before, $this->retakes());
        // A principality's player is in the family: K3 is a principality of K, and the player's own counter goes.
        $k3 = $this->fx->insert('kingdom', ['name' => "{$w->tag}K3", 'abbreviation' => 'K3', 'parent_kingdom_id' => $w->k, 'active' => 'Active']);
        $p3 = $this->fx->insert('park', ['kingdom_id' => $k3, 'name' => "{$w->tag}P3", 'abbreviation' => 'P3', 'active' => 'Active']);
        $member = $this->fx->player(['persona' => "{$w->tag} PrincipalityMember", 'kingdom_id' => $k3, 'park_id' => $p3, 'has_heraldry' => 0, 'has_image' => 0, 'is_legend' => 0, 'legend_year' => 0, 'waivered' => 0, 'suspended_at' => null, 'suspension' => '']);
        $this->retake($member, $w->k);
        $this->assertSame(204, $this->del($this->base() . "/retakes/$member", $w->mgr, self::CONFIRM)->status);
        $this->assertArrayNotHasKey("$member:{$w->k}:reeve", $this->retakes());
        $this->assertSame($before, array_diff_key($this->retakes(), ["$member:{$w->k}:reeve" => 1]));
    }

    public function testResetOneRefusesOutsidersAndChangesNothing(): void
    {
        $w = $this->w;
        $this->seedRetakes();
        $before = $this->retakes();
        $path = $this->base() . "/retakes/{$w->target}";
        $this->assertProblem($this->del($path, $w->stranger, self::CONFIRM), 403, 'forbidden');
        $this->assertProblem($this->del($path, $w->farMgr, self::CONFIRM), 403, 'forbidden');
        // Through the far manager's own kingdom, the player of K is outside the family.
        $this->assertProblem($this->del($this->base($w->k2) . "/retakes/{$w->target}", $w->farMgr, self::CONFIRM), 404, 'not_found');
        $this->assertSame($before, $this->retakes());
    }

    public function testAnActingKeyResetsAsItsOwner(): void
    {
        $w = $this->w;
        $this->seedRetakes();
        $key = ['key_type' => 'secret', 'scopes' => ['qualtests:manage'], 'acts_as_owner' => 1, 'owner_mundane_id' => $w->mgr];
        $r = $this->call('DELETE', $this->base() . '/retakes', ['key' => $key] + self::CONFIRM);
        $this->assertSame(204, $r->status, (string) $r->body);
        $audit = array_values(array_filter($this->auditRows((string) $this->lastRequest->requestId), static fn (array $a): bool => $a['event'] === 'request.write'));
        $this->assertCount(1, $audit);
        $this->assertSame((string) $w->mgr, (string) $audit[0]['actor_mundane_id'], 'the audit row names the owner');
        $far = ['key_type' => 'secret', 'scopes' => ['qualtests:manage'], 'acts_as_owner' => 1, 'owner_mundane_id' => $w->farMgr];
        $this->report($w->q1, $w->target);
        $this->assertProblem($this->call('DELETE', "/v2/qual-questions/{$w->q1}/reports", ['key' => $far] + self::CONFIRM), 404, 'not_found');
        $this->assertSame(1, $this->reportCount($w->q1));
    }
}

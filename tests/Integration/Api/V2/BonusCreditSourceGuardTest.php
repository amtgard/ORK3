<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/W22WriteFixture.php';

/**
 * W-22 fix round 1. A category an automated source owns (a survey's) is system-only through the API: grant,
 * archive, restore, PATCH of its credits and naming a granter for it are 409 (after the caller's authority, so a refused
 * caller still gets 403); revoking one of its credits stays an officer's correction. Grant and PATCH answer 403 to a
 * caller without authority whatever the target's state (live, revoked, archived). PATCH never raises a credit of
 * an archived category.
 */
final class BonusCreditSourceGuardTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['credits:write']];

    private W22WriteFixture $w;
    private int $catSurveyLive;
    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->w = new W22WriteFixture($this->pdo);
        $this->catSurveyLive = $this->w->category(['name' => $this->w->tag . 'SurveyLive', 'source_type' => 'survey', 'source_id' => 2147000002]);
    }

    protected function tearDown(): void
    {
        if (isset($this->w)) {
            $this->w->cleanup();
            unset($this->w);
        }
        parent::tearDown();
    }

    private function req(string $method, string $path, ?array $body, int $actor, array $headers = [], array $query = []): \Ork\Api\Kernel\Response
    {
        $opts = ['key' => self::KEY, 'actor' => $actor, 'headers' => $headers, 'query' => $query];
        if ($body !== null) {
            $opts['body'] = $body;
        }
        return $this->call($method, $path, $opts);
    }

    private function grant(int $player, array $body, int $actor): \Ork\Api\Kernel\Response
    {
        return $this->req('POST', "/v2/players/$player/bonus-credits", $body + ['class_id' => $this->w->classId], $actor, ['Idempotency-Key' => 'w22f-' . $this->w->tag . '-' . (++$this->n)]);
    }

    private function snapshot(): array
    {
        $in = implode(',', array_map('intval', $this->w->players()));
        return $this->w->rows('SELECT * FROM ' . DB_PREFIX . "bonus_credit WHERE mundane_id IN ($in) ORDER BY bonus_credit_id");
    }

    private function cat(int $id): array
    {
        return (array) $this->w->row('bonus_credit_category', 'category_id', $id);
    }

    private function assertConflict(\Ork\Api\Kernel\Response $r, string $detail): void
    {
        $this->assertProblem($r, 409, 'conflict');
        $this->assertSame($detail, $this->json($r)['detail'] ?? null);
    }

    /** @return array<string,int> */
    private function sources(): array
    {
        return ['live survey category' => $this->catSurveyLive, 'archived survey category' => $this->w->catSource];
    }

    // ---- I-1 -------------------------------------------------------------------------------------------------------

    public function testASurveyCategoryIsNeverGrantedByHand(): void
    {
        $w = $this->w;
        foreach ($this->sources() as $label => $cat) {
            $this->assertConflict($this->grant($w->target, ['bonus_credit_category_id' => $cat], $w->definer), ApiDataBonusCredits::SOURCE_OWNED);
            // The reviewer's over-grant probe: a partial grant by hand, which the survey's own grant would then top up past the allowance.
            $this->assertConflict($this->grant($w->target, ['bonus_credit_category_id' => $cat, 'credits' => 0.5], $w->parkOfficer), ApiDataBonusCredits::SOURCE_OWNED);
            // A refused caller learns nothing about the category.
            $this->assertProblem($this->grant($w->target, ['bonus_credit_category_id' => $cat], $w->farOfficer), 403, 'forbidden');
            $this->assertSame([], $this->snapshot(), $label);
        }
    }

    public function testAPlayerWithNoHomeParkIsRefusedBeforeTheSourceIsTold(): void
    {
        $w = $this->w;
        // No page named and no home park: the domain refuses (403) before it looks at authority, so the source stays untold.
        $this->assertProblem($this->grant($w->stranger, ['bonus_credit_category_id' => $this->catSurveyLive], $w->definer), 403, 'forbidden');
        $this->assertSame([], $this->snapshot());
    }

    public function testAnotherKingdomsSurveyCategoryIsNotOneOfThisKingdoms(): void
    {
        $w = $this->w;
        $farSurvey = $w->category(['name' => $w->tag . 'FarSurvey', 'scope_id' => $w->far, 'source_type' => 'survey', 'source_id' => 2147000003, 'created_by' => $w->farDefiner]);
        $r = $this->req('POST', "/v2/kingdoms/{$w->k}/bonus-credit-granters", ['player_id' => $w->target, 'bonus_credit_category_id' => $farSurvey], $w->definer);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertSame(0, (int) $w->value('SELECT COUNT(*) FROM ' . DB_PREFIX . 'bonus_credit_granter WHERE kingdom_id = ? AND mundane_id = ?', [$w->k, $w->target]));
    }

    public function testASurveyCategoryIsNeverArchivedOrRestoredByHand(): void
    {
        $w = $this->w;
        foreach (['archive' => $this->catSurveyLive, 'restore' => $w->catSource] as $action => $cat) {
            foreach ([false, true] as $active) {
                $before = $this->cat($cat);
                $this->assertConflict($this->req('PUT', "/v2/bonus-credit-categories/$cat/active", ['active' => $active], $w->definer), ApiDataBonusCredits::SOURCE_OWNED);
                $this->assertProblem($this->req('PUT', "/v2/bonus-credit-categories/$cat/active", ['active' => $active], $w->farDefiner), 403, 'forbidden');
                $this->assertSame($before, $this->cat($cat), $action . ($active ? ' / restore' : ' / archive'));
            }
        }
        $this->assertSame([], $w->dangerAudit('archiveCategory', 'Kingdom', $w->k));
        $this->assertSame([], $w->dangerAudit('restoreCategory', 'Kingdom', $w->k));
    }

    public function testASurveyCreditIsNeverChangedButMayBeRevoked(): void
    {
        $w = $this->w;
        foreach ($this->sources() as $label => $cat) {
            $c = $w->credit($w->target, $cat, ['granted_by' => $w->definer]);
            $before = $w->row('bonus_credit', 'bonus_credit_id', $c);
            $this->assertConflict($this->req('PATCH', "/v2/bonus-credits/$c", ['class_id' => $w->classId2], $w->definer), ApiDataBonusCredits::SOURCE_OWNED);
            $this->assertConflict($this->req('PATCH', "/v2/bonus-credits/$c", ['credits' => 0.5], $w->parkOfficer), ApiDataBonusCredits::SOURCE_OWNED);
            $this->assertProblem($this->req('PATCH', "/v2/bonus-credits/$c", ['credits' => 0.5], $w->farDefiner), 403, 'forbidden');
            $this->assertSame($before, $w->row('bonus_credit', 'bonus_credit_id', $c), $label);
            // Revoking stays an officer's correction.
            $this->assertSame(204, $this->req('DELETE', "/v2/bonus-credits/$c", null, $w->parkOfficer)->status, $label);
            $this->assertNotNull($w->row('bonus_credit', 'bonus_credit_id', $c)['revoked_at']);
        }
    }

    public function testNoGranterIsNamedForASurveyCategory(): void
    {
        $w = $this->w;
        foreach ($this->sources() as $label => $cat) {
            $this->assertConflict($this->req('POST', "/v2/kingdoms/{$w->k}/bonus-credit-granters", ['player_id' => $w->target, 'bonus_credit_category_id' => $cat], $w->definer), ApiDataBonusCredits::SOURCE_OWNED);
            $this->assertProblem($this->req('POST', "/v2/kingdoms/{$w->k}/bonus-credit-granters", ['player_id' => $w->target, 'bonus_credit_category_id' => $cat], $w->farDefiner), 403, 'forbidden');
            $this->assertSame(0, (int) $w->value('SELECT COUNT(*) FROM ' . DB_PREFIX . 'bonus_credit_granter WHERE kingdom_id = ? AND mundane_id = ?', [$w->k, $w->target]), $label);
        }
    }

    // ---- W-22 review 2, findings 1 to 3): Amtgard-wide survey categories -------------------------------

    /** An Amtgard-wide survey-owned category, adopted in $k (as switching the survey's credit on for $k records it). */
    private function adoptedOrkSurveyCategory(): int
    {
        $w = $this->w;
        $cat = $w->category(['name' => $w->tag . 'OrkSurvey', 'scope_type' => 'ork', 'scope_id' => 0, 'source_type' => 'survey', 'source_id' => 2147000004, 'created_by' => $w->admin]);
        $w->fx->insert('bonus_credit_adoption', ['category_id' => $cat, 'kingdom_id' => $w->k, 'adopted_by' => $w->definer, 'adopted_at' => '2026-11-01 00:00:00']);
        return $cat;
    }

    public function testAnAdoptedAmtgardWideSurveyCategoryIsSystemOnlyToo(): void
    {
        $w = $this->w;
        $cat = $this->adoptedOrkSurveyCategory();
        $before = $this->cat($cat);
        // Grant: the park officer may grant adopted Amtgard-wide credits at the park, but not this one.
        $this->assertConflict($this->grant($w->target, ['bonus_credit_category_id' => $cat], $w->parkOfficer), ApiDataBonusCredits::SOURCE_OWNED);
        $this->assertProblem($this->grant($w->target, ['bonus_credit_category_id' => $cat], $w->farOfficer), 403, 'forbidden');
        $this->assertSame([], $this->snapshot());
        // add_granter's adopted branch.
        $this->assertConflict($this->req('POST', "/v2/kingdoms/{$w->k}/bonus-credit-granters", ['player_id' => $w->target, 'bonus_credit_category_id' => $cat], $w->definer), ApiDataBonusCredits::SOURCE_OWNED);
        $this->assertSame(0, (int) $w->value('SELECT COUNT(*) FROM ' . DB_PREFIX . 'bonus_credit_granter WHERE kingdom_id = ? AND mundane_id = ?', [$w->k, $w->target]));
        // Archive and restore: the ORK admin (who may define Amtgard-wide categories) gets 409; a kingdom's definer 403.
        $admin = ['key' => ['key_type' => 'secret', 'scopes' => ['credits:write', 'admin:write']], 'actor' => $w->admin];
        foreach ([false, true] as $active) {
            $this->assertConflict($this->call('PUT', "/v2/bonus-credit-categories/$cat/active", $admin + ['body' => ['active' => $active]]), ApiDataBonusCredits::SOURCE_OWNED);
            $this->assertProblem($this->req('PUT', "/v2/bonus-credit-categories/$cat/active", ['active' => $active], $w->definer), 403, 'forbidden');
        }
        // PATCH of one of its credits.
        $c = $w->credit($w->target, $cat, ['granted_by' => 0]);
        $credit = $w->row('bonus_credit', 'bonus_credit_id', $c);
        $this->assertConflict($this->req('PATCH', "/v2/bonus-credits/$c", ['credits' => 0.5], $w->definer), ApiDataBonusCredits::SOURCE_OWNED);
        $this->assertProblem($this->req('PATCH', "/v2/bonus-credits/$c", ['credits' => 0.5], $w->farOfficer), 403, 'forbidden');
        $this->assertSame($credit, $w->row('bonus_credit', 'bonus_credit_id', $c));
        $this->assertSame($before, $this->cat($cat));
    }

    /**
     * Finding 1, ruled safer: withdrawing the adoption of a survey's Amtgard-wide category while the survey's credit is on in
     * that kingdom (its own switch, or one of its parks') is 409, since the survey would then show credit on and grant nothing.
     * Once the switches are off, the withdrawal goes ahead; a refused caller still gets 403 first.
     */
    public function testASurveysAdoptionIsNotWithdrawnWhileItsCreditIsOnThere(): void
    {
        $w = $this->w;
        $cat = $this->adoptedOrkSurveyCategory();
        $sid = $w->fx->insert('survey', ['scope_type' => 'ork', 'scope_id' => 0, 'title' => $w->tag . ' survey', 'slug' => strtolower($w->tag) . '-survey',
            'status' => 'open', 'created_by' => $w->admin, 'created_at' => '2026-11-01 00:00:00', 'updated_at' => '2026-11-01 00:00:00', 'bonus_category_id' => $cat]);
        $on = ['survey_id' => $sid, 'enabled_by' => $w->definer, 'enabled_at' => '2026-11-01 00:00:00'];
        $kingdomSwitch = $w->fx->insert('survey_credit', $on + ['grantor_type' => 'kingdom', 'grantor_id' => $w->k]);
        $path = "/v2/kingdoms/{$w->k}/bonus-credit-adoptions/$cat";
        $adopted = fn (): int => (int) $w->value('SELECT COUNT(*) FROM ' . DB_PREFIX . 'bonus_credit_adoption WHERE category_id = ? AND kingdom_id = ? AND withdrawn_at IS NULL', [$cat, $w->k]);

        $this->assertProblem($this->req('DELETE', $path, null, $w->farDefiner), 403, 'forbidden');
        $this->assertConflict($this->req('DELETE', $path, null, $w->definer), ApiDataBonusCredits::SOURCE_ADOPTION_IN_USE);
        $this->assertSame(1, $adopted());
        // A park's switch in the kingdom holds it too.
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'survey_credit SET disabled_at = ?, disabled_by = ? WHERE credit_id = ?')->execute(['2026-11-05 00:00:00', $w->definer, $kingdomSwitch]);
        $parkSwitch = $w->fx->insert('survey_credit', $on + ['grantor_type' => 'park', 'grantor_id' => $w->park2]);
        $this->assertConflict($this->req('DELETE', $path, null, $w->definer), ApiDataBonusCredits::SOURCE_ADOPTION_IN_USE);
        // Another kingdom's switch does not.
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'survey_credit SET grantor_type = \'kingdom\', grantor_id = ? WHERE credit_id = ?')->execute([$w->far, $parkSwitch]);
        $this->assertSame(204, $this->req('DELETE', $path, null, $w->definer)->status);
        $this->assertSame(0, $adopted());
        // Adopting again stays open.
        $this->assertSame(204, $this->req('PUT', $path, null, $w->definer)->status);
        $this->assertSame(1, $adopted());
    }

    /** Finding 3: a Legend is refused (403, the domain's own answer) before the category's source is told. */
    public function testALegendIsRefusedBeforeTheSourceIsTold(): void
    {
        $w = $this->w;
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'mundane SET is_legend = 1, legend_year = 2020 WHERE mundane_id = ?')->execute([$w->target]);
        $r = $this->grant($w->target, ['bonus_credit_category_id' => $this->catSurveyLive], $w->definer);
        $this->assertProblem($r, 403, 'forbidden');
        $this->assertSame([], $this->snapshot());
    }

    // ---- M-1 -------------------------------------------------------------------------------------------------------

    public function testAuthorityIsCheckedBeforeTheTargetsState(): void
    {
        $w = $this->w;
        $live = $w->credit($w->target, $w->catRepeat, ['credits' => 0.5]);
        $revoked = $w->credit($w->target, $w->catRepeat, ['credits' => 0.5, 'revoked_at' => '2026-11-03 00:00:00', 'revoked_by' => $w->definer]);
        $archived = $w->credit($w->target, $w->catArchived, ['credits' => 0.5]);
        foreach (['live' => $live, 'revoked' => $revoked, 'archived category' => $archived] as $label => $c) {
            $before = $w->row('bonus_credit', 'bonus_credit_id', $c);
            $this->assertProblem($this->req('PATCH', "/v2/bonus-credits/$c", ['credits' => 0.25], $w->farOfficer), 403, 'forbidden');
            $this->assertSame($before, $w->row('bonus_credit', 'bonus_credit_id', $c), $label);
        }
        // The same caller granting a live or an archived category: 403 alike.
        $this->assertProblem($this->grant($w->target, ['bonus_credit_category_id' => $w->catRepeat], $w->farOfficer), 403, 'forbidden');
        $this->assertProblem($this->grant($w->target, ['bonus_credit_category_id' => $w->catArchived], $w->farOfficer), 403, 'forbidden');
        $this->assertProblem($this->grant($w->target, ['bonus_credit_category_id' => $w->catArchived, 'scope_type' => 'park', 'scope_id' => $w->farPark], $w->farOfficer), 403, 'forbidden');
        // With authority the state answers.
        $this->assertProblem($this->req('PATCH', "/v2/bonus-credits/$revoked", ['credits' => 0.25], $w->definer), 409, 'conflict');
        $this->assertProblem($this->grant($w->target, ['bonus_credit_category_id' => $w->catArchived], $w->definer), 409, 'conflict');
        $this->assertCount(3, $this->snapshot());
    }

    // ---- M-2 -------------------------------------------------------------------------------------------------------

    public function testACreditOfAnArchivedCategoryIsNeverRaised(): void
    {
        $w = $this->w;
        $c = $w->credit($w->target, $w->catArchived, ['credits' => 0.5]);
        $this->assertConflict($this->req('PATCH', "/v2/bonus-credits/$c", ['credits' => 0.75], $w->definer), ApiDataBonusCredits::ARCHIVED_RAISE);
        $this->assertSame('0.50', (string) $w->row('bonus_credit', 'bonus_credit_id', $c)['credits']);
        $r = $this->req('PATCH', "/v2/bonus-credits/$c", ['credits' => 0.25, 'class_id' => $w->classId2], $w->definer);
        $this->assertSame(200, $r->status, (string) $r->body);
        $row = $w->row('bonus_credit', 'bonus_credit_id', $c);
        $this->assertSame('0.25', (string) $row['credits']);
        $this->assertSame((string) $w->classId2, (string) $row['class_id']);
        $this->assertSame(200, $this->req('PATCH', "/v2/bonus-credits/$c", ['credits' => 0.25], $w->definer)->status, 'the same amount is no raise');
    }
}

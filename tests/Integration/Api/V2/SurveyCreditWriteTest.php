<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/W19WriteFixture.php';

/**
 * W-19.2: a survey's bonus-credit switch (PUT and DELETE `…/credit`) and credit reconciliations, through the real kernel
 * and the compiled routes (run `php tools/api-spec/build.php` first). World: W19WriteFixture. Every count is scoped to
 * fixture ids.
 */
final class SurveyCreditWriteTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['surveys:write']];

    private W19WriteFixture $w;

    protected function setUp(): void
    {
        parent::setUp();
        $this->w = new W19WriteFixture($this->pdo);
    }

    protected function tearDown(): void
    {
        if (isset($this->w)) {
            $this->w->cleanup();
            unset($this->w);
        }
        parent::tearDown();
    }

    private function req(string $method, string $path, ?array $body, ?int $actor, array $key = self::KEY, array $query = []): \Ork\Api\Kernel\Response
    {
        $opts = ['key' => $key] + ($body !== null ? ['body' => $body] : []) + ($query !== [] ? ['query' => $query] : []);
        if ($actor !== null) {
            $opts['actor'] = $actor;
        }
        return $this->call($method, $path, $opts);
    }

    private function put(int $sid, string $type, int $id, ?int $actor, array $key = self::KEY, array $extra = []): \Ork\Api\Kernel\Response
    {
        return $this->req('PUT', "/v2/surveys/$sid/credit", $extra + ['grantor_type' => $type, 'grantor_id' => $id], $actor, $key);
    }

    private function delete(int $sid, string $type, int $id, ?int $actor): \Ork\Api\Kernel\Response
    {
        return $this->req('DELETE', "/v2/surveys/$sid/credit", null, $actor, self::KEY, ['grantor_type' => $type, 'grantor_id' => (string) $id]);
    }

    /** A full response with the credit line shown, owed a credit (stored as the website's submit stores it). */
    private function owed(array $s, int $player): void
    {
        $r = (new SurveyResponse())->submit($s['survey'], $player, [$s['single'] => $s['yes']], 'full', 30, false, true);
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
    }

    /** @return list<array<string,mixed>> */
    private function switches(int $sid): array
    {
        return $this->w->rows('SELECT * FROM ' . DB_PREFIX . 'survey_credit WHERE survey_id = ? ORDER BY credit_id', [$sid]);
    }

    /** @return list<array<string,mixed>> */
    private function credits(int $sid): array
    {
        return $this->w->rows('SELECT b.* FROM ' . DB_PREFIX . 'survey_credit_grant g JOIN ' . DB_PREFIX . 'bonus_credit b ON b.bonus_credit_id = g.bonus_credit_id WHERE g.survey_id = ? ORDER BY b.mundane_id', [$sid]);
    }

    private function categoryId(int $sid): int
    {
        return (int) $this->w->value('SELECT COALESCE(bonus_category_id, 0) FROM ' . DB_PREFIX . 'survey WHERE survey_id = ?', [$sid]);
    }

    private function categories(int $sid): int
    {
        return (int) $this->w->value('SELECT COUNT(*) FROM ' . DB_PREFIX . "bonus_credit_category WHERE source_type = 'survey' AND source_id = ?", [$sid]);
    }

    private function activity(int $sid): array
    {
        return $this->w->rows('SELECT * FROM ' . DB_PREFIX . "survey_activity WHERE survey_id = ? AND action = 'credit' ORDER BY activity_id", [$sid]);
    }

    // ---- boundary ---------------------------------------------------------------------------------------------------

    public function testBoundaryCases(): void
    {
        $w = $this->w;
        $sid = $w->openSurvey()['survey'];
        $this->assertBoundary('setSurveyCredit', ['survey_id' => $sid], ['grantor_type' => 'kingdom', 'grantor_id' => $w->k]);
        $this->assertBoundary('deleteSurveyCredit', ['survey_id' => $sid], null, ['grantor_type' => 'kingdom', 'grantor_id' => (string) $w->k]);
        $this->assertBoundary('createSurveyCreditReconciliation', ['survey_id' => $sid], []);
        $this->assertSame([], $this->switches($sid));
    }

    // ---- PUT …/credit -----------------------------------------------------------------------------------------------

    public function testAnOfficerTurnsCreditOnAndOwedRespondentsAreCredited(): void
    {
        $w = $this->w;
        $s = $w->openSurvey();
        $sid = $s['survey'];
        $this->owed($s, $w->resp);
        $r = $this->put($sid, 'kingdom', $w->k, $w->kOfficer);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'SurveyCreditChange');
        $d = $this->json($r)['data'];
        $cat = $this->categoryId($sid);
        $this->assertGreaterThan(0, $cat);
        [$sw] = $this->switches($sid);
        $this->assertSame(['credit_id' => (int) $sw['credit_id'], 'bonus_credit_category_id' => $cat, 'already' => false, 'granted' => 1, 'skipped' => 0, 'pending' => 0, 'remaining' => 0], $d);
        $this->assertSame([(string) $w->kOfficer, 'kingdom', (string) $w->k, null], [(string) $sw['enabled_by'], $sw['grantor_type'], (string) $sw['grantor_id'], $sw['disabled_at']]);
        // The category is the survey's own, in the owning kingdom (never a client value).
        $row = $w->row('bonus_credit_category', 'category_id', $cat);
        $this->assertSame(['kingdom', (string) $w->k, 'survey', (string) $sid], [$row['scope_type'], (string) $row['scope_id'], $row['source_type'], (string) $row['source_id']]);
        $credits = $this->credits($sid);
        $this->assertCount(1, $credits);
        $this->assertSame([(string) $w->resp, (string) $cat, (string) $w->kOfficer], [(string) $credits[0]['mundane_id'], (string) $credits[0]['category_id'], (string) $credits[0]['granted_by']]);
        $this->assertSame((string) $w->kOfficer, (string) $this->activity($sid)[0]['mundane_id'], 'the activity row names the actor');
        // Again: nothing new, one switch, one category, one credit.
        $again = $this->json($this->put($sid, 'kingdom', $w->k, $w->kOfficer))['data'];
        $this->assertTrue($again['already']);
        $this->assertSame(0, $again['granted']);
        $this->assertCount(1, $this->switches($sid));
        $this->assertSame(1, $this->categories($sid));
        $this->assertCount(1, $this->credits($sid));
    }

    public function testAParkOfficerSwitchesOnForTheirPark(): void
    {
        $w = $this->w;
        $sid = $w->openSurvey()['survey'];
        $r = $this->put($sid, 'park', $w->park, $w->parkOfficer);
        $this->assertSame(200, $r->status, (string) $r->body);
        [$sw] = $this->switches($sid);
        $this->assertSame(['park', (string) $w->park, (string) $w->parkOfficer], [$sw['grantor_type'], (string) $sw['grantor_id'], (string) $sw['enabled_by']]);
        // The category is still the owning kingdom's.
        $this->assertSame((string) $w->k, (string) $w->row('bonus_credit_category', 'category_id', $this->categoryId($sid))['scope_id']);
    }

    public function testCreditCannotBePointedAtAnyCategory(): void
    {
        $w = $this->w;
        $sid = $w->openSurvey()['survey'];
        $farCat = $w->w->fx->insert('bonus_credit_category', ['scope_type' => 'kingdom', 'scope_id' => $w->far, 'name' => "{$w->tag} far cat", 'source_type' => 'manual', 'source_id' => 0, 'created_by' => $w->farOfficer, 'created_at' => '2026-11-01 10:00:00']);
        foreach (['bonus_credit_category_id', 'category_id', 'bonus_category_id'] as $prop) {
            $r = $this->put($sid, 'kingdom', $w->k, $w->kOfficer, self::KEY, [$prop => $farCat]);
            $this->assertProblem($r, 422, 'validation_failed');
            $this->assertSame("body.$prop", $this->json($r)['errors'][0]['field']);
        }
        $this->assertSame([], $this->switches($sid));
        $this->assertSame(0, $this->categoryId($sid));
        // Switching on afterwards makes the survey's own category, never the far one.
        $this->assertSame(200, $this->put($sid, 'kingdom', $w->k, $w->kOfficer)->status);
        $this->assertNotSame($farCat, $this->categoryId($sid));
        $this->assertSame('0', (string) $w->value('SELECT COUNT(*) FROM ' . DB_PREFIX . 'bonus_credit WHERE category_id = ?', [$farCat]));
    }

    public function testCrossTenantAndUnauthorizedCallersChangeNothing(): void
    {
        $w = $this->w;
        $s = $w->openSurvey();
        $sid = $s['survey'];
        $this->owed($s, $w->resp);
        // Another kingdom's officer, for this kingdom (403) or for their own, which the survey does not reach (422).
        $this->assertProblem($this->put($sid, 'kingdom', $w->k, $w->farOfficer), 403, 'forbidden');
        $far = $this->put($sid, 'kingdom', $w->far, $w->farOfficer);
        $this->assertProblem($far, 422, 'validation_failed');
        $this->assertSame('body.grantor_id', $this->json($far)['errors'][0]['field']);
        $this->assertProblem($this->put($sid, 'park', $w->farPark, $w->farOfficer), 422, 'validation_failed');
        // No authority at all, or a park officer for the kingdom.
        $this->assertProblem($this->put($sid, 'kingdom', $w->k, $w->stranger), 403, 'forbidden');
        $this->assertProblem($this->put($sid, 'kingdom', $w->k, $w->parkOfficer), 403, 'forbidden');
        $this->assertProblem($this->put(999999999, 'kingdom', $w->k, $w->kOfficer), 404, 'not_found');
        $this->assertSame([], $this->switches($sid));
        $this->assertSame(0, $this->categories($sid));
        $this->assertSame([], $this->credits($sid));
    }

    public function testTheSurveysStateGatesTheSwitch(): void
    {
        $w = $this->w;
        // A draft: its owner may set the credit up; anyone else is refused as for the panel (403), whatever they hold.
        $draft = $w->openSurvey(['status' => 'draft', 'opened_at' => null])['survey'];
        $this->assertProblem($this->put($draft, 'park', $w->park, $w->parkOfficer), 403, 'forbidden');
        $this->assertSame([], $this->switches($draft));
        $this->assertSame(200, $this->put($draft, 'kingdom', $w->k, $w->kOfficer)->status);
        // No Any ORK Data choice, or archived: 409.
        $gate = $w->openSurvey(['data_gate_enabled' => 0])['survey'];
        $this->assertProblem($this->put($gate, 'kingdom', $w->k, $w->kOfficer), 409, 'conflict');
        $archived = $w->openSurvey(['status' => 'archived'])['survey'];
        $this->assertProblem($this->put($archived, 'kingdom', $w->k, $w->kOfficer), 409, 'conflict');
        $this->assertSame([], $this->switches($gate));
        $this->assertSame([], $this->switches($archived));
    }

    public function testTheGrantorPairIsValidated(): void
    {
        $w = $this->w;
        $sid = $w->openSurvey()['survey'];
        $this->assertProblem($this->req('PUT', "/v2/surveys/$sid/credit", ['grantor_type' => 'kingdom'], $w->kOfficer), 422, 'validation_failed');
        $this->assertProblem($this->req('PUT', "/v2/surveys/$sid/credit", ['grantor_id' => $w->k], $w->kOfficer), 422, 'validation_failed');
        $this->assertProblem($this->put($sid, 'unit', $w->k, $w->kOfficer), 422, 'validation_failed');
        $this->assertProblem($this->req('DELETE', "/v2/surveys/$sid/credit", null, $w->kOfficer, self::KEY, ['grantor_type' => 'kingdom']), 422, 'validation_failed');
        $this->assertSame([], $this->switches($sid));
    }

    public function testAnAdminNeedsAdminWriteWhenTheGrantIsTheirOnlyAuthority(): void
    {
        $w = $this->w;
        $sid = $w->openSurvey()['survey'];
        $this->assertProblem($this->put($sid, 'kingdom', $w->k, $w->admin), 403, 'forbidden');
        $this->assertSame([], $this->switches($sid));
        $r = $this->put($sid, 'kingdom', $w->k, $w->admin, ['key_type' => 'secret', 'scopes' => ['surveys:write', 'admin:write']]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame((string) $w->admin, (string) $this->switches($sid)[0]['enabled_by']);
    }

    // ---- DELETE …/credit --------------------------------------------------------------------------------------------

    public function testSwitchingOffKeepsCreditsGivenAndStopsLaterOnes(): void
    {
        $w = $this->w;
        $s = $w->openSurvey();
        $sid = $s['survey'];
        $this->owed($s, $w->resp);
        $this->put($sid, 'kingdom', $w->k, $w->kOfficer);
        $this->assertProblem($this->delete($sid, 'kingdom', $w->k, $w->farOfficer), 403, 'forbidden');
        $this->assertNull($this->switches($sid)[0]['disabled_at']);
        $r = $this->delete($sid, 'kingdom', $w->k, $w->kOfficer);
        $this->assertSame(204, $r->status, (string) $r->body);
        [$sw] = $this->switches($sid);
        $this->assertNotNull($sw['disabled_at']);
        $this->assertSame((string) $w->kOfficer, (string) $sw['disabled_by']);
        $this->assertCount(1, $this->credits($sid), 'a credit already given stays');
        $this->assertSame(['enable', 'disable'], array_map(static fn (array $a): string => json_decode((string) $a['detail'], true)['action'], $this->activity($sid)));
        // Off again is a no-op; a switch that was never on is 404.
        $this->assertSame(204, $this->delete($sid, 'kingdom', $w->k, $w->kOfficer)->status);
        $this->assertCount(2, $this->activity($sid));
        $this->assertProblem($this->delete($sid, 'park', $w->park, $w->kOfficer), 404, 'not_found');
        // A later response earns nothing from it.
        $this->owed($s, $w->resp2);
        $this->assertCount(1, $this->credits($sid));
    }

    // ---- POST …/credit/reconciliations -----------------------------------------------------------------------------

    public function testAReconciliationPostsOwedCreditsOnceAndOnlyUnderTheCategorysRules(): void
    {
        $w = $this->w;
        $s = $w->openSurvey();
        $sid = $s['survey'];
        $this->put($sid, 'kingdom', $w->k, $w->kOfficer);
        // A full response noticed but never credited live (as if the live grant failed): owed.
        $w->w->response($sid, ['consent' => 'full', 'mundane_id' => $w->resp, 'kingdom_id' => $w->k, 'park_id' => $w->park, 'credit_notice' => 1, 'submitted_at' => '2026-11-20 10:00:00']);
        $w->w->fx->insert('survey_participation', ['survey_id' => $sid, 'mundane_id' => $w->resp]);
        $this->assertProblem($this->req('POST', "/v2/surveys/$sid/credit/reconciliations", [], $w->stranger), 403, 'forbidden');
        $this->assertProblem($this->req('POST', "/v2/surveys/$sid/credit/reconciliations", [], $w->farOfficer), 403, 'forbidden');
        $this->assertSame([], $this->credits($sid));
        $r = $this->req('POST', "/v2/surveys/$sid/credit/reconciliations", [], $w->kOfficer);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'SurveyCreditReconciliation');
        $this->assertSame(['granted' => 1, 'skipped' => 0, 'pending' => 0, 'remaining' => 0], $this->json($r)['data']);
        $this->assertCount(1, $this->credits($sid));
        // Re-running changes nothing (one credit per player per survey).
        $this->assertSame(['granted' => 0, 'skipped' => 0, 'pending' => 0, 'remaining' => 0], $this->json($this->req('POST', "/v2/surveys/$sid/credit/reconciliations", [], $w->kOfficer))['data']);
        $this->assertCount(1, $this->credits($sid));
        // An archived category gives nothing more: the owed credit stays owed.
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'bonus_credit_category SET archived_at = ?, archived_by = ? WHERE category_id = ?')->execute(['2026-11-21 10:00:00', $w->kOfficer, $this->categoryId($sid)]);
        $w->w->response($sid, ['consent' => 'full', 'mundane_id' => $w->resp2, 'kingdom_id' => $w->k, 'park_id' => $w->park, 'credit_notice' => 1, 'submitted_at' => '2026-11-20 11:00:00']);
        $w->w->fx->insert('survey_participation', ['survey_id' => $sid, 'mundane_id' => $w->resp2]);
        $d = $this->json($this->req('POST', "/v2/surveys/$sid/credit/reconciliations", [], $w->kOfficer))['data'];
        $this->assertSame(0, $d['granted']);
        $this->assertCount(1, $this->credits($sid));
        $this->assertSame('0', (string) $w->value('SELECT COUNT(*) FROM ' . DB_PREFIX . 'bonus_credit WHERE mundane_id = ?', [$w->resp2]));
    }

    public function testAnOfficerActingForAReachedOrgReconcilesAndHalfAPairIs422(): void
    {
        $w = $this->w;
        $sid = $w->openSurvey()['survey'];
        $this->put($sid, 'park', $w->park, $w->parkOfficer);
        $r = $this->req('POST', "/v2/surveys/$sid/credit/reconciliations", ['grantor_type' => 'park', 'grantor_id' => $w->park], $w->parkOfficer);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertProblem($this->req('POST', "/v2/surveys/$sid/credit/reconciliations", [], $w->parkOfficer), 403, 'forbidden');
        $this->assertProblem($this->req('POST', "/v2/surveys/$sid/credit/reconciliations", ['grantor_type' => 'park'], $w->parkOfficer), 422, 'validation_failed');
    }

    // ---- acting key -------------------------------------------------------------------------------------------------

    public function testAnActingKeySwitchesCreditAsItsOwner(): void
    {
        $w = $this->w;
        $sid = $w->openSurvey()['survey'];
        $key = ['key_type' => 'secret', 'scopes' => ['surveys:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $w->kOfficer, 'owner_confirmed_at' => gmdate('Y-m-d H:i:s')];
        $r = $this->put($sid, 'kingdom', $w->k, null, $key);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame((string) $w->kOfficer, (string) $this->switches($sid)[0]['enabled_by']);
        $this->assertSame((string) $w->kOfficer, (string) $w->row('bonus_credit_category', 'category_id', $this->categoryId($sid))['created_by']);
        $this->assertSame((string) $w->kOfficer, (string) $this->activity($sid)[0]['mundane_id']);
        $audit = array_values(array_filter($this->auditRows((string) $this->lastRequest->requestId), static fn (array $a): bool => $a['event'] === 'request.write'));
        $this->assertCount(1, $audit);
        $this->assertSame((string) $w->kOfficer, (string) $audit[0]['actor_mundane_id']);
        $this->assertSame('setSurveyCredit', $audit[0]['operation']);
        $far = ['key_type' => 'secret', 'scopes' => ['surveys:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $w->farOfficer, 'owner_confirmed_at' => gmdate('Y-m-d H:i:s')];
        $this->assertProblem($this->req('DELETE', "/v2/surveys/$sid/credit", null, null, $far, ['grantor_type' => 'kingdom', 'grantor_id' => (string) $w->k]), 403, 'forbidden');
        $this->assertNull($this->switches($sid)[0]['disabled_at']);
    }
}

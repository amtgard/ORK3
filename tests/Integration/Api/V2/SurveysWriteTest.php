<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/W18WriteFixture.php';

/**
 * W-18.1: create, change, delete, clone and set the status of a survey (run `php tools/api-spec/build.php` first:
 * assertBoundary reads the built spec). World: W18WriteFixture. Every count is scoped to fixture ids.
 */
final class SurveysWriteTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['surveys:write']];

    private W18WriteFixture $w;

    protected function setUp(): void
    {
        parent::setUp();
        $this->w = new W18WriteFixture($this->pdo);
    }

    protected function tearDown(): void
    {
        if (isset($this->w)) {
            $this->w->cleanup();
            unset($this->w);
        }
        parent::tearDown();
    }

    private function req(string $method, string $path, ?array $body, ?int $actor, array $key = self::KEY, array $headers = []): \Ork\Api\Kernel\Response
    {
        $opts = ['key' => $key] + ($body !== null ? ['body' => $body] : []) + ($headers !== [] ? ['headers' => $headers] : []);
        if ($actor !== null) {
            $opts['actor'] = $actor;
        }
        return $this->call($method, $path, $opts);
    }

    private function createBody(array $over = []): array
    {
        return $over + ['scope_type' => 'kingdom', 'scope_id' => $this->w->k, 'title' => "{$this->w->tag} New survey"];
    }

    /** A draft survey of $k with one page and a two-option single-choice question (ready to open). @return array{0:int,1:int,2:int} */
    private function ready(array $over = []): array
    {
        $w = $this->w;
        $sid = $w->survey($over);
        $page = $w->page($sid);
        $q = $w->question($sid, $page, 'single', 'Pick one');
        $w->option($q, 'Yes', 0);
        $w->option($q, 'No', 1);
        return [$sid, $page, $q];
    }

    private function titled(string $title): int
    {
        return (int) $this->w->value('SELECT COUNT(*) FROM ' . DB_PREFIX . 'survey WHERE title = ?', [$title]);
    }

    private function activity(int $sid, string $action): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'survey_activity WHERE survey_id = ? AND action = ? ORDER BY activity_id');
        $st->execute([$sid, $action]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    // ---- boundary ---------------------------------------------------------------------------------------------------

    public function testBoundaryCases(): void
    {
        [$sid] = $this->ready();
        $this->assertBoundary('createSurvey', [], $this->createBody());
        $this->assertBoundary('updateSurvey', ['survey_id' => $sid], ['title' => 'x']);
        $this->assertBoundary('deleteSurvey', ['survey_id' => $sid]);
        $this->assertBoundary('cloneSurvey', ['survey_id' => $sid]);
        $this->assertBoundary('setSurveyStatus', ['survey_id' => $sid], ['status' => 'open']);
        $this->assertBoundary('deleteSurveyResponses', ['survey_id' => $sid], null, ['confirm' => 'true']);
    }

    // ---- POST /surveys ----------------------------------------------------------------------------------------------

    public function testAKingdomOfficerCreatesADraftWithOnePageAttributedToThem(): void
    {
        $w = $this->w;
        $r = $this->req('POST', '/v2/surveys', $this->createBody(), $w->kOfficer);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'Survey');
        $d = $this->json($r)['data'];
        $this->assertSame("/api/v2/surveys/{$d['survey_id']}", $this->header($r, 'Location'));
        $this->assertSame('draft', $d['status']);
        $this->assertSame('kingdom', $d['scope_type']);
        $this->assertSame($w->k, $d['scope_id']);
        $this->assertSame("{$w->tag} New survey", $d['title']);
        $this->assertCount(1, $d['pages']);
        $this->assertSame([], $d['pages'][0]['questions']);
        $this->assertFalse($d['locked']);
        $row = $w->row('survey', 'survey_id', $d['survey_id']);
        $this->assertSame((string) $w->kOfficer, (string) $row['created_by']);
        $this->assertSame((string) $w->kOfficer, (string) $row['updated_by']);
        $this->assertSame((string) $w->kOfficer, (string) $this->activity($d['survey_id'], 'create')[0]['mundane_id'], 'the activity row names the actor (CO-8)');
        // The same body as the GET shows.
        $get = $this->req('GET', "/v2/surveys/{$d['survey_id']}", null, $w->kOfficer, ['key_type' => 'secret', 'scopes' => ['surveys:read']]);
        $this->assertSame($d, $this->json($get)['data']);
    }

    public function testParkAndAmtgardWideScopes(): void
    {
        $w = $this->w;
        $park = $this->req('POST', '/v2/surveys', $this->createBody(['scope_type' => 'park', 'scope_id' => $w->park, 'title' => "{$w->tag} Park one"]), $w->parkOfficer);
        $this->assertSame(201, $park->status, (string) $park->body);
        $this->assertSame($w->park, $this->json($park)['data']['scope_id']);
        // A kingdom officer may create at a park of their kingdom.
        $this->assertSame(201, $this->req('POST', '/v2/surveys', $this->createBody(['scope_type' => 'park', 'scope_id' => $w->park2, 'title' => "{$w->tag} Park two"]), $w->kOfficer)->status);
        // Amtgard-wide is an ORK admin's, and an admin whose authority is only the global grant needs admin:write.
        $ork = ['scope_type' => 'ork', 'title' => "{$w->tag} Wide"];
        $this->assertProblem($this->req('POST', '/v2/surveys', $ork, $w->admin), 403, 'insufficient_scope');
        $this->assertSame(0, $this->titled("{$w->tag} Wide"));
        $ok = $this->req('POST', '/v2/surveys', $ork + ['scope_id' => null], $w->admin, ['key_type' => 'secret', 'scopes' => ['surveys:write', 'admin:write'], 'owner_mundane_id' => $w->admin]);
        $this->assertSame(201, $ok->status, (string) $ok->body);
        $d = $this->json($ok)['data'];
        $this->assertSame('ork', $d['scope_type']);
        $this->assertNull($d['scope_id']);
        $this->assertSame('All of Amtgard', $d['scope_name']);
    }

    public function testCrossTenantAndUnauthorizedCallersCreateNothing(): void
    {
        $w = $this->w;
        $title = "{$w->tag} Refused";
        $body = $this->createBody(['title' => $title]);
        $this->assertProblem($this->req('POST', '/v2/surveys', $body, $w->stranger), 403, 'forbidden');
        $this->assertProblem($this->req('POST', '/v2/surveys', $body, $w->farOfficer), 403, 'forbidden');
        $this->assertProblem($this->req('POST', '/v2/surveys', $body, $w->parkOfficer), 403, 'forbidden');
        $this->assertProblem($this->req('POST', '/v2/surveys', ['scope_type' => 'ork', 'title' => $title], $w->kOfficer), 403, 'forbidden');
        $this->assertProblem($this->req('POST', '/v2/surveys', $this->createBody(['title' => $title, 'scope_id' => 2147000000]), $w->kOfficer), 404, 'not_found');
        $this->assertProblem($this->req('POST', '/v2/surveys', $this->createBody(['title' => $title, 'scope_type' => 'park', 'scope_id' => $w->farPark]), $w->parkOfficer), 403, 'forbidden');
        $this->assertSame(0, $this->titled($title));
    }

    public function testBadTitlesAndScopesAre422(): void
    {
        $w = $this->w;
        $this->assertProblem($this->req('POST', '/v2/surveys', $this->createBody(['title' => '   ']), $w->kOfficer), 422, 'validation_failed');
        $this->assertProblem($this->req('POST', '/v2/surveys', $this->createBody(['title' => '']), $w->kOfficer), 422, 'validation_failed');
        $this->assertProblem($this->req('POST', '/v2/surveys', $this->createBody(['title' => str_repeat('x', 201)]), $w->kOfficer), 422, 'validation_failed');
        $r = $this->req('POST', '/v2/surveys', ['scope_type' => 'ork', 'scope_id' => 5, 'title' => 'x'], $w->admin, ['key_type' => 'secret', 'scopes' => ['surveys:write', 'admin:write']]);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertSame('body.scope_id', $this->json($r)['errors'][0]['field']);
    }

    public function testIdempotencyIsOptionalAndAReplayCreatesOneSurvey(): void
    {
        $w = $this->w;
        $title = "{$w->tag} Replayed";
        $idem = 'w18-' . bin2hex(random_bytes(8));
        $h = ['Idempotency-Key' => $idem];
        try {
            $first = $this->req('POST', '/v2/surveys', $this->createBody(['title' => $title]), $w->kOfficer, self::KEY, $h);
            $second = $this->req('POST', '/v2/surveys', $this->createBody(['title' => $title]), $w->kOfficer, self::KEY, $h);
            $this->assertSame(201, $first->status, (string) $first->body);
            $this->assertSame(201, $second->status);
            $this->assertSame('true', $this->header($second, 'Idempotent-Replayed'));
            $this->assertSame($this->json($first)['data']['survey_id'], $this->json($second)['data']['survey_id']);
            $this->assertSame(1, $this->titled($title));
            $this->assertProblem($this->req('POST', '/v2/surveys', $this->createBody(['title' => $title . ' other']), $w->kOfficer, self::KEY, $h), 422, 'idempotency_key_reuse');
        } finally {
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'api_idempotency WHERE idem_key_hash = ?')->execute([hash('sha256', $idem)]);
        }
        // Without a key a retry makes a second survey (the key is optional).
        $this->req('POST', '/v2/surveys', $this->createBody(['title' => "{$title} 2"]), $w->kOfficer);
        $this->req('POST', '/v2/surveys', $this->createBody(['title' => "{$title} 2"]), $w->kOfficer);
        $this->assertSame(2, $this->titled("{$title} 2"));
    }

    public function testAKingdomOrParkScopeWithoutAScopeIdIs422BeforeThePolicy(): void
    {
        $w = $this->w;
        $title = "{$w->tag} NoScopeId";
        foreach (['kingdom', 'park'] as $type) {
            foreach ([['scope_type' => $type, 'title' => $title], ['scope_type' => $type, 'scope_id' => null, 'title' => $title]] as $body) {
                foreach ([$w->kOfficer, $w->stranger] as $who) {
                    $r = $this->req('POST', '/v2/surveys', $body, $who);
                    $this->assertProblem($r, 422, 'validation_failed');
                    $this->assertSame(['body.scope_id', 'required'], [$this->json($r)['errors'][0]['field'], $this->json($r)['errors'][0]['code']]);
                }
            }
        }
        $this->assertSame(0, $this->titled($title));
        // An unknown id is still 404, and a refused caller of a real org 403.
        $this->assertProblem($this->req('POST', '/v2/surveys', ['scope_type' => 'park', 'scope_id' => 2147000000, 'title' => $title], $w->kOfficer), 404, 'not_found');
        $this->assertProblem($this->req('POST', '/v2/surveys', ['scope_type' => 'kingdom', 'scope_id' => $w->far, 'title' => $title], $w->kOfficer), 403, 'forbidden');
    }

    // ---- PATCH /surveys/{id} ----------------------------------------------------------------------------------------

    public function testPatchChangesOnlyTheSentPropertiesAndNullClears(): void
    {
        $w = $this->w;
        [$sid] = $this->ready(['description' => 'Old', 'welcome_md' => 'Hello', 'accent_color' => '#112233', 'results_share' => 'none']);
        $r = $this->req('PATCH', "/v2/surveys/$sid", [
            'title' => "{$w->tag} Renamed", 'description' => null, 'close_at' => '2031-01-31T23:59:00', 'audience_kingdom_ids' => [$w->k, $w->far],
            'audience_min_tenure_months' => 6, 'audience_recent_months' => 3, 'show_progress' => false, 'accent_color' => '#AABBCC', 'results_share' => 'scoped',
            'results_share_timing' => 'ongoing', 'allow_resume' => false, 'data_gate_enabled' => true,
        ], $w->kOfficer);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'Survey');
        $d = $this->json($r)['data'];
        $this->assertSame("{$w->tag} Renamed", $d['title']);
        $this->assertNull($d['description']);
        $this->assertSame('Hello', $d['welcome_md'], 'an unsent property is left alone');
        $this->assertSame('2031-01-31T23:59:00', $d['close_at']);
        $this->assertSame([$w->k, $w->far], $d['audience_kingdom_ids']);
        $this->assertSame(6, $d['audience_min_tenure_months']);
        $this->assertSame(3, $d['audience_recent_months']);
        $this->assertFalse($d['show_progress']);
        $this->assertFalse($d['allow_resume']);
        $this->assertSame('#aabbcc', $d['accent_color']);
        $this->assertSame('scoped', $d['results_share']);
        $this->assertSame('ongoing', $d['results_share_timing']);
        $this->assertSame('draft', $d['status']);
        $row = $w->row('survey', 'survey_id', $sid);
        $this->assertSame((string) $w->kOfficer, (string) $row['updated_by']);
        $this->assertSame((string) $w->kOfficer, (string) $this->activity($sid, 'update')[0]['mundane_id']);
        // null clears the colour; an empty body changes nothing.
        $this->assertNull($this->json($this->req('PATCH', "/v2/surveys/$sid", ['accent_color' => null, 'close_at' => null], $w->kOfficer))['data']['accent_color']);
        $this->assertSame(200, $this->req('PATCH', "/v2/surveys/$sid", [], $w->kOfficer)->status);
    }

    public function testNoGenericPatchReachesTheStatusOrTheCreditCategory(): void
    {
        $w = $this->w;
        [$sid] = $this->ready();
        foreach (['status' => 'open', 'bonus_credit_category_id' => 5, 'slug' => 'x', 'response_count' => 3, 'opened_at' => '2026-01-01T00:00:00', 'created_by' => $w->stranger] as $k => $v) {
            $r = $this->req('PATCH', "/v2/surveys/$sid", [$k => $v], $w->kOfficer);
            $this->assertProblem($r, 422, 'validation_failed');
            $this->assertSame("body.$k", $this->json($r)['errors'][0]['field']);
        }
        $row = $w->row('survey', 'survey_id', $sid);
        $this->assertSame('draft', $row['status']);
        $this->assertNull($row['opened_at']);
        $this->assertSame((string) $w->kOfficer, (string) $row['created_by']);
    }

    public function testRefusedPatchesChangeNothing(): void
    {
        $w = $this->w;
        [$sid] = $this->ready(['title' => "{$w->tag} Keep"]);
        $this->assertProblem($this->req('PATCH', "/v2/surveys/$sid", ['title' => 'Hijack'], $w->farOfficer), 403, 'forbidden');
        $this->assertProblem($this->req('PATCH', "/v2/surveys/$sid", ['title' => 'Hijack'], $w->stranger), 403, 'forbidden'); // a draft: S17-3
        $this->assertProblem($this->req('PATCH', '/v2/surveys/2147000000', ['title' => 'x'], $w->kOfficer), 404, 'not_found');
        $this->assertSame("{$w->tag} Keep", $w->row('survey', 'survey_id', $sid)['title']);
        // A draft or an open survey gives a refused caller the same 403: only the id's existence is observable.
        $w->lock($sid);
        $this->assertProblem($this->req('PATCH', "/v2/surveys/$sid", ['title' => 'Hijack'], $w->farOfficer), 403, 'forbidden');
    }

    public function testAnAdminNeedsAdminWriteWhenTheirOnlyAuthorityIsTheGrant(): void
    {
        $w = $this->w;
        [$sid] = $this->ready();
        $this->assertProblem($this->req('PATCH', "/v2/surveys/$sid", ['title' => "{$w->tag} Admin"], $w->admin), 403, 'insufficient_scope');
        $ok = $this->req('PATCH', "/v2/surveys/$sid", ['title' => "{$w->tag} Admin"], $w->admin, ['key_type' => 'secret', 'scopes' => ['surveys:write', 'admin:write'], 'owner_mundane_id' => $w->admin]);
        $this->assertSame(200, $ok->status, (string) $ok->body);
    }

    public function testValuesTheSurveyCannotHoldAre422OnTheirField(): void
    {
        $w = $this->w;
        [$sid] = $this->ready();
        [$other] = $this->ready();
        $foreignImage = $w->image($other);
        $r = $this->req('PATCH', "/v2/surveys/$sid", ['welcome_image_id' => $foreignImage], $w->kOfficer);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertSame('body.welcome_image_id', $this->json($r)['errors'][0]['field']);
        $r = $this->req('PATCH', "/v2/surveys/$sid", ['thanks_image_id' => 2147000000], $w->kOfficer);
        $this->assertSame('body.thanks_image_id', $this->json($r)['errors'][0]['field']);
        $this->assertNull($w->row('survey', 'survey_id', $sid)['welcome_image_id']);
        $own = $w->image($sid);
        $ok = $this->req('PATCH', "/v2/surveys/$sid", ['welcome_image_id' => $own], $w->kOfficer);
        $this->assertSame($own, $this->json($ok)['data']['welcome_image_id']);
        $this->assertSame(200, $this->req('PATCH', "/v2/surveys/$sid", ['welcome_image_id' => null], $w->kOfficer)->status);
        // close at or before open; a park survey shares with no one; a bad date; an event that is not the survey's own.
        foreach ([['open_at' => '2031-02-01T00:00:00', 'close_at' => '2031-01-01T00:00:00'], ['audience_occurrence_id' => 2147000000], ['results_share' => 'all', 'scope_type' => 'park', 'scope_id' => $w->park]] as $body) {
            $this->assertProblem($this->req('PATCH', "/v2/surveys/$sid", $body, $w->kOfficer), 422, 'validation_failed');
        }
        $this->assertProblem($this->req('PATCH', "/v2/surveys/$sid", ['scope_id' => $w->k], $w->kOfficer), 422, 'validation_failed');
        $this->assertProblem($this->req('PATCH', "/v2/surveys/$sid", ['scope_type' => 'kingdom'], $w->kOfficer), 422, 'validation_failed');
        $this->assertNull($w->row('survey', 'survey_id', $sid)['close_at']);
    }

    public function testADraftMovesToAnotherOrgAndAnOpenedSurveyDoesNot(): void
    {
        $w = $this->w;
        [$sid] = $this->ready();
        $moved = $this->req('PATCH', "/v2/surveys/$sid", ['scope_type' => 'park', 'scope_id' => $w->park], $w->kOfficer);
        $this->assertSame(200, $moved->status, (string) $moved->body);
        $this->assertSame(['park', $w->park], [$this->json($moved)['data']['scope_type'], $this->json($moved)['data']['scope_id']]);
        // The park officer cannot move it to a park they do not run.
        $this->assertProblem($this->req('PATCH', "/v2/surveys/$sid", ['scope_type' => 'park', 'scope_id' => $w->park2], $w->parkOfficer), 403, 'forbidden');
        $this->assertSame((string) $w->park, (string) $w->row('survey', 'survey_id', $sid)['scope_id']);
        $w->lock($sid);
        $r = $this->req('PATCH', "/v2/surveys/$sid", ['scope_type' => 'kingdom', 'scope_id' => $w->k], $w->kOfficer);
        $this->assertProblem($r, 409, 'conflict');
        $this->assertSame('park', $w->row('survey', 'survey_id', $sid)['scope_type']);
    }

    public function testTurningOffTheOrkDataChoiceWhileCreditIsOnIs409(): void
    {
        $w = $this->w;
        [$sid] = $this->ready();
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'survey_credit (survey_id, grantor_type, grantor_id, enabled_by, enabled_at) VALUES (?, ?, ?, ?, NOW())')->execute([$sid, 'kingdom', $w->k, $w->kOfficer]);
        $this->assertProblem($this->req('PATCH', "/v2/surveys/$sid", ['data_gate_enabled' => false], $w->kOfficer), 409, 'conflict');
        $this->assertSame('1', (string) $w->row('survey', 'survey_id', $sid)['data_gate_enabled']);
    }

    /** @return array{0:int,1:array<string,mixed>} the survey and its scope columns */
    private function scopeOf(int $sid): array
    {
        $r = $this->w->row('survey', 'survey_id', $sid);
        return [(int) $r['survey_id'], ['t' => $r['scope_type'], 'id' => (int) $r['scope_id']]];
    }

    public function testScopeMovesNeedCreateAuthorityOnTheTargetAndChangeNothingWhenRefused(): void
    {
        $w = $this->w;
        [$sid] = $this->ready();
        $home = ['t' => 'kingdom', 'id' => $w->k];
        $move = fn (int $who, string $type, ?int $id, array $key = self::KEY): \Ork\Api\Kernel\Response => $this->req('PATCH', "/v2/surveys/$sid", ['scope_type' => $type, 'scope_id' => $id], $who, $key);
        // A kingdom officer: not into a far kingdom or park, not Amtgard-wide, and a nonexistent org.
        foreach ([['kingdom', $w->far], ['park', $w->farPark], ['ork', null]] as [$type, $id]) {
            $this->assertProblem($move($w->kOfficer, $type, $id), 403, 'forbidden');
        }
        $r = $move($w->kOfficer, 'kingdom', 2147000000);
        $this->assertContains($r->status, [403, 422], (string) $r->body);
        $this->assertNotSame(200, $r->status);
        $this->assertSame($home, $this->scopeOf($sid)[1]);
        // A park officer manages a park survey: not up into their own kingdom, not Amtgard-wide.
        $park = $w->survey(['scope_type' => 'park', 'scope_id' => $w->park, 'created_by' => $w->parkOfficer]);
        foreach ([['kingdom', $w->k], ['ork', null], ['park', $w->park2]] as [$type, $id]) {
            $this->assertProblem($this->req('PATCH', "/v2/surveys/$park", ['scope_type' => $type, 'scope_id' => $id], $w->parkOfficer), 403, 'forbidden');
        }
        $this->assertSame(['t' => 'park', 'id' => $w->park], $this->scopeOf($park)[1]);
        // A kingdom officer may move it down to a park of their kingdom.
        $this->assertSame(200, $move($w->kOfficer, 'park', $w->park2)->status);
        $this->assertSame(['t' => 'park', 'id' => $w->park2], $this->scopeOf($sid)[1]);
    }

    public function testAnAdminWhoIsAlsoAnOfficerNeedsAdminWriteToMoveBeyondTheirOfficerScope(): void
    {
        $w = $this->w;
        $both = $w->person($w->k, $w->park, 'AdminOfficer');
        $w->grant($both, ['kingdom_id' => $w->k], 'create');
        $w->grant($both, [], 'admin');
        [$sid] = $this->ready(['created_by' => $both]);
        $plain = self::KEY;
        $this->assertProblem($this->req('PATCH', "/v2/surveys/$sid", ['scope_type' => 'kingdom', 'scope_id' => $w->far], $both, $plain), 403, 'forbidden');
        $this->assertProblem($this->req('PATCH', "/v2/surveys/$sid", ['scope_type' => 'ork'], $both, $plain), 403, 'forbidden');
        $this->assertSame((string) $w->k, (string) $w->row('survey', 'survey_id', $sid)['scope_id']);
        $this->assertSame('kingdom', $w->row('survey', 'survey_id', $sid)['scope_type']);
        $withAdmin = ['key_type' => 'secret', 'scopes' => ['surveys:write', 'admin:write'], 'owner_mundane_id' => $both];
        $r = $this->req('PATCH', "/v2/surveys/$sid", ['scope_type' => 'kingdom', 'scope_id' => $w->far], $both, $withAdmin);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame((string) $w->far, (string) $w->row('survey', 'survey_id', $sid)['scope_id']);
    }

    // ---- DELETE /surveys/{id} ---------------------------------------------------------------------------------------

    public function testADraftWithNoRealResponsesIsDeletedWithItsChildren(): void
    {
        $w = $this->w;
        [$sid, $page, $q] = $this->ready();
        $w->response($sid, ['is_test' => 1]);
        $r = $this->req('DELETE', "/v2/surveys/$sid", null, $w->kOfficer);
        $this->assertSame(204, $r->status, (string) $r->body);
        $this->assertNull($w->row('survey', 'survey_id', $sid));
        $this->assertNull($w->row('survey_page', 'page_id', $page));
        $this->assertNull($w->row('survey_question', 'question_id', $q));
        $this->assertSame(0, (int) $w->value('SELECT COUNT(*) FROM ' . DB_PREFIX . 'survey_response WHERE survey_id = ?', [$sid]));
        $this->assertCount(1, $this->activity($sid, 'delete'), 'the activity log keeps the record');
        $this->assertProblem($this->req('DELETE', "/v2/surveys/$sid", null, $w->kOfficer), 404, 'not_found');
    }

    public function testRefusedAndStateBlockedDeletesChangeNothing(): void
    {
        $w = $this->w;
        [$sid, $page, $q] = $this->ready();
        $this->assertProblem($this->req('DELETE', "/v2/surveys/$sid", null, $w->farOfficer), 403, 'forbidden');
        $this->assertProblem($this->req('DELETE', "/v2/surveys/$sid", null, $w->stranger), 403, 'forbidden');
        $this->assertNotNull($w->row('survey', 'survey_id', $sid));
        // A draft with a real response, and any survey that is not a draft: 409, nothing deleted.
        $w->response($sid);
        $this->assertProblem($this->req('DELETE', "/v2/surveys/$sid", null, $w->kOfficer), 409, 'conflict');
        [$open] = $this->ready(['status' => 'open']);
        $this->assertProblem($this->req('DELETE', "/v2/surveys/$open", null, $w->kOfficer), 409, 'conflict');
        foreach ([$sid, $open] as $id) {
            $this->assertNotNull($w->row('survey', 'survey_id', $id));
        }
        $this->assertNotNull($w->row('survey_question', 'question_id', $q));
    }

    // ---- POST /surveys/{id}/clone -----------------------------------------------------------------------------------

    public function testCloneCopiesTheDefinitionIntoANewDraftOwnedByTheCaller(): void
    {
        $w = $this->w;
        [$sid, $page, $q] = $this->ready(['title' => "{$w->tag} Original", 'status' => 'open', 'opened_at' => '2026-11-03 08:00:00']);
        $r = $this->req('POST', "/v2/surveys/$sid/clone", null, $w->parkOfficer);
        $this->assertProblem($r, 403, 'forbidden'); // a park officer does not manage a kingdom survey
        $r = $this->req('POST', "/v2/surveys/$sid/clone", null, $w->kOfficer);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'Survey');
        $d = $this->json($r)['data'];
        $this->assertNotSame($sid, $d['survey_id']);
        $this->assertSame("/api/v2/surveys/{$d['survey_id']}", $this->header($r, 'Location'));
        $this->assertSame("Copy of {$w->tag} Original", $d['title']);
        $this->assertSame('draft', $d['status']);
        $this->assertFalse($d['locked']);
        $this->assertCount(1, $d['pages']);
        $this->assertSame('Pick one', $d['pages'][0]['questions'][0]['prompt']);
        $this->assertCount(2, $d['pages'][0]['questions'][0]['options']);
        $this->assertNotSame($q, $d['pages'][0]['questions'][0]['survey_question_id']);
        $this->assertSame((string) $w->kOfficer, (string) $w->row('survey', 'survey_id', $d['survey_id'])['created_by']);
        $this->assertSame('open', $w->row('survey', 'survey_id', $sid)['status'], 'the original is untouched');
        $this->assertSame((string) $w->kOfficer, (string) $this->activity($d['survey_id'], 'clone')[0]['mundane_id']);
    }

    public function testRefusedClonesCreateNothing(): void
    {
        $w = $this->w;
        [$sid] = $this->ready(['title' => "{$w->tag} Source"]);
        $before = $this->titled("Copy of {$w->tag} Source");
        $this->assertProblem($this->req('POST', "/v2/surveys/$sid/clone", null, $w->farOfficer), 403, 'forbidden');
        $this->assertProblem($this->req('POST', '/v2/surveys/2147000000/clone', null, $w->kOfficer), 404, 'not_found');
        $this->assertSame($before, $this->titled("Copy of {$w->tag} Source"));
    }

    // ---- PUT /surveys/{id}/status -----------------------------------------------------------------------------------

    public function testTheLifecycleWalksDraftOpenClosedOpenArchivedOpen(): void
    {
        $w = $this->w;
        [$sid] = $this->ready();
        $set = fn (string $s): \Ork\Api\Kernel\Response => $this->req('PUT', "/v2/surveys/$sid/status", ['status' => $s], $w->kOfficer);
        $r = $set('open');
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'Survey');
        $d = $this->json($r)['data'];
        $this->assertSame('open', $d['status']);
        $this->assertTrue($d['locked']);
        $this->assertNotNull($d['opened_at']);
        $this->assertSame((string) $w->kOfficer, (string) $this->activity($sid, 'status')[0]['mundane_id']);
        // CL-P3C: the status it already has is a 200 no-op, so a retried PUT is safe: nothing is written or logged.
        $before = [$w->row('survey', 'survey_id', $sid), count($this->activity($sid, 'status'))];
        $again = $set('open');
        $this->assertSame(200, $again->status, (string) $again->body);
        $this->assertSame('open', $this->json($again)['data']['status']);
        $this->assertSame($before, [$w->row('survey', 'survey_id', $sid), count($this->activity($sid, 'status'))]);
        $this->assertSame('closed', $this->json($set('closed'))['data']['status']);
        $this->assertNotNull($this->json($this->req('GET', "/v2/surveys/$sid", null, $w->kOfficer, ['key_type' => 'secret', 'scopes' => ['surveys:read']]))['data']['closed_at']);
        $this->assertSame('open', $this->json($set('open'))['data']['status']);
        $this->assertSame('archived', $this->json($set('archived'))['data']['status']);
        $this->assertProblem($set('closed'), 409, 'conflict'); // archived goes only to open
        $this->assertSame('open', $this->json($set('open'))['data']['status']);
        $this->assertProblem($this->req('PUT', "/v2/surveys/$sid/status", ['status' => 'draft'], $w->kOfficer), 422, 'validation_failed');
    }

    public function testOpeningRunsTheDefinitionCheckAndReportsEachProblem(): void
    {
        $w = $this->w;
        $empty = $w->survey();
        $w->page($empty);
        $r = $this->req('PUT', "/v2/surveys/$empty/status", ['status' => 'open'], $w->kOfficer);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertSame('draft', $w->row('survey', 'survey_id', $empty)['status']);

        $sid = $w->survey();
        $page = $w->page($sid);
        $bad = $w->question($sid, $page, 'single', 'No options yet');
        $good = $w->question($sid, $page, 'short_text', 'Free text', 1);
        $r = $this->req('PUT', "/v2/surveys/$sid/status", ['status' => 'open'], $w->kOfficer);
        $this->assertProblem($r, 422, 'validation_failed');
        $fields = array_column($this->json($r)['errors'], 'field');
        $this->assertSame(["survey_questions.$bad"], $fields);
        $row = $w->row('survey', 'survey_id', $sid);
        $this->assertSame('draft', $row['status']);
        $this->assertNull($row['opened_at'], 'a failed opening does not lock the structure');
        $this->assertNotNull($good);
    }

    public function testRefusedStatusChangesChangeNothing(): void
    {
        $w = $this->w;
        [$sid] = $this->ready();
        $this->assertProblem($this->req('PUT', "/v2/surveys/$sid/status", ['status' => 'open'], $w->farOfficer), 403, 'forbidden');
        $this->assertProblem($this->req('PUT', "/v2/surveys/$sid/status", ['status' => 'open'], $w->stranger), 403, 'forbidden');
        $this->assertProblem($this->req('PUT', '/v2/surveys/2147000000/status', ['status' => 'open'], $w->kOfficer), 404, 'not_found');
        $this->assertSame('draft', $w->row('survey', 'survey_id', $sid)['status']);
        // Opening past a close date that has already passed is 409.
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'survey SET close_at = ? WHERE survey_id = ?')->execute(['2020-01-01 00:00:00', $sid]);
        $this->assertProblem($this->req('PUT', "/v2/surveys/$sid/status", ['status' => 'open'], $w->kOfficer), 409, 'conflict');
        $this->assertSame('draft', $w->row('survey', 'survey_id', $sid)['status']);
    }

    /**
     * CL-P3D: a status change (opening, the survey's publish) runs under the survey's named lock with the row read again
     * under it, so two moves never both pass the transition check on one early read. A held lock is 503 `busy` with
     * Retry-After (Phase 3 gate F-3: the API's one answer to lock contention).
     */
    public function testAStatusChangeWaitsForTheSurveysLock(): void
    {
        $w = $this->w;
        [$sid] = $this->ready();
        $other = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8', DB_HOSTNAME, DB_PORT, DB_DATABASE), DB_USERNAME, DB_PASSWORD, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $name = ApiDataSurveys::status_lock_name($sid);
        $this->assertSame(1, (int) $other->query('SELECT GET_LOCK(' . $other->quote($name) . ', 0)')->fetchColumn());
        try {
            $busy = $this->req('PUT', "/v2/surveys/$sid/status", ['status' => 'open'], $w->kOfficer);
            $this->assertProblem($busy, 503, 'busy');
            $this->assertSame((string) ApiDataSurveys::BUSY_RETRY_AFTER, $this->header($busy, 'Retry-After'));
            $this->assertSame('draft', $w->row('survey', 'survey_id', $sid)['status']);
        } finally {
            $other->query('SELECT RELEASE_LOCK(' . $other->quote($name) . ')');
        }
        $this->assertSame(200, $this->req('PUT', "/v2/surveys/$sid/status", ['status' => 'open'], $w->kOfficer)->status);
        $this->assertSame('open', $w->row('survey', 'survey_id', $sid)['status']);
    }

    // ---- DELETE /surveys/{id}/responses -----------------------------------------------------------------------------

    /** A survey with a page, a question and three responses (one test, one anonymous, one fully identified). @return array<string,int> */
    private function withResponses(): array
    {
        $w = $this->w;
        [$sid, $page, $q] = $this->ready(['status' => 'open', 'opened_at' => '2026-11-03 08:00:00', 'response_count' => 3]);
        $test = $w->response($sid, ['is_test' => 1]);
        $anon = $w->response($sid);
        $full = $w->response($sid, ['consent' => 'full', 'mundane_id' => $w->stranger, 'kingdom_id' => $w->k]);
        $w->fx->insert('survey_answer', ['response_id' => $full, 'question_id' => $q, 'value_text' => 'secret answer']);
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'survey_draft (survey_id, mundane_id, answers_json, page_index, started_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$sid, $w->stranger, '{}', 0, '2026-11-20 09:00:00', '2026-11-20 09:05:00']);
        return ['survey' => $sid, 'test' => $test, 'anon' => $anon, 'full' => $full];
    }

    private function responseCount(int $sid): int
    {
        return (int) $this->w->value('SELECT COUNT(*) FROM ' . DB_PREFIX . 'survey_response WHERE survey_id = ?', [$sid]);
    }

    public function testClearingResponsesNeedsConfirmAndAReallyDeletesEverything(): void
    {
        $w = $this->w;
        $x = $this->withResponses();
        $sid = $x['survey'];
        $url = "/v2/surveys/$sid/responses";
        // No confirm (or a wrong one) is 422 and deletes nothing.
        $r = $this->call('DELETE', $url, ['key' => self::KEY, 'actor' => $w->kOfficer]);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertSame('query.confirm', $this->json($r)['errors'][0]['field']);
        $this->assertProblem($this->call('DELETE', $url, ['key' => self::KEY, 'actor' => $w->kOfficer, 'query' => ['confirm' => 'false']]), 422, 'validation_failed');
        $this->assertSame(3, $this->responseCount($sid));
        // A dry run counts and deletes nothing.
        $dry = $this->call('DELETE', $url, ['key' => self::KEY, 'actor' => $w->kOfficer, 'query' => ['dry_run' => 'true']]);
        $this->assertSame(200, $dry->status, (string) $dry->body);
        $this->assertMatchesSchema($dry, 'SurveyResponsesCleared');
        $this->assertSame(['count' => 3, 'dry_run' => true], $this->json($dry)['data']);
        $this->assertSame(3, $this->responseCount($sid));
        // Confirmed.
        $r = $this->call('DELETE', $url, ['key' => self::KEY, 'actor' => $w->kOfficer, 'query' => ['confirm' => 'true']]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame(['count' => 3, 'dry_run' => false], $this->json($r)['data']);
        $this->assertStringNotContainsString((string) $w->stranger, (string) $r->body, 'no respondent identity in a write response');
        $this->assertStringNotContainsString('secret answer', (string) $r->body);
        $this->assertSame(0, $this->responseCount($sid));
        $this->assertSame(0, (int) $w->value('SELECT COUNT(*) FROM ' . DB_PREFIX . 'survey_answer WHERE response_id = ?', [$x['full']]));
        $this->assertSame(0, (int) $w->value('SELECT COUNT(*) FROM ' . DB_PREFIX . 'survey_draft WHERE survey_id = ?', [$sid]));
        $row = $w->row('survey', 'survey_id', $sid);
        $this->assertSame('0', (string) $row['response_count']);
        $this->assertNotNull($row['opened_at'], 'the structure stays locked');
        $log = $this->activity($sid, 'clear_results');
        $this->assertCount(1, $log);
        $this->assertSame((string) $w->kOfficer, (string) $log[0]['mundane_id']);
        $this->assertSame(['responses' => 3], json_decode((string) $log[0]['detail'], true));
    }

    public function testRefusedClearsDeleteNothing(): void
    {
        $w = $this->w;
        $x = $this->withResponses();
        $sid = $x['survey'];
        $q = ['confirm' => 'true'];
        $this->assertProblem($this->call('DELETE', "/v2/surveys/$sid/responses", ['key' => self::KEY, 'actor' => $w->farOfficer, 'query' => $q]), 403, 'forbidden');
        $this->assertProblem($this->call('DELETE', "/v2/surveys/$sid/responses", ['key' => self::KEY, 'actor' => $w->stranger, 'query' => $q]), 403, 'forbidden');
        $this->assertProblem($this->call('DELETE', '/v2/surveys/2147000000/responses', ['key' => self::KEY, 'actor' => $w->kOfficer, 'query' => $q]), 404, 'not_found');
        $this->assertProblem($this->call('DELETE', "/v2/surveys/$sid/responses", ['key' => self::KEY, 'actor' => $w->farOfficer, 'query' => ['dry_run' => 'true']]), 403, 'forbidden');
        $this->assertSame(3, $this->responseCount($sid));
    }

    // ---- acting key -------------------------------------------------------------------------------------------------

    public function testAnActingKeyWritesAsItsOwner(): void
    {
        $w = $this->w;
        $key = ['key_type' => 'secret', 'scopes' => ['surveys:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $w->kOfficer, 'owner_confirmed_at' => gmdate('Y-m-d H:i:s')];
        $r = $this->req('POST', '/v2/surveys', $this->createBody(['title' => "{$w->tag} Acting"]), null, $key);
        $this->assertSame(201, $r->status, (string) $r->body);
        $id = $this->json($r)['data']['survey_id'];
        $this->assertSame((string) $w->kOfficer, (string) $w->row('survey', 'survey_id', $id)['created_by']);
        $audit = array_values(array_filter($this->auditRows((string) $this->lastRequest->requestId), static fn (array $a): bool => $a['event'] === 'request.write'));
        $this->assertCount(1, $audit);
        $this->assertSame((string) $w->kOfficer, (string) $audit[0]['actor_mundane_id']);
        $this->assertSame('createSurvey', $audit[0]['operation']);
        $this->assertSame((string) $w->kOfficer, (string) $this->activity($id, 'create')[0]['mundane_id']);
        // The same key changes and moves it as the owner; a far owner is refused.
        $this->assertSame(200, $this->req('PATCH', "/v2/surveys/$id", ['title' => "{$w->tag} Acting 2"], null, $key)->status);
        $this->assertSame((string) $w->kOfficer, (string) $this->activity($id, 'update')[0]['mundane_id']);
        $far = ['key_type' => 'secret', 'scopes' => ['surveys:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $w->farOfficer, 'owner_confirmed_at' => gmdate('Y-m-d H:i:s')];
        $this->assertProblem($this->req('DELETE', "/v2/surveys/$id", null, null, $far), 403, 'forbidden');
        $this->assertSame(204, $this->req('DELETE', "/v2/surveys/$id", null, null, $key)->status);
        // Clearing results as the owner is attributed to the owner.
        $x = $this->withResponses();
        $this->assertSame(200, $this->call('DELETE', "/v2/surveys/{$x['survey']}/responses", ['key' => $key, 'query' => ['confirm' => 'true']])->status);
        $this->assertSame((string) $w->kOfficer, (string) $this->activity($x['survey'], 'clear_results')[0]['mundane_id']);
    }
}

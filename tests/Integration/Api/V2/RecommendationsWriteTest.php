<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/W15WriteFixture.php';

/**
 * W-15.1: POST /recommendations, PATCH and DELETE /recommendations/{id}, POST /recommendations/{id}/restore through the
 * real kernel and the compiled routes (run `php tools/api-spec/build.php` first). Every count is scoped to fixture ids.
 */
final class RecommendationsWriteTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['recommendations:write']];

    private W15WriteFixture $w;

    protected function setUp(): void
    {
        parent::setUp();
        $this->w = new W15WriteFixture($this->pdo);
    }

    protected function tearDown(): void
    {
        if (isset($this->w)) {
            $this->w->cleanup();
            unset($this->w);
        }
        parent::tearDown();
    }

    private function body(array $over = []): array
    {
        return $over + ['player_id' => $this->w->recipient, 'kingdom_award_id' => $this->w->ladder, 'rank' => 3, 'reason' => "W15 create {$this->w->tag}"];
    }

    private function create(int $actor, array $body, array $opts = []): \Ork\Api\Kernel\Response
    {
        return $this->call('POST', '/v2/recommendations', $opts + ['key' => self::KEY, 'actor' => $actor, 'body' => $body]);
    }

    private function as(string $method, string $path, int $actor, ?array $body = null): \Ork\Api\Kernel\Response
    {
        return $this->call($method, $path, ['key' => self::KEY, 'actor' => $actor] + ($body !== null ? ['body' => $body] : []));
    }

    private function fieldErrors(\Ork\Api\Kernel\Response $r): array
    {
        return array_column($this->json($r)['errors'] ?? [], 'field');
    }

    public function testBoundaryCases(): void
    {
        $rec = $this->w->recommendation($this->w->recipient, $this->w->ladder, 2, $this->w->author);
        $this->assertBoundary('createRecommendation', [], $this->body());
        $this->assertBoundary('updateRecommendation', ['recommendation_id' => $rec], ['reason' => 'changed']);
        $this->assertBoundary('deleteRecommendation', ['recommendation_id' => $rec]);
        $this->assertBoundary('restoreRecommendation', ['recommendation_id' => $rec]);
        $this->assertCount(1, $this->w->recsAbout($this->w->recipient), 'no boundary case wrote a row');
        $this->assertNull($this->w->rec($rec)['deleted_by']);
    }

    // ---- POST /recommendations ------------------------------------------------------------------------------------

    public function testCreateRecordsTheRecommendationAndReturnsIt(): void
    {
        $r = $this->create($this->w->author, $this->body());
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'Recommendation');
        $rows = $this->w->recsAbout($this->w->recipient);
        $this->assertCount(1, $rows);
        $row = $rows[0];
        $id = (int) $row['recommendations_id'];
        $this->assertSame("/api/v2/recommendations/$id", $this->header($r, 'Location'));
        $this->assertSame($this->w->author, (int) $row['recommended_by_id']);
        $this->assertSame($this->w->ladder, (int) $row['kingdomaward_id']);
        $this->assertSame(3, (int) $row['rank']);
        $this->assertSame(0, (int) $row['monarchy_only']);
        $this->assertSame(0, (int) $row['mask_giver']);
        $d = $this->json($r)['data'];
        $this->assertSame($id, $d['recommendation_id']);
        $this->assertSame($this->w->recipient, $d['player_id']);
        $this->assertSame($this->w->author, $d['recommended_by_id']);
        $this->assertSame("W15 create {$this->w->tag}", $d['reason']);
        $this->assertSame('public', $d['monarchy_only']);

        // the same body as GET returns
        $get = $this->call('GET', "/v2/recommendations/$id", ['key' => ['key_type' => 'secret', 'scopes' => ['recommendations:read']], 'actor' => $this->w->author]);
        $this->assertSame($this->json($get)['data'], $d);
    }

    public function testCreateAnonymousHidesTheRecommender(): void
    {
        $r = $this->create($this->w->author, $this->body(['anonymous' => true]));
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertSame(1, (int) $this->w->recsAbout($this->w->recipient)[0]['mask_giver']);
        $this->assertTrue($this->json($r)['data']['is_anonymous']);
        $this->assertNull($this->json($r)['data']['recommended_by_id']);
    }

    public function testCreateChecksItsInput(): void
    {
        $cases = [
            'yourself' => [$this->w->recipient, [], 'body.player_id'],
            'unknown player' => [$this->w->author, ['player_id' => 2147000000], 'body.player_id'],
            'another family' => [$this->w->author, ['kingdom_award_id' => $this->w->farAward], 'body.kingdom_award_id'],
            'unknown award' => [$this->w->author, ['kingdom_award_id' => 2147000000], 'body.kingdom_award_id'],
            'above the top rank' => [$this->w->author, ['rank' => 11], 'body.rank'],
            'a rank on an unranked award' => [$this->w->author, ['kingdom_award_id' => $this->w->custom, 'rank' => 2], 'body.rank'],
            'monarchy only by a non-officer' => [$this->w->author, ['monarchy_only' => true], 'body.monarchy_only'],
        ];
        foreach ($cases as $name => [$actor, $over, $field]) {
            $r = $this->create($actor, $this->body($over));
            $this->assertProblem($r, 422, 'validation_failed');
            $this->assertSame([$field], $this->fieldErrors($r), $name);
        }
        foreach (['empty' => '', 'blank' => '   ', 'too long' => str_repeat('x', 401)] as $name => $reason) {
            $this->assertProblem($this->create($this->w->author, $this->body(['reason' => $reason])), 422, 'validation_failed');
        }
        $suspended = $this->w->player(['kingdom_id' => $this->w->kingdom, 'park_id' => $this->w->park, 'suspended' => 1]);
        $r = $this->create($this->w->author, $this->body(['player_id' => $suspended]));
        $this->assertSame(['body.player_id'], $this->fieldErrors($r));
        $this->assertSame([], $this->w->recsAbout($this->w->recipient));
        $this->assertSame([], $this->w->recsAbout($suspended));
    }

    public function testCreateAcceptsTheOwnOrParentKingdomsAwardAndAnUnrankedAward(): void
    {
        $r = $this->create($this->w->author, $this->body(['player_id' => $this->w->princeRecipient, 'kingdom_award_id' => $this->w->ladder]));
        $this->assertSame(201, $r->status, 'a principality player takes the parent kingdom\'s award: ' . $r->body);
        $r = $this->create($this->w->author, $this->body(['player_id' => $this->w->princeRecipient, 'kingdom_award_id' => $this->w->princeAward]));
        $this->assertSame(201, $r->status, 'and their own principality\'s: ' . $r->body);
        $r = $this->create($this->w->author, $this->body(['kingdom_award_id' => $this->w->custom, 'rank' => 0]));
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertNull($this->json($r)['data']['rank']);
    }

    /** Fix round 1, M-2: the award is of the recipient's own kingdom or its parent; never a child or a sibling principality. */
    public function testCreateRefusesAChildOrSiblingPrincipalitysAward(): void
    {
        foreach ([
            'a kingdom player, a principality award' => [$this->w->recipient, $this->w->princeAward],
            'a principality player, a sibling principality award' => [$this->w->princeRecipient, $this->w->siblingAward],
        ] as $name => [$player, $award]) {
            $r = $this->create($this->w->author, $this->body(['player_id' => $player, 'kingdom_award_id' => $award]));
            $this->assertProblem($r, 422, 'validation_failed');
            $this->assertSame(['body.kingdom_award_id'], $this->fieldErrors($r), $name);
            $this->assertSame([], $this->w->recsAbout($player), $name);
        }
    }

    public function testCreateRefusalsTheDomainDecides(): void
    {
        $this->assertSame(201, $this->create($this->w->author, $this->body())->status);
        $r = $this->create($this->w->author, $this->body());
        $this->assertProblem($r, 409, 'conflict');
        $this->assertCount(1, $this->w->recsAbout($this->w->recipient), 'the same author recommends one award and rank once');

        $this->w->award($this->w->recipient2, $this->w->ladder, 4);
        $this->assertProblem($this->create($this->w->author, $this->body(['player_id' => $this->w->recipient2, 'rank' => 4])), 409, 'conflict');

        $this->assertProblem($this->create($this->w->author, $this->body(['player_id' => $this->w->legend])), 403, 'forbidden');
        $this->assertSame([], $this->w->recsAbout($this->w->legend), 'a Legend is honored through the profile page only (no FromProfile here)');
    }

    public function testMonarchyOnlyLevelComesFromTheCallersAuthority(): void
    {
        $r = $this->create($this->w->parkOfficer, $this->body(['monarchy_only' => true]));
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertSame('park', $this->json($r)['data']['monarchy_only']);
        $r = $this->create($this->w->kingdomOfficer, $this->body(['monarchy_only' => true, 'rank' => 4]));
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertSame('kingdom', $this->json($r)['data']['monarchy_only']);
        $levels = array_map('intval', array_column($this->w->recsAbout($this->w->recipient), 'monarchy_only'));
        $this->assertSame([1, 2], $levels);
    }

    public function testAPrivateKingdomPlayerMayBeRecommended(): void
    {
        $r = $this->create($this->w->author, $this->body(['player_id' => $this->w->privRecipient, 'kingdom_award_id' => $this->w->privAward]));
        $this->assertSame(201, $r->status, 'the author sees their own recommendation: ' . $r->body);
        $id = $this->json($r)['data']['recommendation_id'];
        $read = ['key_type' => 'secret', 'scopes' => ['recommendations:read']];
        $this->assertProblem($this->call('GET', "/v2/recommendations/$id", ['key' => $read, 'actor' => $this->w->plain]), 404, 'not_found');
    }

    public function testCreateHonoursAnOptionalIdempotencyKey(): void
    {
        $key = $this->w->idempotencyKey();
        $opts = ['headers' => ['Idempotency-Key' => $key]];
        // a repeatable award: the domain itself would record a second one
        $body = $this->body(['kingdom_award_id' => $this->w->custom, 'rank' => 0]);
        $first = $this->create($this->w->author, $body, $opts);
        $this->assertSame(201, $first->status, (string) $first->body);
        $replay = $this->create($this->w->author, $body, $opts);
        $this->assertSame('true', $this->header($replay, 'Idempotent-Replayed'));
        $this->assertSame((string) $first->body, (string) $replay->body);
        $this->assertCount(1, $this->w->recsAbout($this->w->recipient));
        $this->assertSame(201, $this->create($this->w->author, $body)->status, 'without a key the repeatable award is recorded again');
        $this->assertCount(2, $this->w->recsAbout($this->w->recipient));
    }

    public function testAnActingKeyRecommendsAsItsOwner(): void
    {
        $acting = ['key_type' => 'secret', 'acts_as_owner' => 1, 'owner_mundane_id' => $this->w->author, 'scopes' => ['recommendations:write'],
            'owner_confirmed_at' => gmdate('Y-m-d H:i:s')];
        $r = $this->call('POST', '/v2/recommendations', ['key' => $acting, 'body' => $this->body()]);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertSame($this->w->author, (int) $this->w->recsAbout($this->w->recipient)[0]['recommended_by_id']);
        $this->assertSame((string) $this->w->author, (string) $this->auditRows($this->lastRequest->requestId)[0]['actor_mundane_id']);
    }

    // ---- PATCH /recommendations/{id} ------------------------------------------------------------------------------

    public function testOnlyTheAuthorChangesTheReason(): void
    {
        $rec = $this->w->recommendation($this->w->recipient, $this->w->ladder, 2, $this->w->author);
        $before = $this->w->rec($rec)['reason'];
        foreach (['recipient' => $this->w->recipient, 'plain' => $this->w->plain, 'park officer' => $this->w->parkOfficer, 'far officer' => $this->w->farOfficer] as $who => $actor) {
            $this->assertProblem($this->as('PATCH', "/v2/recommendations/$rec", $actor, ['reason' => 'hijacked']), 403, 'forbidden');
            $this->assertSame($before, $this->w->rec($rec)['reason'], $who);
        }
        $r = $this->as('PATCH', "/v2/recommendations/$rec", $this->w->author, ['reason' => '  Better words.  ']);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'Recommendation');
        $this->assertSame('Better words.', $this->json($r)['data']['reason']);
        $this->assertSame('Better words.', $this->w->rec($rec)['reason']);
        $this->assertSame(0, (int) $this->w->rec($rec)['monarchy_only'], 'nothing else changed');

        $r = $this->as('PATCH', "/v2/recommendations/$rec", $this->w->author, []);
        $this->assertSame(200, $r->status, 'an empty patch changes nothing');
    }

    public function testHiddenOrDismissedRecommendationsAre404ToEveryWrite(): void
    {
        $hidden = $this->w->recommendation($this->w->recipient, $this->w->ladder, 2, $this->w->author, ['monarchy_only' => 2]);
        $private = $this->w->recommendation($this->w->privRecipient, $this->w->privAward, 2, $this->w->privAuthor);
        $dismissed = $this->w->recommendation($this->w->recipient, $this->w->ladder, 5, $this->w->author, ['deleted_at' => '2026-03-01 10:00:00', 'deleted_by' => $this->w->parkOfficer]);
        $cases = [
            'monarchy only, to its recipient' => [$hidden, $this->w->recipient],
            'monarchy only, to a park officer' => [$hidden, $this->w->parkOfficer],
            'private kingdom, to its recipient' => [$private, $this->w->privRecipient],
            'private kingdom, to a plain player' => [$private, $this->w->plain],
            'private kingdom, to a far officer' => [$private, $this->w->farOfficer],
            'dismissed' => [$dismissed, $this->w->author],
            'unknown' => [2147000000, $this->w->author],
        ];
        foreach ($cases as $name => [$rec, $actor]) {
            $before = $rec < 2147000000 ? $this->w->rec($rec) : [];
            $this->assertProblem($this->as('PATCH', "/v2/recommendations/$rec", $actor, ['reason' => 'x']), 404, 'not_found');
            $this->assertProblem($this->as('DELETE', "/v2/recommendations/$rec", $actor), 404, 'not_found');
            if ($before !== []) {
                $this->assertSame($before, $this->w->rec($rec), $name);
            }
        }
        // the private kingdom's own officer and author pass the gate
        $this->assertSame(200, $this->as('PATCH', "/v2/recommendations/$private", $this->w->privAuthor, ['reason' => 'mine'])->status);
        $this->assertSame(204, $this->as('DELETE', "/v2/recommendations/$private", $this->w->privOfficer)->status);
    }

    // ---- DELETE /recommendations/{id} -----------------------------------------------------------------------------

    public function testDismissByAuthorRecipientOrParkOfficer(): void
    {
        foreach (['author' => $this->w->author, 'recipient' => $this->w->recipient, 'park officer' => $this->w->parkOfficer, 'kingdom officer' => $this->w->kingdomOfficer] as $who => $actor) {
            $rec = $this->w->recommendation($this->w->recipient, $this->w->ladder, 1 + count($this->w->recsAbout($this->w->recipient)), $this->w->author);
            $sec = $this->w->second($rec, $this->w->author2);
            $r = $this->as('DELETE', "/v2/recommendations/$rec", $actor);
            $this->assertSame(204, $r->status, "$who: " . $r->body);
            $this->assertSame($actor, (int) $this->w->rec($rec)['deleted_by'], $who);
            $this->assertNotNull($this->w->row('recommendation_seconds', 'recommendation_seconds_id', $sec)['deleted_at'], 'its seconds are withdrawn with it');
        }
        $this->assertSame(0, $this->w->grantedNotices($this->w->author2), 'a dismissal is never a grant: no "granted" notice');
        $this->assertSame(0, $this->w->grantedNotices($this->w->author));
    }

    public function testDismissRefusedToOthersAndNothingChanges(): void
    {
        $rec = $this->w->recommendation($this->w->recipient, $this->w->ladder, 2, $this->w->author);
        foreach (['plain' => $this->w->plain, 'park edit officer' => $this->w->parkEditOfficer, 'other park officer' => $this->w->park2Officer, 'far officer' => $this->w->farOfficer] as $who => $actor) {
            $this->assertProblem($this->as('DELETE', "/v2/recommendations/$rec", $actor), 403, 'forbidden');
            $this->assertNull($this->w->rec($rec)['deleted_by'], $who);
        }
    }

    public function testAnAdminNeedsAdminWriteToDismiss(): void
    {
        $rec = $this->w->recommendation($this->w->recipient, $this->w->ladder, 2, $this->w->author);
        $r = $this->call('DELETE', "/v2/recommendations/$rec", ['key' => self::KEY + ['owner_mundane_id' => $this->w->admin], 'actor' => $this->w->admin]);
        $this->assertProblem($r, 403, 'forbidden');
        $this->assertNull($this->w->rec($rec)['deleted_by']);
        $secret = ['key_type' => 'secret', 'scopes' => ['recommendations:write', 'admin:write'], 'owner_mundane_id' => $this->w->admin];
        $this->assertSame(204, $this->call('DELETE', "/v2/recommendations/$rec", ['key' => $secret, 'actor' => $this->w->admin])->status);
    }

    // ---- POST /recommendations/{id}/restore -----------------------------------------------------------------------

    public function testRestoreBringsBackTheRecommendationAndItsSeconds(): void
    {
        $rec = $this->w->recommendation($this->w->recipient, $this->w->ladder, 2, $this->w->author);
        $sec = $this->w->second($rec, $this->w->author2);
        $this->assertSame(204, $this->as('DELETE', "/v2/recommendations/$rec", $this->w->author)->status);

        foreach (['plain' => $this->w->plain, 'author' => $this->w->author, 'far officer' => $this->w->farOfficer, 'other park officer' => $this->w->park2Officer] as $who => $actor) {
            $this->assertProblem($this->as('POST', "/v2/recommendations/$rec/restore", $actor), 404, 'not_found');
            $this->assertSame($this->w->author, (int) $this->w->rec($rec)['deleted_by'], "$who: a dismissed recommendation stays dismissed");
        }
        $r = $this->as('POST', "/v2/recommendations/$rec/restore", $this->w->parkOfficer);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'Recommendation');
        $this->assertFalse($this->json($r)['data']['is_dismissed']);
        $this->assertNull($this->w->rec($rec)['deleted_by']);
        $this->assertNull($this->w->row('recommendation_seconds', 'recommendation_seconds_id', $sec)['deleted_at']);

        // live: the officer gets it back unchanged; anyone else who can see it is refused
        $this->assertSame(200, $this->as('POST', "/v2/recommendations/$rec/restore", $this->w->kingdomOfficer)->status);
        $this->assertProblem($this->as('POST', "/v2/recommendations/$rec/restore", $this->w->plain), 403, 'forbidden');
    }

    // ---- CL-P3C item 2 (W-15 M-3): a recommendation closed as granted stays closed -----------------------------

    /** Closed by a cluster resolution (DeleteAwardRecommendation with Granted, as every granted close is recorded). */
    public function testRestoreRefusesARecommendationClosedAsGranted(): void
    {
        $w = $this->w;
        $rec = $w->recommendation($w->recipient, $w->custom, 0, $w->author);
        $w->award($w->recipient, $w->custom, 0, ['award_id' => $w->customAwardId]);
        $r = $this->call('POST', '/v2/recommendations/cluster-resolutions', ['key' => self::KEY, 'actor' => $w->parkOfficer, 'body' => ['player_id' => $w->recipient, 'kingdom_award_id' => $w->custom, 'rank' => 0]]);
        $this->assertSame(1, $this->json($r)['data']['resolved'] ?? null, (string) $r->body);
        $closed = $w->rec($rec);

        $this->assertProblem($this->as('POST', "/v2/recommendations/$rec/restore", $w->parkOfficer), 409, 'conflict');
        $this->assertSame($closed, $w->rec($rec), 'it stays closed');
        // Without authority it reads as missing, as for any dismissed recommendation: no oracle for "granted".
        $this->assertProblem($this->as('POST', "/v2/recommendations/$rec/restore", $w->plain), 404, 'not_found');

        // A batch restore gets the same answer.
        $r = $this->call('POST', '/v2/recommendations/batches', ['key' => self::KEY, 'actor' => $w->kingdomOfficer, 'body' => ['kingdom_id' => $w->kingdom, 'action' => 'restore', 'recommendation_ids' => [$rec]]]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame('conflict', $this->json($r)['data']['results'][0]['code']);
        $this->assertSame($closed, $w->rec($rec));

        // CL-P3D (wave 3C re-review): the recorded close counts only while the grant stands. A grant revoked (given in
        // error) leaves the honour ungiven, so the recommendation can be reopened, as on the website.
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'awards SET revoked = 1 WHERE mundane_id = ?')->execute([$w->recipient]);
        $r = $this->as('POST', "/v2/recommendations/$rec/restore", $w->parkOfficer);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertNull($w->rec($rec)['deleted_by']);
    }

    /**
     * CL-P3D: a recorded granted close holds while an unrevoked grant at the recommended rank or higher stands, whatever its
     * date (a backdated grant closes the recommendation it names, so the date rule alone would reopen it); once none stands, it reopens.
     */
    public function testARecordedGrantedCloseHoldsWhileAFulfillingGrantStands(): void
    {
        $w = $this->w;
        $rec = $w->recommendation($w->recipient, $w->ladder, 3, $w->author, ['deleted_at' => '2026-03-10 10:00:00', 'deleted_by' => $w->parkOfficer]);
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "danger_audit (entity, entity_id, method_call, parameters, prior_state, post_state, by_whom_id, modified_at) VALUES ('Player', ?, 'Player::DeleteAwardRecommendation', ?, '', '', ?, NOW())")
            ->execute([$w->recipient, json_encode(['RecommendationsId' => $rec, 'Granted' => 1]), $w->parkOfficer]);
        $w->award($w->recipient, $w->ladder, 4, ['date' => '2020-01-01']); // backdated, and above the recommended rank
        $this->assertProblem($this->as('POST', "/v2/recommendations/$rec/restore", $w->parkOfficer), 409, 'conflict');
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'awards SET revoked = 1 WHERE mundane_id = ?')->execute([$w->recipient]);
        $w->award($w->recipient, $w->ladder, 2, ['date' => '2026-04-01']); // a lower rank fulfils nothing
        $this->assertSame(200, $this->as('POST', "/v2/recommendations/$rec/restore", $w->parkOfficer)->status);
    }

    /**
     * Phase 3 gate F-2: a recorded granted close reopens only when a grant that fulfilled it has since been revoked. A close that
     * left no matching grant (a court line that committed a lower rank or another award, an undated legacy grant, a grant of a
     * different kingdom award) stays closed: nothing was revoked, so there is nothing to undo.
     */
    public function testARecordedGrantedCloseWithNoRevokedFulfillingGrantStaysClosed(): void
    {
        $w = $this->w;
        $close = function (int $rec, string $method) use ($w): void {
            $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "danger_audit (entity, entity_id, method_call, parameters, prior_state, post_state, by_whom_id, modified_at) VALUES ('Player', ?, ?, ?, '', '', ?, NOW())")
                ->execute([$w->recipient, $method, json_encode(['RecommendationsId' => $rec, 'Granted' => 1]), $w->parkOfficer]);
        };
        // A court line committed rank 4 against a rank 5 recommendation; nothing revoked.
        $court = $w->recommendation($w->recipient, $w->ladder, 5, $w->author, ['deleted_at' => '2026-03-10 10:00:00', 'deleted_by' => $w->parkOfficer]);
        $close($court, 'Player::resolve_court_line_recommendation');
        $w->award($w->recipient, $w->ladder, 4, ['date' => '2026-03-10']);
        $this->assertProblem($this->as('POST', "/v2/recommendations/$court/restore", $w->parkOfficer), 409, 'conflict');
        $this->assertSame($w->parkOfficer, (int) $w->rec($court)['deleted_by']);
        // A revoked grant below the recommended rank fulfilled nothing, so it reopens nothing.
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'awards SET revoked = 1 WHERE mundane_id = ? AND kingdomaward_id = ?')->execute([$w->recipient, $w->ladder]);
        $this->assertProblem($this->as('POST', "/v2/recommendations/$court/restore", $w->parkOfficer), 409, 'conflict');

        // Closed as granted by an undated legacy grant: no dated grant stands, none was revoked.
        $legacy = $w->recommendation($w->recipient, $w->custom, 0, $w->author, ['deleted_at' => '2026-03-11 10:00:00', 'deleted_by' => $w->parkOfficer]);
        $close($legacy, 'Player::DeleteAwardRecommendation');
        $w->award($w->recipient, $w->custom, 0, ['award_id' => $w->customAwardId, 'date' => '0000-00-00']);
        $this->assertProblem($this->as('POST', "/v2/recommendations/$legacy/restore", $w->parkOfficer), 409, 'conflict');

        // Closed as granted with no grant at all (a W-03 grant naming another award): stays closed.
        $none = $w->recommendation($w->recipient, $w->ladder, 9, $w->author, ['deleted_at' => '2026-03-12 10:00:00', 'deleted_by' => $w->parkOfficer]);
        $close($none, 'Player::close_recommendation_as_granted');
        $this->assertProblem($this->as('POST', "/v2/recommendations/$none/restore", $w->parkOfficer), 409, 'conflict');
    }

    /** A dismissal of a recommendation whose honour has been given since (the legacy close wrote no Granted flag) is a grant. */
    public function testRestoreRefusesADismissalTheHonourHasSinceFulfilled(): void
    {
        $w = $this->w;
        $rec = $w->recommendation($w->recipient, $w->ladder, 4, $w->author, ['deleted_at' => '2026-01-10 10:00:00', 'deleted_by' => $w->author]);
        $w->award($w->recipient, $w->ladder, 4, ['date' => '2026-01-05']);
        $this->assertProblem($this->as('POST', "/v2/recommendations/$rec/restore", $w->parkOfficer), 409, 'conflict');
        $this->assertSame($w->author, (int) $w->rec($rec)['deleted_by']);
        // A higher rank of the ladder given since fulfils it too (the one rank rule: that rank or higher).
        $lower = $w->recommendation($w->recipient, $w->ladder, 2, $w->author, ['deleted_at' => '2026-01-10 10:00:00', 'deleted_by' => $w->author]);
        $this->assertProblem($this->as('POST', "/v2/recommendations/$lower/restore", $w->parkOfficer), 409, 'conflict');
        $this->assertSame($w->author, (int) $w->rec($lower)['deleted_by']);
    }

    /** Plain dismissals restore: also when the player holds an older instance of a repeatable award, or another rank. */
    public function testRestoreStillWorksForADismissal(): void
    {
        $w = $this->w;
        $w->award($w->recipient, $w->custom, 0, ['award_id' => $w->customAwardId, 'date' => '2025-06-01']);
        $w->award($w->recipient, $w->ladder, 2, ['date' => '2026-03-01']);
        $custom = $w->recommendation($w->recipient, $w->custom, 0, $w->author);
        $ladder = $w->recommendation($w->recipient, $w->ladder, 3, $w->author);
        foreach ([$custom, $ladder] as $rec) {
            $this->assertSame(204, $this->as('DELETE', "/v2/recommendations/$rec", $w->author)->status);
            $r = $this->as('POST', "/v2/recommendations/$rec/restore", $w->parkOfficer);
            $this->assertSame(200, $r->status, (string) $r->body);
            $this->assertNull($w->rec($rec)['deleted_by']);
        }
    }
}

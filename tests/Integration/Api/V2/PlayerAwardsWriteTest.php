<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/W03WriteFixture.php';

/**
 * W-03 (player award writes) through the real kernel and the compiled routes (run `php tools/api-spec/build.php`
 * first). Every count is scoped to the fixture's own players; the fixture removes every award, recommendation and
 * notification about them.
 */
final class PlayerAwardsWriteTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['awards:write', 'players:read']];

    private W03WriteFixture $w;

    protected function setUp(): void
    {
        parent::setUp();
        $this->w = new W03WriteFixture($this->pdo);
    }

    protected function tearDown(): void
    {
        if (isset($this->w)) {
            $this->w->cleanup();
            unset($this->w);
        }
        parent::tearDown();
    }

    /**
     * Every POST carries a fresh Idempotency-Key unless the test sends its own or sets 'idem' => false, so the generic
     * boundary cases (which cannot pass headers) reach the checks they test instead of the 400 for a missing key.
     */
    protected function call(string $method, string $path, array $opts = []): \Ork\Api\Kernel\Response
    {
        $idem = $opts['idem'] ?? true;
        unset($opts['idem']);
        $headers = array_change_key_case($opts['headers'] ?? [], CASE_LOWER);
        if ($idem && strtoupper($method) === 'POST' && !isset($headers['idempotency-key'])) {
            $headers['idempotency-key'] = 'w03-' . bin2hex(random_bytes(8));
        }
        $opts['headers'] = $headers;
        return parent::call($method, $path, $opts);
    }

    private function grantBody(array $over = []): array
    {
        return $over + [
            'kingdom_award_id' => $this->w->ladder,
            'rank' => 3,
            'date' => '2026-11-14',
            'given_by_id' => $this->w->giver,
            'note' => 'For tireless service.',
            'park_id' => $this->w->park,
        ];
    }

    private function grant(int $actor, array $body, array $opts = []): \Ork\Api\Kernel\Response
    {
        return $this->call('POST', "/v2/players/{$this->w->target}/awards", $opts + ['key' => self::KEY, 'actor' => $actor, 'body' => $body]);
    }

    private function assertField(\Ork\Api\Kernel\Response $r, string $field): void
    {
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertContains($field, array_column($this->json($r)['errors'] ?? [], 'field'), (string) $r->body);
    }

    // ---- POST /players/{player_id}/awards: boundary and policy ----------------------------------------------------

    public function testBoundaryCasesCreate(): void
    {
        $this->assertBoundary('createPlayerAward', ['player_id' => $this->w->target], $this->grantBody());
        $this->assertSame([], $this->w->awardsOf($this->w->target));
    }

    public function testIdempotencyKeyIsRequiredAndAReplayGrantsOnce(): void
    {
        $r = $this->grant($this->w->officer, $this->grantBody(), ['idem' => false]);
        $this->assertProblem($r, 400, 'idempotency_key_required');

        $key = 'w03-replay-' . bin2hex(random_bytes(6));
        $first = $this->grant($this->w->officer, $this->grantBody(), ['headers' => ['Idempotency-Key' => $key]]);
        $this->assertSame(201, $first->status, (string) $first->body);
        $again = $this->grant($this->w->officer, $this->grantBody(), ['headers' => ['Idempotency-Key' => $key]]);
        $this->assertSame(201, $again->status, (string) $again->body);
        $this->assertSame('true', $this->header($again, 'Idempotent-Replayed'));
        $this->assertSame($this->json($first)['data'], $this->json($again)['data']);
        $this->assertCount(1, $this->w->awardsOf($this->w->target), 'a replay never writes a second award');
    }

    public function testOfficersWithoutCreateOverThePlayerAreRefused(): void
    {
        foreach ([$this->w->farOfficer, $this->w->plain, $this->w->editOfficer, $this->w->target] as $actor) {
            $this->assertProblem($this->grant($actor, $this->grantBody()), 403, 'forbidden');
        }
        $this->assertSame([], $this->w->awardsOf($this->w->target));
        $r = $this->call('POST', '/v2/players/2147000000/awards', ['key' => self::KEY, 'actor' => $this->w->officer, 'body' => $this->grantBody()]);
        $this->assertProblem($r, 404, 'not_found');
    }

    public function testAnAdminNeedsASecretKeyWithAdminWrite(): void
    {
        $pub = ['key_type' => 'publishable', 'scopes' => ['awards:write'], 'owner_mundane_id' => $this->w->admin];
        $this->assertProblem($this->grant($this->w->admin, $this->grantBody(), ['key' => $pub]), 403, 'insufficient_scope');
        $this->assertSame([], $this->w->awardsOf($this->w->target));
        $secret = ['key_type' => 'secret', 'scopes' => ['awards:write', 'admin:write'], 'owner_mundane_id' => $this->w->admin];
        $r = $this->grant($this->w->admin, $this->grantBody(), ['key' => $secret]);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertSame($this->w->admin, (int) $this->w->awardsOf($this->w->target)[0]['by_whom_id']);
    }

    // ---- POST: the grant ------------------------------------------------------------------------------------------

    public function testGrantRecordsTheAwardAndReturnsIt(): void
    {
        $r = $this->grant($this->w->officer, $this->grantBody());
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'PlayerAwardGrant');
        $rows = $this->w->awardsOf($this->w->target);
        $this->assertCount(1, $rows);
        $row = $rows[0];
        $id = (int) $row['awards_id'];
        $this->assertSame("/api/v2/players/{$this->w->target}/awards/$id", $this->header($r, 'Location'));
        $this->assertSame($this->w->ladder, (int) $row['kingdomaward_id']);
        $this->assertSame(3, (int) $row['rank']);
        $this->assertSame('2026-11-14', $row['date']);
        $this->assertSame($this->w->giver, (int) $row['given_by_id']);
        $this->assertSame($this->w->officer, (int) $row['by_whom_id'], 'entered by the actor');
        $this->assertSame($this->w->park, (int) $row['at_park_id']);
        $this->assertSame($this->w->kingdom, (int) $row['at_kingdom_id'], 'the kingdom is derived from the park');

        $d = $this->json($r)['data'];
        $this->assertSame($id, $d['award']['player_award_id']);
        $this->assertSame("W03Rose{$this->w->tag}", $d['award']['name']);
        $this->assertSame(3, $d['award']['rank']);
        $this->assertSame($this->w->officer, $d['award']['entered_by_id']);
        $this->assertSame('For tireless service.', $d['award']['note']);
        $this->assertSame($this->w->kingdom, $d['award']['kingdom_id']);
        $this->assertNull($d['duplicate_warning']);
        $this->assertFalse($d['note_withheld']);
        $this->assertNull($d['court_action']);
        $this->assertSame(0, $d['court_lines']);
        $this->assertSame(0, $d['recommendations_resolved']);
        $this->assertNull($d['court_warning']);
        $this->assertNull($d['cluster_warning']);

        // The list read sees it (no stale cache) with the same mapping.
        $list = $this->call('GET', "/v2/players/{$this->w->target}/awards", ['key' => self::KEY]);
        $this->assertSame($d['award'], array_column($this->json($list)['data'], null, 'player_award_id')[$id]);
    }

    public function testAKingdomOfficerGrantsAPrincipalityAwardOfTheSameFamily(): void
    {
        $body = $this->grantBody(['kingdom_award_id' => $this->w->princeAward, 'kingdom_id' => $this->w->principality]);
        unset($body['park_id']);
        $r = $this->grant($this->w->kingdomOfficer, $body);
        $this->assertSame(201, $r->status, (string) $r->body);
        $row = $this->w->awardsOf($this->w->target)[0];
        $this->assertSame($this->w->princeAward, (int) $row['kingdomaward_id']);
        $this->assertSame(0, (int) $row['at_park_id']);
        $this->assertSame($this->w->principality, (int) $row['at_kingdom_id']);
    }

    public function testTheAwardMustExistAndBelongToTheRecipientsKingdomFamily(): void
    {
        $this->assertField($this->grant($this->w->officer, $this->grantBody(['kingdom_award_id' => 2147000000])), 'body.kingdom_award_id');
        $this->assertField($this->grant($this->w->officer, $this->grantBody(['kingdom_award_id' => $this->w->farAward])), 'body.kingdom_award_id');
        $this->assertSame([], $this->w->awardsOf($this->w->target));
    }

    public function testInvalidReferencesAndCombinationsAre422(): void
    {
        $cases = [
            'body.kingdom_id' => $this->grantBody(['kingdom_id' => $this->w->kingdom]),
            'body.park_id' => $this->grantBody(['park_id' => 2147000000]),
            'body.event_id' => $this->grantBody(['event_id' => 2147000000]),
            'body.given_by_id' => $this->grantBody(['given_by_id' => 2147000000]),
            'body.court_action' => $this->grantBody(['court_action' => 'remove']),
            'body.recommendation_id' => $this->grantBody(['recommendation_id' => 2147000000]),
            'body.date' => $this->grantBody(['date' => '2026-02-30']),
            'body.rank' => $this->grantBody(['rank' => -1]),
        ];
        foreach ($cases as $field => $body) {
            $this->assertField($this->grant($this->w->officer, $body), $field);
        }
        $body = $this->grantBody();
        unset($body['date']);
        $this->assertField($this->grant($this->w->officer, $body), 'body.date');
        $this->assertSame([], $this->w->awardsOf($this->w->target));
    }

    public function testASecondGrantOfTheSameLadderRankOnTheSameDateIsSavedWithAWarning(): void
    {
        $this->w->award($this->w->target, $this->w->ladder, '2026-11-14', 3);
        $r = $this->grant($this->w->officer, $this->grantBody());
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertStringContainsString('2026-11-14', (string) $this->json($r)['data']['duplicate_warning']);
        $this->assertCount(2, $this->w->awardsOf($this->w->target), 'advisory only: the grant is saved');

        // A repeatable award (neither ladder nor title) is never flagged; another rank or date is not a duplicate.
        $this->w->award($this->w->target, $this->w->custom, '2026-11-14', 0);
        $r = $this->grant($this->w->officer, $this->grantBody(['kingdom_award_id' => $this->w->custom, 'rank' => 0]));
        $this->assertNull($this->json($r)['data']['duplicate_warning']);
        $r = $this->grant($this->w->officer, $this->grantBody(['rank' => 4]));
        $this->assertNull($this->json($r)['data']['duplicate_warning']);
    }

    // ---- POST: grant from a recommendation (P3-26 b) ------------------------------------------------------------

    public function testGrantFromARecommendationReconcilesTheCourtAndClosesTheCluster(): void
    {
        $rec = $this->w->recommendation($this->w->target, $this->w->ladder, 3, $this->w->plain);
        $sibling = $this->w->recommendation($this->w->target, $this->w->ladder, 3, $this->w->giver);
        $otherRank = $this->w->recommendation($this->w->target, $this->w->ladder, 4, $this->w->giver);
        [, $line] = $this->w->courtLine($this->w->target, $this->w->ladder, 3, $rec);
        [, $doneLine] = $this->w->courtLine($this->w->target, $this->w->ladder, 3, $rec, 'complete');

        $r = $this->grant($this->w->officer, $this->grantBody(['recommendation_id' => $rec]));
        $this->assertSame(201, $r->status, (string) $r->body);
        $d = $this->json($r)['data'];
        $awardId = $d['award']['player_award_id'];
        $this->assertSame('leave', $d['court_action']);
        $this->assertSame(1, $d['court_lines'], 'only the line on the open court');
        $this->assertSame(2, $d['recommendations_resolved']);
        $this->assertNull($d['court_warning']);
        $this->assertNull($d['cluster_warning']);

        $l = $this->w->row('court_award', 'court_award_id', $line);
        $this->assertSame('given', $l['status']);
        $this->assertSame($awardId, (int) $l['award_id']);
        $this->assertSame($this->w->giver, (int) $l['given_by_mundane_id']);
        $this->assertSame('planned', $this->w->row('court_award', 'court_award_id', $doneLine)['status'], 'a finalized court is history');
        foreach ([$rec, $sibling] as $id) {
            $this->assertSame($this->w->officer, (int) $this->w->row('recommendations', 'recommendations_id', $id)['deleted_by']);
        }
        $this->assertNull($this->w->row('recommendations', 'recommendations_id', $otherRank)['deleted_by'], 'another rank is another cluster');

        // The same recommendation cannot be granted again: 409, and no second award.
        $again = $this->grant($this->w->officer, $this->grantBody(['recommendation_id' => $rec]));
        $this->assertProblem($again, 409, 'conflict');
        $this->assertCount(1, $this->w->awardsOf($this->w->target));
    }

    public function testCourtActionRemoveCancelsTheLine(): void
    {
        $rec = $this->w->recommendation($this->w->target, $this->w->ladder, 3, $this->w->plain);
        [, $line] = $this->w->courtLine($this->w->target, $this->w->ladder, 3, $rec);
        $r = $this->grant($this->w->officer, $this->grantBody(['recommendation_id' => $rec, 'court_action' => 'remove']));
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertSame('remove', $this->json($r)['data']['court_action']);
        $this->assertSame('cancelled', $this->w->row('court_award', 'court_award_id', $line)['status']);
    }

    public function testARecommendationOfAnotherPlayerOrHiddenFromTheActorIs422(): void
    {
        $other = $this->w->recommendation($this->w->plain, $this->w->ladder, 3, $this->w->giver);
        $this->assertField($this->grant($this->w->officer, $this->grantBody(['recommendation_id' => $other])), 'body.recommendation_id');
        // Kingdom-level Monarchy Only: a park officer may not see it, so it is unknown to them.
        $hidden = $this->w->recommendation($this->w->target, $this->w->ladder, 3, $this->w->giver, ['monarchy_only' => 2]);
        $this->assertField($this->grant($this->w->officer, $this->grantBody(['recommendation_id' => $hidden])), 'body.recommendation_id');
        $this->assertSame([], $this->w->awardsOf($this->w->target));
        $this->assertNull($this->w->row('recommendations', 'recommendations_id', $hidden)['deleted_by']);
    }

    public function testAMonarchyOnlyReasonIsNotSavedAsTheNoteAndHiddenSiblingsAreReported(): void
    {
        // Park-level Monarchy Only: the park officer sees it; its reason must not become the public note.
        $rec = $this->w->recommendation($this->w->target, $this->w->ladder, 3, $this->w->plain, ['monarchy_only' => 1]);
        $hidden = $this->w->recommendation($this->w->target, $this->w->ladder, 3, $this->w->giver, ['monarchy_only' => 2]);
        $r = $this->grant($this->w->officer, $this->grantBody(['recommendation_id' => $rec, 'note' => "W03 reason {$this->w->tag}"]));
        $this->assertSame(201, $r->status, (string) $r->body);
        $d = $this->json($r)['data'];
        $this->assertTrue($d['note_withheld']);
        $this->assertNull($d['award']['note']);
        $this->assertSame('', $this->w->awardsOf($this->w->target)[0]['note']);
        $this->assertSame(1, $d['recommendations_resolved']);
        // Wave 3C review I-3: a recommendation the caller may not see is neither closed nor counted.
        $this->assertNull($d['cluster_warning'], 'no warning reveals a hidden recommendation');
        $this->assertNull($this->w->row('recommendations', 'recommendations_id', $hidden)['deleted_by']);
    }

    public function testAnActingKeyGrantsAsItsOwner(): void
    {
        $acting = ['key_type' => 'secret', 'scopes' => ['awards:write'], 'owner_mundane_id' => $this->w->officer, 'acts_as_owner' => 1];
        $r = $this->call('POST', "/v2/players/{$this->w->target}/awards", ['key' => $acting, 'body' => $this->grantBody()]);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertSame($this->w->officer, (int) $this->w->awardsOf($this->w->target)[0]['by_whom_id']);
        $audit = $this->auditRows($this->lastRequest->requestId);
        $this->assertNotSame([], $audit);
        $this->assertSame($this->w->officer, (int) $audit[0]['actor_mundane_id']);
    }

    // ---- W-03.2: PATCH, DELETE, revocation PUT/DELETE -------------------------------------------------------------

    private function send(string $method, string $path, int $actor, ?array $body = null): \Ork\Api\Kernel\Response
    {
        return $this->call($method, $path, ['key' => self::KEY, 'actor' => $actor] + ($body !== null ? ['body' => $body] : []));
    }

    private function seeded(int $player = 0, array $extra = []): int
    {
        return $this->w->award($player ?: $this->w->target, $this->w->ladder, '2025-06-10', 2, $extra + ['note' => 'Original note']);
    }

    public function testBoundaryCasesDispatch2(): void
    {
        $id = $this->seeded();
        $path = ['player_id' => $this->w->target, 'player_award_id' => $id];
        $this->assertBoundary('updatePlayerAward', $path, ['rank' => 3]);
        $this->assertBoundary('deletePlayerAward', $path);
        $this->assertBoundary('setPlayerAwardRevocation', $path, ['revocation' => 'Typo']);
        $revoked = $this->w->award(0, $this->w->ladder, '2024-01-01', 1, ['stripped_from' => $this->w->target, 'revoked' => 1, 'revoked_at' => '2026-01-01', 'revocation' => 'x', 'revoked_by_id' => $this->w->officer]);
        $this->assertBoundary('deletePlayerAwardRevocation', ['player_id' => $this->w->target, 'player_award_id' => $revoked]);
        $row = $this->w->row('awards', 'awards_id', $id);
        $this->assertSame(2, (int) $row['rank']);
        $this->assertSame($this->w->target, (int) $row['mundane_id']);
        $this->assertSame(0, (int) $this->w->row('awards', 'awards_id', $revoked)['mundane_id']);
    }

    public function testPatchChangesOnlyWhatIsSent(): void
    {
        $id = $this->seeded();
        $base = "/v2/players/{$this->w->target}/awards/$id";
        $r = $this->send('PATCH', $base, $this->w->officer, ['rank' => 5]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'PlayerAward');
        $row = $this->w->row('awards', 'awards_id', $id);
        $this->assertSame(5, (int) $row['rank']);
        $this->assertSame('2025-06-10', $row['date']);
        $this->assertSame('Original note', $row['note']);
        $this->assertSame($this->w->giver, (int) $row['given_by_id']);
        $this->assertSame($this->w->park, (int) $row['at_park_id']);
        $this->assertSame($this->w->kingdom, (int) $row['at_kingdom_id']);
        $this->assertSame(5, $this->json($r)['data']['rank']);

        $r = $this->send('PATCH', $base, $this->w->officer, ['note' => null, 'date' => '2025-07-01', 'given_by_id' => $this->w->plain]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $row = $this->w->row('awards', 'awards_id', $id);
        $this->assertSame('', $row['note']);
        $this->assertSame('2025-07-01', $row['date']);
        $this->assertSame($this->w->plain, (int) $row['given_by_id']);
        $this->assertSame(5, (int) $row['rank'], 'kept');
        $this->assertNull($this->json($r)['data']['note']);

        // The place is one group.
        $this->send('PATCH', $base, $this->w->officer, ['kingdom_id' => $this->w->principality]);
        $row = $this->w->row('awards', 'awards_id', $id);
        $this->assertSame([0, $this->w->principality, 0], [(int) $row['at_park_id'], (int) $row['at_kingdom_id'], (int) $row['at_event_id']]);
        $event = $this->w->fx->insert('event', ['kingdom_id' => $this->w->kingdom, 'park_id' => $this->w->park, 'mundane_id' => $this->w->officer, 'unit_id' => 0, 'name' => "W03Evt{$this->w->tag}", 'status' => 'published']);
        $r = $this->send('PATCH', $base, $this->w->officer, ['event_id' => $event]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $row = $this->w->row('awards', 'awards_id', $id);
        $here = [$this->w->park, $this->w->kingdom, $event]; // the event's host
        $this->assertSame($here, [(int) $row['at_park_id'], (int) $row['at_kingdom_id'], (int) $row['at_event_id']]);
        $this->assertSame($event, $this->json($r)['data']['event_id']);
        $r = $this->grant($this->w->officer, $this->grantBody(['event_id' => $event]));
        $this->assertSame(201, $r->status, (string) $r->body);
        $made = $this->json($r)['data']['award'];
        $this->assertSame($here, [$made['park_id'], $made['kingdom_id'], $made['event_id']]);
        $this->send('PATCH', $base, $this->w->officer, ['rank' => 6]);
        $this->assertSame($event, (int) $this->w->row('awards', 'awards_id', $id)['at_event_id'], 'an untouched place is kept');
    }

    public function testPatchRefusals(): void
    {
        $id = $this->seeded();
        $base = "/v2/players/{$this->w->target}/awards/$id";
        $this->assertField($this->send('PATCH', $base, $this->w->officer, ['given_by_id' => 2147000000]), 'body.given_by_id');
        $this->assertField($this->send('PATCH', $base, $this->w->officer, ['park_id' => $this->w->park, 'kingdom_id' => $this->w->kingdom]), 'body.kingdom_id');
        $this->assertField($this->send('PATCH', $base, $this->w->officer, ['park_id' => 2147000000]), 'body.park_id');
        $this->assertField($this->send('PATCH', $base, $this->w->officer, ['kingdom_award_id' => $this->w->custom]), 'body.kingdom_award_id');
        foreach ([$this->w->farOfficer, $this->w->plain, $this->w->editOfficer] as $actor) {
            $this->assertProblem($this->send('PATCH', $base, $actor, ['rank' => 9]), 403, 'forbidden');
        }
        $other = $this->seeded($this->w->plain);
        $this->assertProblem($this->send('PATCH', "/v2/players/{$this->w->target}/awards/$other", $this->w->officer, ['rank' => 9]), 404, 'not_found');
        $this->assertProblem($this->send('PATCH', "/v2/players/{$this->w->target}/awards/2147000000", $this->w->officer, ['rank' => 9]), 404, 'not_found');
        $this->assertSame(2, (int) $this->w->row('awards', 'awards_id', $id)['rank']);
        $this->assertSame(2, (int) $this->w->row('awards', 'awards_id', $other)['rank']);

        // A Legend's awards: the domain refuses a park officer (403), a kingdom officer may.
        $legendAward = $this->seeded($this->w->legend);
        $path = "/v2/players/{$this->w->legend}/awards/$legendAward";
        $this->assertProblem($this->send('PATCH', $path, $this->w->officer, ['rank' => 9]), 403, 'forbidden');
        $this->assertSame(200, $this->send('PATCH', $path, $this->w->kingdomOfficer, ['rank' => 9])->status);
    }

    public function testDelete(): void
    {
        $id = $this->seeded();
        $other = $this->seeded($this->w->plain);
        $this->assertProblem($this->send('DELETE', "/v2/players/{$this->w->target}/awards/$other", $this->w->officer), 404, 'not_found');
        $this->assertProblem($this->send('DELETE', "/v2/players/{$this->w->target}/awards/$id", $this->w->farOfficer), 403, 'forbidden');
        $this->assertCount(1, $this->w->awardsOf($this->w->target));
        $r = $this->send('DELETE', "/v2/players/{$this->w->target}/awards/$id", $this->w->officer);
        $this->assertSame(204, $r->status, (string) $r->body);
        $this->assertSame([], $this->w->awardsOf($this->w->target));
        $this->assertCount(1, $this->w->awardsOf($this->w->plain));
        $this->assertProblem($this->send('DELETE', "/v2/players/{$this->w->target}/awards/$id", $this->w->officer), 404, 'not_found');
    }

    public function testRevokeAndReactivate(): void
    {
        $id = $this->seeded();
        $base = "/v2/players/{$this->w->target}/awards/$id/revocation";
        $this->assertField($this->send('PUT', $base, $this->w->officer, ['revocation' => '   ']), 'body.revocation');
        $this->assertField($this->send('PUT', $base, $this->w->officer, ['revocation' => str_repeat('x', 51)]), 'body.revocation');
        $this->assertProblem($this->send('PUT', $base, $this->w->farOfficer, ['revocation' => 'No']), 403, 'forbidden');
        $this->assertProblem($this->send('DELETE', $base, $this->w->officer), 409, 'conflict');

        $r = $this->send('PUT', $base, $this->w->officer, ['revocation' => 'Entered for the wrong player.']);
        $this->assertSame(204, $r->status, (string) $r->body);
        $row = $this->w->row('awards', 'awards_id', $id);
        $this->assertSame([0, $this->w->target, 1, 'Entered for the wrong player.', $this->w->officer], [(int) $row['mundane_id'], (int) $row['stripped_from'], (int) $row['revoked'], $row['revocation'], (int) $row['revoked_by_id']]);
        $list = $this->json($this->call('GET', "/v2/players/{$this->w->target}/awards", ['key' => self::KEY]))['data'];
        $this->assertNotContains($id, array_column($list, 'player_award_id'));
        // Revoked, it is no longer the player's: a second revoke is 404.
        $this->assertProblem($this->send('PUT', $base, $this->w->officer, ['revocation' => 'Again']), 404, 'not_found');

        // Reactivation: only for the player it was stripped from, by an officer over them.
        $this->assertProblem($this->send('DELETE', "/v2/players/{$this->w->plain}/awards/$id/revocation", $this->w->officer), 404, 'not_found');
        $this->assertProblem($this->send('DELETE', $base, $this->w->farOfficer), 403, 'forbidden');
        $this->assertSame(0, (int) $this->w->row('awards', 'awards_id', $id)['mundane_id']);
        $r = $this->send('DELETE', $base, $this->w->officer);
        $this->assertSame(204, $r->status, (string) $r->body);
        $row = $this->w->row('awards', 'awards_id', $id);
        $this->assertSame([$this->w->target, 0, 0, ''], [(int) $row['mundane_id'], (int) $row['stripped_from'], (int) $row['revoked'], $row['revocation']]);
        $this->assertNull($row['revoked_at']);
        $list = $this->json($this->call('GET', "/v2/players/{$this->w->target}/awards", ['key' => self::KEY]))['data'];
        $this->assertContains($id, array_column($list, 'player_award_id'));
    }

    /**
     * CL-P3A (W-03 C-1): reactivation resolves the award through the `award_row` fact's owner_id (the holder, or stripped_from once
     * revoked), like every other award route, instead of in the wrapper. A parent-bound fact is read only once the policy allows
     * (G-05): a refused officer gets 403 whatever the id, an allowed one 404 for an id that is not the path player's.
     */
    public function testReactivationResolvesTheAwardThroughTheFactOwner(): void
    {
        $policy = $this->compiledRoute('deletePlayerAwardRevocation')['policy'];
        $this->assertSame(['fact' => 'award_row', 'id' => 'path.player_award_id', 'field' => 'owner_id', 'parent' => 'path.player_id'], $policy['player']);

        $revoked = $this->w->award(0, $this->w->ladder, '2024-01-01', 1, ['stripped_from' => $this->w->target, 'revoked' => 1, 'revoked_at' => '2026-01-01', 'revocation' => 'x', 'revoked_by_id' => $this->w->officer]);
        $others = $this->w->award(0, $this->w->ladder, '2024-01-01', 1, ['stripped_from' => $this->w->plain, 'revoked' => 1, 'revoked_at' => '2026-01-01', 'revocation' => 'x', 'revoked_by_id' => $this->w->officer]);
        $base = "/v2/players/{$this->w->target}/awards";
        foreach ([$revoked, $others, 2147000000] as $id) {
            $this->assertProblem($this->send('DELETE', "$base/$id/revocation", $this->w->farOfficer), 403, 'forbidden');
        }
        $this->assertProblem($this->send('DELETE', "$base/$others/revocation", $this->w->officer), 404, 'not_found');
        $this->assertProblem($this->send('DELETE', "$base/2147000000/revocation", $this->w->officer), 404, 'not_found');
        $this->assertSame(0, (int) $this->w->row('awards', 'awards_id', $others)['mundane_id']);
        $this->assertSame(204, $this->send('DELETE', "$base/$revoked/revocation", $this->w->officer)->status);
        $this->assertSame($this->w->target, (int) $this->w->row('awards', 'awards_id', $revoked)['mundane_id']);
    }

    // ---- W-03.3: revoke all (confirm), reconciliation ------------------------------------------------------------

    public function testBoundaryCasesDispatch3(): void
    {
        $id = $this->seeded();
        $this->assertBoundary('createPlayerAwardRevocations', ['player_id' => $this->w->target], ['revocation' => 'Typo'], ['confirm' => 'true']);
        $this->assertBoundary('setPlayerAwardReconciliation', ['player_id' => $this->w->target, 'player_award_id' => $id], ['rank' => 3]);
        $this->assertSame($this->w->target, (int) $this->w->row('awards', 'awards_id', $id)['mundane_id']);
    }

    public function testRevokeAllNeedsConfirmAndRevokesEveryHeldAward(): void
    {
        $ids = [$this->seeded(), $this->seeded(), $this->w->award($this->w->target, $this->w->custom, '2024-01-01', 0)];
        $other = $this->seeded($this->w->plain);
        $path = "/v2/players/{$this->w->target}/awards/revocations";
        $body = ['revocation' => 'Duplicate account'];

        $r = $this->call('POST', $path, ['key' => self::KEY, 'actor' => $this->w->editOfficer, 'body' => $body]);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertContains('query.confirm', array_column($this->json($r)['errors'] ?? [], 'field'));
        $this->assertProblem($this->call('POST', $path, ['key' => self::KEY, 'actor' => $this->w->farOfficer, 'body' => $body, 'query' => ['confirm' => 'true']]), 403, 'forbidden');
        $this->assertProblem($this->call('POST', $path, ['key' => self::KEY, 'actor' => $this->w->plain, 'body' => $body, 'query' => ['confirm' => 'true']]), 403, 'forbidden');
        foreach ($ids as $id) {
            $this->assertSame($this->w->target, (int) $this->w->row('awards', 'awards_id', $id)['mundane_id']);
        }

        // Edit authority is enough here (the domain gates revoke-all on edit).
        $r = $this->call('POST', $path, ['key' => self::KEY, 'actor' => $this->w->editOfficer, 'body' => $body, 'query' => ['confirm' => 'true']]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'PlayerAwardRevocations');
        $this->assertSame(['revoked' => 3], $this->json($r)['data']);
        foreach ($ids as $id) {
            $row = $this->w->row('awards', 'awards_id', $id);
            $this->assertSame([0, $this->w->target, 1, 'Duplicate account', $this->w->editOfficer], [(int) $row['mundane_id'], (int) $row['stripped_from'], (int) $row['revoked'], $row['revocation'], (int) $row['revoked_by_id']]);
        }
        $this->assertSame($this->w->plain, (int) $this->w->row('awards', 'awards_id', $other)['mundane_id']);

        // Nothing left to revoke: 200 with 0, not the domain's 422.
        $r = $this->call('POST', $path, ['key' => self::KEY, 'actor' => $this->w->editOfficer, 'body' => $body, 'query' => ['confirm' => 'true']]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame(['revoked' => 0], $this->json($r)['data']);
    }

    public function testRevokeAllOnALegendNeedsAKingdomOfficer(): void
    {
        $id = $this->seeded($this->w->legend);
        $path = "/v2/players/{$this->w->legend}/awards/revocations";
        $opts = ['key' => self::KEY, 'body' => ['revocation' => 'x'], 'query' => ['confirm' => 'true']];
        $this->assertProblem($this->call('POST', $path, $opts + ['actor' => $this->w->officer]), 403, 'forbidden');
        $this->assertSame($this->w->legend, (int) $this->w->row('awards', 'awards_id', $id)['mundane_id'], 'nothing revoked');
        $r = $this->call('POST', $path, $opts + ['actor' => $this->w->kingdomOfficer]);
        $this->assertSame(['revoked' => 1], $this->json($r)['data'], (string) $r->body);
    }

    public function testReconcileMergesChecksTheFamilyAndKeepsTheDate(): void
    {
        $id = $this->w->award($this->w->target, $this->w->ladder, '2010-05-05', 0, ['given_by_id' => 0, 'by_whom_id' => 0, 'note' => 'Paper ledger', 'custom_name' => 'Old name']);
        $base = "/v2/players/{$this->w->target}/awards/$id/reconciliation";
        $this->assertField($this->send('PUT', $base, $this->w->editOfficer, ['kingdom_award_id' => $this->w->farAward]), 'body.kingdom_award_id');
        $this->assertField($this->send('PUT', $base, $this->w->editOfficer, ['kingdom_award_id' => 2147000000]), 'body.kingdom_award_id');
        $this->assertField($this->send('PUT', $base, $this->w->editOfficer, ['given_by_id' => 2147000000]), 'body.given_by_id');
        $this->assertProblem($this->send('PUT', $base, $this->w->farOfficer, ['rank' => 4]), 403, 'forbidden');
        $other = $this->seeded($this->w->plain);
        $this->assertProblem($this->send('PUT', "/v2/players/{$this->w->target}/awards/$other/reconciliation", $this->w->editOfficer, ['rank' => 4]), 404, 'not_found');
        $this->assertSame(0, (int) $this->w->row('awards', 'awards_id', $id)['by_whom_id'], 'unchanged so far');

        // Rank and giver only: the award, custom name, note and place are kept.
        $r = $this->send('PUT', $base, $this->w->editOfficer, ['rank' => 4, 'given_by_id' => $this->w->giver]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'PlayerAward');
        $row = $this->w->row('awards', 'awards_id', $id);
        $this->assertSame(
            [$this->w->ladder, 4, $this->w->giver, 'Paper ledger', 'Old name', '2010-05-05', $this->w->park, $this->w->editOfficer],
            [(int) $row['kingdomaward_id'], (int) $row['rank'], (int) $row['given_by_id'], $row['note'], $row['custom_name'], $row['date'], (int) $row['at_park_id'], (int) $row['by_whom_id']]
        );

        // A principality award of the same family: the award changes, the custom name is cleared, the date never moves.
        $r = $this->send('PUT', $base, $this->w->editOfficer, ['kingdom_award_id' => $this->w->princeAward, 'note' => null]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $row = $this->w->row('awards', 'awards_id', $id);
        $this->assertSame(
            [$this->w->princeAward, $this->w->roseAwardId, '', '', '2010-05-05', 4],
            [(int) $row['kingdomaward_id'], (int) $row['award_id'], $row['custom_name'], $row['note'], $row['date'], (int) $row['rank']]
        );
        $this->assertSame("W03PRose{$this->w->tag}", $this->json($r)['data']['name']);
    }

    // ---- fix round 1 (Opus review) ---------------------------------------------------------------------------------

    /** C1: `ork_recommendations` is MyISAM; the honor's named lock is what serialises grants, for every grant. */
    public function testAGrantWhileAnotherHoldsTheHonorLockIs503NeverASecondGrant(): void
    {
        $rec = $this->w->recommendation($this->w->target, $this->w->ladder, 3, $this->w->plain);
        $other = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8', DB_HOSTNAME, DB_PORT, DB_DATABASE), DB_USERNAME, DB_PASSWORD, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $name = \ApiDataAwards::grant_lock_name($this->w->target, $this->w->ladder, 3);
        // database-scoped (ApiNamedLock): ork and ork_test on one server never share an honor lock
        $this->assertSame('ork:' . DB_DATABASE . ':grant:' . $this->w->target . ':' . $this->w->ladder . ':3', $name);
        $this->assertNotSame($name, \ApiNamedLock::lock_name('grant:' . $this->w->target . ':' . $this->w->ladder . ':3', DB_DATABASE . '_staging'));
        $this->assertSame(1, (int) $other->query("SELECT GET_LOCK('$name', 0)")->fetchColumn(), 'the second connection holds the honor');
        try {
            foreach ([$this->grantBody(['recommendation_id' => $rec]), $this->grantBody()] as $body) {
                $r = $this->grant($this->w->officer, $body);
                $this->assertProblem($r, 503, 'busy');
                $this->assertSame((string) \ApiDataAwards::BUSY_RETRY_AFTER, $this->header($r, 'Retry-After'));
            }
            $this->assertSame([], $this->w->awardsOf($this->w->target), 'never a grant while another holds the honor');
            $this->assertNull($this->w->row('recommendations', 'recommendations_id', $rec)['deleted_by']);
        } finally {
            $other->query("SELECT RELEASE_LOCK('$name')")->fetchColumn();
        }
        // Released: the grant goes through, and the API released its own lock (a third grant is not blocked).
        $this->assertSame(201, $this->grant($this->w->officer, $this->grantBody(['recommendation_id' => $rec]))->status);
        $this->assertSame(1, (int) $other->query("SELECT GET_LOCK('$name', 0)")->fetchColumn(), 'the API released the lock');
        $other->query("SELECT RELEASE_LOCK('$name')")->fetchColumn();
    }

    /** I1: a park officer may not grant to a Legend (Legend::blocksEdit, as every other award write); a kingdom officer may. */
    public function testAParkOfficerCannotGrantToALegend(): void
    {
        $path = "/v2/players/{$this->w->legend}/awards";
        $r = $this->call('POST', $path, ['key' => self::KEY, 'actor' => $this->w->officer, 'body' => $this->grantBody()]);
        $this->assertProblem($r, 403, 'forbidden');
        $this->assertSame([], $this->w->awardsOf($this->w->legend));
        $r = $this->call('POST', $path, ['key' => self::KEY, 'actor' => $this->w->kingdomOfficer, 'body' => $this->grantBody()]);
        $this->assertSame(201, $r->status, (string) $r->body);
    }

    /** I3: from a recommendation, an honor the player already holds (any date, not revoked) is 409 already_awarded. */
    public function testAGrantFromARecommendationOfAnHonorAlreadyHeldIs409(): void
    {
        $held = $this->w->award($this->w->target, $this->w->ladder, '2024-03-03', 3);
        $rec = $this->w->recommendation($this->w->target, $this->w->ladder, 3, $this->w->plain);
        $r = $this->grant($this->w->officer, $this->grantBody(['recommendation_id' => $rec]));
        $this->assertProblem($r, 409, 'conflict');
        $this->assertSame([['field' => 'body.recommendation_id', 'code' => 'already_awarded']], array_map(
            static fn (array $e): array => ['field' => $e['field'], 'code' => $e['code']],
            $this->json($r)['errors'] ?? []
        ));
        $this->assertCount(1, $this->w->awardsOf($this->w->target));
        $this->assertNull($this->w->row('recommendations', 'recommendations_id', $rec)['deleted_by']);
        // A revoked one does not count; another rank is another honor.
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "awards SET mundane_id = 0, stripped_from = {$this->w->target}, revoked = 1 WHERE awards_id = $held");
        $this->assertSame(201, $this->grant($this->w->officer, $this->grantBody(['recommendation_id' => $rec]))->status);
    }

    /** M3: from a recommendation, the granted award must be the recommended one. */
    public function testAGrantFromARecommendationMustBeForTheRecommendedAward(): void
    {
        $rec = $this->w->recommendation($this->w->target, $this->w->ladder, 3, $this->w->plain);
        $this->assertField($this->grant($this->w->officer, $this->grantBody(['recommendation_id' => $rec, 'kingdom_award_id' => $this->w->custom, 'rank' => 0])), 'body.kingdom_award_id');
        $this->assertSame([], $this->w->awardsOf($this->w->target));
        $this->assertNull($this->w->row('recommendations', 'recommendations_id', $rec)['deleted_by']);
    }

    /**
     * M4 (as amended by N1): an event the caller may see, from any kingdom (inter-kingdom events are normal); drafts the
     * caller may not see and unknown ids answer alike. Grant, PATCH and reconciliation.
     */
    public function testTheEventMustBeVisibleToTheCallerFromAnyKingdom(): void
    {
        $ev = fn (int $kingdom, int $park, int $owner, string $status): int => $this->w->fx->insert('event', ['kingdom_id' => $kingdom, 'park_id' => $park, 'mundane_id' => $owner, 'unit_id' => 0, 'name' => "W03Ev$status{$this->w->tag}", 'status' => $status]);
        $farDraft = $ev($this->w->farKingdom, $this->w->farPark, $this->w->farOfficer, 'draft');
        $farPublished = $ev($this->w->farKingdom, $this->w->farPark, $this->w->farOfficer, 'published');
        $prince = $ev($this->w->principality, $this->w->princePark, $this->w->giver, 'published');
        $bodies = [];
        foreach ([$farDraft, 2147000000] as $id) {
            $r = $this->grant($this->w->officer, $this->grantBody(['event_id' => $id]));
            $this->assertField($r, 'body.event_id');
            $bodies[] = $this->json($r)['errors'];
        }
        $this->assertSame($bodies[0], $bodies[1], 'a draft and an unknown event answer alike');
        $this->assertSame([], $this->w->awardsOf($this->w->target));

        $r = $this->grant($this->w->officer, $this->grantBody(['event_id' => $farPublished]));
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertSame($farPublished, $this->json($r)['data']['award']['event_id'], 'an inter-kingdom event is accepted');
        $id = $this->json($r)['data']['award']['player_award_id'];
        $base = "/v2/players/{$this->w->target}/awards/$id";
        $this->assertSame(200, $this->send('PATCH', $base, $this->w->officer, ['event_id' => $prince])->status);
        $this->assertField($this->send('PATCH', $base, $this->w->officer, ['event_id' => $farDraft]), 'body.event_id');
        $this->assertSame(200, $this->send('PUT', "$base/reconciliation", $this->w->officer, ['event_id' => $farPublished])->status);
        $this->assertField($this->send('PUT', "$base/reconciliation", $this->w->officer, ['event_id' => 2147000000]), 'body.event_id');
        $this->assertSame($farPublished, (int) $this->w->row('awards', 'awards_id', $id)['at_event_id']);
    }

    /** N2: on the recommendation path only a ladder award or a title is refused as already held; a repeatable award is not. */
    public function testARepeatableAwardFromARecommendationIsGrantedAgain(): void
    {
        $this->w->award($this->w->target, $this->w->custom, '2024-03-03', 0);
        $rec = $this->w->recommendation($this->w->target, $this->w->custom, 0, $this->w->plain);
        $r = $this->grant($this->w->officer, $this->grantBody(['recommendation_id' => $rec, 'kingdom_award_id' => $this->w->custom, 'rank' => 0]));
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertCount(2, $this->w->awardsOf($this->w->target));
        $this->assertSame($this->w->officer, (int) $this->w->row('recommendations', 'recommendations_id', $rec)['deleted_by']);

        // A per-kingdom title flag makes the same award non-repeatable.
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "kingdomaward SET is_title = 1 WHERE kingdomaward_id = {$this->w->custom}");
        $rec2 = $this->w->recommendation($this->w->target, $this->w->custom, 0, $this->w->giver);
        $r = $this->grant($this->w->officer, $this->grantBody(['recommendation_id' => $rec2, 'kingdom_award_id' => $this->w->custom, 'rank' => 0]));
        $this->assertProblem($r, 409, 'conflict');
        $this->assertSame('already_awarded', $this->json($r)['errors'][0]['code'] ?? null);
    }

    /** M2: the Legend check runs before the zero-awards answer of revoke-all. */
    public function testRevokeAllOnALegendWithNoAwardsIsStillRefusedToAParkOfficer(): void
    {
        $r = $this->call('POST', "/v2/players/{$this->w->legend}/awards/revocations", ['key' => self::KEY, 'actor' => $this->w->editOfficer, 'body' => ['revocation' => 'x'], 'query' => ['confirm' => 'true']]);
        $this->assertProblem($r, 403, 'forbidden');
    }

    // ---- CL-P3C item 3: no award carries a future date (today is the database clock's, UTC) ----------------------

    public function testAGrantOrAChangeDatedAfterTodayIs422(): void
    {
        $count = fn (): int => (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'awards WHERE mundane_id = ' . (int) $this->w->target)->fetchColumn();
        $before = $count();
        $this->assertField($this->grant($this->w->officer, $this->grantBody(['date' => $this->dbDate(1)])), 'body.date');
        $this->assertField($this->grant($this->w->officer, $this->grantBody(['date' => '2099-01-01'])), 'body.date');
        $this->assertSame($before, $count(), 'nothing was granted');
        $r = $this->grant($this->w->officer, $this->grantBody(['date' => $this->dbDate(0)]));
        $this->assertSame(201, $r->status, (string) $r->body);

        $id = $this->seeded();
        $base = "/v2/players/{$this->w->target}/awards/$id";
        $this->assertField($this->send('PATCH', $base, $this->w->officer, ['date' => $this->dbDate(1)]), 'body.date');
        $this->assertSame('2025-06-10', substr((string) $this->w->row('awards', 'awards_id', $id)['date'], 0, 10));
        $r = $this->send('PATCH', $base, $this->w->officer, ['date' => $this->dbDate(0)]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame($this->dbDate(0), substr((string) $this->w->row('awards', 'awards_id', $id)['date'], 0, 10));
        // A change that does not send a date leaves a stored (legacy) future date alone.
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'awards SET date = ? WHERE awards_id = ?')->execute([$this->dbDate(5), $id]);
        $this->assertSame(200, $this->send('PATCH', $base, $this->w->officer, ['rank' => 4])->status);
    }

    // ---- Wave 3C review: one rank rule and one cluster close (ApiDataRecommendations::close_granted_cluster) -----------

    public function testAGrantFromARecommendationIsAtItsRankOrHigher(): void
    {
        $rec = $this->w->recommendation($this->w->target, $this->w->ladder, 3, $this->w->plain);
        $low = $this->grant($this->w->officer, $this->grantBody(['recommendation_id' => $rec, 'rank' => 2]));
        $this->assertField($low, 'body.rank');
        $this->assertStringContainsString('the recommended rank or higher', (string) $low->body, 'the reason reaches the client (re-review: not dropped by sanitise)');
        $this->assertSame([], $this->w->awardsOf($this->w->target));
        $this->assertNull($this->w->row('recommendations', 'recommendations_id', $rec)['deleted_by']);
        $r = $this->grant($this->w->officer, $this->grantBody(['recommendation_id' => $rec, 'rank' => 4]));
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertSame($this->w->officer, (int) $this->w->row('recommendations', 'recommendations_id', $rec)['deleted_by']);
    }

    public function testABackdatedGrantClosesItsRecommendationButNotALaterSibling(): void
    {
        $rec = $this->w->recommendation($this->w->target, $this->w->ladder, 3, $this->w->plain);
        $older = $this->w->recommendation($this->w->target, $this->w->ladder, 3, $this->w->giver, ['date_recommended' => '2024-06-01']);
        $later = $this->w->recommendation($this->w->target, $this->w->ladder, 3, $this->w->giver, ['date_recommended' => '2026-03-01']);
        $r = $this->grant($this->w->officer, $this->grantBody(['recommendation_id' => $rec, 'date' => '2025-01-01']));
        $this->assertSame(201, $r->status, (string) $r->body);
        $d = $this->json($r)['data'];
        $this->assertSame(2, $d['recommendations_resolved'], 'the named recommendation and the one made before the grant');
        $this->assertSame($this->w->officer, (int) $this->w->row('recommendations', 'recommendations_id', $rec)['deleted_by']);
        $this->assertSame($this->w->officer, (int) $this->w->row('recommendations', 'recommendations_id', $older)['deleted_by']);
        $this->assertNull($this->w->row('recommendations', 'recommendations_id', $later)['deleted_by'], 'made after the grant: not fulfilled by it');
        $this->assertNotNull($d['cluster_warning'], 'the visible one left open is reported');
        $this->assertStringContainsString('1 recommendation', (string) $d['cluster_warning']);
    }

    public function testAPrivateKingdomsRecommendationIsGrantedOnlyByItsKingdomAuthority(): void
    {
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "configuration (type, id, `key`, value, var_type, user_setting, allowed_values) VALUES ('Kingdom', ?, 'AwardRecsPublic', ?, 'fixed', 1, 'null')")
            ->execute([$this->w->kingdom, json_encode('0')]);
        $cfg = (int) $this->pdo->lastInsertId();
        try {
            $rec = $this->w->recommendation($this->w->target, $this->w->ladder, 3, $this->w->plain);
            $sibling = $this->w->recommendation($this->w->target, $this->w->ladder, 3, $this->w->giver);
            // The park officer gets 404 on GET /recommendations/{id}: here the same id is unknown (one neutral 422).
            $r = $this->grant($this->w->officer, $this->grantBody(['recommendation_id' => $rec]));
            $this->assertField($r, 'body.recommendation_id');
            $this->assertStringNotContainsString('W03 reason', (string) $r->body);
            $this->assertSame([], $this->w->awardsOf($this->w->target));
            $r = $this->grant($this->w->kingdomOfficer, $this->grantBody(['recommendation_id' => $rec]));
            $this->assertSame(201, $r->status, (string) $r->body);
            $this->assertSame(2, $this->json($r)['data']['recommendations_resolved']);
            $this->assertSame($this->w->kingdomOfficer, (int) $this->w->row('recommendations', 'recommendations_id', $sibling)['deleted_by']);
        } finally {
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'configuration WHERE configuration_id = ' . $cfg);
        }
    }
}

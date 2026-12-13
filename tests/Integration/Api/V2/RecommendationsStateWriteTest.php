<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/W15WriteFixture.php';

/**
 * W-15.2: PUT/DELETE /recommendations/{id}/snooze, PUT …/visibility, POST …/pass-to-local through the real kernel and
 * the compiled routes (run `php tools/api-spec/build.php` first). Every count is scoped to fixture ids.
 */
final class RecommendationsStateWriteTest extends ApiTestCase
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

    private function snoozeCols(int $rec): array
    {
        $r = $this->w->rec($rec);
        return array_map(static fn ($v) => $v === null ? null : (int) $v, [$r['snoozed_by_id'], $r['snoozed_monarch_id'], $r['snoozed_kingdom_id'], $r['snoozed_park_id']]);
    }

    public function testBoundaryCases(): void
    {
        $id = ['recommendation_id' => $this->rec];
        $this->assertBoundary('setRecommendationSnooze', $id, []);
        $this->assertBoundary('deleteRecommendationSnooze', $id);
        $this->assertBoundary('setRecommendationVisibility', $id, ['monarchy_only' => true]);
        $this->assertBoundary('passRecommendationToLocal', $id, ['passed' => true]);
        $row = $this->w->rec($this->rec);
        $this->assertSame([null, 0, 0], [$row['snoozed_by_id'], (int) $row['monarchy_only'], (int) $row['passed_to_local']], 'no boundary case wrote');
    }

    // ---- snooze ---------------------------------------------------------------------------------------------------

    public function testSnoozeSnapshotsTheChosenScope(): void
    {
        $r = $this->as('PUT', "/v2/recommendations/{$this->rec}/snooze", $this->w->parkEditOfficer, []);
        $this->assertSame(204, $r->status, (string) $r->body);
        $this->assertSame([$this->w->parkEditOfficer, $this->w->monarch, $this->w->kingdom, $this->w->park], $this->snoozeCols($this->rec), 'no scope: the recipient\'s park');

        $r = $this->as('PUT', "/v2/recommendations/{$this->rec}/snooze", $this->w->kingdomOfficer, ['kingdom_id' => $this->w->kingdom]);
        $this->assertSame(204, $r->status, (string) $r->body);
        $this->assertSame([$this->w->kingdomOfficer, $this->w->monarch, $this->w->kingdom, 0], $this->snoozeCols($this->rec));

        $read = $this->call('GET', "/v2/recommendations/{$this->rec}", ['key' => ['key_type' => 'secret', 'scopes' => ['recommendations:read']], 'actor' => $this->w->kingdomOfficer]);
        $this->assertTrue($this->json($read)['data']['is_snoozed']);

        $r = $this->as('DELETE', "/v2/recommendations/{$this->rec}/snooze", $this->w->parkEditOfficer);
        $this->assertSame(204, $r->status, (string) $r->body);
        $this->assertSame([null, null, null, null], $this->snoozeCols($this->rec));
        $this->assertSame(204, $this->as('DELETE', "/v2/recommendations/{$this->rec}/snooze", $this->w->parkEditOfficer)->status, 'not snoozed: unchanged');
    }

    public function testSnoozeOfAPrincipalityPlayerMayWaitForTheParentCrown(): void
    {
        $rec = $this->w->recommendation($this->w->princeRecipient, $this->w->princeAward, 2, $this->w->author);
        $r = $this->as('PUT', "/v2/recommendations/$rec/snooze", $this->w->kingdomOfficer, ['kingdom_id' => $this->w->kingdom]);
        $this->assertSame(204, $r->status, (string) $r->body);
        $this->assertSame($this->w->kingdom, (int) $this->w->rec($rec)['snoozed_kingdom_id']);
    }

    public function testSnoozeRefusalsChangeNothing(): void
    {
        $id = $this->rec;
        $cases = [
            'plain player' => [$this->w->plain, [], 403, 'forbidden'],
            'author' => [$this->w->author, [], 403, 'forbidden'],
            'other park officer' => [$this->w->park2Officer, [], 403, 'forbidden'],
            'far officer' => [$this->w->farOfficer, ['kingdom_id' => $this->w->farKingdom], 403, 'forbidden'],
            'another kingdom\'s Crown' => [$this->w->kingdomOfficer, ['kingdom_id' => $this->w->farKingdom], 422, 'validation_failed'],
            'another park' => [$this->w->kingdomOfficer, ['park_id' => $this->w->park2], 422, 'validation_failed'],
            'both scopes' => [$this->w->kingdomOfficer, ['kingdom_id' => $this->w->kingdom, 'park_id' => $this->w->park], 422, 'validation_failed'],
        ];
        foreach ($cases as $name => [$actor, $body, $status, $code]) {
            $r = $this->as('PUT', "/v2/recommendations/$id/snooze", $actor, $body);
            $this->assertProblem($r, $status, $code);
            $this->assertSame([null, null, null, null], $this->snoozeCols($id), $name);
        }
        // a park with no Monarch or Regent: the snooze could never lift
        $rec2 = $this->w->recommendation($this->w->recipient2, $this->w->ladder, 2, $this->w->author);
        $this->assertProblem($this->as('PUT', "/v2/recommendations/$rec2/snooze", $this->w->park2Officer, []), 409, 'conflict');
        $this->assertSame([null, null, null, null], $this->snoozeCols($rec2));

        $this->assertSame(204, $this->as('PUT', "/v2/recommendations/$id/snooze", $this->w->parkOfficer, [])->status);
        $before = $this->snoozeCols($id);
        $this->assertProblem($this->as('DELETE', "/v2/recommendations/$id/snooze", $this->w->plain), 403, 'forbidden');
        $this->assertProblem($this->as('DELETE', "/v2/recommendations/$id/snooze", $this->w->farOfficer), 403, 'forbidden');
        $this->assertSame($before, $this->snoozeCols($id));
    }

    // ---- visibility (Monarchy Only) -------------------------------------------------------------------------------

    public function testMonarchyOnlyHidesAtTheCallersLevelAndNeverLowers(): void
    {
        $path = "/v2/recommendations/{$this->rec}/visibility";
        $this->assertSame(204, $this->as('PUT', $path, $this->w->parkOfficer, ['monarchy_only' => true])->status);
        $this->assertSame(1, (int) $this->w->rec($this->rec)['monarchy_only']);
        $this->assertSame(204, $this->as('PUT', $path, $this->w->kingdomOfficer, ['monarchy_only' => true])->status);
        $this->assertSame(2, (int) $this->w->rec($this->rec)['monarchy_only']);
        // a kingdom-level hide is invisible to the park officer: 404, not a refusal that confirms it
        $this->assertProblem($this->as('PUT', $path, $this->w->parkOfficer, ['monarchy_only' => false]), 404, 'not_found');
        $this->assertProblem($this->as('PUT', $path, $this->w->recipient, ['monarchy_only' => false]), 404, 'not_found');
        $this->assertSame(2, (int) $this->w->rec($this->rec)['monarchy_only']);
        $this->assertSame(204, $this->as('PUT', $path, $this->w->kingdomOfficer, ['monarchy_only' => false])->status);
        $this->assertSame(0, (int) $this->w->rec($this->rec)['monarchy_only']);
        $this->assertSame(204, $this->as('PUT', $path, $this->w->kingdomOfficer, ['monarchy_only' => false])->status, 'already visible');
    }

    public function testMonarchyOnlyRefusedToNonOfficers(): void
    {
        $path = "/v2/recommendations/{$this->rec}/visibility";
        foreach (['author' => $this->w->author, 'recipient' => $this->w->recipient, 'plain' => $this->w->plain, 'far officer' => $this->w->farOfficer, 'other park officer' => $this->w->park2Officer] as $who => $actor) {
            $this->assertProblem($this->as('PUT', $path, $actor, ['monarchy_only' => true]), 403, 'forbidden');
            $this->assertSame(0, (int) $this->w->rec($this->rec)['monarchy_only'], $who);
        }
    }

    public function testAPassedDownKingdomHideIsSeenButNotLiftedByTheParkOfficer(): void
    {
        $rec = $this->w->recommendation($this->w->recipient, $this->w->ladder, 3, $this->w->author, ['monarchy_only' => 2, 'passed_to_local' => 1]);
        $this->assertProblem($this->as('PUT', "/v2/recommendations/$rec/visibility", $this->w->parkOfficer, ['monarchy_only' => false]), 403, 'forbidden');
        $this->assertSame(2, (int) $this->w->rec($rec)['monarchy_only']);
    }

    // ---- pass to local --------------------------------------------------------------------------------------------

    public function testPassToLocalByAKingdomOfficer(): void
    {
        $path = "/v2/recommendations/{$this->rec}/pass-to-local";
        $r = $this->as('POST', $path, $this->w->kingdomOfficer, ['passed' => true]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'Recommendation');
        $this->assertTrue($this->json($r)['data']['passed_to_local']);
        $row = $this->w->rec($this->rec);
        $this->assertSame([1, $this->w->kingdomOfficer], [(int) $row['passed_to_local'], (int) $row['passed_to_local_by']]);

        $r = $this->as('POST', $path, $this->w->kingdomOfficer, ['passed' => false]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertFalse($this->json($r)['data']['passed_to_local']);
        $this->assertSame(0, (int) $this->w->rec($this->rec)['passed_to_local']);
    }

    public function testPassToLocalNeedsKingdomAuthority(): void
    {
        $path = "/v2/recommendations/{$this->rec}/pass-to-local";
        foreach (['park officer' => $this->w->parkOfficer, 'author' => $this->w->author, 'far officer' => $this->w->farOfficer, 'principality officer' => $this->w->princeOfficer] as $who => $actor) {
            $this->assertProblem($this->as('POST', $path, $actor, ['passed' => true]), 403, 'forbidden');
            $this->assertSame(0, (int) $this->w->rec($this->rec)['passed_to_local'], $who);
        }
        // a private kingdom's recommendation is not even there for another kingdom's officer
        $priv = $this->w->recommendation($this->w->privRecipient, $this->w->privAward, 2, $this->w->privAuthor);
        $this->assertProblem($this->as('POST', "/v2/recommendations/$priv/pass-to-local", $this->w->farOfficer, ['passed' => true]), 404, 'not_found');
        $this->assertSame(0, (int) $this->w->rec($priv)['passed_to_local']);
    }

    public function testAnActingKeyPassesAsItsOwner(): void
    {
        $acting = ['key_type' => 'secret', 'acts_as_owner' => 1, 'owner_mundane_id' => $this->w->kingdomOfficer, 'scopes' => ['recommendations:write'],
            'owner_confirmed_at' => gmdate('Y-m-d H:i:s')];
        $r = $this->call('POST', "/v2/recommendations/{$this->rec}/pass-to-local", ['key' => $acting, 'body' => ['passed' => true]]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame($this->w->kingdomOfficer, (int) $this->w->rec($this->rec)['passed_to_local_by']);
        $this->assertSame((string) $this->w->kingdomOfficer, (string) $this->auditRows($this->lastRequest->requestId)[0]['actor_mundane_id']);
    }
}

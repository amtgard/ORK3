<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/W15WriteFixture.php';

/**
 * W-15.4: POST /recommendations/batches and POST /recommendations/cluster-resolutions through the real kernel and the
 * compiled routes (run `php tools/api-spec/build.php` first). Every count is scoped to fixture ids.
 */
final class RecommendationsBatchWriteTest extends ApiTestCase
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

    private function batch(int $actor, array $body, array $key = self::KEY): \Ork\Api\Kernel\Response
    {
        return $this->call('POST', '/v2/recommendations/batches', ['key' => $key, 'actor' => $actor, 'body' => $body]);
    }

    private function resolve(int $actor, array $body): \Ork\Api\Kernel\Response
    {
        return $this->call('POST', '/v2/recommendations/cluster-resolutions', ['key' => self::KEY, 'actor' => $actor, 'body' => $body]);
    }

    /** @return array<int,?string> recommendation id => null when applied, else the error code */
    private function outcomes(\Ork\Api\Kernel\Response $r): array
    {
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'RecommendationBatchResult');
        $out = [];
        foreach ($this->json($r)['data']['results'] as $item) {
            $this->assertSame($item['ok'], $item['code'] === null);
            $out[$item['recommendation_id']] = $item['code'];
        }
        return $out;
    }

    private function dismissedBy(int $rec): ?int
    {
        $v = $this->w->rec($rec)['deleted_by'];
        return $v === null ? null : (int) $v;
    }

    public function testBoundaryCases(): void
    {
        $rec = $this->w->recommendation($this->w->recipient, $this->w->ladder, 2, $this->w->author);
        $this->assertBoundary('createRecommendationBatch', [], ['kingdom_id' => $this->w->kingdom, 'action' => 'dismiss', 'recommendation_ids' => [$rec]]);
        $this->assertBoundary('createRecommendationClusterResolution', [], ['player_id' => $this->w->recipient, 'kingdom_award_id' => $this->w->ladder, 'rank' => 2]);
        $this->assertNull($this->dismissedBy($rec), 'no boundary case wrote');
    }

    // ---- batches --------------------------------------------------------------------------------------------------

    public function testAKingdomBatchDismissesOnlyItsOwnVisibleRecommendations(): void
    {
        $a = $this->w->recommendation($this->w->recipient, $this->w->ladder, 2, $this->w->author);
        $b = $this->w->recommendation($this->w->recipient2, $this->w->ladder, 2, $this->w->author);
        $hidden = $this->w->recommendation($this->w->recipient, $this->w->ladder, 3, $this->w->author, ['monarchy_only' => 2]);
        $far = $this->w->recommendation($this->w->farPlayer, $this->w->farAward, 2, $this->w->author);
        $priv = $this->w->recommendation($this->w->privRecipient, $this->w->privAward, 2, $this->w->privAuthor);
        $prince = $this->w->recommendation($this->w->princeRecipient, $this->w->princeAward, 2, $this->w->author);
        $ids = [$a, $b, $hidden, $far, $priv, $prince, 2147000000];
        $r = $this->batch($this->w->kingdomOfficer, ['kingdom_id' => $this->w->kingdom, 'action' => 'dismiss', 'recommendation_ids' => $ids]);
        $this->assertSame([$a => null, $b => null, $hidden => null, $far => 'not_found', $priv => 'not_found', $prince => 'not_found', 2147000000 => 'not_found'], $this->outcomes($r));
        $d = $this->json($r)['data'];
        $this->assertSame(['dismiss', 3, 4], [$d['action'], $d['ok'], $d['failed']]);
        $this->assertSame($ids, array_column($d['results'], 'recommendation_id'), 'in the order sent');
        foreach ([$a, $b, $hidden] as $rec) {
            $this->assertSame($this->w->kingdomOfficer, $this->dismissedBy($rec));
        }
        foreach ([$far, $priv, $prince] as $rec) {
            $this->assertNull($this->dismissedBy($rec), 'outside the kingdom (its principality is not folded in): untouched');
        }
        $this->assertSame(0, $this->w->grantedNotices($this->w->author));
    }

    public function testAParkBatchSnoozesWithThePark(): void
    {
        $a = $this->w->recommendation($this->w->recipient, $this->w->ladder, 2, $this->w->author);
        $b = $this->w->recommendation($this->w->recipient2, $this->w->ladder, 2, $this->w->author);
        $hidden = $this->w->recommendation($this->w->recipient, $this->w->ladder, 3, $this->w->author, ['monarchy_only' => 2]);
        $r = $this->batch($this->w->parkOfficer, ['park_id' => $this->w->park, 'action' => 'snooze', 'recommendation_ids' => [$a, $b, $hidden]]);
        $this->assertSame([$a => null, $b => 'not_found', $hidden => 'not_found'], $this->outcomes($r), 'another park, and a kingdom-level hide, are not there for a park officer');
        $row = $this->w->rec($a);
        $this->assertSame([$this->w->parkOfficer, $this->w->kingdom, $this->w->park], [(int) $row['snoozed_by_id'], (int) $row['snoozed_kingdom_id'], (int) $row['snoozed_park_id']]);
        $this->assertNull($this->w->rec($b)['snoozed_by_id']);
        $this->assertNull($this->w->rec($hidden)['snoozed_by_id']);

        $r = $this->batch($this->w->kingdomOfficer, ['kingdom_id' => $this->w->kingdom, 'action' => 'snooze', 'recommendation_ids' => [$b]]);
        $this->assertSame([$b => null], $this->outcomes($r));
        $this->assertSame([$this->w->kingdom, 0], [(int) $this->w->rec($b)['snoozed_kingdom_id'], (int) $this->w->rec($b)['snoozed_park_id']], 'a kingdom batch waits for the Crown');

        $this->assertSame([$a => null], $this->outcomes($this->batch($this->w->parkOfficer, ['park_id' => $this->w->park, 'action' => 'unsnooze', 'recommendation_ids' => [$a]])));
        $this->assertNull($this->w->rec($a)['snoozed_by_id']);
    }

    public function testEachIdKeepsItsOperationsOwnAuthorityRule(): void
    {
        $a = $this->w->recommendation($this->w->recipient, $this->w->ladder, 2, $this->w->author);
        // court authority over the park, but pass to local needs the kingdom
        $r = $this->batch($this->w->parkOfficer, ['park_id' => $this->w->park, 'action' => 'pass_to_local', 'recommendation_ids' => [$a]]);
        $this->assertSame([$a => 'forbidden'], $this->outcomes($r));
        $this->assertSame(0, (int) $this->w->rec($a)['passed_to_local']);
        $r = $this->batch($this->w->kingdomOfficer, ['kingdom_id' => $this->w->kingdom, 'action' => 'pass_to_local', 'recommendation_ids' => [$a]]);
        $this->assertSame([$a => null], $this->outcomes($r));
        $this->assertSame(1, (int) $this->w->rec($a)['passed_to_local']);
        $this->assertSame([$a => null], $this->outcomes($this->batch($this->w->kingdomOfficer, ['kingdom_id' => $this->w->kingdom, 'action' => 'unpass_to_local', 'recommendation_ids' => [$a]])));
        $this->assertSame(0, (int) $this->w->rec($a)['passed_to_local']);

        $this->assertSame([$a => null], $this->outcomes($this->batch($this->w->parkOfficer, ['park_id' => $this->w->park, 'action' => 'hide', 'recommendation_ids' => [$a]])));
        $this->assertSame(1, (int) $this->w->rec($a)['monarchy_only']);
        $this->assertSame([$a => null], $this->outcomes($this->batch($this->w->parkOfficer, ['park_id' => $this->w->park, 'action' => 'unhide', 'recommendation_ids' => [$a]])));
        $this->assertSame(0, (int) $this->w->rec($a)['monarchy_only']);
    }

    public function testRestoreBatch(): void
    {
        $live = $this->w->recommendation($this->w->recipient, $this->w->ladder, 2, $this->w->author);
        $gone = $this->w->recommendation($this->w->recipient, $this->w->ladder, 3, $this->w->author, ['deleted_at' => '2026-03-01 10:00:00', 'deleted_by' => $this->w->author]);
        $this->assertSame([$gone => 'not_found'], $this->outcomes($this->batch($this->w->kingdomOfficer, ['kingdom_id' => $this->w->kingdom, 'action' => 'dismiss', 'recommendation_ids' => [$gone]])));
        $r = $this->batch($this->w->kingdomOfficer, ['kingdom_id' => $this->w->kingdom, 'action' => 'restore', 'recommendation_ids' => [$gone, $live]]);
        $this->assertSame([$gone => null, $live => null], $this->outcomes($r));
        $this->assertNull($this->dismissedBy($gone));
    }

    public function testAPrivateKingdomsRecommendationsNeedItsKingdomAuthority(): void
    {
        $privParkOfficer = $this->w->player(['kingdom_id' => $this->w->privKingdom, 'park_id' => $this->w->privPark]);
        $this->w->grant($privParkOfficer, ['park_id' => $this->w->privPark], 'create');
        $p1 = $this->w->recommendation($this->w->privRecipient, $this->w->privAward, 2, $this->w->privAuthor);
        $p2 = $this->w->recommendation($this->w->privRecipient, $this->w->privAward, 3, $this->w->privAuthor);
        $r = $this->batch($privParkOfficer, ['park_id' => $this->w->privPark, 'action' => 'dismiss', 'recommendation_ids' => [$p1, $p2]]);
        $this->assertSame([$p1 => 'not_found', $p2 => 'not_found'], $this->outcomes($r), 'as the single routes: private recommendations are for the kingdom\'s create officers');
        $this->assertNull($this->dismissedBy($p1));
        $r = $this->batch($this->w->privOfficer, ['kingdom_id' => $this->w->privKingdom, 'action' => 'dismiss', 'recommendation_ids' => [$p1, $p2]]);
        $this->assertSame([$p1 => null, $p2 => null], $this->outcomes($r));
    }

    public function testBatchRefusalsWriteNothing(): void
    {
        $a = $this->w->recommendation($this->w->recipient, $this->w->ladder, 2, $this->w->author);
        $body = ['kingdom_id' => $this->w->kingdom, 'action' => 'dismiss', 'recommendation_ids' => [$a]];
        foreach (['far officer' => $this->w->farOfficer, 'plain' => $this->w->plain, 'author' => $this->w->author, 'park edit officer' => $this->w->parkEditOfficer] as $who => $actor) {
            $this->assertProblem($this->batch($actor, $body), 403, 'forbidden');
            $this->assertNull($this->dismissedBy($a), $who);
        }
        $this->assertProblem($this->batch($this->w->kingdomOfficer, ['park_id' => $this->w->farPark] + $body), 404, 'not_found');
        $this->assertProblem($this->batch($this->w->kingdomOfficer, ['action' => 'dismiss', 'recommendation_ids' => [$a]]), 404, 'not_found');
        $this->assertProblem($this->batch($this->w->kingdomOfficer, ['recommendation_ids' => range(1, 1001)] + $body), 422, 'validation_failed');
        $this->assertProblem($this->batch($this->w->kingdomOfficer, ['recommendation_ids' => [$a, $a]] + $body), 422, 'validation_failed');
        $this->assertProblem($this->batch($this->w->kingdomOfficer, ['action' => 'grant'] + $body), 422, 'validation_failed');
        $this->assertNull($this->dismissedBy($a));
    }

    public function testAnActingKeyBatchesAsItsOwner(): void
    {
        $a = $this->w->recommendation($this->w->recipient, $this->w->ladder, 2, $this->w->author);
        $acting = ['key_type' => 'secret', 'acts_as_owner' => 1, 'owner_mundane_id' => $this->w->kingdomOfficer, 'scopes' => ['recommendations:write'],
            'owner_confirmed_at' => gmdate('Y-m-d H:i:s')];
        $r = $this->call('POST', '/v2/recommendations/batches', ['key' => $acting, 'body' => ['kingdom_id' => $this->w->kingdom, 'action' => 'dismiss', 'recommendation_ids' => [$a]]]);
        $this->assertSame([$a => null], $this->outcomes($r));
        $this->assertSame($this->w->kingdomOfficer, $this->dismissedBy($a));
        $this->assertSame((string) $this->w->kingdomOfficer, (string) $this->auditRows($this->lastRequest->requestId)[0]['actor_mundane_id']);
    }

    // ---- cluster resolutions --------------------------------------------------------------------------------------

    public function testClusterResolutionClosesTheHonorsVisibleRecommendationsAsGranted(): void
    {
        $this->w->award($this->w->recipient, $this->w->ladder, 3);
        $mine = $this->w->recommendation($this->w->recipient, $this->w->ladder, 3, $this->w->author);
        $theirs = $this->w->recommendation($this->w->recipient, $this->w->ladder, 3, $this->w->author2);
        $this->w->second($theirs, $this->w->plain);
        $hidden = $this->w->recommendation($this->w->recipient, $this->w->ladder, 3, $this->w->author, ['monarchy_only' => 2]);
        $otherRank = $this->w->recommendation($this->w->recipient, $this->w->ladder, 4, $this->w->author);

        $r = $this->resolve($this->w->parkOfficer, ['player_id' => $this->w->recipient, 'kingdom_award_id' => $this->w->ladder, 'rank' => 3]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'RecommendationClusterResolution');
        $this->assertSame(['player_id' => $this->w->recipient, 'kingdom_award_id' => $this->w->ladder, 'rank' => 3, 'resolved' => 2, 'remaining' => 0], $this->json($r)['data'], 'remaining counts only what the caller can see (fix round 1, I-3)');
        $this->assertSame($this->w->parkOfficer, $this->dismissedBy($mine));
        $this->assertSame($this->w->parkOfficer, $this->dismissedBy($theirs));
        $this->assertNull($this->dismissedBy($hidden), 'a kingdom-level hide is the kingdom\'s to close');
        $this->assertNull($this->dismissedBy($otherRank));
        $this->assertGreaterThan(0, $this->w->grantedNotices($this->w->author2), 'advocates hear it was granted');
        $this->assertGreaterThan(0, $this->w->grantedNotices($this->w->plain));

        $r = $this->resolve($this->w->kingdomOfficer, ['player_id' => $this->w->recipient, 'kingdom_award_id' => $this->w->ladder, 'rank' => 3]);
        $this->assertSame([1, 0], [$this->json($r)['data']['resolved'], $this->json($r)['data']['remaining']]);
        $r = $this->resolve($this->w->kingdomOfficer, ['player_id' => $this->w->recipient, 'kingdom_award_id' => $this->w->ladder, 'rank' => 3]);
        $this->assertSame([0, 0], [$this->json($r)['data']['resolved'], $this->json($r)['data']['remaining']], 'running it again closes nothing more');
    }

    public function testClusterResolutionRefusals(): void
    {
        $this->w->award($this->w->recipient, $this->w->ladder, 3);
        $rec = $this->w->recommendation($this->w->recipient, $this->w->ladder, 3, $this->w->author);
        $unheld = $this->w->recommendation($this->w->recipient, $this->w->ladder, 5, $this->w->author);
        $body = ['player_id' => $this->w->recipient, 'kingdom_award_id' => $this->w->ladder, 'rank' => 3];
        foreach (['far officer' => $this->w->farOfficer, 'plain' => $this->w->plain, 'author' => $this->w->author, 'recipient' => $this->w->recipient, 'park edit officer' => $this->w->parkEditOfficer, 'other park officer' => $this->w->park2Officer] as $who => $actor) {
            $this->assertProblem($this->resolve($actor, $body), 404, 'not_found');
            $this->assertNull($this->dismissedBy($rec), $who);
        }
        $this->assertProblem($this->resolve($this->w->parkOfficer, ['player_id' => 2147000000] + $body), 404, 'not_found');

        $r = $this->resolve($this->w->parkOfficer, ['rank' => 5] + $body);
        $this->assertProblem($r, 409, 'conflict');
        $this->assertNull($this->dismissedBy($unheld), 'no "granted" notice for an honor nobody granted');
        $this->assertSame(0, $this->w->grantedNotices($this->w->author));

        $r = $this->resolve($this->w->parkOfficer, ['kingdom_award_id' => $this->w->farAward] + $body);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertSame(['body.kingdom_award_id'], array_column($this->json($r)['errors'], 'field'));

        $this->w->fx->insert('awards', ['mundane_id' => $this->w->recipient2, 'kingdomaward_id' => $this->w->ladder, 'award_id' => $this->w->roseAwardId, 'rank' => 2, 'date' => '2026-02-01', 'given_by_id' => 0, 'by_whom_id' => 0, 'note' => '', 'at_park_id' => 0, 'at_kingdom_id' => 0, 'at_event_id' => 0, 'custom_name' => '', 'entered_at' => '2026-02-01 10:00:00', 'revoked' => 1, 'revocation' => 'x', 'revoked_by_id' => 0]);
        $rec2 = $this->w->recommendation($this->w->recipient2, $this->w->ladder, 2, $this->w->author);
        $this->assertProblem($this->resolve($this->w->kingdomOfficer, ['player_id' => $this->w->recipient2, 'kingdom_award_id' => $this->w->ladder, 'rank' => 2]), 409, 'conflict');
        $this->assertNull($this->dismissedBy($rec2), 'a revoked grant fulfils nothing');
        $this->assertNull($this->dismissedBy($rec));
    }

    public function testClusterResolutionWaitsForTheHonorsGrantLock(): void
    {
        $this->w->award($this->w->recipient, $this->w->ladder, 3);
        $rec = $this->w->recommendation($this->w->recipient, $this->w->ladder, 3, $this->w->author);
        $other = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8', DB_HOSTNAME, DB_PORT, DB_DATABASE), DB_USERNAME, DB_PASSWORD, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $name = \ApiDataAwards::grant_lock_name($this->w->recipient, $this->w->ladder, 3);
        $this->assertSame(1, (int) $other->query("SELECT GET_LOCK('$name', 0)")->fetchColumn());
        try {
            $r = $this->resolve($this->w->parkOfficer, ['player_id' => $this->w->recipient, 'kingdom_award_id' => $this->w->ladder, 'rank' => 3]);
            $this->assertProblem($r, 503, 'busy');
            $this->assertSame((string) \ApiDataRecommendations::BUSY_RETRY_AFTER, $this->header($r, 'Retry-After'));
            $this->assertNull($this->dismissedBy($rec));
        } finally {
            $other->query("SELECT RELEASE_LOCK('$name')")->fetchColumn();
        }
        $this->assertSame(200, $this->resolve($this->w->parkOfficer, ['player_id' => $this->w->recipient, 'kingdom_award_id' => $this->w->ladder, 'rank' => 3])->status);
        $this->assertSame(1, (int) $other->query("SELECT GET_LOCK('$name', 0)")->fetchColumn(), 'the API released the lock');
        $other->query("SELECT RELEASE_LOCK('$name')")->fetchColumn();
        unset($other);
    }

    // ---- fix round 1 ----------------------------------------------------------------------------------------------

    /** I-2: an old instance of a repeatable award fulfils nothing recommended after it; a new grant (W-03, no recommendation) does. */
    public function testClusterResolutionNeedsAGrantNoOlderThanTheRecommendation(): void
    {
        $this->w->award($this->w->recipient, $this->w->custom, 0, ['award_id' => $this->w->customAwardId, 'date' => '2020-05-01', 'entered_at' => '2020-05-01 10:00:00']);
        $rec = $this->w->recommendation($this->w->recipient, $this->w->custom, 0, $this->w->author2, ['date_recommended' => '2026-01-05']);
        $body = ['player_id' => $this->w->recipient, 'kingdom_award_id' => $this->w->custom, 'rank' => 0];
        $this->assertProblem($this->resolve($this->w->parkOfficer, $body), 409, 'conflict');
        $this->assertNull($this->dismissedBy($rec));
        $this->assertSame(0, $this->w->grantedNotices($this->w->author2), 'no "granted" notice without a new grant');

        // the W-03 flow: a second instance granted without naming the recommendation, then closed here
        $grant = $this->call('POST', "/v2/players/{$this->w->recipient}/awards", [
            'key' => ['key_type' => 'secret', 'scopes' => ['awards:write']], 'actor' => $this->w->parkOfficer,
            'headers' => ['Idempotency-Key' => $this->w->idempotencyKey()],
            'body' => ['kingdom_award_id' => $this->w->custom, 'rank' => 0, 'date' => $this->dbDate(), 'given_by_id' => $this->w->parkOfficer, 'park_id' => $this->w->park],
        ]);
        $this->assertSame(201, $grant->status, (string) $grant->body);
        $this->assertNull($this->dismissedBy($rec), 'a grant without recommendation_id leaves the recommendation open');
        $r = $this->resolve($this->w->parkOfficer, $body);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame([1, 0], [$this->json($r)['data']['resolved'], $this->json($r)['data']['remaining']]);
        $this->assertSame($this->w->parkOfficer, $this->dismissedBy($rec));
        $this->assertGreaterThan(0, $this->w->grantedNotices($this->w->author2));
    }

    /** I-2: only recommendations made on or before the grant are fulfilled by it. */
    public function testClusterResolutionLeavesRecommendationsNewerThanTheGrant(): void
    {
        $this->w->award($this->w->recipient, $this->w->ladder, 3, ['date' => '2026-02-01']);
        $before = $this->w->recommendation($this->w->recipient, $this->w->ladder, 3, $this->w->author, ['date_recommended' => '2026-01-05']);
        $sameDay = $this->w->recommendation($this->w->recipient, $this->w->ladder, 3, $this->w->author2, ['date_recommended' => '2026-02-01']);
        $after = $this->w->recommendation($this->w->recipient, $this->w->ladder, 3, $this->w->plain, ['date_recommended' => '2026-03-01']);
        $r = $this->resolve($this->w->kingdomOfficer, ['player_id' => $this->w->recipient, 'kingdom_award_id' => $this->w->ladder, 'rank' => 3]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame([2, 1], [$this->json($r)['data']['resolved'], $this->json($r)['data']['remaining']]);
        $this->assertSame($this->w->kingdomOfficer, $this->dismissedBy($before));
        $this->assertSame($this->w->kingdomOfficer, $this->dismissedBy($sameDay));
        $this->assertNull($this->dismissedBy($after));
        $this->assertSame(0, $this->w->grantedNotices($this->w->plain));

        // only newer recommendations left: the grant fulfils none of them
        $only = $this->w->recommendation($this->w->recipient2, $this->w->ladder, 2, $this->w->author, ['date_recommended' => '2026-03-01']);
        $this->w->award($this->w->recipient2, $this->w->ladder, 2, ['date' => '2026-02-01']);
        $this->assertProblem($this->resolve($this->w->kingdomOfficer, ['player_id' => $this->w->recipient2, 'kingdom_award_id' => $this->w->ladder, 'rank' => 2]), 409, 'conflict');
        $this->assertNull($this->dismissedBy($only));
    }

    /** I-3: a private kingdom's recommendations are closed only by callers who may see them (404 for the whole call). */
    public function testClusterResolutionHonoursThePrivateKingdomGate(): void
    {
        $privParkOfficer = $this->w->player(['kingdom_id' => $this->w->privKingdom, 'park_id' => $this->w->privPark]);
        $this->w->grant($privParkOfficer, ['park_id' => $this->w->privPark], 'create');
        $this->w->award($this->w->privRecipient, $this->w->privAward, 2, ['date' => '2026-02-01']);
        $rec = $this->w->recommendation($this->w->privRecipient, $this->w->privAward, 2, $this->w->privAuthor, ['date_recommended' => '2026-01-05']);
        $body = ['player_id' => $this->w->privRecipient, 'kingdom_award_id' => $this->w->privAward, 'rank' => 2];
        $read = ['key_type' => 'secret', 'scopes' => ['recommendations:read']];
        $this->assertProblem($this->call('GET', "/v2/recommendations/$rec", ['key' => $read, 'actor' => $privParkOfficer]), 404, 'not_found');
        $this->assertProblem($this->resolve($privParkOfficer, $body), 404, 'not_found');
        $this->assertNull($this->dismissedBy($rec));
        $this->assertSame(0, $this->w->grantedNotices($this->w->privAuthor));

        $r = $this->resolve($this->w->privOfficer, $body);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame(1, $this->json($r)['data']['resolved']);
    }

    /** M-2: a sibling principality's award is not the player's. */
    public function testClusterResolutionRefusesASiblingPrincipalitysAward(): void
    {
        $this->w->award($this->w->princeRecipient, $this->w->siblingAward, 2, ['date' => '2026-02-01']);
        $r = $this->resolve($this->w->kingdomOfficer, ['player_id' => $this->w->princeRecipient, 'kingdom_award_id' => $this->w->siblingAward, 'rank' => 2]);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertSame(['body.kingdom_award_id'], array_column($this->json($r)['errors'], 'field'));
    }

    /** CL-P3C item 3: a (legacy) grant dated after today counts as given today, so it never fulfils a later-dated recommendation. */
    public function testClusterResolutionCapsAFutureGrantDateAtToday(): void
    {
        $w = $this->w;
        $w->award($w->recipient, $w->ladder, 6, ['date' => $this->dbDate(30)]);
        $today = $w->recommendation($w->recipient, $w->ladder, 6, $w->author, ['date_recommended' => $this->dbDate(0)]);
        $later = $w->recommendation($w->recipient, $w->ladder, 6, $w->author2, ['date_recommended' => $this->dbDate(10)]);
        $r = $this->resolve($w->parkOfficer, ['player_id' => $w->recipient, 'kingdom_award_id' => $w->ladder, 'rank' => 6]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame([1, 1], [$this->json($r)['data']['resolved'], $this->json($r)['data']['remaining']]);
        $this->assertSame($w->parkOfficer, $this->dismissedBy($today));
        $this->assertNull($this->dismissedBy($later), 'the grant counts as given today, not on its future date');
        // Only the later one is left: it is newer than the (capped) grant, so the route refuses.
        $this->assertProblem($this->resolve($w->parkOfficer, ['player_id' => $w->recipient, 'kingdom_award_id' => $w->ladder, 'rank' => 6]), 409, 'conflict');
        $this->assertNull($this->dismissedBy($later));
    }
}

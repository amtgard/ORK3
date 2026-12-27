<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/W17CourtRunFixture.php';

/**
 * W-17.3 (POST /courts/{court_id}/finalize). Run `php tools/api-spec/build.php` first: assertBoundary reads the built spec.
 *
 * World: W17CourtRunFixture. The court under test is the W-16 world's published kingdom court ($w->court, re-dated to COURT_DATE (2026-05-06) in setUp because finalize refuses a court dated after today, with
 * line1 planned and line2 announced); each test stages its own lines. Every count is scoped to the fixture's players and courts.
 */
final class CourtFinalizeWriteTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['courts:write']];
    private const COURT_DATE = '2026-05-06';

    private ApiFactsFixture $fx;
    private W17CourtRunFixture $r;
    private W16CourtsWriteFixture $w;
    /** @var list<string> */
    private array $idem = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx = new ApiFactsFixture($this->pdo);
        $this->r = new W17CourtRunFixture($this->fx, $this->pdo);
        $this->w = $this->r->w;
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'court SET court_date = ? WHERE court_id IN (?, ?)')->execute([self::COURT_DATE, $this->w->court, $this->w->parkCourt]);
    }

    protected function tearDown(): void
    {
        foreach ($this->idem as $k) {
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'api_idempotency WHERE idem_key_hash = ?')->execute([hash('sha256', $k)]);
        }
        if (isset($this->r)) {
            $this->r->cleanup();
            unset($this->r, $this->w, $this->fx);
        }
        parent::tearDown();
    }

    private function key(): string
    {
        return $this->idem[] = 'w17-fin-' . bin2hex(random_bytes(8));
    }

    /** POST finalize with a fresh Idempotency-Key unless $idem is given ('' sends none). */
    private function finalize(int $court, ?int $actor, ?array $body = ['skip_remaining' => false], ?string $idem = null, array $key = self::KEY): \Ork\Api\Kernel\Response
    {
        $idem ??= $this->key();
        $headers = $idem === '' ? [] : ['Idempotency-Key' => $idem];
        return $this->call('POST', "/v2/courts/$court/finalize", ['key' => $key, 'headers' => $headers]
            + ($body !== null ? ['body' => $body] : []) + ($actor !== null ? ['actor' => $actor] : []));
    }

    /** @return array<int,array<string,mixed>> the response's line results by line id */
    private function results(\Ork\Api\Kernel\Response $r): array
    {
        return array_column($this->json($r)['data']['lines'], null, 'line_id');
    }

    /** A direct wrapper whose locks never wait, and whose cluster resolve can be made to fail. */
    private function wrapper(bool $failCluster = false, ?Closure $onLock = null, ?Closure $onClose = null): ApiDataCourts
    {
        return new class ($failCluster, $onLock, $onClose) extends ApiDataCourts {
            private int $calls = 0;

            public function __construct(private bool $failCluster, private ?Closure $onLock, private ?Closure $onClose)
            {
                parent::__construct();
            }

            /** Never waits; `$onLock(n)` runs before the n-th lock acquisition (1 is the court's own lock). */
            protected function lock_wait(): int
            {
                $this->calls++;
                if ($this->onLock !== null) {
                    ($this->onLock)($this->calls);
                }
                return 0;
            }

            protected function close_cluster(int $actor_id, string $token, array $line, string $granted): array
            {
                if ($this->onClose !== null) {
                    ($this->onClose)($line);
                }
                if ($this->failCluster) {
                    throw new RuntimeException('cluster store unavailable');
                }
                return parent::close_cluster($actor_id, $token, $line, $granted);
            }
        };
    }

    // ---- boundary ---------------------------------------------------------------------------------------------------

    public function testBoundaryCases(): void
    {
        $this->assertBoundary('finalizeCourt', ['court_id' => $this->w->court], ['skip_remaining' => false], null, ['Idempotency-Key' => $this->key()]);
    }

    // ---- the happy path ---------------------------------------------------------------------------------------------

    public function testFinalizeCommitsEveryStagedLineResolvesTheClusterAndCompletesTheCourt(): void
    {
        $w = $this->w;
        $recA = $this->r->rec($w->recipient, $this->r->ladderKa, 3, 'Fought well');
        $sibling = $this->r->rec($w->recipient, $this->r->ladderKa, 3, 'Also fought well');
        $a = $this->r->staged($w->court, ['kingdomaward_id' => $this->r->ladderKa, 'rank' => 3, 'recommendations_id' => $recA, 'public_comment' => 'For valour.']);
        $b = $this->r->staged($w->court, ['rank' => 1]);
        $r = $this->finalize($w->court, $w->officer);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'CourtFinalization');
        $d = $this->json($r)['data'];
        $this->assertTrue($d['completed']);
        $this->assertSame('complete', $d['status']);
        $this->assertSame(2, $d['committed']);
        $this->assertSame(0, $d['cancelled']);
        $this->assertSame([], $d['cluster_warnings']);
        $res = $this->results($r);
        $this->assertSame([$a, $b], array_keys($res), 'every staged line, in running order');
        $awards = $this->r->awardsOf($w->recipient);
        $this->assertCount(2, $awards);
        foreach ([$a, $b] as $line) {
            $this->assertSame('ok', $res[$line]['result']);
            $this->assertNull($res[$line]['code']);
            $row = $w->lineRow($line);
            $this->assertSame('given', $row['status']);
            $this->assertSame((string) $res[$line]['player_award_id'], (string) $row['award_id']);
        }
        $byId = array_column($awards, null, 'awards_id');
        $granted = $byId[$res[$a]['player_award_id']];
        $this->assertSame(self::COURT_DATE, $granted['date']);
        $this->assertSame((string) $this->r->monarch, (string) $granted['given_by_id']);
        $this->assertSame((string) $w->officer, (string) $granted['by_whom_id']);
        $this->assertSame('For valour.', $granted['note']);
        $this->assertSame('3', (string) $granted['rank']);
        // The line's own recommendation and its sibling in the cluster are closed.
        $this->assertNotNull($this->r->recRow($recA)['deleted_by']);
        $this->assertNotNull($this->r->recRow($sibling)['deleted_by']);
        // Planned and announced lines are left as they were; the court records who finalized it.
        $this->assertSame('planned', $w->lineRow($w->line1)['status']);
        $this->assertSame('announced', $w->lineRow($w->line2)['status']);
        $court = $w->courtRow($w->court);
        $this->assertSame('complete', $court['status']);
        $this->assertSame((string) $w->officer, (string) $court['finalized_by']);
        $this->assertNotNull($court['finalized_at']);
    }

    public function testSkipRemainingCancelsEveryUnresolvedLineFirst(): void
    {
        $w = $this->w;
        $staged = $this->r->staged($w->court);
        $r = $this->finalize($w->court, $w->officer, ['skip_remaining' => true]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $d = $this->json($r)['data'];
        $this->assertTrue($d['completed']);
        $this->assertSame(2, $d['cancelled']);
        $this->assertSame('cancelled', $w->lineRow($w->line1)['status']);
        $this->assertSame('cancelled', $w->lineRow($w->line2)['status']);
        $this->assertSame('given', $w->lineRow($staged)['status']);
    }

    public function testAnEmptyBodyFinalizesWithoutSkipping(): void
    {
        $w = $this->w;
        $r = $this->finalize($w->court, $w->officer, null);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertTrue($this->json($r)['data']['completed']);
        $this->assertSame([], $this->json($r)['data']['lines']);
        $this->assertSame('planned', $w->lineRow($w->line1)['status']);
    }

    // ---- partial success and re-runs --------------------------------------------------------------------------------

    public function testPartialSuccessIsA200WithPerLineErrorsAndAReRunNeverGrantsTwice(): void
    {
        $w = $this->w;
        $ok = $this->r->staged($w->court);
        $outside = $this->r->staged($w->court, ['mundane_id' => $this->r->farRecipient, 'rank' => 2]);
        $noGiver = $this->r->staged($w->court, ['given_by_mundane_id' => 0, 'rank' => 4]);
        $closed = $this->r->staged($w->court, ['recommendations_id' => $w->deletedRec, 'rank' => 5]);
        $r = $this->finalize($w->court, $w->officer);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'CourtFinalization');
        $d = $this->json($r)['data'];
        $this->assertFalse($d['completed']);
        $this->assertSame('published', $d['status']);
        $this->assertSame(1, $d['committed']);
        $res = $this->results($r);
        $this->assertSame('ok', $res[$ok]['result']);
        foreach ([$outside => 'not_authorized', $noGiver => 'no_giver', $closed => 'recommendation_closed'] as $line => $code) {
            $this->assertSame('error', $res[$line]['result'], "line $line");
            $this->assertSame($code, $res[$line]['code'], "line $line");
            $this->assertNull($res[$line]['player_award_id']);
            $this->assertNotSame('', (string) $res[$line]['detail']);
            $this->assertSame('staged', $w->lineRow($line)['status'], 'a failed line stays staged for a retry');
        }
        $this->assertNotNull($w->lineRow($outside)['last_finalize_error'], 'the domain records why the commit failed');
        $this->assertSame('published', $w->courtRow($w->court)['status']);
        $this->assertSame([], $this->r->awardsOf($this->r->farRecipient));
        // A re-run with a new key (not a replay) retries only what is still staged: the committed line is never granted again.
        $again = $this->finalize($w->court, $w->officer);
        $this->assertSame(200, $again->status);
        $res2 = $this->results($again);
        $this->assertArrayNotHasKey($ok, $res2);
        $this->assertSame([$outside, $noGiver, $closed], array_keys($res2));
        $this->assertCount(1, $this->r->awardsOf($w->recipient));
        // Skipping the failed lines lets the court complete.
        foreach ([$outside, $noGiver, $closed] as $line) {
            $this->pdo->prepare('UPDATE ' . DB_PREFIX . "court_award SET status = 'cancelled' WHERE court_award_id = ?")->execute([$line]);
        }
        $done = $this->json($this->finalize($w->court, $w->officer))['data'];
        $this->assertTrue($done['completed']);
        $this->assertSame('complete', $w->courtRow($w->court)['status']);
        $this->assertCount(1, $this->r->awardsOf($w->recipient));
    }

    public function testAGivenLineWithNoAwardIsReportedForReviewAndNeverGranted(): void
    {
        $w = $this->w;
        $orphan = $this->r->line($w->court, ['status' => 'given', 'given_by_mundane_id' => $this->r->monarch, 'rank' => 6, 'row_version' => 3]);
        $staged = $this->r->staged($w->court);
        foreach ([1, 2] as $run) {
            $r = $this->finalize($w->court, $w->officer);
            $this->assertSame(200, $r->status, (string) $r->body);
            $d = $this->json($r)['data'];
            $res = $this->results($r);
            $this->assertFalse($d['completed'], "run $run");
            $this->assertSame('error', $res[$orphan]['result']);
            $this->assertSame('needs_review', $res[$orphan]['code']);
            $this->assertSame('given', $w->lineRow($orphan)['status']);
            $this->assertNull($w->lineRow($orphan)['award_id']);
        }
        // One grant only: the staged line's. The orphan's rank 6 never reached the record.
        $awards = $this->r->awardsOf($w->recipient);
        $this->assertCount(1, $awards);
        $this->assertSame((string) $w->lineRow($staged)['award_id'], (string) $awards[0]['awards_id']);
        $this->assertSame('published', $w->courtRow($w->court)['status']);
    }

    public function testTheSameHonorTwiceInOneRunIsCommittedOnce(): void
    {
        $w = $this->w;
        $first = $this->r->staged($w->court, ['rank' => 2, 'sort_order' => 60]);
        $second = $this->r->staged($w->court, ['rank' => 2, 'sort_order' => 70]);
        $r = $this->finalize($w->court, $w->officer);
        $res = $this->results($r);
        $this->assertSame('ok', $res[$first]['result']);
        $this->assertSame('duplicate', $res[$second]['result']);
        $this->assertSame('same_court', $res[$second]['code']);
        $this->assertSame($first, $res[$second]['duplicate_of_line_id']);
        $this->assertSame('cancelled', $w->lineRow($second)['status']);
        $this->assertTrue($this->json($r)['data']['completed']);
        $this->assertCount(1, $this->r->awardsOf($w->recipient));
    }

    public function testAnHonorAlreadyOnTheRecordForTheCourtDateIsCancelledNotGrantedAgain(): void
    {
        $w = $this->w;
        $awardId = (int) $this->pdo->query('SELECT award_id FROM ' . DB_PREFIX . 'kingdomaward WHERE kingdomaward_id = ' . $w->ka)->fetchColumn();
        $this->fx->insert('awards', ['mundane_id' => $w->recipient, 'kingdomaward_id' => $w->ka, 'award_id' => $awardId, 'rank' => 1, 'date' => self::COURT_DATE, 'given_by_id' => $this->r->monarch, 'revoked' => 0]);
        $line = $this->r->staged($w->court, ['rank' => 1]);
        $r = $this->finalize($w->court, $w->officer);
        $res = $this->results($r);
        $this->assertSame('duplicate', $res[$line]['result']);
        $this->assertSame('ledger', $res[$line]['code']);
        $this->assertNull($res[$line]['duplicate_of_line_id']);
        $this->assertSame('cancelled', $w->lineRow($line)['status']);
        $this->assertCount(1, $this->r->awardsOf($w->recipient));
        $this->assertTrue($this->json($r)['data']['completed']);
    }

    // ---- racing an API grant of the same honor ----------------------------------------------------------------------

    public function testAFinalizeWhileAnApiGrantHoldsTheHonorWaitsItsTurnAndGrantsOnce(): void
    {
        $w = $this->w;
        $rec = $this->r->rec($w->recipient, $this->r->ladderKa, 3);
        $line = $this->r->staged($w->court, ['kingdomaward_id' => $this->r->ladderKa, 'rank' => 3, 'recommendations_id' => $rec]);
        $other = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8', DB_HOSTNAME, DB_PORT, DB_DATABASE), DB_USERNAME, DB_PASSWORD, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $name = ApiDataAwards::grant_lock_name($w->recipient, $this->r->ladderKa, 3);
        $this->assertSame(1, (int) $other->query("SELECT GET_LOCK('$name', 0)")->fetchColumn(), 'the second connection holds the honor, as a W-03 grant does');
        try {
            $token = $this->sessions->seedSession($w->officer);
            $out = $this->wrapper()->finalize_court($w->court, $w->officer, $token, false);
            $this->assertSame(0, $out['Status']);
            $this->assertFalse($out['Detail']['completed']);
            $this->assertSame(['error', 'busy'], [$out['Detail']['lines'][0]['result'], $out['Detail']['lines'][0]['code']]);
            $this->assertSame('staged', $w->lineRow($line)['status'], 'never claimed while another holds the honor');
            $this->assertSame([], $this->r->awardsOf($w->recipient));
        } finally {
            $other->query("SELECT RELEASE_LOCK('$name')")->fetchColumn();
        }
        $r = $this->finalize($w->court, $w->officer);
        $this->assertSame('ok', $this->results($r)[$line]['result']);
        $this->assertCount(1, $this->r->awardsOf($w->recipient));
        $this->assertSame(1, (int) $other->query("SELECT GET_LOCK('$name', 0)")->fetchColumn(), 'finalize released the honor');
        $other->query("SELECT RELEASE_LOCK('$name')")->fetchColumn();
    }

    public function testAnApiGrantOfTheSameRecommendationFirstLeavesFinalizeNothingToGrant(): void
    {
        $w = $this->w;
        $rec = $this->r->rec($w->recipient, $this->r->ladderKa, 3);
        $line = $this->r->staged($w->court, ['kingdomaward_id' => $this->r->ladderKa, 'rank' => 3, 'recommendations_id' => $rec]);
        $g = $this->grant($rec);
        $this->assertSame(201, $g->status, (string) $g->body);
        $this->assertSame('given', $w->lineRow($line)['status'], 'the grant reconciled the staged line');
        $r = $this->finalize($w->court, $w->officer);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertArrayNotHasKey($line, $this->results($r));
        $this->assertTrue($this->json($r)['data']['completed']);
        $this->assertCount(1, $this->r->awardsOf($w->recipient));
    }

    public function testFinalizeFirstLeavesAnApiGrantOfTheSameRecommendationNothingToGrant(): void
    {
        $w = $this->w;
        $rec = $this->r->rec($w->recipient, $this->r->ladderKa, 3);
        $line = $this->r->staged($w->court, ['kingdomaward_id' => $this->r->ladderKa, 'rank' => 3, 'recommendations_id' => $rec]);
        $this->assertSame('ok', $this->results($this->finalize($w->court, $w->officer))[$line]['result']);
        $this->assertProblem($this->grant($rec), 409, 'conflict');
        $this->assertCount(1, $this->r->awardsOf($w->recipient));
    }

    private function grant(int $rec): \Ork\Api\Kernel\Response
    {
        $w = $this->w;
        return $this->call('POST', "/v2/players/{$w->recipient}/awards", [
            'key' => ['key_type' => 'secret', 'scopes' => ['awards:write', 'players:read']],
            'actor' => $w->officer,
            'headers' => ['Idempotency-Key' => $this->key()],
            'body' => ['kingdom_award_id' => $this->r->ladderKa, 'rank' => 3, 'date' => self::COURT_DATE, 'given_by_id' => $this->r->monarch,
                'kingdom_id' => $w->kingdom, 'recommendation_id' => $rec, 'court_action' => 'leave'],
        ]);
    }

    // ---- cluster warnings -------------------------------------------------------------------------------------------

    public function testAClusterResolveFailureIsAWarningAndNeverUndoesTheGrant(): void
    {
        $w = $this->w;
        $sibling = $this->r->rec($w->recipient, $this->r->ladderKa, 3);
        $line = $this->r->staged($w->court, ['kingdomaward_id' => $this->r->ladderKa, 'rank' => 3]);
        $out = $this->wrapper(true)->finalize_court($w->court, $w->officer, $this->sessions->seedSession($w->officer), false);
        $this->assertSame(0, $out['Status']);
        $this->assertTrue($out['Detail']['completed'], 'cluster cleanup is best-effort');
        $this->assertSame('ok', $out['Detail']['lines'][0]['result']);
        $this->assertSame([['player_id' => $w->recipient, 'kingdom_award_id' => $this->r->ladderKa, 'rank' => 3, 'code' => 'failed']],
            array_map(static fn (array $c): array => array_intersect_key($c, array_flip(['player_id', 'kingdom_award_id', 'rank', 'code'])), $out['Detail']['cluster_warnings']));
        $this->assertNull($this->r->recRow($sibling)['deleted_by'], 'the sibling is still live');
        $this->assertSame('given', $w->lineRow($line)['status']);
        $this->assertCount(1, $this->r->awardsOf($w->recipient));
    }

    public function testAHiddenRecommendationInTheClusterIsLeftAloneAndNotReported(): void
    {
        $w = $this->w;
        $visible = $this->r->rec($w->recipient, $w->ka, 1, 'Public praise');
        $hidden = $this->r->rec($w->recipient, $w->ka, 1, "HIDDEN{$w->tag}", 2);
        $line = $this->r->staged($w->parkCourt, ['rank' => 1]);
        // The park officer cannot see a kingdom-level Monarchy Only recommendation.
        $r = $this->finalize($w->parkCourt, $w->parkOfficer);
        $this->assertSame(200, $r->status, (string) $r->body);
        $d = $this->json($r)['data'];
        $this->assertSame('ok', $this->results($r)[$line]['result']);
        $this->assertSame([], $d['cluster_warnings']);
        $this->assertStringNotContainsString("HIDDEN{$w->tag}", (string) $r->body);
        $this->assertNotNull($this->r->recRow($visible)['deleted_by']);
        $this->assertNull($this->r->recRow($hidden)['deleted_by']);
    }

    // ---- the cluster close rule (W-15's close path; coordinator follow-up) ------------------------------------------

    public function testOnlyRecommendationsMadeOnOrBeforeTheCourtDateAreClosed(): void
    {
        $w = $this->w;
        $before = $this->r->rec($w->recipient, $this->r->ladderKa, 3, 'Before the court', 0, '2026-05-01');
        $onTheDay = $this->r->rec($w->recipient, $this->r->ladderKa, 3, 'On the day', 0, self::COURT_DATE);
        $after = $this->r->rec($w->recipient, $this->r->ladderKa, 3, 'After the court', 0, '2026-06-01');
        $line = $this->r->staged($w->court, ['kingdomaward_id' => $this->r->ladderKa, 'rank' => 3]);
        $r = $this->finalize($w->court, $w->officer);
        $this->assertSame(200, $r->status, (string) $r->body);
        $d = $this->json($r)['data'];
        $this->assertSame('ok', $this->results($r)[$line]['result']);
        $this->assertTrue($d['completed']);
        $this->assertNotNull($this->r->recRow($before)['deleted_by'], 'made before the court: closed as granted');
        $this->assertNotNull($this->r->recRow($onTheDay)['deleted_by'], 'made on the court date: closed');
        $this->assertNull($this->r->recRow($after)['deleted_by'], 'made after the court: still open');
        $this->assertSame([['player_id' => $w->recipient, 'kingdom_award_id' => $this->r->ladderKa, 'rank' => 3, 'code' => 'remaining']],
            array_map(static fn (array $c): array => array_intersect_key($c, array_flip(['player_id', 'kingdom_award_id', 'rank', 'code'])), $d['cluster_warnings']));
        $this->assertCount(1, $this->r->awardsOf($w->recipient));
    }

    public function testAPrivateKingdomsRecommendationsAreClosedOnlyByItsKingdomCreateOfficers(): void
    {
        $w = $this->w;
        $this->r->makeRecsPrivate();
        $sibling = $this->r->rec($w->recipient, $w->ka, 1, 'Private praise');
        // The park officer (park create) grants on the park court, but may not close a private kingdom's recommendations.
        $parkLine = $this->r->staged($w->parkCourt, ['rank' => 1]);
        $r = $this->finalize($w->parkCourt, $w->parkOfficer);
        $this->assertSame('ok', $this->results($r)[$parkLine]['result']);
        $this->assertSame([], $this->json($r)['data']['cluster_warnings'], 'nothing is reported about what the caller may not close');
        $this->assertNull($this->r->recRow($sibling)['deleted_by']);
        // A kingdom create officer may (another rank, so it is a fresh grant of its own cluster).
        $kingdomSibling = $this->r->rec($w->recipient, $w->ka, 2, 'Private praise too');
        $line = $this->r->staged($w->court, ['rank' => 2]);
        $this->assertSame('ok', $this->results($this->finalize($w->court, $w->officer))[$line]['result']);
        $this->assertNotNull($this->r->recRow($kingdomSibling)['deleted_by']);
    }

    public function testTheSharedCloseRereadsEachRecommendationAndSkipsOneClosedMeanwhile(): void
    {
        $w = $this->w;
        $first = $this->r->rec($w->recipient, $this->r->ladderKa, 3, 'First', 0, '2026-01-01');
        $second = $this->r->rec($w->recipient, $this->r->ladderKa, 3, 'Second', 0, '2026-02-01');
        $awardId = (int) $this->pdo->query('SELECT award_id FROM ' . DB_PREFIX . 'kingdomaward WHERE kingdomaward_id = ' . $this->r->ladderKa)->fetchColumn();
        $this->fx->insert('awards', ['mundane_id' => $w->recipient, 'kingdomaward_id' => $this->r->ladderKa, 'award_id' => $awardId, 'rank' => 3, 'date' => self::COURT_DATE, 'given_by_id' => $this->r->monarch, 'revoked' => 0]);
        $pdo = $this->pdo;
        // A Player whose first close also closes the second recommendation behind the listing's back (a concurrent dismissal).
        $player = new class ($pdo, $second, $w->officer) extends Player {
            /** @var list<int> */
            public array $closed = [];

            public function __construct(private PDO $pdo, private int $other, private int $by)
            {
                parent::__construct();
            }

            public function grant_recommendation_by_id($token, $rec_id)
            {
                $this->closed[] = (int) $rec_id;
                if (count($this->closed) === 1) {
                    $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'recommendations SET deleted_at = NOW(), deleted_by = ? WHERE recommendations_id = ?')->execute([$this->by, $this->other]);
                }
                return parent::grant_recommendation_by_id($token, $rec_id);
            }
        };
        $data = new class ($player) extends ApiDataRecommendations {
            public function __construct(private Player $p)
            {
                parent::__construct();
            }

            protected function player(): Player
            {
                return $this->p;
            }
        };
        $out = $data->close_granted_cluster($w->officer, $this->sessions->seedSession($w->officer), $w->recipient, $this->r->ladderKa, 3, self::COURT_DATE);
        $this->assertSame([$first], $player->closed, 'the recommendation closed meanwhile is never closed (or announced) a second time');
        $this->assertSame(1, $out['Resolved']);
        $this->assertSame(0, $out['Remaining']);
        $this->assertNotNull($this->r->recRow($first)['deleted_by']);
    }

    // ---- fix round 1: a line changed while finalize runs (review I-1, M-2, M-4) --------------------------------------

    /** Probe A: a co-manager unstages and restages the line at another rank between finalize's first read and its lock. */
    public function testALineRestagedAtAnotherRankMidFinalizeIsGrantedAtTheNewRankUnderThatRanksLock(): void
    {
        $w = $this->w;
        $rank3 = $this->r->rec($w->recipient, $this->r->ladderKa, 3, 'Rank three');
        $rank5 = $this->r->rec($w->recipient, $this->r->ladderKa, 5, 'Rank five');
        $line = $this->r->staged($w->court, ['kingdomaward_id' => $this->r->ladderKa, 'rank' => 3]);
        $pdo = $this->pdo;
        $heldAtClose = null;
        $data = $this->wrapper(false, function (int $n) use ($pdo, $line): void {
            if ($n === 2) { // the honour lock for rank 3 is about to be taken: the restage lands first
                $pdo->prepare('UPDATE ' . DB_PREFIX . 'court_award SET rank = 5, row_version = row_version + 2 WHERE court_award_id = ?')->execute([$line]);
            }
        }, function (array $l) use ($w, &$heldAtClose): void {
            $other = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8', DB_HOSTNAME, DB_PORT, DB_DATABASE), DB_USERNAME, DB_PASSWORD);
            $heldAtClose = [];
            foreach ([3, 5] as $rank) {
                $name = ApiDataAwards::grant_lock_name($w->recipient, $this->r->ladderKa, $rank);
                $heldAtClose[$rank] = (int) $other->query("SELECT IS_USED_LOCK('$name') IS NOT NULL")->fetchColumn();
            }
        });
        $out = $data->finalize_court($w->court, $w->officer, $this->sessions->seedSession($w->officer), false);
        $this->assertSame(0, $out['Status']);
        $res = $out['Detail']['lines'][0];
        $this->assertSame(['ok', 5], [$res['result'], $res['rank']], 'the response states the rank actually granted');
        $awards = $this->r->awardsOf($w->recipient);
        $this->assertCount(1, $awards);
        $this->assertSame('5', (string) $awards[0]['rank']);
        $this->assertNull($this->r->recRow($rank3)['deleted_by'], 'the rank-3 recommendation is not closed as granted');
        $this->assertNotNull($this->r->recRow($rank5)['deleted_by'], 'the rank-5 one is');
        $this->assertTrue($out['Detail']['completed']);
        $this->assertSame([3 => 0, 5 => 1], $heldAtClose, 'the grant and its cluster close ran under the rank-5 honour lock, the rank-3 one released');
    }

    public function testALineThatKeepsChangingIsReportedBusyAndNotGranted(): void
    {
        $w = $this->w;
        $line = $this->r->staged($w->court, ['kingdomaward_id' => $this->r->ladderKa, 'rank' => 3]);
        $pdo = $this->pdo;
        $data = $this->wrapper(false, function (int $n) use ($pdo, $line): void {
            if ($n >= 2) {
                $pdo->prepare('UPDATE ' . DB_PREFIX . 'court_award SET rank = rank + 1 WHERE court_award_id = ?')->execute([$line]);
            }
        });
        $out = $data->finalize_court($w->court, $w->officer, $this->sessions->seedSession($w->officer), false);
        $this->assertSame(['error', 'busy'], [$out['Detail']['lines'][0]['result'], $out['Detail']['lines'][0]['code']]);
        $this->assertSame('staged', $w->lineRow($line)['status']);
        $this->assertSame([], $this->r->awardsOf($w->recipient));
    }

    public function testALineUnstagedMidFinalizeIsSkippedAndOneGivenElsewhereIsANoop(): void
    {
        $w = $this->w;
        $unstaged = $this->r->staged($w->court, ['rank' => 1]);
        $given = $this->r->staged($w->court, ['rank' => 2]);
        $pdo = $this->pdo;
        $data = $this->wrapper(false, function (int $n) use ($pdo, $unstaged, $given): void {
            if ($n === 2) {
                $pdo->prepare('UPDATE ' . DB_PREFIX . "court_award SET status = 'planned', given_by_mundane_id = 0 WHERE court_award_id = ?")->execute([$unstaged]);
                $pdo->prepare('UPDATE ' . DB_PREFIX . "court_award SET status = 'given', award_id = 999999999 WHERE court_award_id = ?")->execute([$given]);
            }
        });
        $out = $data->finalize_court($w->court, $w->officer, $this->sessions->seedSession($w->officer), false);
        $res = array_column($out['Detail']['lines'], null, 'line_id');
        $this->assertSame(['skipped', 'unstaged'], [$res[$unstaged]['result'], $res[$unstaged]['code']]);
        $this->assertSame(['noop', null], [$res[$given]['result'], $res[$given]['code']]);
        $this->assertTrue($out['Detail']['completed'], 'neither is a failure');
        $this->assertSame([], $this->r->awardsOf($w->recipient));
    }

    /** The residual window: the rank changes inside the domain's own commit, after finalize's locked re-read. */
    public function testARankChangedInsideTheCommitIsNeedsReviewWithTheAwardAndClosesNoCluster(): void
    {
        $w = $this->w;
        $sibling = $this->r->rec($w->recipient, $this->r->ladderKa, 3, 'Rank three');
        $line = $this->r->staged($w->court, ['kingdomaward_id' => $this->r->ladderKa, 'rank' => 3]);
        $data = new class () extends ApiDataCourts {
            protected function lock_wait(): int
            {
                return 0;
            }

            protected function court_domain(): Court
            {
                return new class () extends Court {
                    public function getAwardCommitFields($court_award_id)
                    {
                        $f = parent::getAwardCommitFields($court_award_id);
                        return $f === null ? null : ['Rank' => 7] + $f; // restaged at rank 7 between the claim and the grant
                    }
                };
            }
        };
        $out = $data->finalize_court($w->court, $w->officer, $this->sessions->seedSession($w->officer), false);
        $res = $out['Detail']['lines'][0];
        $this->assertSame(['error', 'needs_review', 7], [$res['result'], $res['code'], $res['rank']]);
        $awards = $this->r->awardsOf($w->recipient);
        $this->assertCount(1, $awards);
        $this->assertSame((string) $awards[0]['awards_id'], (string) $res['player_award_id']);
        $this->assertStringContainsString('website', $res['detail']);
        $this->assertFalse($out['Detail']['completed']);
        $this->assertNull($this->r->recRow($sibling)['deleted_by'], 'no cluster is closed for a rank nobody locked');
    }

    public function testACourtDatedAfterTodayIsNotFinalized(): void
    {
        $w = $this->w;
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'court SET court_date = ? WHERE court_id = ?')->execute([$this->dbDate(2), $w->court]);
        $this->r->staged($w->court);
        $before = $this->r->snapshot();
        $this->assertProblem($this->finalize($w->court, $w->officer), 409, 'conflict');
        $this->assertSame($before, $this->r->snapshot());
        $this->assertSame([], $this->r->awardsOf($w->recipient));
    }

    public function testANeedsReviewLineSaysToResolveItOnTheWebsite(): void
    {
        $w = $this->w;
        $orphan = $this->r->line($w->court, ['status' => 'given', 'rank' => 6, 'row_version' => 3]);
        $res = $this->results($this->finalize($w->court, $w->officer));
        $this->assertStringContainsString('website', $res[$orphan]['detail']);
    }

    /** M-3: a recipient finalizing their own line, backed by a recommendation hidden from them and since closed, learns nothing of it. */
    public function testARecipientsOwnLineWithAHiddenClosedRecommendationFailsNeutrally(): void
    {
        $w = $this->w;
        $hidden = $this->r->rec($w->officer, $w->ka, 1, "HID{$w->tag}", 2);
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'recommendations SET deleted_at = NOW(), deleted_by = ? WHERE recommendations_id = ?')->execute([$w->recorder, $hidden]);
        $line = $this->r->staged($w->court, ['mundane_id' => $w->officer, 'recommendations_id' => $hidden]);
        $r = $this->finalize($w->court, $w->officer);
        $res = $this->results($r)[$line];
        $this->assertSame(['error', 'not_committable'], [$res['result'], $res['code']]);
        $this->assertStringNotContainsStringIgnoringCase('recommendation', (string) $res['detail']);
        $this->assertStringNotContainsString("HID{$w->tag}", (string) $r->body);
        $this->assertSame('staged', $w->lineRow($line)['status']);
    }

    /**
     * Re-review R-1: finalize commits a line backed by a recommendation only when the line fits it (its kingdom award, at its
     * rank or higher). The probe: the recipient, a court manager, stages their own line backed by a rank-5 recommendation hidden
     * from them, at rank 2 (stage lets them, so it reveals nothing).
     */
    public function testFinalizeRefusesALineThatDoesNotFitItsRecommendation(): void
    {
        $w = $this->w;
        $hidden = $this->r->rec($w->officer, $w->ka, 5, "HIDFIT{$w->tag}", 2);
        $line = $this->r->staged($w->court, ['mundane_id' => $w->officer, 'recommendations_id' => $hidden, 'rank' => 2]);
        // The recipient finalizing: neutral, nothing about a recommendation.
        $res = $this->results($this->finalize($w->court, $w->officer))[$line];
        $this->assertSame(['error', 'not_committable'], [$res['result'], $res['code']]);
        $this->assertStringNotContainsStringIgnoringCase('recommendation', (string) $res['detail']);
        // Another manager: the mismatch, named.
        $r = $this->finalize($w->court, $w->recorder);
        $res = $this->results($r)[$line];
        $this->assertSame(['error', 'recommendation_mismatch'], [$res['result'], $res['code']]);
        $this->assertNotSame('', (string) $res['detail']);
        $this->assertStringNotContainsString("HIDFIT{$w->tag}", (string) $r->body);
        $this->assertSame('staged', $w->lineRow($line)['status']);
        $this->assertNull($this->r->recRow($hidden)['deleted_by'], 'the recommendation stays live');
        $this->assertSame([], $this->r->awardsOf($w->officer), 'no award row');
    }

    /** Re-review R-1: a website-style line for another award, or below the recommended rank, is never committed. */
    public function testFinalizeRefusesAWebsiteMadeMismatchedLine(): void
    {
        $w = $this->w;
        $rec = $this->r->rec($w->recipient, $w->ka, 3, "FIT{$w->tag}");
        $otherAward = $this->r->staged($w->court, ['kingdomaward_id' => $this->r->ladderKa, 'rank' => 3, 'recommendations_id' => $rec]);
        $rec2 = $this->r->rec($w->recipient, $w->ka, 3, "FIT2{$w->tag}");
        $lower = $this->r->staged($w->court, ['rank' => 2, 'recommendations_id' => $rec2, 'sort_order' => 60]);
        $r = $this->finalize($w->court, $w->officer);
        $this->assertSame(200, $r->status, (string) $r->body);
        foreach ([$otherAward => $rec, $lower => $rec2] as $line => $id) {
            $res = $this->results($r)[$line];
            $this->assertSame(['error', 'recommendation_mismatch'], [$res['result'], $res['code']]);
            $this->assertNull($res['player_award_id']);
            $this->assertSame('staged', $w->lineRow($line)['status']);
            $this->assertNull($this->r->recRow($id)['deleted_by']);
        }
        $this->assertSame([], $this->r->awardsOf($w->recipient));
    }

    // ---- refusals ---------------------------------------------------------------------------------------------------

    public function testFinalizeRefusesDraftCompleteUnknownAndOutsidersAndChangesNothing(): void
    {
        $w = $this->w;
        $this->r->staged($w->court);
        $this->r->staged($w->draft);
        $before = $this->r->snapshot();
        $this->assertProblem($this->finalize($w->draft, $w->officer), 409, 'conflict');
        $this->assertProblem($this->finalize($w->done, $w->officer), 409, 'conflict');
        foreach ([$w->stranger, $w->farOfficer, $w->parkOfficer] as $outsider) {
            $this->assertProblem($this->finalize($w->court, $outsider), 403, 'forbidden');
        }
        $this->assertProblem($this->finalize($w->far, $w->officer), 403, 'forbidden');
        $this->assertProblem($this->finalize(2147000000, $w->officer), 404, 'not_found');
        $this->assertProblem($this->finalize($w->court, $w->officer, ['skip_remaining' => true, 'force' => true]), 422, 'validation_failed');
        $this->assertProblem($this->finalize($w->court, $w->officer, ['skip_remaining' => 'yes']), 422, 'validation_failed');
        $this->assertProblem($this->finalize($w->court, $w->officer, ['skip_remaining' => false], ''), 400, 'idempotency_key_required');
        $this->assertSame($before, $this->r->snapshot());
        $this->assertSame('published', $w->courtRow($w->court)['status']);
    }

    public function testAReplayWithTheSameKeyReturnsTheSameAnswerAndGrantsOnce(): void
    {
        $w = $this->w;
        $line = $this->r->staged($w->court);
        $idem = $this->key();
        $first = $this->finalize($w->court, $w->officer, ['skip_remaining' => false], $idem);
        $second = $this->finalize($w->court, $w->officer, ['skip_remaining' => false], $idem);
        $this->assertSame(200, $first->status, (string) $first->body);
        $this->assertSame(200, $second->status);
        $this->assertSame('true', $this->header($second, 'Idempotent-Replayed'));
        $this->assertSame($this->json($first)['data'], $this->json($second)['data']);
        $this->assertSame('ok', $this->results($second)[$line]['result']);
        $this->assertCount(1, $this->r->awardsOf($w->recipient));
        $this->assertProblem($this->finalize($w->court, $w->officer, ['skip_remaining' => true], $idem), 422, 'idempotency_key_reuse');
    }

    public function testARunWithoutTheKeyOnAFinalizedCourtIs409AndGrantsNothing(): void
    {
        $w = $this->w;
        $this->r->staged($w->court);
        $this->assertTrue($this->json($this->finalize($w->court, $w->officer))['data']['completed']);
        $before = $this->r->snapshot();
        $this->assertProblem($this->finalize($w->court, $w->officer), 409, 'conflict');
        $this->assertSame($before, $this->r->snapshot());
        $this->assertCount(1, $this->r->awardsOf($w->recipient));
    }

    public function testAnActingKeyFinalizesAsItsOwner(): void
    {
        $w = $this->w;
        $key = ['key_type' => 'secret', 'scopes' => ['courts:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $w->officer];
        $far = ['key_type' => 'secret', 'scopes' => ['courts:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $w->farOfficer];
        $this->r->staged($w->court);
        $before = $this->r->snapshot();
        $this->assertProblem($this->finalize($w->court, null, ['skip_remaining' => false], null, $far), 403, 'forbidden');
        $this->assertSame($before, $this->r->snapshot());
        $r = $this->finalize($w->court, null, ['skip_remaining' => false], null, $key);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertTrue($this->json($r)['data']['completed']);
        $audit = array_values(array_filter($this->auditRows((string) $this->lastRequest->requestId), static fn (array $a): bool => $a['event'] === 'request.write'));
        $this->assertCount(1, $audit);
        $this->assertSame((string) $w->officer, (string) $audit[0]['actor_mundane_id']);
        $this->assertSame('finalizeCourt', $audit[0]['operation']);
        $this->assertSame((string) $w->officer, (string) $this->r->awardsOf($w->recipient)[0]['by_whom_id'], 'the grant is entered by the owner');
        $this->assertSame((string) $w->officer, (string) $w->courtRow($w->court)['finalized_by']);
    }
}

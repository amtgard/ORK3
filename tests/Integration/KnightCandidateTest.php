<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Circle of Knights Manager, pipeline half (KnightCandidate): reconcile, the
 * suggestions, adding and moving candidates, notes, the award hook and the
 * authority rules. Needs the knight-circle migration applied to the test DB;
 * skips otherwise.
 */
final class KnightCandidateTest extends TestCase
{
    private ReportsFixture $fixture;
    private KnightCandidate $kc;
    private KnightCircle $circle;
    private PDO $pdo;
    private int $kingdom = 0;
    private int $park = 0;
    private bool $hadConfigRow = false;
    /** @var int[] */
    private array $mundaneIds = [];

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        unset($_SESSION['is_authorized_mundane_id']);
        $this->fixture = ReportsFixture::create();
        $this->pdo     = $this->fixture->pdo();
        $exists = $this->pdo->query("SHOW TABLES LIKE '" . DB_PREFIX . "knight_candidate'")->fetchColumn();
        if (!$exists) {
            $this->markTestSkipped('db-migrations/2026-11-28-knight-circle.sql is not applied to the test database.');
        }
        $this->kc     = new KnightCandidate();
        $this->circle = new KnightCircle();

        $this->kingdom = $this->fixture->firstKingdomId();
        $this->park    = $this->fixture->parkIdInKingdom($this->kingdom);
        $this->assertGreaterThan(0, $this->park, 'the sandbox needs a park in its first kingdom');
        $this->hadConfigRow = (bool) $this->pdo->query(
            'SELECT 1 FROM ' . DB_PREFIX . 'knight_circle_config WHERE kingdom_id = ' . $this->kingdom
        )->fetchColumn();
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo, $this->fixture)) {
            if ($this->mundaneIds) {
                $in = implode(',', $this->mundaneIds);
                // History and notes cascade from the candidate rows.
                $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'knight_candidate WHERE mundane_id IN (' . $in . ')');
                $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'knight_circle_admin WHERE mundane_id IN (' . $in . ')');
            }
            if (!$this->hadConfigRow && $this->kingdom > 0) {
                $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'knight_circle_config WHERE kingdom_id = ' . $this->kingdom);
            }
            $this->fixture->cleanup();
        }
    }

    // ---- helpers ----------------------------------------------------------

    private function player(string $suffix): int
    {
        $p = $this->fixture->createPlayer($this->park, $suffix);
        $this->mundaneIds[] = $p['mundane_id'];
        return $p['mundane_id'];
    }

    /** A Guildmaster of Knights (a knight made GMoK by an ORK admin). */
    private function gmok(): int
    {
        $mid = $this->player('gmok');
        $this->knight($mid, 20);
        $admin = $this->player('orkadmin');
        $this->fixture->insertGlobalAdmin($admin);
        $r = $this->circle->setGmok($admin, $this->kingdom, $mid);
        $this->assertSame(0, $r['Status'], $r['Error'] ?? '');
        return $mid;
    }

    private function knight(int $mid, int $orderId = 17, int $revoked = 0): int
    {
        $ka = $this->kingdomAward($orderId, 'KC test knight ' . $orderId);
        return $this->fixture->insertAwardOn($mid, $this->park, $this->kingdom, $ka, $orderId, 0, '2020-01-01', $revoked);
    }

    /** Award id => awards_id; a Master (award 1 = Master Rose leads to Flame). */
    private function master(int $mid, int $masterId = 1): int
    {
        $ka = $this->kingdomAward($masterId, 'KC test master ' . $masterId);
        return $this->fixture->insertAwardOn($mid, $this->park, $this->kingdom, $ka, $masterId, 0, '2020-01-01');
    }

    /** @var array<string,int> one kingdomaward row per (award, name) per test; the table is unique on it */
    private array $kingdomAwards = [];

    private function kingdomAward(int $awardId, string $name): int
    {
        $key = $awardId . '|' . $name;
        if (!isset($this->kingdomAwards[$key])) {
            $this->kingdomAwards[$key] = $this->fixture->insertKingdomAward($this->kingdom, $awardId, $name);
        }
        return $this->kingdomAwards[$key];
    }

    private function row(int $cid): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'knight_candidate WHERE candidate_id = ?');
        $st->execute([$cid]);
        return (array) $st->fetch(PDO::FETCH_ASSOC);
    }

    private function historyCount(int $cid): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'knight_candidate_history WHERE candidate_id = ?');
        $st->execute([$cid]);
        return (int) $st->fetchColumn();
    }

    private function add(int $gmok, int $mid, int $order = 17): int
    {
        $r = $this->kc->addCandidate($gmok, $this->kingdom, $mid, $order, 'seed');
        $this->assertSame(0, $r['Status'], $r['Error'] ?? '');
        return $r['CandidateId'];
    }

    // ---- add --------------------------------------------------------------

    public function testOnlyACircleAdminAddsCandidates(): void
    {
        $stranger = $this->player('stranger');
        $target   = $this->player('target');
        $this->assertSame(3, $this->kc->addCandidate($stranger, $this->kingdom, $target, 17)['Status']);

        $gmok = $this->gmok();
        $this->assertSame(1, $this->kc->addCandidate($gmok, $this->kingdom, $target, 999)['Status'], 'unknown order');
        $this->assertSame(1, $this->kc->addCandidate($gmok, $this->kingdom, 0, 17)['Status'], 'player required');

        $cid = $this->add($gmok, $target, 17);
        $this->assertSame('watchlist', $this->row($cid)['stage']);
        $this->assertSame(1, $this->historyCount($cid));
        $this->assertSame(1, $this->kc->addCandidate($gmok, $this->kingdom, $target, 17)['Status'], 'already a candidate');
    }

    public function testCannotAddSomeoneWhoAlreadyHoldsTheOrder(): void
    {
        $gmok  = $this->gmok();
        $held  = $this->player('held');
        $this->knight($held, 17);
        $this->assertSame(1, $this->kc->addCandidate($gmok, $this->kingdom, $held, 17)['Status']);
        $this->assertSame(0, $this->kc->addCandidate($gmok, $this->kingdom, $held, 19)['Status'], 'a different order is fine');
    }

    public function testLegendsAreRefused(): void
    {
        $gmok   = $this->gmok();
        $legend = $this->player('legend');
        $this->pdo->exec('UPDATE ' . DB_PREFIX . 'mundane SET is_legend = 1 WHERE mundane_id = ' . $legend);
        $r = $this->kc->addCandidate($gmok, $this->kingdom, $legend, 17);
        $this->assertSame(3, $r['Status']);
        $this->assertSame(Legend::REFUSED, $r['Error']);
        $this->pdo->exec('UPDATE ' . DB_PREFIX . 'mundane SET is_legend = 0 WHERE mundane_id = ' . $legend);
    }

    // ---- moves ------------------------------------------------------------

    public function testMovesFollowTheGraphAndRecordHistory(): void
    {
        $gmok = $this->gmok();
        $cid  = $this->add($gmok, $this->player('walker'));

        $this->assertSame(1, $this->kc->moveCandidate($gmok, $cid, 'knighted')['Status'], 'Knighted is system-only');
        $this->assertSame(1, $this->kc->moveCandidate($gmok, $cid, 'nonsense')['Status']);

        $this->assertSame(0, $this->kc->moveCandidate($gmok, $cid, 'discussion', 'Talked it over')['Status']);
        $this->assertSame(0, $this->kc->moveCandidate($gmok, $cid, 'voting')['Status']);
        $this->assertSame('voting', $this->row($cid)['stage']);
        $this->assertSame($gmok, (int) $this->row($cid)['stage_changed_by']);
        $this->assertSame(3, $this->historyCount($cid));

        // Catching up records: a card may skip stages, e.g. Masterhood straight to Knight-Elect.
        $skip = $this->add($gmok, $this->player('skipper'));
        $this->assertSame(0, $this->kc->moveCandidate($gmok, $skip, 'masterhood')['Status']);
        $this->assertSame(0, $this->kc->moveCandidate($gmok, $skip, 'elect', 'Catching up')['Status']);
        $this->assertSame('elect', $this->row($skip)['stage']);
    }

    public function testVotesAreRecordedOnlyWhenLeavingVoting(): void
    {
        $gmok = $this->gmok();
        $cid  = $this->add($gmok, $this->player('voted'));
        $this->kc->moveCandidate($gmok, $cid, 'discussion');
        // Votes sent for a move that is not leaving Voting are ignored.
        $this->kc->moveCandidate($gmok, $cid, 'voting', '', ['For' => 9, 'Against' => 9]);
        $st = $this->pdo->prepare('SELECT votes_for FROM ' . DB_PREFIX . 'knight_candidate_history WHERE candidate_id = ? AND to_stage = ?');
        $st->execute([$cid, 'voting']);
        $this->assertNull($st->fetchColumn(), 'the tally is only kept when leaving Voting');

        $this->assertSame(1, $this->kc->moveCandidate($gmok, $cid, 'elect', '', ['For' => -4])['Status'], 'bad tally');
        $this->assertSame(0, $this->kc->moveCandidate($gmok, $cid, 'elect', 'Carried', ['For' => 8, 'Against' => 2, 'Abstain' => 1])['Status']);
        $st = $this->pdo->prepare('SELECT votes_for, votes_against, votes_abstain FROM ' . DB_PREFIX . 'knight_candidate_history WHERE candidate_id = ? AND to_stage = ?');
        $st->execute([$cid, 'elect']);
        $this->assertSame([8, 2, 1], array_map('intval', array_values((array) $st->fetch(PDO::FETCH_ASSOC))));
    }

    public function testMovingNeedsCircleAuthority(): void
    {
        $gmok = $this->gmok();
        $cid  = $this->add($gmok, $this->player('card'));
        $knightViewer = $this->player('viewer');
        $this->knight($knightViewer);
        $this->assertSame(3, $this->kc->moveCandidate($knightViewer, $cid, 'discussion')['Status']);
        $this->assertSame(1, $this->kc->moveCandidate($gmok, 0, 'discussion')['Status']);
    }

    public function testDismissedCanBeReinstatedByAddingAgain(): void
    {
        $gmok = $this->gmok();
        $mid  = $this->player('back');
        $cid  = $this->add($gmok, $mid);
        $this->assertSame(0, $this->kc->moveCandidate($gmok, $cid, 'dismissed', 'Not yet')['Status']);
        $again = $this->kc->addCandidate($gmok, $this->kingdom, $mid, 17);
        $this->assertSame(0, $again['Status'], $again['Error'] ?? '');
        $this->assertSame($cid, $again['CandidateId']);
        $this->assertSame('watchlist', $this->row($cid)['stage']);
    }

    public function testASuggestionCanBeDismissedAndStaysDismissed(): void
    {
        $gmok = $this->gmok();
        $mid  = $this->player('turneddown');
        $this->fixture->insertLadderAward($mid, $this->park, $this->kingdom, $this->kingdomAward(21, 'KC test rose'), 21, 9);
        $this->assertContains($mid, array_column($this->kc->suggestions($this->kingdom, 9)['Suggestions'], 'MundaneId'));

        $r = $this->kc->addCandidate($gmok, $this->kingdom, $mid, 17, '', 'dismissed', 'suggested');
        $this->assertSame(0, $r['Status'], $r['Error'] ?? '');
        $this->assertSame('dismissed', $this->row($r['CandidateId'])['stage']);
        $this->assertNotContains($mid, array_column($this->kc->suggestions($this->kingdom, 9)['Suggestions'], 'MundaneId'));
        $this->assertSame(1, $this->kc->addCandidate($gmok, $this->kingdom, $mid, 17, '', 'dismissed')['Status'], 'already dismissed');
        $this->assertSame(0, $this->kc->addCandidate($gmok, $this->kingdom, $mid, 17)['Status'], 'and can still be reinstated');
    }

    public function testARevokedKnighthoodIsFlaggedAndCanBeMovedOrAddedAgain(): void
    {
        $gmok = $this->gmok();
        $mid  = $this->player('mistake');
        $cid  = $this->add($gmok, $mid, 17);
        $awardsId = $this->knight($mid, 17);
        $this->kc->reconcile($this->kingdom);
        $this->assertSame('knighted', $this->row($cid)['stage']);
        $this->assertSame(1, $this->kc->moveCandidate($gmok, $cid, 'voting')['Status'], 'still a knight: final');

        $revoke = 'UPDATE ' . DB_PREFIX . 'awards SET revoked = %d WHERE awards_id = ' . $awardsId;
        $this->pdo->exec(sprintf($revoke, 1));
        $lane = array_column($this->kc->board($gmok, $this->kingdom)['Stages']['knighted'], null, 'CandidateId');
        $this->assertTrue($lane[$cid]['KnightRevoked'], 'on the board, flagged, even for a 2020 knighting');
        $this->assertSame(1, $this->kc->moveCandidate($gmok, $cid, 'knighted')['Status']);
        $this->assertSame(0, $this->kc->moveCandidate($gmok, $cid, 'elect')['Status']);
        $this->assertNull($this->row($cid)['knighted_awards_id']);

        // The other way back: adding them again.
        $this->pdo->exec(sprintf($revoke, 0));
        $this->kc->reconcile($this->kingdom);
        $this->pdo->exec(sprintf($revoke, 1));
        $again = $this->kc->addCandidate($gmok, $this->kingdom, $mid, 17);
        $this->assertSame(0, $again['Status'], $again['Error'] ?? '');
        $this->assertSame($cid, $again['CandidateId']);
        $this->assertSame('watchlist', $this->row($cid)['stage']);
    }

    public function testBlankVotesStoreNoCount(): void
    {
        $gmok = $this->gmok();
        $cid  = $this->add($gmok, $this->player('uncounted'));
        $this->kc->moveCandidate($gmok, $cid, 'voting');
        $this->assertSame(0, $this->kc->moveCandidate($gmok, $cid, 'elect', '', ['For' => '', 'Against' => '', 'Abstain' => ''])['Status']);
        $history = $this->kc->candidate($gmok, $cid)['History'];
        $this->assertNull(end($history)['Votes']);
    }

    // ---- suspended players and own candidacies ------------------------------

    public function testSuspendedPlayersAreSuppressedEverywhereUntilTheSuspensionEnds(): void
    {
        $gmok = $this->gmok();
        $card = $this->player('card');
        $cid  = $this->add($gmok, $card, 17);
        $master = $this->player('susmaster');
        $this->master($master, 4);
        $rose = $this->player('susrose');
        $this->fixture->insertLadderAward($rose, $this->park, $this->kingdom, $this->kingdomAward(21, 'KC test rose'), 21, 9);
        $new = $this->player('susknight');
        $this->fixture->insertAwardOn($new, $this->park, $this->kingdom, $this->kingdomAward(20, 'KC test knight 20'), 20, 0, date('Y-m-d', strtotime('-5 days')));
        $all = [$card, $master, $rose, $new];
        foreach ($all as $mid) {
            $this->fixture->setPlayerState($mid, 1, 1);
        }

        $onBoard = function () use ($gmok): array {
            $b = $this->kc->board($gmok, $this->kingdom);
            return array_column(array_merge($b['Suggestions'], ...array_values($b['Stages'])), 'MundaneId');
        };
        $this->assertSame([], array_values(array_intersect($all, $onBoard())), 'no lane and no suggestion');
        $this->assertNotContains($new, array_column($this->circle->roster($gmok, $this->kingdom)['Knights'], 'MundaneId'));
        $this->assertSame(1, $this->kc->addCandidate($gmok, $this->kingdom, $rose, 17)['Status']);
        $this->assertSame(1, $this->kc->moveCandidate($gmok, $cid, 'voting')['Status']);
        $this->assertSame(1, $this->kc->addNote($gmok, $cid, 'hello')['Status']);
        $this->assertSame(1, $this->kc->candidate($gmok, $cid)['Status']);
        $this->assertSame('watchlist', $this->row($cid)['stage'], 'the record is untouched');

        // Past its end date the suspension no longer counts, even with the flag still set.
        $this->pdo->exec('UPDATE ' . DB_PREFIX . 'mundane SET suspended_until = CURDATE() - INTERVAL 1 DAY WHERE mundane_id IN (' . implode(',', $all) . ')');
        $this->assertEqualsCanonicalizing($all, array_values(array_unique(array_intersect($onBoard(), $all))));
    }

    public function testNobodyActsOnTheirOwnCandidacyNotEvenTheGmok(): void
    {
        $gmok  = $this->gmok();
        $admin = $this->player('orkadmin2');
        $this->fixture->insertGlobalAdmin($admin);
        $own = $this->add($admin, $gmok, 17);
        $note = $this->kc->addNote($admin, $own, 'Not for their eyes')['NoteId'];

        $this->assertSame(3, $this->kc->addCandidate($gmok, $this->kingdom, $gmok, 19)['Status']);
        $this->assertSame(3, $this->kc->moveCandidate($gmok, $own, 'elect')['Status']);
        $this->assertSame(3, $this->kc->candidate($gmok, $own)['Status']);
        $this->assertSame(3, $this->kc->addNote($gmok, $own, 'me')['Status']);
        $this->assertSame(3, $this->kc->deleteNote($gmok, $note)['Status']);
        $this->assertNotContains($own, array_column($this->kc->board($gmok, $this->kingdom)['Stages']['watchlist'], 'CandidateId'));
        $this->assertSame(0, $this->kc->moveCandidate($admin, $own, 'elect')['Status'], 'another officer handles it');
    }

    // ---- reconcile --------------------------------------------------------

    public function testReconcileKnightsACandidateAndIsIdempotent(): void
    {
        $gmok = $this->gmok();
        $mid  = $this->player('rising');
        $cid  = $this->add($gmok, $mid, 17);
        $this->kc->moveCandidate($gmok, $cid, 'discussion');

        $awardsId = $this->knight($mid, 17);
        $r = $this->kc->reconcile($this->kingdom);
        $this->assertSame(0, $r['Status']);
        $row = $this->row($cid);
        $this->assertSame('knighted', $row['stage']);
        $this->assertSame($awardsId, (int) $row['knighted_awards_id']);
        $this->assertSame(0, (int) $row['stage_changed_by']);

        $count = $this->historyCount($cid);
        $again = $this->kc->reconcile($this->kingdom);
        $this->assertSame(0, $again['Knighted']);
        $this->assertSame($count, $this->historyCount($cid), 'a second reconcile writes nothing');
    }

    public function testReconcilePromotesWatchlistToMasterhoodAndNeverBackwards(): void
    {
        $gmok = $this->gmok();
        $mid  = $this->player('master');
        $cid  = $this->add($gmok, $mid, 17);
        $this->master($mid, 1);
        $this->kc->reconcile($this->kingdom);
        $this->assertSame('masterhood', $this->row($cid)['stage']);

        $other = $this->player('deeper');
        $cid2  = $this->add($gmok, $other, 17);
        $this->kc->moveCandidate($gmok, $cid2, 'discussion');
        $this->master($other, 1);
        $this->kc->reconcile($this->kingdom);
        $this->assertSame('discussion', $this->row($cid2)['stage'], 'never moved backwards to Masterhood');
    }

    public function testReconcileAutoIncludesMastersWithoutTheKnighthood(): void
    {
        $mid = $this->player('automaster');
        $this->master($mid, 4); // Master Owl -> Serpent
        $this->kc->reconcile($this->kingdom);
        $st = $this->pdo->prepare('SELECT candidate_id, stage, source FROM ' . DB_PREFIX . 'knight_candidate WHERE kingdom_id = ? AND mundane_id = ? AND award_id = 19');
        $st->execute([$this->kingdom, $mid]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        $this->assertNotFalse($row);
        $this->assertSame('masterhood', $row['stage']);
        $this->assertSame('master_auto', $row['source']);
        $this->assertSame(1, $this->historyCount((int) $row['candidate_id']));

        $this->kc->reconcile($this->kingdom);
        $this->assertSame(1, $this->historyCount((int) $row['candidate_id']), 'idempotent');
    }

    public function testReconcileSkipsMastersWhoAreAlreadyKnightsAndDismissedRows(): void
    {
        $gmok = $this->gmok();
        $knight = $this->player('knightmaster');
        $this->master($knight, 4);
        $this->knight($knight, 19);
        $dismissed = $this->player('dismissedmaster');
        $cid = $this->add($gmok, $dismissed, 19);
        $this->kc->moveCandidate($gmok, $cid, 'dismissed');
        $this->master($dismissed, 4);
        $this->kc->reconcile($this->kingdom);

        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'knight_candidate WHERE mundane_id = ?');
        $st->execute([$knight]);
        $this->assertSame(0, (int) $st->fetchColumn(), 'a knight is not auto-included');
        $this->assertSame('dismissed', $this->row($cid)['stage'], 'dismissal sticks');
    }

    // ---- suggestions ------------------------------------------------------

    public function testSuggestionsUseRankAndExcludeHoldersAndExistingRows(): void
    {
        $gmok   = $this->gmok();
        $high   = $this->player('high');
        $low    = $this->player('low');
        $holder = $this->player('holder');
        $listed = $this->player('listed');
        foreach ([[$high, 9], [$low, 4], [$holder, 9], [$listed, 9]] as [$mid, $rank]) {
            $ka = $this->kingdomAward(21, 'KC test rose'); // Rose -> Flame
            $this->fixture->insertLadderAward($mid, $this->park, $this->kingdom, $ka, 21, $rank);
        }
        $this->knight($holder, 17);
        $this->add($gmok, $listed, 17);

        $r = $this->kc->suggestions($this->kingdom, 9);
        $this->assertSame(0, $r['Status'], $r['Error'] ?? '');
        $ids = array_column($r['Suggestions'], 'MundaneId');
        $this->assertContains($high, $ids);
        $this->assertNotContains($low, $ids, 'below the minimum rank');
        $this->assertNotContains($holder, $ids, 'already holds the order');
        $this->assertNotContains($listed, $ids, 'already a candidate');
        foreach ($r['Suggestions'] as $s) {
            if ($s['MundaneId'] === $high) {
                $this->assertSame(17, $s['OrderAwardId']);
            }
        }
        $this->assertContains($low, array_column($this->kc->suggestions($this->kingdom, 3)['Suggestions'], 'MundaneId'));
    }

    public function testSuggestionsFlagPlayersWithoutASignInInThePastYear(): void
    {
        $fresh = $this->player('fresh');
        $stale = $this->player('stale');
        $never = $this->player('never');
        foreach ([$fresh, $stale, $never] as $mid) {
            $this->fixture->insertLadderAward($mid, $this->park, $this->kingdom, $this->kingdomAward(21, 'KC test rose'), 21, 9);
        }
        $this->fixture->insertAttendance($fresh, $this->park, $this->kingdom, date('Y-m-d', strtotime('-20 days')));
        $this->fixture->insertAttendance($stale, $this->park, $this->kingdom, date('Y-m-d', strtotime('-400 days')));

        $by = [];
        foreach ($this->kc->suggestions($this->kingdom, 9)['Suggestions'] as $s) {
            $by[$s['MundaneId']] = $s;
        }
        $this->assertTrue($by[$fresh]['Recent']);
        $this->assertFalse($by[$stale]['Recent'], 'last signed in over a year ago');
        $this->assertSame(date('Y-m-d', strtotime('-400 days')), substr($by[$stale]['LastSignIn'], 0, 10));
        $this->assertFalse($by[$never]['Recent'], 'never signed in');
        $this->assertSame('', $by[$never]['LastSignIn']);
    }

    public function testTiedLaddersAlwaysSuggestTheSameOne(): void
    {
        $mid = $this->player('tied');
        foreach ([23, 22, 21] as $ladder) {
            $this->fixture->insertLadderAward($mid, $this->park, $this->kingdom, $this->kingdomAward($ladder, 'KC test ladder ' . $ladder), $ladder, 9);
        }
        $mine = array_values(array_filter($this->kc->suggestions($this->kingdom, 9)['Suggestions'], fn ($s) => $s['MundaneId'] === $mid));
        $this->assertSame([21], array_column($mine, 'LadderAwardId'), 'one suggestion for the order, the first ladder of the tie');
    }

    // ---- board / candidate / notes ----------------------------------------

    public function testKnightedLaneShowsRecentKnightsOnlyIncludingThoseNeverInThePipeline(): void
    {
        $gmok = $this->gmok();
        $viaPipeline = $this->player('piped');
        $cid = $this->add($gmok, $viaPipeline, 17);
        $recentA = $this->kingdomAward(17, 'KC test knight 17');
        $this->fixture->insertAwardOn($viaPipeline, $this->park, $this->kingdom, $recentA, 17, 0, date('Y-m-d', strtotime('-10 days')));

        $walkIn = $this->player('walkin');
        $this->fixture->insertAwardOn($walkIn, $this->park, $this->kingdom, $this->kingdomAward(19, 'KC test knight 19'), 19, 0, date('Y-m-d', strtotime('-2 months')));

        $old = $this->player('oldknight');
        $this->fixture->insertAwardOn($old, $this->park, $this->kingdom, $this->kingdomAward(20, 'KC test knight 20'), 20, 0, date('Y-m-d', strtotime('-8 months')));

        $board = $this->kc->board($gmok, $this->kingdom);
        $lane = $board['Stages']['knighted'];
        $byMid = array_column($lane, null, 'MundaneId');
        $this->assertSame($cid, $byMid[$viaPipeline]['CandidateId'], 'the candidacy card, reconciled to Knighted');
        $this->assertSame(0, $byMid[$walkIn]['CandidateId'], 'knighted without a candidacy: read-only card');
        $this->assertSame(19, $byMid[$walkIn]['OrderAwardId']);
        $this->assertArrayNotHasKey($old, $byMid, 'older than six months');
        $this->assertArrayNotHasKey($gmok, $byMid, "the GMoK's 2020 knighthood is old");
    }

    public function testBoardReconcilesHidesOwnCandidacyFromNonAdminsAndShowsSuggestionsToAdmins(): void
    {
        $gmok   = $this->gmok();
        $viewer = $this->player('viewer');
        $this->knight($viewer, 17);
        $own    = $this->add($gmok, $viewer, 19);
        $other  = $this->add($gmok, $this->player('other'), 19);

        $asKnight = $this->kc->board($viewer, $this->kingdom);
        $this->assertSame(0, $asKnight['Status'], $asKnight['Error'] ?? '');
        $seen = array_column($asKnight['Stages']['watchlist'], 'CandidateId');
        $this->assertContains($other, $seen);
        $this->assertNotContains($own, $seen, 'a knight does not see their own candidacy');
        $this->assertSame([], $asKnight['Suggestions']);

        $asAdmin = $this->kc->board($gmok, $this->kingdom);
        $this->assertContains($own, array_column($asAdmin['Stages']['watchlist'], 'CandidateId'));
        $this->assertArrayHasKey('Suggestions', $asAdmin);

        $this->assertSame(3, $this->kc->board($this->player('nobody'), $this->kingdom)['Status']);
        $this->assertSame(3, $this->kc->candidate($viewer, $own)['Status'], 'own candidacy detail is hidden too');
    }

    public function testCardsListTheKnighthoodsAPlayerHoldsNow(): void
    {
        $gmok   = $this->gmok();
        $knight = $this->player('sitting');
        $this->knight($knight, 20);
        $this->knight($knight, 17);
        $this->knight($knight, 18, 1); // revoked: not held
        $cid = $this->add($gmok, $knight, 19);
        $new = $this->add($gmok, $this->player('unbelted'), 19);

        $board = $this->kc->board($gmok, $this->kingdom);
        $by = array_column($board['Stages']['watchlist'], 'KnightOrders', 'CandidateId');
        $this->assertSame([17, 20], $by[$cid]);
        $this->assertSame([], $by[$new]);
        $this->assertSame([17, 20], $this->kc->candidate($gmok, $cid)['Candidate']['KnightOrders']);
    }

    public function testAMasterMovedBackToTheWatchlistStaysUntilANewMasterIsEntered(): void
    {
        $gmok = $this->gmok();
        $mid  = $this->player('stepback');
        $old  = $this->master($mid);
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "awards SET entered_at = '2020-01-01' WHERE awards_id = $old");
        $cid = $this->add($gmok, $mid);
        $this->kc->reconcile($this->kingdom);
        $this->assertSame('masterhood', $this->row($cid)['stage'], 'a new card for a Master is promoted');

        $this->assertSame(0, $this->kc->moveCandidate($gmok, $cid, 'watchlist')['Status']);
        $this->kc->reconcile($this->kingdom);
        $this->assertSame('watchlist', $this->row($cid)['stage']);

        $this->assertSame(0, $this->kc->moveCandidate($gmok, $cid, 'dismissed')['Status']);
        $this->add($gmok, $mid);
        $this->kc->reconcile($this->kingdom);
        $this->assertSame('watchlist', $this->row($cid)['stage'], 'reinstated by an officer');

        $new = $this->master($mid, 1);
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "awards SET entered_at = NOW() + INTERVAL 1 MINUTE WHERE awards_id = $new");
        $this->kc->reconcile($this->kingdom);
        $this->assertSame('masterhood', $this->row($cid)['stage']);
    }

    public function testMastersEnteredAsCustomTitlesCount(): void
    {
        $gmok  = $this->gmok();
        $title = $this->kingdomAward(94, 'KC test custom title');
        $give  = function (int $mid) use ($title): int {
            $id = $this->fixture->insertAwardOn($mid, $this->park, $this->kingdom, $title, 94, 0, '2020-01-01');
            $this->pdo->exec('UPDATE ' . DB_PREFIX . "awards SET alias_award_id = 1 WHERE awards_id = $id");
            return $id;
        };
        $auto = $this->player('aliasauto');
        $give($auto);
        $hooked = $this->player('aliashook');
        $cid = $this->add($gmok, $hooked);
        $this->kc->onAwardGranted($hooked, 94, $give($hooked));
        $this->assertSame('masterhood', $this->row($cid)['stage'], 'the grant hook');

        $by = array_column($this->kc->board($gmok, $this->kingdom)['Stages']['masterhood'], null, 'MundaneId');
        $this->assertArrayHasKey($auto, $by, 'added automatically');
        $this->assertSame([1], array_column($by[$auto]['Masters'], 'AwardId'));
    }

    public function testBannedPlayersAndLegendsAreSuppressed(): void
    {
        $gmok = $this->gmok();
        $mid  = $this->player('barred');
        $cid  = $this->add($gmok, $mid);
        $this->fixture->insertAwardOn($mid, $this->park, $this->kingdom, $this->kingdomAward(19, 'KC test recent'), 19, 0, date('Y-m-d'));
        $seen = function () use ($gmok, $mid): bool {
            $b = $this->kc->board($gmok, $this->kingdom);
            return in_array($mid, array_column(array_merge(...array_values($b['Stages'])), 'MundaneId'), true);
        };
        $this->assertTrue($seen());
        foreach (['penalty_box' => 1, 'is_legend' => 3] as $flag => $status) {
            $this->pdo->exec('UPDATE ' . DB_PREFIX . "mundane SET $flag = 1 WHERE mundane_id = $mid");
            $this->assertFalse($seen(), $flag);
            $this->assertSame($status, $this->kc->candidate($gmok, $cid)['Status'], $flag);
            $this->assertSame($status, $this->kc->moveCandidate($gmok, $cid, 'voting')['Status'], $flag);
            $this->assertSame($status, $this->kc->addNote($gmok, $cid, 'x')['Status'], $flag);
            $this->pdo->exec('UPDATE ' . DB_PREFIX . "mundane SET $flag = 0 WHERE mundane_id = $mid");
        }
        $this->assertTrue($seen());
    }

    public function testAStageChangeAndItsHistoryAreSavedTogetherAndOnlyOnce(): void
    {
        $gmok = $this->gmok();
        $cid  = $this->add($gmok, $this->player('race'));
        $set  = new ReflectionMethod($this->kc, 'setStage');
        $move = fn (?array $votes) => $set->invoke($this->kc, $cid, 'watchlist', 'elect', $gmok, '', $votes, date('Y-m-d H:i:s'));

        // A history row that cannot be saved takes the move back with it.
        $this->pdo->exec('CREATE TRIGGER kc_test_fail BEFORE INSERT ON ' . DB_PREFIX . "knight_candidate_history FOR EACH ROW
            BEGIN IF NEW.votes_for = 7777 THEN SIGNAL SQLSTATE '45000'; END IF; END");
        try {
            $this->assertFalse(@$move(['For' => 7777, 'Against' => 0, 'Abstain' => 0]));
        } finally {
            $this->pdo->exec('DROP TRIGGER kc_test_fail');
        }
        $this->assertSame('watchlist', $this->row($cid)['stage']);
        $this->assertSame(1, $this->historyCount($cid));

        // The second of two identical moves finds the card already gone.
        $this->assertTrue($move(['For' => 8, 'Against' => 2, 'Abstain' => 0]));
        $this->assertFalse($move(['For' => 7, 'Against' => 3, 'Abstain' => 0]));
        $this->assertSame(2, $this->historyCount($cid));
    }

    public function testAReenteredKnighthoodDoesNotLookRecent(): void
    {
        $gmok = $this->gmok();
        $mid  = $this->player('oldknight');
        $this->knight($mid, 17);
        $this->fixture->insertAwardOn($mid, $this->park, $this->kingdom, $this->kingdomAward(17, 'KC test again'), 17, 0, date('Y-m-d', strtotime('-1 month')));
        $lane = fn () => array_column($this->kc->board($gmok, $this->kingdom)['Stages']['knighted'], 'OrderAwardId', 'MundaneId');
        $this->assertArrayNotHasKey($mid, $lane());
        $this->fixture->insertAwardOn($mid, $this->park, $this->kingdom, $this->kingdomAward(19, 'KC test second order'), 19, 0, date('Y-m-d', strtotime('-1 month')));
        $this->assertSame(19, $lane()[$mid] ?? 0, 'a new order is recent');
    }

    public function testMergingPlayersKeepsTheirCandidaciesAndOffices(): void
    {
        $gmok = $this->gmok();
        $from = $this->player('mergefrom');
        $to   = $this->player('mergeto');
        $shared = $this->add($gmok, $from, 17);
        $this->kc->moveCandidate($gmok, $shared, 'voting');
        $this->kc->addNote($gmok, $shared, 'from note');
        $only = $this->add($gmok, $from, 19);
        $dupe = $this->add($gmok, $to, 17);
        $this->kc->addNote($gmok, $dupe, 'to note');
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "knight_candidate SET stage_changed_at = '2026-01-01' WHERE candidate_id = $dupe");

        $this->assertTrue($this->kc->mergePlayer($from, $to));
        $this->assertSame([], $this->row($dupe) ? array_filter($this->row($dupe)) : []);
        foreach ([$shared => 'voting', $only => 'watchlist'] as $cid => $stage) {
            $this->assertSame($to, (int) $this->row($cid)['mundane_id']);
            $this->assertSame($stage, $this->row($cid)['stage']);
        }
        $this->assertSame(3, $this->historyCount($shared));
        $this->assertCount(2, $this->kc->candidate($gmok, $shared)['Notes']);

        // Office: a merged-away GMoK who was also a deputy under the other record stays GMoK.
        $this->assertSame(0, $this->circle->addDeputy($gmok, $this->kingdom, $to)['Status']);
        $this->assertTrue($this->kc->mergePlayer($gmok, $to));
        $this->assertTrue($this->circle->isGmok($to, $this->kingdom));
        $this->assertFalse($this->circle->isGmok($gmok, $this->kingdom));
        $actors = $this->pdo->query('SELECT DISTINCT actor_id FROM ' . DB_PREFIX . "knight_candidate_history WHERE candidate_id = $only")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame([$to], array_map('intval', $actors));
    }

    public function testNotesAreAddedAndSoftDeleted(): void
    {
        $gmok = $this->gmok();
        $cid  = $this->add($gmok, $this->player('noted'));
        $stranger = $this->player('stranger');
        $this->assertSame(3, $this->kc->addNote($stranger, $cid, 'hello')['Status']);
        $this->assertSame(1, $this->kc->addNote($gmok, $cid, "   ")['Status']);

        $n = $this->kc->addNote($gmok, $cid, "It's a 'quoted' \\ note");
        $this->assertSame(0, $n['Status'], $n['Error'] ?? '');
        $detail = $this->kc->candidate($gmok, $cid);
        $this->assertSame(0, $detail['Status'], $detail['Error'] ?? '');
        $this->assertSame("It's a 'quoted' \\ note", $detail['Notes'][0]['Body']);

        $this->assertSame(3, $this->kc->deleteNote($stranger, $n['NoteId'])['Status']);
        $this->assertSame(0, $this->kc->deleteNote($gmok, $n['NoteId'])['Status']);
        $this->assertSame(1, $this->kc->deleteNote($gmok, $n['NoteId'])['Status'], 'already deleted');
        $this->assertSame([], $this->kc->candidate($gmok, $cid)['Notes']);
        $row = $this->pdo->query('SELECT deleted_by FROM ' . DB_PREFIX . 'knight_candidate_note WHERE note_id = ' . (int) $n['NoteId'])->fetch(PDO::FETCH_ASSOC);
        $this->assertSame($gmok, (int) $row['deleted_by'], 'soft delete keeps the row');
    }

    // ---- candidate facts --------------------------------------------------

    public function testCandidateDetailCarriesTheRosterFactsAndTheOrdersLadders(): void
    {
        $gmok = $this->gmok();
        $this->assertSame(0, $this->circle->saveConfig($gmok, $this->kingdom, ['min_signins' => 5, 'signin_mode' => 'count'])['Status']);

        $mid = $this->player('facts');
        $this->fixture->makeVotingReady($mid);
        for ($i = 1; $i <= 4; $i++) {
            $this->fixture->insertAttendance($mid, $this->park, $this->kingdom, date('Y-m-d', strtotime("-{$i} days")));
        }
        $this->fixture->insertAttendance($mid, $this->park, $this->kingdom, date('Y-m-d', strtotime('-2 years')));
        $this->fixture->insertDues($mid, $this->park, $this->kingdom, '2099-01-31');
        // Rose and Lion lead to Flame; Owl leads to Serpent and is left out.
        $this->fixture->insertAwardOn($mid, $this->park, $this->kingdom, $this->kingdomAward(21, 'KC test rose'), 21, 9, '2021-01-01');
        $this->fixture->insertAwardOn($mid, $this->park, $this->kingdom, $this->kingdomAward(23, 'KC test lion'), 23, 3, '2021-01-01');
        $this->fixture->insertAwardOn($mid, $this->park, $this->kingdom, $this->kingdomAward(24, 'KC test owl'), 24, 7, '2021-01-01');
        $this->master($mid, 1);
        $cid = $this->add($gmok, $mid, 17);

        $r = $this->kc->candidate($gmok, $cid);
        $this->assertSame(0, $r['Status'], $r['Error'] ?? '');
        $f = $r['Facts'];
        $this->assertSame(
            ['SignIns', 'WindowMonths', 'SignInMode', 'SignInScope', 'MinSignIns', 'DuesPaid', 'DuesUntil', 'Waivered', 'Resident', 'Ladders'],
            array_keys($f)
        );
        $this->assertSame(4, $f['SignIns'], 'only sign-ins inside the window count');
        $this->assertSame(6, $f['WindowMonths']);
        $this->assertSame('count', $f['SignInMode']);
        $this->assertSame('kingdom', $f['SignInScope']);
        $this->assertSame(5, $f['MinSignIns']);
        $this->assertTrue($f['DuesPaid']);
        $this->assertSame('2099-01-31', $f['DuesUntil']);
        $this->assertTrue($f['Waivered']);
        $this->assertTrue($f['Resident']);
        $this->assertSame([
            ['Name' => $this->fixture->awardGlobalName(21), 'Rank' => 9, 'Master' => true],
            ['Name' => $this->fixture->awardGlobalName(23), 'Rank' => 3, 'Master' => false],
        ], $f['Ladders']);
        $this->assertArrayNotHasKey('Eligible', $f, 'no eligibility verdict for a non-knight');
        $this->assertArrayNotHasKey('Reasons', $f);

        // A knight who may view the pipeline sees the same facts.
        $viewer = $this->player('viewer');
        $this->knight($viewer, 18);
        $asViewer = $this->kc->candidate($viewer, $cid);
        $this->assertSame(0, $asViewer['Status'], $asViewer['Error'] ?? '');
        $this->assertSame($f, $asViewer['Facts']);
    }

    public function testCandidateFactsWithNoDuesAndNoLadders(): void
    {
        $gmok = $this->gmok();
        $mid  = $this->player('bare');
        $this->pdo->exec('UPDATE ' . DB_PREFIX . 'mundane SET waivered = 0 WHERE mundane_id = ' . $mid);
        $this->fixture->insertDues($mid, $this->park, $this->kingdom, '2001-01-01');
        $cid = $this->add($gmok, $mid, 20);

        $f = $this->kc->candidate($gmok, $cid)['Facts'];
        $this->assertSame(0, $f['SignIns']);
        $this->assertFalse($f['DuesPaid']);
        $this->assertNull($f['DuesUntil'], 'lapsed dues are not live dues');
        $this->assertFalse($f['Waivered']);
        $this->assertSame([], $f['Ladders']);
    }

    // ---- the award hook ---------------------------------------------------

    public function testHookKnightsAndPromotesMatchingCandidatesAndNeverCreatesRows(): void
    {
        $gmok = $this->gmok();
        $mid  = $this->player('hooked');
        $cid  = $this->add($gmok, $mid, 17);

        $masterAwards = $this->master($mid, 1);
        $this->kc->onAwardGranted($mid, 1, $masterAwards);
        $this->assertSame('masterhood', $this->row($cid)['stage']);

        $knightAwards = $this->knight($mid, 17);
        $this->kc->onAwardGranted($mid, 17, $knightAwards);
        $this->assertSame('knighted', $this->row($cid)['stage']);
        $this->assertSame($knightAwards, (int) $this->row($cid)['knighted_awards_id']);

        $stranger = $this->player('norow');
        $a = $this->knight($stranger, 17);
        $this->kc->onAwardGranted($stranger, 17, $a);
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'knight_candidate WHERE mundane_id = ?');
        $st->execute([$stranger]);
        $this->assertSame(0, (int) $st->fetchColumn(), 'the hook never creates rows');

        // Only the knighted order's candidacy moves: a new Knight of the Flame stays a
        // candidate for the other orders they are tracking toward.
        $multi   = $this->player('multi');
        $flame   = $this->add($gmok, $multi, 17);
        $serpent = $this->add($gmok, $multi, 19);
        $this->kc->onAwardGranted($multi, 17, $this->knight($multi, 17));
        $this->assertSame('knighted', $this->row($flame)['stage']);
        $this->assertSame('watchlist', $this->row($serpent)['stage']);

        // Garbage in, no exception out.
        $this->kc->onAwardGranted(0, 0, 0);
        $this->kc->onAwardGranted(-5, 99999999, 99999999);
        $this->assertTrue(true);
    }

    /** Player::AddAward swallows a throw from the hook and goes on writing, so none may leave a transaction open. */
    public function testAThrowPartwayThroughAMoveRollsBackAndClosesTheTransaction(): void
    {
        $gmok = $this->gmok();
        $mid  = $this->player('thrown');
        $cid  = $this->add($gmok, $mid, 17);
        $awardsId = $this->knight($mid, 17);

        $db   = Ork3::$Lib->player->db;
        $prop = new ReflectionProperty(KnightCandidate::class, 'db');
        $prop->setValue($this->kc, new class ($db) {
            public function __construct(private $db)
            {
            }
            public function ExecuteChecked($sql)
            {
                if (str_contains($sql, 'knight_candidate_history')) {
                    throw new RuntimeException('connection lost');
                }
                return $this->db->ExecuteChecked($sql);
            }
            public function __call($name, $args)
            {
                return $this->db->$name(...$args);
            }
        });
        $thrown = false;
        try {
            $this->kc->onAwardGranted($mid, 17, $awardsId);
        } catch (RuntimeException $e) {
            $thrown = true;
        } finally {
            $prop->setValue($this->kc, $db);
        }
        $open = $db->InTrans();
        while ($db->RollbackTrans()) {
            // leave nothing behind for the next test, whatever happened
        }
        $this->assertTrue($thrown);
        $this->assertFalse($open, 'no transaction left open');
        $this->assertSame('watchlist', $this->row($cid)['stage']);
    }
}

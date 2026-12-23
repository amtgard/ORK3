<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Regalia and the Court Planner (spec §7): the award editor's regalia maker
 * field carries garment pieces; a save that changes the maker or newly ticks a
 * piece creates an assignment when the person saving has authority over the
 * recipient; court events end the matching assignments and never reopen them.
 */
final class RegaliaCourtTest extends TestCase
{
    private RegaliaFixture $fixture;
    private Court $court;
    private int $park = 0;
    private int $kingdom = 0;
    private int $courtId = 0;

    /** @var list<int> */
    private array $recIds = [];

    /** @var list<int> */
    private array $ledgerIds = [];

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        unset($_SESSION['is_authorized_mundane_id']);
        Legend::clearMemo();
        $this->fixture = RegaliaFixture::create();
        $this->court = new Court();
        $this->park = $this->fixture->firstParkId();
        $this->kingdom = $this->fixture->kingdomIdForPark($this->park);
        $this->courtId = $this->fixture->addCourt($this->kingdom, $this->park);
    }

    protected function tearDown(): void
    {
        if (!isset($this->fixture)) {
            return;
        }
        $pdo = $this->fixture->pdo();
        foreach ($this->ledgerIds as $id) {
            $pdo->exec('DELETE FROM ' . DB_PREFIX . 'awards WHERE awards_id = ' . (int) $id);
        }
        foreach ($this->recIds as $id) {
            $pdo->exec('DELETE FROM ' . DB_PREFIX . 'recommendations WHERE recommendations_id = ' . (int) $id);
        }
        $this->fixture->cleanup();
    }

    private function player(string $suffix = 'wearer', int $park = 0): int
    {
        $id = $this->fixture->addPlayer($park ?: $this->park, $suffix)['mundane_id'];
        $this->setStanding($id, 0, 0);

        return $id;
    }

    private function officer(): int
    {
        $id = $this->fixture->addParkOfficer($this->park);
        $this->setStanding($id, 0, 0);

        return $id;
    }

    private function setStanding(int $mundaneId, int $penaltyBox, int $suspended): void
    {
        $this->fixture->pdo()->prepare('UPDATE ' . DB_PREFIX . 'mundane SET penalty_box = ?, suspended = ? WHERE mundane_id = ?')
            ->execute([$penaltyBox, $suspended, $mundaneId]);
    }

    private function otherPark(): int
    {
        $park = $this->fixture->parkOutsideKingdom($this->kingdom);
        if ($park <= 0) {
            $this->markTestSkipped('No park outside the first kingdom.');
        }

        return $park;
    }

    private function line(int $recipient): int
    {
        return $this->fixture->addCourtLine($this->courtId, $recipient);
    }

    /**
     * One planner save of the regalia maker and pieces, through the call
     * controller.CourtAjax::update_award makes.
     *
     * @param list<string>|null $garments
     * @return array{Status: int, Access?: string, Error?: string}
     */
    private function save(int $uid, int $courtAwardId, int $makerId, ?array $garments): array
    {
        $result = $this->court->updateAwardWithRegalia($uid, $courtAwardId, ['RegaliaMakerId' => $makerId], $garments);

        return array_intersect_key($result, ['Status' => 0, 'Access' => 0, 'Error' => 0]);
    }

    /** @return list<array<string, mixed>> every assignment row for a court line, oldest first */
    private function rowsFor(int $courtAwardId): array
    {
        return $this->fixture->pdo()
            ->query('SELECT * FROM ' . DB_PREFIX . 'regalia_assignment WHERE court_award_id = ' . $courtAwardId . ' ORDER BY assignment_id')
            ->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<string> garments with an open (not ended, not expired) assignment for the line */
    private function openFor(int $courtAwardId): array
    {
        return $this->fixture->pdo()
            ->query('SELECT garment FROM ' . DB_PREFIX . 'regalia_assignment
                     WHERE court_award_id = ' . $courtAwardId . ' AND ended_at IS NULL AND expires_at > NOW() ORDER BY garment')
            ->fetchAll(PDO::FETCH_COLUMN);
    }

    private function regaliaStatus(int $courtAwardId): int
    {
        return (int) $this->fixture->value('court_award', 'regalia_status', 'court_award_id = ' . $courtAwardId);
    }

    /**
     * @param list<string> $garments
     * @return list<string>
     */
    private function sorted(array $garments): array
    {
        sort($garments);

        return $garments;
    }

    private function rowVersion(int $courtAwardId): int
    {
        return (int) $this->fixture->value('court_award', 'row_version', 'court_award_id = ' . $courtAwardId);
    }

    /** The planner's status picker, with a fresh row_version. */
    private function track(int $courtAwardId, string $type, int $status): void
    {
        $result = $this->court->setAwardTrackingStatus($courtAwardId, $type, $status, $this->rowVersion($courtAwardId));
        $this->assertSame([0, $status], [$result['status'], $result['newStatus'] ?? null]);
    }

    /** @return array{kingdomaward_id: int, award_id: int} */
    private function kingdomAward(bool $ladderOrTitle = false): array
    {
        $sql = 'SELECT ka.kingdomaward_id, ka.award_id FROM ' . DB_PREFIX . 'kingdomaward ka
                LEFT JOIN ' . DB_PREFIX . 'award a ON a.award_id = ka.award_id
                WHERE ka.kingdom_id = ' . $this->kingdom
            . ($ladderOrTitle ? ' AND (' . Award::sqlEffectiveIsLadder('ka', 'a') . ' = 1 OR IFNULL(a.is_title, 0) = 1 OR IFNULL(ka.is_title, 0) = 1)' : '')
            . ' ORDER BY ka.kingdomaward_id LIMIT 1';
        $row = $this->fixture->pdo()->query($sql)->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            $this->markTestSkipped('No suitable kingdom award.');
        }

        return ['kingdomaward_id' => (int) $row['kingdomaward_id'], 'award_id' => (int) $row['award_id']];
    }

    private function recommendation(int $recipient, array $ka): int
    {
        $this->fixture->pdo()->prepare(
            'INSERT INTO ' . DB_PREFIX . 'recommendations
             (mundane_id, kingdomaward_id, award_id, rank, recommended_by_id, date_recommended, mask_giver, reason, monarchy_only, passed_to_local)
             VALUES (?, ?, ?, 1, ?, CURDATE(), 0, ?, 0, 0)'
        )->execute([$recipient, $ka['kingdomaward_id'], $ka['award_id'], $recipient, 'Regalia court fixture.']);

        return $this->recIds[] = (int) $this->fixture->pdo()->lastInsertId();
    }

    public function testOfficerSavingMakerAndSashGrantsOneAssignment(): void
    {
        $recipient = $this->player();
        $officer = $this->officer();
        $maker = $this->player('maker');
        $line = $this->line($recipient);

        $this->assertSame(['Status' => 0, 'Access' => 'granted'], $this->save($officer, $line, $maker, ['sash']));

        $rows = $this->rowsFor($line);
        $this->assertCount(1, $rows);
        $this->assertSame('sash', $rows[0]['garment']);
        $this->assertSame($recipient, (int) $rows[0]['mundane_id']);
        $this->assertSame($maker, (int) $rows[0]['maker_id']);
        $this->assertSame($officer, (int) $rows[0]['created_by']);
        $this->assertSame(['MakerId' => $maker, 'RecipientId' => $recipient, 'Garments' => ['sash']], Regalia::courtState($line));
        $this->assertSame(['sash'], Regalia::access($maker, $recipient)['Garments']);
    }

    public function testEditorWithoutAuthorityOverAVisitorIsRefusedButTheCreditSaves(): void
    {
        $visitor = $this->player('visitor', $this->otherPark());
        $editor = $this->officer();
        $maker = $this->player('maker');
        $line = $this->line($visitor);

        $this->assertSame(['Status' => 0, 'Access' => 'refused'], array_intersect_key(
            $this->save($editor, $line, $maker, ['belt']),
            ['Status' => 0, 'Access' => 0]
        ));
        $this->assertSame($maker, (int) $this->fixture->value('court_award', 'regalia_maker_id', 'court_award_id = ' . $line));
        $this->assertSame(['belt'], Regalia::courtState($line)['Garments']);
        $this->assertSame([], $this->rowsFor($line));
        $this->assertSame('none', Regalia::access($maker, $visitor)['Level']);
        $this->assertSame(0, $this->fixture->count('notification', "mundane_id = {$maker}"));
    }

    public function testSameMakerAndPiecesNeverRecreateAfterExpiryDoneOrRemoval(): void
    {
        $recipient = $this->player();
        $officer = $this->officer();
        $maker = $this->player('maker');

        foreach (['expired', 'done', 'removed'] as $how) {
            $line = $this->line($recipient);
            $this->assertSame('granted', $this->save($officer, $line, $maker, ['belt'])['Access'], $how);
            $id = (int) $this->rowsFor($line)[0]['assignment_id'];
            if ($how === 'expired') {
                $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . 'regalia_assignment SET expires_at = NOW() - INTERVAL 1 DAY WHERE assignment_id = ' . $id);
            } elseif ($how === 'done') {
                $this->assertSame(['Status' => 0], Regalia::markDone($maker, $id));
            } else {
                $this->assertSame(['Status' => 0], Regalia::remove($officer, $id));
            }

            // A notes edit sends the same maker and pieces again.
            $this->assertSame(['Status' => 0, 'Access' => 'unchanged'], $this->save($officer, $line, $maker, ['belt']), $how);
            $this->assertCount(1, $this->rowsFor($line), $how);
            $this->assertSame([], $this->openFor($line), $how);
        }
    }

    public function testNullGarmentsKeepTheStoredPieces(): void
    {
        $recipient = $this->player();
        $officer = $this->officer();
        $maker = $this->player('maker');
        $line = $this->line($recipient);
        $this->save($officer, $line, $maker, ['belt', 'sash']);

        $this->assertSame(['Status' => 0, 'Access' => 'unchanged'], $this->save($officer, $line, $maker, null));
        $this->assertSame(['sash', 'belt'], Regalia::courtState($line)['Garments']);
        $this->assertSame(['belt', 'sash'], $this->openFor($line));
    }

    public function testUnknownGarmentKeysAreDropped(): void
    {
        $recipient = $this->player();
        $officer = $this->officer();
        $maker = $this->player('maker');
        $line = $this->line($recipient);

        $this->assertSame('granted', $this->save($officer, $line, $maker, ['cape', 'hood', 'hood', "x' OR 1=1"])['Access']);
        $this->assertSame(['hood'], Regalia::courtState($line)['Garments']);
        $this->assertSame(['hood'], $this->openFor($line));
    }

    public function testChangingTheMakerEndsTheOldAndCreatesTheNew(): void
    {
        $recipient = $this->player();
        $officer = $this->officer();
        $first = $this->player('first');
        $second = $this->player('second');
        $line = $this->line($recipient);
        $this->save($officer, $line, $first, ['belt', 'head']);

        $this->assertSame('granted', $this->save($officer, $line, $second, ['belt', 'head'])['Access']);

        $rows = $this->rowsFor($line);
        $this->assertCount(4, $rows);
        foreach ($rows as $row) {
            if ((int) $row['maker_id'] === $first) {
                $this->assertNotNull($row['ended_at']);
                $this->assertSame('maker_changed', $row['end_reason']);
                $this->assertSame($officer, (int) $row['ended_by']);
            } else {
                $this->assertNull($row['ended_at']);
            }
        }
        $this->assertSame('none', Regalia::access($first, $recipient)['Level']);
        $this->assertSame(['head', 'belt'], Regalia::access($second, $recipient)['Garments']);

        // Clearing the maker ends the rest.
        $this->assertSame('unchanged', $this->save($officer, $line, 0, ['belt', 'head'])['Access']);
        $this->assertSame([], $this->openFor($line));
    }

    public function testUntickingEndsOnlyThatPiece(): void
    {
        $recipient = $this->player();
        $officer = $this->officer();
        $maker = $this->player('maker');
        $line = $this->line($recipient);
        $this->save($officer, $line, $maker, ['belt', 'sash']);

        $this->assertSame('unchanged', $this->save($officer, $line, $maker, ['sash'])['Access']);
        $this->assertSame(['sash'], $this->openFor($line));
        $belt = array_values(array_filter($this->rowsFor($line), static fn (array $r): bool => $r['garment'] === 'belt'))[0];
        $this->assertSame('unticked', $belt['end_reason']);

        // Re-ticking is a new grant.
        $this->assertSame('granted', $this->save($officer, $line, $maker, ['sash', 'belt'])['Access']);
        $this->assertSame(['belt', 'sash'], $this->openFor($line));
        $this->assertCount(3, $this->rowsFor($line));
    }

    public function testRefusedMakerIsReportedAndNothingIsCreated(): void
    {
        $recipient = $this->player();
        $officer = $this->officer();
        $line = $this->line($recipient);

        // An officer may not grant themselves access.
        $result = $this->save($officer, $line, $officer, ['belt']);
        $this->assertSame('refused', $result['Access']);
        $this->assertNotSame('', $result['Error'] ?? '');
        $this->assertSame([], $this->rowsFor($line));
    }

    public function testTrackingToDoneEndsAndCyclingOffDoesNotReopen(): void
    {
        $recipient = $this->player();
        $officer = $this->officer();
        $maker = $this->player('maker');
        $line = $this->line($recipient);
        $this->save($officer, $line, $maker, ['belt']);

        $this->track($line, 'regalia', Court::REGALIA_IN_PROGRESS);
        $this->assertSame(['belt'], $this->openFor($line));
        // Scroll tracking never touches regalia access.
        $this->track($line, 'scroll', Court::SCROLL_COMPLETE);
        $this->assertSame(['belt'], $this->openFor($line));
        // A stale write moves nothing, so it ends nothing.
        $stale = $this->court->setAwardTrackingStatus($line, 'regalia', Court::REGALIA_COMPLETE, $this->rowVersion($line) - 1);
        $this->assertSame(9, $stale['status']);
        $this->assertSame(['belt'], $this->openFor($line));

        $this->track($line, 'regalia', Court::REGALIA_COMPLETE);
        $this->assertSame([], $this->openFor($line));
        $this->assertSame('done', $this->rowsFor($line)[0]['end_reason']);

        $this->track($line, 'regalia', Court::REGALIA_PENDING);
        $this->assertSame([], $this->openFor($line));
        $this->assertSame('none', Regalia::access($maker, $recipient)['Level']);
        // A notes save after cycling off "done" does not restore access either.
        $this->assertSame('unchanged', $this->save($officer, $line, $maker, ['belt'])['Access']);
        $this->assertSame([], $this->openFor($line));
    }

    public function testNotNeededEndsAccessAndTickingThenCreatesNothing(): void
    {
        $recipient = $this->player();
        $officer = $this->officer();
        $maker = $this->player('maker');
        $line = $this->line($recipient);
        $this->save($officer, $line, $maker, ['belt']);

        $this->track($line, 'regalia', Court::REGALIA_NOT_NEEDED);
        $this->assertSame([], $this->openFor($line));
        $this->assertSame('not_needed', $this->rowsFor($line)[0]['end_reason']);
        $this->assertSame(['belt' => 'ended'], Regalia::courtPieceAccess($officer, [$line])[$line]);
        $this->assertSame('none', Regalia::access($maker, $recipient)['Level']);

        $this->assertSame('done', $this->save($officer, $line, $maker, ['belt', 'sash'])['Access']);
        $this->assertSame([], $this->openFor($line));
    }

    public function testARegaliaSaveRunsTheMakerRuleAndAnswersTheNewToken(): void
    {
        $recipient = $this->player();
        $officer = $this->officer();
        $maker = $this->player('maker');
        $line = $this->line($recipient);
        $post = ['CourtAwardId' => $line, 'Notes' => 'n', 'ScrollMakerId' => $maker, 'RegaliaMakerId' => $maker, 'RegaliaGarments' => 'belt'];

        $assigned = $this->endpoint($officer, $post + ['RowVersion' => $this->rowVersion($line)]);
        $this->assertSame('granted', $assigned['regalia_access']);
        $this->assertSame([1, 1, $this->rowVersion($line)], [$assigned['ScrollStatus'], $assigned['RegaliaStatus'], $assigned['RowVersion']]);

        // The next save, with that token, moves nothing and so answers no token.
        $same = $this->endpoint($officer, $post + ['RowVersion' => $assigned['RowVersion']]);
        $this->assertSame('unchanged', $same['regalia_access']);
        $this->assertArrayNotHasKey('RowVersion', $same);

        // Clearing the regalia maker: Pending again, and the access ends.
        $cleared = $this->endpoint($officer, ['CourtAwardId' => $line, 'RegaliaMakerId' => 0, 'RowVersion' => $this->rowVersion($line)]);
        $this->assertSame(0, $cleared['status']);
        $this->assertSame([1, 0], [$cleared['ScrollStatus'], $cleared['RegaliaStatus']]);
        $this->assertSame([], $this->openFor($line));

        // Resource Planning posts only the maker: the stored pieces give access.
        $planned = $this->endpoint($officer, ['CourtAwardId' => $line, 'RegaliaMakerId' => $maker, 'RowVersion' => $this->rowVersion($line)]);
        $this->assertSame('granted', $planned['regalia_access']);
        $this->assertSame(['belt'], $planned['regalia_granted']);
        $this->assertSame(1, $planned['RegaliaStatus']);
    }

    public function testAFailedRegaliaSaveStillRunsTheScrollMakerRule(): void
    {
        $officer = $this->officer();
        $maker = $this->player('maker');
        $line = $this->line($this->player());

        $reply = $this->endpoint($officer, ['CourtAwardId' => $line, 'ScrollMakerId' => $maker, 'RegaliaMakerId' => $maker, 'RowVersion' => $this->rowVersion($line)], true);
        $this->assertSame('error', $reply['regalia_access']);
        $this->assertSame([1, 0, $this->rowVersion($line)], [$reply['ScrollStatus'], $reply['RegaliaStatus'], $reply['RowVersion']]);
        $this->assertSame(0, Regalia::courtState($line)['MakerId']);
    }

    public function testMarkDoneMovesTheRowVersionSoAStalePlannerCannotUndoIt(): void
    {
        $recipient = $this->player();
        $officer = $this->officer();
        $maker = $this->player('maker');
        $line = $this->line($recipient);
        $this->save($officer, $line, $maker, ['belt']);
        $seen = $this->rowVersion($line);

        Regalia::markDone($maker, (int) $this->rowsFor($line)[0]['assignment_id']);
        $this->assertSame(Court::REGALIA_COMPLETE, $this->regaliaStatus($line));
        $this->assertSame(9, $this->court->setAwardTrackingStatus($line, 'regalia', Court::REGALIA_ASSIGNED, $seen)['status']);
        $this->assertSame(Court::REGALIA_COMPLETE, $this->regaliaStatus($line));
    }

    public function testTickingOnADoneLineCreatesNothing(): void
    {
        $recipient = $this->player();
        $officer = $this->officer();
        $maker = $this->player('maker');
        $line = $this->line($recipient);
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . 'court_award SET regalia_status = 2 WHERE court_award_id = ' . $line);

        $this->assertSame(['Status' => 0, 'Access' => 'done'], $this->save($officer, $line, $maker, ['belt']));
        $this->assertSame([], $this->rowsFor($line));
        $this->assertSame(['belt'], Regalia::courtState($line)['Garments']);
    }

    public function testRemoveSkipAndCancelUnresolvedEachEndAndTheRowsSurvive(): void
    {
        $recipient = $this->player();
        $officer = $this->officer();
        $maker = $this->player('maker');

        $removed = $this->line($recipient);
        $this->save($officer, $removed, $maker, ['belt']);
        $this->assertTrue($this->court->removeAward($removed));
        $this->assertSame(0, $this->fixture->count('court_award', 'court_award_id = ' . $removed));
        $rows = $this->rowsFor($removed);
        $this->assertCount(1, $rows);
        $this->assertSame('court_removed', $rows[0]['end_reason']);
        $this->assertSame([], Regalia::courtState($removed)['Garments']);

        $skipped = $this->line($recipient);
        $this->save($officer, $skipped, $maker, ['sash']);
        $this->assertTrue($this->court->skipAward($skipped));
        $this->assertSame('court_cancelled', $this->rowsFor($skipped)[0]['end_reason']);

        $planned = $this->line($recipient);
        $this->save($officer, $planned, $maker, ['hood']);
        $announced = $this->line($recipient);
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "court_award SET status = 'announced' WHERE court_award_id = " . $announced);
        $this->save($officer, $announced, $maker, ['head']);
        $this->assertSame(2, $this->court->cancelUnresolved($this->courtId));
        $this->assertSame('court_cancelled', $this->rowsFor($planned)[0]['end_reason']);
        $this->assertSame('court_cancelled', $this->rowsFor($announced)[0]['end_reason']);

        $this->assertSame('none', Regalia::access($maker, $recipient)['Level']);
    }

    public function testMovingALineToAnotherCourtKeepsItsPiecesAndAccessAsTheyWere(): void
    {
        $recipient = $this->player();
        $officer = $this->officer();
        $maker = $this->player('maker');
        $line = $this->line($recipient);
        $this->save($officer, $line, $maker, ['belt', 'sash']);
        // One piece is already ended: the move must not bring it back.
        $sash = (int) array_column($this->rowsFor($line), 'assignment_id', 'garment')['sash'];
        $this->assertSame(0, Regalia::remove($officer, $sash)['Status']);
        $before = $this->rowsFor($line);

        $target = $this->fixture->addCourt($this->kingdom, $this->park);
        $this->assertSame(['ok' => true], $this->court->moveAward($line, $target));

        $this->assertSame($target, (int) $this->court->getCourtAwardCourtId($line));
        $this->assertSame(['belt', 'sash'], $this->sorted(Regalia::courtState($line)['Garments']));
        $this->assertSame($maker, Regalia::courtState($line)['MakerId']);
        $this->assertSame(['belt'], Regalia::access($maker, $recipient)['Garments']);
        $this->assertSame($before, $this->rowsFor($line));

        // The new court shows it, an unrelated save there grants nothing new, and
        // skipping the line there ends it.
        $rows = array_column($this->court->getCourtAwards($target, $officer), null, 'CourtAwardId');
        $this->assertEquals((object) ['sash' => 'ended', 'belt' => 'open'], $rows[$line]['RegaliaAccess']);
        $this->assertSame('unchanged', $this->save($officer, $line, $maker, ['belt', 'sash'])['Access']);
        $this->assertSame($before, $this->rowsFor($line));
        $this->assertTrue($this->court->skipAward($line));
        $this->assertSame('none', Regalia::access($maker, $recipient)['Level']);
    }

    public function testSetStatusCancelledEnds(): void
    {
        $recipient = $this->player();
        $officer = $this->officer();
        $maker = $this->player('maker');
        $line = $this->line($recipient);
        $this->save($officer, $line, $maker, ['belt']);

        $this->assertTrue($this->court->setAwardStatus($line, 'announced'));
        $this->assertSame(['belt'], $this->openFor($line));
        $this->assertTrue($this->court->setAwardStatus($line, 'cancelled'));
        $this->assertSame([], $this->openFor($line));
    }

    public function testRevivingACancelledLineRestoresNothing(): void
    {
        $recipient = $this->player();
        $officer = $this->officer();
        $maker = $this->player('maker');
        $ka = $this->kingdomAward();
        $rec = $this->recommendation($recipient, $ka);

        $added = $this->court->addAward($this->courtId, $this->kingdom, $recipient, $ka['kingdomaward_id'], 1, $rec, 0, '', '', false, $officer);
        $this->assertIsArray($added);
        $line = (int) $added['CourtAwardId'];
        $this->save($officer, $line, $maker, ['belt']);
        $this->assertTrue($this->court->skipAward($line));

        $again = $this->court->addAward($this->courtId, $this->kingdom, $recipient, $ka['kingdomaward_id'], 1, $rec, 0, '', '', false, $officer);
        $this->assertSame($line, (int) $again['CourtAwardId']);
        $this->assertSame('planned', $this->fixture->value('court_award', 'status', 'court_award_id = ' . $line));

        $this->assertSame([], $this->openFor($line));
        $this->assertSame('court_cancelled', $this->rowsFor($line)[0]['end_reason']);
        $this->assertSame('none', Regalia::access($maker, $recipient)['Level']);
        // The revived line starts clean, like a fresh one.
        $this->assertSame(['MakerId' => 0, 'RecipientId' => $recipient, 'Garments' => []], Regalia::courtState($line));
    }

    public function testGrantingOutsideCourtWithRemoveEnds(): void
    {
        $recipient = $this->player();
        $officer = $this->officer();
        $maker = $this->player('maker');
        $ka = $this->kingdomAward();
        $rec = $this->recommendation($recipient, $ka);
        $line = (int) $this->court->addAward($this->courtId, $this->kingdom, $recipient, $ka['kingdomaward_id'], 1, $rec, 0, '', '', false, $officer)['CourtAwardId'];
        $this->save($officer, $line, $maker, ['belt']);

        $this->assertSame(1, $this->court->reconcileGrantForRecommendation($rec, 0, $officer, 1, $recipient, $ka['kingdomaward_id'], 'remove', $officer));
        $this->assertSame('cancelled', $this->fixture->value('court_award', 'status', 'court_award_id = ' . $line));
        $this->assertSame('court_cancelled', $this->rowsFor($line)[0]['end_reason']);
    }

    public function testGrantingOutsideCourtAndLeavingItStaysOpen(): void
    {
        $recipient = $this->player();
        $officer = $this->officer();
        $maker = $this->player('maker');
        $ka = $this->kingdomAward();
        $rec = $this->recommendation($recipient, $ka);
        $line = (int) $this->court->addAward($this->courtId, $this->kingdom, $recipient, $ka['kingdomaward_id'], 1, $rec, 0, '', '', false, $officer)['CourtAwardId'];
        $this->save($officer, $line, $maker, ['belt']);

        $this->assertSame(1, $this->court->reconcileGrantForRecommendation($rec, 0, $officer, 1, $recipient, $ka['kingdomaward_id'], 'leave', $officer));
        $this->assertSame(['belt'], $this->openFor($line));
    }

    public function testFinalizingToGivenLeavesItOpen(): void
    {
        $recipient = $this->player();
        $officer = $this->officer();
        $maker = $this->player('maker');
        $line = $this->line($recipient);
        $this->save($officer, $line, $maker, ['belt']);

        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "court_award SET status = 'staged' WHERE court_award_id = " . $line);
        $this->assertTrue($this->court->claimStagedForGrant($line));
        Regalia::syncCourtAward($line);

        $this->assertSame(['belt'], $this->openFor($line));
        $this->assertSame('assigned', Regalia::access($maker, $recipient)['Level']);
    }

    public function testCommitThatFindsTheHonorAlreadyGrantedEnds(): void
    {
        $recipient = $this->player();
        $officer = $this->officer();
        $maker = $this->player('maker');
        $ka = $this->kingdomAward(true);
        $date = date('Y-m-d');
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "court SET court_date = '{$date}' WHERE court_id = " . $this->courtId);
        $line = $this->line($recipient);
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "court_award SET kingdomaward_id = {$ka['kingdomaward_id']}, rank = 1,
            status = 'staged', given_by_mundane_id = {$officer} WHERE court_award_id = {$line}");
        $this->save($officer, $line, $maker, ['belt']);
        $this->fixture->pdo()->prepare('INSERT INTO ' . DB_PREFIX . 'awards (mundane_id, kingdomaward_id, award_id, rank, date, given_by_id, revoked)
                                         VALUES (?, ?, ?, 1, ?, ?, 0)')
            ->execute([$recipient, $ka['kingdomaward_id'], $ka['award_id'], $date, $officer]);
        $this->ledgerIds[] = (int) $this->fixture->pdo()->lastInsertId();

        $this->assertSame('duplicate', $this->court->commitStagedAward($line, [])['status']);
        $this->assertSame('cancelled', $this->fixture->value('court_award', 'status', 'court_award_id = ' . $line));
        $this->assertSame('court_cancelled', $this->rowsFor($line)[0]['end_reason']);
    }

    public function testAccessIsTheBackstopWhenAHookWasMissed(): void
    {
        $recipient = $this->player();
        $officer = $this->officer();
        $maker = $this->player('maker');
        $line = $this->line($recipient);
        $this->save($officer, $line, $maker, ['belt']);

        // A court change that bypassed every hook.
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "court_award SET status = 'cancelled' WHERE court_award_id = " . $line);

        $this->assertSame('none', Regalia::access($maker, $recipient)['Level']);
        $this->assertSame('court_cancelled', $this->rowsFor($line)[0]['end_reason']);
        $this->assertSame([], Regalia::workFor($maker)['Assigned']);
    }

    public function testMarkDoneOnTheLastOpenPieceSetsRegaliaDone(): void
    {
        $recipient = $this->player();
        $officer = $this->officer();
        $maker = $this->player('maker');
        $line = $this->line($recipient);
        $this->save($officer, $line, $maker, ['belt', 'sash']);
        $ids = array_map('intval', array_column($this->rowsFor($line), 'assignment_id', 'garment'));
        [$belt, $sash] = [$ids['belt'], $ids['sash']];

        $this->assertSame(['Status' => 0], Regalia::markDone($maker, $belt));
        $this->assertSame(Court::REGALIA_ASSIGNED, $this->regaliaStatus($line));
        $this->assertSame(['sash'], $this->openFor($line));

        $this->assertSame(['Status' => 0], Regalia::markDone($maker, $sash));
        $this->assertSame(2, $this->regaliaStatus($line));
    }

    public function testMarkDoneWithoutACourtLineTouchesNoCourt(): void
    {
        $recipient = $this->player();
        $officer = $this->officer();
        $maker = $this->player('maker');
        $line = $this->line($recipient);
        $id = Regalia::assign($officer, $recipient, $maker, 'belt')['AssignmentId'];

        $this->assertSame(['Status' => 0], Regalia::markDone($maker, $id));
        $this->assertSame(0, $this->regaliaStatus($line));
    }

    public function testR4DeduplicatesPerSourceSoEndingOneCourtLineKeepsTheOthers(): void
    {
        $recipient = $this->player();
        $officer = $this->officer();
        $maker = $this->player('maker');
        $manual = Regalia::assign($officer, $recipient, $maker, 'belt');
        $this->assertSame(0, $manual['Status']);

        $first = $this->line($recipient);
        $second = $this->line($recipient);
        $this->assertSame('granted', $this->save($officer, $first, $maker, ['belt'])['Access']);
        $this->assertSame('granted', $this->save($officer, $second, $maker, ['belt'])['Access']);
        $this->assertSame(['belt'], $this->openFor($first));
        $this->assertSame(['belt'], $this->openFor($second));
        // The same source again is returned, not duplicated.
        $this->assertSame($manual, Regalia::assign($officer, $recipient, $maker, 'belt'));
        $this->assertSame((int) $this->rowsFor($first)[0]['assignment_id'], Regalia::assign($officer, $recipient, $maker, 'belt', $first)['AssignmentId']);
        // The maker is told once about the piece, not once per source.
        $this->assertSame(1, $this->fixture->count('notification', "mundane_id = {$maker}"));

        $this->assertTrue($this->court->removeAward($first));
        $this->assertSame(['belt'], $this->openFor($second));
        $this->assertTrue($this->court->skipAward($second));
        $this->assertSame([], $this->openFor($second));
        $this->assertSame(['belt'], Regalia::access($maker, $recipient)['Garments']);
        $this->assertNull($this->fixture->value('regalia_assignment', 'ended_at', 'assignment_id = ' . $manual['AssignmentId']));
    }

    public function testR5AssignRefusesTheActorAsMakerAMakerNotInGoodStandingAndAForeignCourtLine(): void
    {
        $recipient = $this->player();
        $other = $this->player('other');
        $officer = $this->officer();
        $maker = $this->player('maker');

        $this->assertSame(1, Regalia::assign($officer, $recipient, $officer, 'belt')['Status']);
        foreach ([[1, 0], [0, 1]] as [$penaltyBox, $suspended]) {
            $this->setStanding($maker, $penaltyBox, $suspended);
            $this->assertSame(1, Regalia::assign($officer, $recipient, $maker, 'belt')['Status']);
        }
        $this->setStanding($maker, 0, 0);

        $othersLine = $this->line($other);
        $this->assertSame(1, Regalia::assign($officer, $recipient, $maker, 'belt', $othersLine)['Status']);
        $this->assertSame(1, Regalia::assign($officer, $recipient, $maker, 'belt', 999999999)['Status']);
        $this->assertSame(0, $this->fixture->count('regalia_assignment', "mundane_id = {$recipient}"));

        $this->assertSame(0, Regalia::assign($officer, $recipient, $maker, 'belt', $this->line($recipient))['Status']);
    }

    public function testR5RenewRefusesWhenAnotherOpenRowHasTheSameKey(): void
    {
        $recipient = $this->player();
        $officer = $this->officer();
        $maker = $this->player('maker');
        $old = Regalia::assign($officer, $recipient, $maker, 'belt')['AssignmentId'];
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . 'regalia_assignment SET expires_at = NOW() - INTERVAL 1 DAY WHERE assignment_id = ' . $old);
        $fresh = Regalia::assign($officer, $recipient, $maker, 'belt')['AssignmentId'];
        $this->assertNotSame($old, $fresh);

        $this->assertSame(1, Regalia::renew($officer, $old)['Status']);
        $this->assertSame(['Status' => 0], Regalia::renew($officer, $fresh));
    }

    public function testCourtAwardRowsCarryGarmentsAndSuggestions(): void
    {
        $recipient = $this->player();
        $officer = $this->officer();
        $maker = $this->player('maker');
        $line = $this->line($recipient);
        $plain = $this->line($recipient);
        $this->save($officer, $line, $maker, ['head', 'belt']);

        $rows = array_column($this->court->getCourtAwards($this->courtId, $officer), null, 'CourtAwardId');
        $this->assertSame(['head', 'belt'], $rows[$line]['RegaliaGarments']);
        $this->assertSame([], $rows[$plain]['RegaliaGarments']);
        $this->assertIsArray($rows[$plain]['SuggestedGarments']);
    }

    /** One CourtAjax::update_award request, run in a child process (jsonOut exits). */
    private function endpoint(int $uid, array $post, bool $failRegaliaRead = false): array
    {
        $input = json_encode(['uid' => $uid, 'post' => $post, 'failRegaliaRead' => $failRegaliaRead], JSON_THROW_ON_ERROR);
        $driver = dirname(__DIR__) . '/Support/court_update_award_driver.php';
        $out = (string) shell_exec(PHP_BINARY . ' -d error_reporting=0 -d error_log=/dev/null ' . escapeshellarg($driver) . ' ' . escapeshellarg($input) . ' 2>/dev/null');
        $decoded = json_decode($out, true);
        $this->assertIsArray($decoded, 'driver printed: ' . $out);

        return $decoded;
    }

    public function testAPlannerSaveSurvivesAFailingRegaliaReadAndGrantsNothing(): void
    {
        $recipient = $this->player();
        $officer = $this->officer();
        $maker = $this->player('maker');
        $line = $this->line($recipient);
        $post = ['CourtAwardId' => (string) $line, 'Notes' => 'Kept despite regalia', 'RegaliaMakerId' => (string) $maker, 'RegaliaGarments' => 'belt'];

        $failed = $this->endpoint($officer, $post, true);

        $this->assertSame(0, $failed['status']);
        $this->assertSame('error', $failed['regalia_access']);
        $this->assertNotSame('', $failed['regalia_message']);
        $this->assertArrayNotHasKey('RegaliaMakerId', $failed);
        $this->assertArrayNotHasKey('regalia_pieces_access', $failed);
        $this->assertSame('Kept despite regalia', $this->fixture->value('court_award', 'notes', 'court_award_id = ' . $line));
        // The maker and pieces were left alone, so the next save sees the change.
        $this->assertSame(['MakerId' => 0, 'RecipientId' => $recipient, 'Garments' => []], Regalia::courtState($line));
        $this->assertSame([], $this->rowsFor($line));

        $again = $this->endpoint($officer, $post);
        $this->assertSame(0, $again['status']);
        $this->assertSame('granted', $again['regalia_access']);
        $this->assertSame(['belt' => 'open'], $again['regalia_pieces_access']);
        $this->assertSame(['belt'], $this->openFor($line));
    }

    public function testMarkDoneEndsThePieceFromEverySource(): void
    {
        $recipient = $this->player();
        $officer = $this->officer();
        $maker = $this->player('maker');
        $first = $this->line($recipient);
        $second = $this->line($recipient);
        $this->save($officer, $first, $maker, ['belt']);
        $this->save($officer, $second, $maker, ['belt', 'sash']);
        $manual = Regalia::assign($officer, $recipient, $maker, 'belt')['AssignmentId'];
        $expiredManual = Regalia::assign($officer, $recipient, $maker, 'hood')['AssignmentId'];
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . 'regalia_assignment SET expires_at = NOW() - INTERVAL 1 DAY WHERE assignment_id = ' . $expiredManual);

        $this->assertSame(['Status' => 0], Regalia::markDone($maker, $manual));

        // Every belt row ended as done; the sash and the other garment did not.
        $this->assertSame([], $this->openFor($first));
        $this->assertSame(['sash'], $this->openFor($second));
        $this->assertSame(0, $this->fixture->count('regalia_assignment', "mundane_id = {$recipient} AND garment = 'belt' AND ended_at IS NULL"));
        $this->assertSame(3, $this->fixture->count('regalia_assignment', "mundane_id = {$recipient} AND garment = 'belt' AND end_reason = 'done' AND ended_by = {$maker}"));
        $this->assertNull($this->fixture->value('regalia_assignment', 'ended_at', 'assignment_id = ' . $expiredManual));
        // The line with nothing left is done; the line still making a sash is not.
        $this->assertSame(2, $this->regaliaStatus($first));
        $this->assertSame(Court::REGALIA_ASSIGNED, $this->regaliaStatus($second));
        $this->assertSame(['sash'], Regalia::access($maker, $recipient)['Garments']);
        $this->assertSame(1, Regalia::markDone($maker, $manual)['Status']);
    }

    public function testAGrantThatFailsPartWayReportsWhatWasGiven(): void
    {
        $recipient = $this->player();
        $officer = $this->officer();
        $maker = $this->player('maker');
        $line = $this->line($recipient);
        $pdo = $this->fixture->pdo();
        $trigger = 'regalia_test_refuse_insert';
        $pdo->exec('DROP TRIGGER IF EXISTS ' . $trigger);
        $pdo->exec('CREATE TRIGGER ' . $trigger . ' BEFORE INSERT ON ' . DB_PREFIX . "regalia_assignment FOR EACH ROW
            BEGIN IF NEW.mundane_id = {$recipient} AND NEW.garment = 'surcoat' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused for the test'; END IF; END");
        $errorLog = ini_set('error_log', '/dev/null');
        set_error_handler(static fn (): bool => true, E_WARNING);
        try {
            $result = $this->save($officer, $line, $maker, ['belt', 'surcoat']);
        } finally {
            restore_error_handler();
            ini_set('error_log', (string) $errorLog);
            $pdo->exec('DROP TRIGGER IF EXISTS ' . $trigger);
        }

        $this->assertSame('partial', $result['Access']);
        $this->assertStringContainsString('given for Belt, but not for Surcoat', $result['Error']);
        $this->assertSame(['belt'], $this->openFor($line));
    }

    public function testCourtPieceAccessShowsEachTickedPieceAndHidesItFromTheRecipient(): void
    {
        $recipient = $this->player();
        $visitor = $this->player('visitor', $this->otherPark());
        $officer = $this->officer();
        $maker = $this->player('maker');
        $line = $this->line($recipient);
        $refused = $this->line($recipient);
        $foreign = $this->line($visitor);
        $plain = $this->line($recipient);
        $this->save($officer, $line, $maker, ['head', 'sash', 'belt']);
        // An officer cannot make themselves the maker, so this line grants nothing.
        $this->save($officer, $refused, $officer, ['belt']);
        // The officer has no authority over a visitor from another kingdom.
        $this->save($officer, $foreign, $maker, ['belt']);
        $ids = array_map('intval', array_column($this->rowsFor($line), 'assignment_id', 'garment'));
        Regalia::markDone($maker, $ids['sash']);
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . 'regalia_assignment SET expires_at = NOW() - INTERVAL 1 DAY WHERE assignment_id = ' . $ids['belt']);

        // Only lines whose recipient the viewer may assign for show their states.
        $this->assertSame([
            $line => ['head' => 'open', 'sash' => 'ended', 'belt' => 'expired'],
            $refused => ['belt' => 'none'],
        ], Regalia::courtPieceAccess($officer, [$line, $refused, $foreign, $plain]));
        // The recipient sees nothing about their own lines, nor does a court
        // editor without authority over the recipient, nor anyone logged out.
        $this->assertSame([], Regalia::courtPieceAccess($recipient, [$line, $refused, $foreign]));
        $this->assertSame([], Regalia::courtPieceAccess($visitor, [$line, $refused]));
        $this->assertSame([], Regalia::courtPieceAccess($maker, [$line, $refused, $foreign]));
        $this->assertSame([], Regalia::courtPieceAccess(0, [$line]));

        // A cancelled line reads as ended even before a hook ends its rows.
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "court_award SET status = 'cancelled' WHERE court_award_id = " . $line);
        $this->assertSame(['head' => 'ended', 'sash' => 'ended', 'belt' => 'ended'], Regalia::courtPieceAccess($officer, [$line])[$line]);
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "court_award SET status = 'planned' WHERE court_award_id = " . $line);

        // The planner's rows carry it, for the viewer.
        $rows = array_column($this->court->getCourtAwards($this->courtId, $officer), null, 'CourtAwardId');
        $this->assertEquals((object) ['head' => 'open', 'sash' => 'ended', 'belt' => 'expired'], $rows[$line]['RegaliaAccess']);
        $this->assertEquals((object) [], $rows[$plain]['RegaliaAccess']);
        $this->assertEquals((object) [], $rows[$foreign]['RegaliaAccess']);
        $mine = array_column($this->court->getCourtAwards($this->courtId, $recipient), null, 'CourtAwardId');
        $this->assertEquals((object) [], $mine[$line]['RegaliaAccess']);
    }

    public function testAGrantSaysWhichPiecesItGave(): void
    {
        $recipient = $this->player();
        $officer = $this->officer();
        $first = $this->player('first');
        $second = $this->player('second');
        $line = $this->line($recipient);

        $this->assertSame(['sash', 'belt'], $this->court->updateAwardWithRegalia($officer, $line, ['RegaliaMakerId' => $first], ['belt', 'sash'])['Granted']);
        // Newly ticked: only the new piece.
        $this->assertSame(['head'], $this->court->updateAwardWithRegalia($officer, $line, ['RegaliaMakerId' => $first], ['belt', 'sash', 'head'])['Granted']);
        // A new maker: every ticked piece.
        $this->assertSame(['head', 'sash', 'belt'], $this->court->updateAwardWithRegalia($officer, $line, ['RegaliaMakerId' => $second], ['belt', 'sash', 'head'])['Granted']);
        $this->assertArrayNotHasKey('Granted', $this->court->updateAwardWithRegalia($officer, $line, ['Notes' => 'x', 'RegaliaMakerId' => $second], ['belt', 'sash', 'head']));
    }

    public function testAConcurrentMakerChangeCannotLandBetweenThisSavesWriteAndItsGrants(): void
    {
        $recipient = $this->player();
        $officer = $this->officer();
        $mine = $this->player('mine');
        $theirs = $this->player('theirs');
        $line = $this->line($recipient);
        $pdo = $this->fixture->pdo();

        // Another save, on its own connection, setting a different maker. It waits
        // at most a second for this save's lock.
        $outcome = '';
        $otherSave = static function () use ($pdo, $line, $theirs, &$outcome): void {
            $pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
            try {
                $done = $pdo->exec('UPDATE ' . DB_PREFIX . "court_award SET regalia_maker_id = {$theirs}, row_version = row_version + 1 WHERE court_award_id = {$line}");
                $code = $done === false ? (int) ($pdo->errorInfo()[1] ?? 0) : 0;
            } catch (PDOException $e) {
                $code = (int) ($e->errorInfo[1] ?? 0);
            } finally {
                $pdo->exec('SET SESSION innodb_lock_wait_timeout = DEFAULT');
            }
            $outcome = $code === 0 ? 'landed' : ($code === 1205 ? 'blocked' : 'failed ' . $code);
        };
        // This save's connection runs the other save at the first statement after
        // its maker write: the moment a separate grant step would read the line.
        $db = new class (DB_HOSTNAME, DB_DATABASE, DB_USERNAME, DB_PASSWORD) extends YapoMysql {
            public ?Closure $afterMakerWrite = null;
            private bool $written = false;

            public function DataSet($sql)
            {
                $this->interleave((string) $sql);

                return parent::DataSet($sql);
            }

            public function ExecuteChecked($sql)
            {
                $this->interleave((string) $sql);

                return parent::ExecuteChecked($sql);
            }

            private function interleave(string $sql): void
            {
                if ($this->written && $this->afterMakerWrite !== null) {
                    $hook = $this->afterMakerWrite;
                    $this->afterMakerWrite = null;
                    $hook();
                }
                if (str_starts_with(ltrim($sql), 'UPDATE ' . DB_PREFIX . 'court_award SET') && str_contains($sql, 'regalia_maker_id')) {
                    $this->written = true;
                }
            }
        };
        $db->afterMakerWrite = $otherSave;
        $saved = $GLOBALS['DB'];
        $GLOBALS['DB'] = $db;
        try {
            $result = (new Court())->updateAwardWithRegalia($officer, $line, ['RegaliaMakerId' => $mine], ['belt', 'sash']);
        } finally {
            $GLOBALS['DB'] = $saved;
        }

        // The other save had to wait until this one finished, write and grants alike.
        $this->assertSame('blocked', $outcome);
        $this->assertSame('granted', $result['Access']);
        $this->assertSame([$mine, $mine], array_map('intval', array_column($this->rowsFor($line), 'maker_id')));

        // It then lands after this save, and the court backstop ends this save's
        // grants as the maker having changed.
        $otherSave();
        $this->assertSame('landed', $outcome);
        Regalia::syncCourtAward($line);
        $this->assertSame(2, $this->fixture->count('regalia_assignment', "court_award_id = {$line} AND maker_id = {$mine} AND end_reason = 'maker_changed'"));
    }

    public function testSuggestedGarmentsMatchWholeWordsOnly(): void
    {
        $this->assertSame([], Regalia::suggestGarments('Guildmaster of Reeves'));
        $this->assertSame([], Regalia::suggestGarments('Knighthood Candidate'));
        $this->assertSame([], Regalia::suggestGarments('Pageant Award'));
        $this->assertSame([], Regalia::suggestGarments('Crowning Glory'));
        $this->assertSame(['belt'], Regalia::suggestGarments('Squires of the Realm'));
        $this->assertSame(['belt'], Regalia::suggestGarments("Knight's Belt"));
        $this->assertSame(['sash'], Regalia::suggestGarments('Master of the Rose'));
        $this->assertSame(['head'], Regalia::suggestGarments('Crowns Champion'));
    }

    public function testSuggestedGarments(): void
    {
        $this->assertSame(['belt'], Regalia::suggestGarments('Knight of the Flame'));
        $this->assertSame(['belt'], Regalia::suggestGarments('SQUIRE'));
        $this->assertSame(['belt'], Regalia::suggestGarments('Man-at-Arms'));
        $this->assertSame(['belt'], Regalia::suggestGarments('Page'));
        $this->assertSame(['sash'], Regalia::suggestGarments('Paragon Bard'));
        $this->assertSame(['sash'], Regalia::suggestGarments('Master Rose'));
        $this->assertSame(['head'], Regalia::suggestGarments('Crown Prince'));
        $this->assertSame(['head'], Regalia::suggestGarments('Coronet'));
        $this->assertSame([], Regalia::suggestGarments('Crown Qualifier', false));
        $this->assertSame([], Regalia::suggestGarments('Order of the Rose'));
        $this->assertSame([], Regalia::suggestGarments(''));
    }
}

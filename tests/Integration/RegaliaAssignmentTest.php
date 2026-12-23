<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Regalia maker assignments (spec §7): one (recipient, maker, piece) that
 * lets the maker read that piece's fields and the style for all pieces, for
 * six months, until it is marked done, removed or expires. The recipient is
 * never told and never sees them.
 */
final class RegaliaAssignmentTest extends TestCase
{
    private RegaliaFixture $fixture;
    private int $park = 0;
    private int $kingdom = 0;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        unset($_SESSION['is_authorized_mundane_id']);
        Legend::clearMemo();
        $this->fixture = RegaliaFixture::create();
        $this->park = $this->fixture->firstParkId();
        $this->kingdom = $this->fixture->kingdomIdForPark($this->park);
    }

    protected function tearDown(): void
    {
        if (isset($this->fixture)) {
            $this->fixture->cleanup();
        }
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

    private function move(int $mundaneId, int $parkId, int $kingdomId): void
    {
        $this->fixture->pdo()->prepare('UPDATE ' . DB_PREFIX . 'mundane SET park_id = ?, kingdom_id = ? WHERE mundane_id = ?')
            ->execute([$parkId, $kingdomId, $mundaneId]);
    }

    private function otherPark(): int
    {
        $park = $this->fixture->parkOutsideKingdom($this->kingdom);
        if ($park <= 0) {
            $this->markTestSkipped('No park outside the first kingdom.');
        }

        return $park;
    }

    private function assign(int $uid, int $playerId, int $makerId, string $piece): int
    {
        $result = Regalia::assign($uid, $playerId, $makerId, $piece);
        $this->assertSame(0, $result['Status']);
        $this->assertGreaterThan(0, $result['AssignmentId']);

        return $result['AssignmentId'];
    }

    private function backdate(int $assignmentId): void
    {
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . 'regalia_assignment SET expires_at = NOW() - INTERVAL 1 DAY WHERE assignment_id = ' . $assignmentId);
    }

    /** @return array<string, mixed> */
    private function row(int $assignmentId): array
    {
        return $this->fixture->pdo()
            ->query('SELECT *, expires_at > NOW() + INTERVAL 5 MONTH AS fresh FROM ' . DB_PREFIX . 'regalia_assignment WHERE assignment_id = ' . $assignmentId)
            ->fetch(PDO::FETCH_ASSOC);
    }

    private function openCount(int $playerId): int
    {
        return $this->fixture->count('regalia_assignment', "mundane_id = {$playerId} AND ended_at IS NULL");
    }

    public function testAssignedBeltMakerSeesOnlyTheBeltAndStyleForAllPieces(): void
    {
        $me = $this->player();
        $this->assertSame(0, Regalia::save($me, $me, ['Fields' => [
            'belt_line' => '40', 'avoid_materials' => 'wool', 'chest' => '44',
        ]])['Status']);
        $officer = $this->officer();
        $maker = $this->player('maker', $this->otherPark());

        $this->assertSame('none', Regalia::access($maker, $me)['Level']);
        $id = $this->assign($officer, $me, $maker, 'belt');

        $row = $this->row($id);
        $this->assertSame($officer, (int) $row['created_by']);
        $this->assertSame(0, (int) $row['court_award_id']);
        $this->assertSame('1', (string) $row['fresh']);
        $this->assertNull($row['ended_at']);

        $access = Regalia::access($maker, $me);
        $this->assertSame('assigned', $access['Level']);
        $this->assertSame('assignment', $access['Via']);
        $this->assertSame(['belt'], $access['Pieces']);
        $this->assertFalse($access['CanEdit']);
        $this->assertFalse($access['CanAssign']);

        $view = Regalia::view($maker, $me);
        $this->assertSame(0, $view['Status']);
        $this->assertArrayHasKey('belt_line', $view['Values']);
        $this->assertArrayHasKey('avoid_materials', $view['Values']);
        $this->assertArrayNotHasKey('chest', $view['Values']);
    }

    public function testTwoPiecesGiveTheUnionAndRemovingOneLeavesTheOther(): void
    {
        $me = $this->player();
        $coordinator = $this->player('coord');
        $this->fixture->pdo()->prepare('INSERT INTO ' . DB_PREFIX . 'regalia_coordinator (kingdom_id, mundane_id, appointed_by) VALUES (?, ?, 0)')
            ->execute([$this->kingdom, $coordinator]);
        $maker = $this->player('maker');

        $belt = $this->assign($coordinator, $me, $maker, 'belt');
        $this->assign($coordinator, $me, $maker, 'sash');
        $this->assertSame(['sash', 'belt'], Regalia::access($maker, $me)['Pieces']);

        $this->assertSame(['Status' => 0], Regalia::remove($coordinator, $belt));
        $access = Regalia::access($maker, $me);
        $this->assertSame('assigned', $access['Level']);
        $this->assertSame(['sash'], $access['Pieces']);

        $row = $this->row($belt);
        $this->assertNotNull($row['ended_at']);
        $this->assertSame($coordinator, (int) $row['ended_by']);
        $this->assertSame('removed', $row['end_reason']);

        // An ended row stays ended.
        $this->assertSame(1, Regalia::remove($coordinator, $belt)['Status']);
        $this->assertSame(1, Regalia::renew($coordinator, $belt)['Status']);
        $this->assertSame(1, Regalia::markDone($maker, $belt)['Status']);
        $this->assertSame($coordinator, (int) $this->row($belt)['ended_by']);
    }

    public function testPickedAndAssignedMakerSeesEverything(): void
    {
        $me = $this->player();
        $maker = $this->player('maker');
        Regalia::addMaker($me, $maker);
        $this->assign($this->officer(), $me, $maker, 'belt');

        $access = Regalia::access($maker, $me);
        $this->assertSame('full', $access['Level']);
        $this->assertSame('maker', $access['Via']);
        $this->assertSame(array_keys(RegaliaCatalog::PIECES), $access['Pieces']);
    }

    public function testOnlyOfficersAndCoordinatorsOverTheRecipientAssign(): void
    {
        $me = $this->player();
        $maker = $this->player('maker');
        $stranger = $this->player('stranger');
        $picked = $this->player('picked');
        Regalia::addMaker($me, $picked);
        $officer = $this->officer();
        $coordinator = $this->player('coord');
        $this->fixture->pdo()->prepare('INSERT INTO ' . DB_PREFIX . 'regalia_coordinator (kingdom_id, mundane_id, appointed_by) VALUES (?, ?, 0)')
            ->execute([$this->kingdom, $coordinator]);
        $this->setStanding($coordinator, 0, 1);

        foreach ([$stranger, $picked, $me, $maker, $coordinator, 0] as $uid) {
            $this->assertSame(3, Regalia::assign($uid, $me, $maker, 'belt')['Status'], "uid {$uid}");
        }
        // An officer cannot assign on their own profile.
        $this->assertSame(3, Regalia::assign($officer, $officer, $maker, 'belt')['Status']);

        // Bad requests from someone who may assign.
        $legend = $this->player('legendmaker');
        $this->fixture->setLegend($legend, 2020);
        $this->assertSame(1, Regalia::assign($officer, $me, $me, 'belt')['Status']);
        $this->assertSame(1, Regalia::assign($officer, $me, $legend, 'belt')['Status']);
        $this->assertSame(1, Regalia::assign($officer, $me, 999999999, 'belt')['Status']);
        $this->assertSame(1, Regalia::assign($officer, $me, 0, 'belt')['Status']);
        $this->assertSame(1, Regalia::assign($officer, $me, $maker, 'surplice')['Status']);
        $this->assertSame(3, Regalia::assign($officer, 999999999, $maker, 'belt')['Status']);

        // A Legend takes no new assignments.
        $legendRecipient = $this->player('legendrecipient');
        $this->fixture->setLegend($legendRecipient, 2020);
        $this->assertSame(3, Regalia::assign($officer, $legendRecipient, $maker, 'belt')['Status']);

        $this->assertSame(0, $this->fixture->count('regalia_assignment', "mundane_id IN ({$me}, {$officer}, {$legendRecipient})"));
        $this->assertSame(0, $this->fixture->count('notification', "mundane_id = {$maker}"));
    }

    public function testMakerIsNotifiedOnceAndTheRecipientNever(): void
    {
        $me = $this->player();
        $persona = "Ælfrida O'Brien \"the Bold\" Ñuñez";
        $this->fixture->pdo()->prepare('UPDATE ' . DB_PREFIX . 'mundane SET persona = ? WHERE mundane_id = ?')->execute([$persona, $me]);
        $officer = $this->officer();
        $maker = $this->player('maker');

        $first = $this->assign($officer, $me, $maker, 'circlet');
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "regalia_assignment SET expires_at = '2030-01-02 03:04:05' WHERE assignment_id = {$first}");
        // The same open piece again: returned as it is, not extended, no second notice.
        $this->assertSame(['Status' => 0, 'AssignmentId' => $first], Regalia::assign($officer, $me, $maker, 'circlet'));
        $this->assertSame('2030-01-02 03:04:05', $this->row($first)['expires_at']);
        $this->assertSame(1, $this->openCount($me));

        $notices = $this->fixture->pdo()
            ->query('SELECT type, message, link FROM ' . DB_PREFIX . "notification WHERE mundane_id = {$maker}")
            ->fetchAll(PDO::FETCH_ASSOC);
        $this->assertSame([[
            'type' => 'regalia_assigned',
            'message' => "You've been asked to make regalia for {$persona}: Circlet. Please keep it a surprise.",
            'link' => UIR . 'Regalia/work',
        ]], $notices);
        $this->assertSame(0, $this->fixture->count('notification', "mundane_id = {$me}"));
    }

    public function testJobCarriesItsNameAndNoteAndRepeatingItTakesTheNewerNote(): void
    {
        $me = $this->player();
        $officer = $this->officer();
        $maker = $this->player('maker');
        $first = Regalia::assign($officer, $me, $maker, 'other', 'Lantern \u{1F3EE}', 'brass')['AssignmentId'];
        $this->assertSame($first, Regalia::assign($officer, $me, $maker, 'other', '', 'copper')['AssignmentId']);

        $list = Regalia::listForPlayer($officer, $me);
        $this->assertSame(['Lantern \u{1F3EE}', 'copper'], [$list[0]['Name'], $list[0]['Note']]);
        $this->assertSame('Lantern \u{1F3EE}', Regalia::workFor($maker)['Jobs'][0]['Name']);
        $this->assertSame(1, Regalia::assign($officer, $me, $maker, 'other', str_repeat('a', 61))['Status']);
        $this->assertSame(1, Regalia::assign($officer, $me, $maker, 'other', '', str_repeat('a', 501))['Status']);
    }

    public function testMarkingOneJobDoneLeavesAnotherJobForTheSamePiece(): void
    {
        $me = $this->player();
        $officer = $this->officer();
        $maker = $this->player('maker');
        $line = $this->fixture->addCourtLine($this->fixture->addCourt($this->kingdom, $this->park), $me);
        $item = $this->fixture->addItem($line, 'sash', ['maker_id' => $maker, 'status' => Court::REGALIA_ASSIGNED]);
        $this->assertSame(0, RegaliaCourt::send($officer, $item, $maker, 'sash')['Status']);
        $first = (int) $this->fixture->value('regalia_assignment', 'assignment_id', "item_id = {$item}");
        $second = $this->assign($officer, $me, $maker, 'sash');
        $this->assertNotSame($first, $second);

        $this->assertSame(['Status' => 0], Regalia::markDone($maker, $second));

        $this->assertNull($this->row($first)['ended_at']);
        $this->assertSame(['sash'], Regalia::access($maker, $me)['Pieces']);
    }

    public function testExpiredAssignmentGivesNothingAndOnlyAnOfficerRenews(): void
    {
        $me = $this->player();
        Regalia::save($me, $me, ['Fields' => ['belt_line' => '40']]);
        $officer = $this->officer();
        $maker = $this->player('maker');
        $id = $this->assign($officer, $me, $maker, 'belt');
        $this->assertCount(1, Regalia::workFor($maker)['Jobs']);

        $this->backdate($id);

        $this->assertSame('none', Regalia::access($maker, $me)['Level']);
        $this->assertSame(3, Regalia::view($maker, $me)['Status']);
        $this->assertSame([], Regalia::workFor($maker)['Jobs']);
        $list = Regalia::listForPlayer($officer, $me);
        $this->assertCount(1, $list);
        $this->assertSame($id, $list[0]['AssignmentId']);
        $this->assertTrue($list[0]['Expired']);

        $this->assertSame(3, Regalia::renew($maker, $id)['Status']);
        $this->assertSame('none', Regalia::access($maker, $me)['Level']);

        $this->assertSame(['Status' => 0], Regalia::renew($officer, $id));
        $this->assertSame('1', (string) $this->row($id)['fresh']);
        $this->assertSame('assigned', Regalia::access($maker, $me)['Level']);
        $this->assertFalse(Regalia::listForPlayer($officer, $me)[0]['Expired']);
        $this->assertCount(1, Regalia::workFor($maker)['Jobs']);
    }

    public function testOnlyTheMakerMarksDone(): void
    {
        $me = $this->player();
        $officer = $this->officer();
        $maker = $this->player('maker');
        $stranger = $this->player('stranger');
        $id = $this->assign($officer, $me, $maker, 'sash');

        foreach ([$officer, $me, $stranger, 0] as $uid) {
            $this->assertSame(3, Regalia::markDone($uid, $id)['Status'], "uid {$uid}");
        }
        $this->assertSame(3, Regalia::markDone($maker, 999999999)['Status']);
        $this->assertNull($this->row($id)['ended_at']);

        $this->assertSame(['Status' => 0], Regalia::markDone($maker, $id));
        $row = $this->row($id);
        $this->assertNotNull($row['ended_at']);
        $this->assertSame($maker, (int) $row['ended_by']);
        $this->assertSame('done', $row['end_reason']);
        $this->assertSame('none', Regalia::access($maker, $me)['Level']);
        $this->assertSame([], Regalia::workFor($maker)['Jobs']);
        $this->assertSame([], Regalia::listForPlayer($officer, $me));
    }

    public function testRenewAndRemoveNeedAuthorityOverTheRecipient(): void
    {
        $me = $this->player();
        $officer = $this->officer();
        $maker = $this->player('maker');
        $stranger = $this->player('stranger');
        $id = $this->assign($officer, $me, $maker, 'sash');

        foreach ([$maker, $me, $stranger, 0] as $uid) {
            $this->assertSame(3, Regalia::renew($uid, $id)['Status'], "uid {$uid}");
            $this->assertSame(3, Regalia::remove($uid, $id)['Status'], "uid {$uid}");
        }
        $this->assertSame(3, Regalia::renew($officer, 999999999)['Status']);
        $this->assertSame(3, Regalia::remove($officer, 999999999)['Status']);
        $this->assertNull($this->row($id)['ended_at']);
    }

    public function testRecipientNeverSeesAssignmentsEvenAsAnOfficer(): void
    {
        $recipient = $this->officer();
        $otherOfficer = $this->officer();
        $maker = $this->player('maker');
        $this->assign($otherOfficer, $recipient, $maker, 'belt');

        $this->assertSame([], Regalia::listForPlayer($recipient, $recipient));
        $this->assertSame('owner', Regalia::access($recipient, $recipient)['Level']);
        $this->assertSame(0, $this->fixture->count('notification', "mundane_id = {$recipient}"));
        $this->assertCount(1, Regalia::listForPlayer($otherOfficer, $recipient));
    }

    public function testListForPlayerIsForOfficersAndCoordinatorsOnly(): void
    {
        $me = $this->player();
        $officer = $this->officer();
        $maker = $this->player('maker');
        $stranger = $this->player('stranger');
        $id = $this->assign($officer, $me, $maker, 'cloak');

        foreach ([$maker, $stranger, $me, 0] as $uid) {
            $this->assertSame([], Regalia::listForPlayer($uid, $me), "uid {$uid}");
        }
        $list = Regalia::listForPlayer($officer, $me);
        $this->assertCount(1, $list);
        $this->assertSame($id, $list[0]['AssignmentId']);
        $this->assertSame($maker, $list[0]['MakerId']);
        $this->assertNotSame('', $list[0]['MakerPersona']);
        $this->assertSame('cloak', $list[0]['Piece']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $list[0]['ExpiresAt']);
        $this->assertFalse($list[0]['Expired']);
    }

    public function testPlayerWhoMovesKingdomKeepsTheOpenAssignment(): void
    {
        $me = $this->player();
        $officer = $this->officer();
        $maker = $this->player('maker');
        $this->assign($officer, $me, $maker, 'belt');

        $other = $this->otherPark();
        $this->move($me, $other, $this->fixture->kingdomIdForPark($other));

        $access = Regalia::access($maker, $me);
        $this->assertSame('assigned', $access['Level']);
        $this->assertSame(['belt'], $access['Pieces']);
        $this->assertCount(1, Regalia::workFor($maker)['Jobs']);
        // The old park's officer no longer has authority over the player.
        $this->assertSame([], Regalia::listForPlayer($officer, $me));
    }

    public function testSuspendedOrPenaltyBoxedMakerGetsNothing(): void
    {
        $me = $this->player();
        $picker = $this->player('picker');
        $maker = $this->player('maker');
        Regalia::addMaker($picker, $maker);
        $this->assign($this->officer(), $me, $maker, 'belt');

        foreach ([[1, 0], [0, 1]] as [$penaltyBox, $suspended]) {
            $this->setStanding($maker, $penaltyBox, $suspended);
            $this->assertSame('none', Regalia::access($maker, $me)['Level']);
            $this->assertSame(3, Regalia::view($maker, $me)['Status']);
            $this->assertSame(['Jobs' => [], 'PickedBy' => []], Regalia::workFor($maker));
            $this->setStanding($maker, 0, 0);
            $this->assertSame('assigned', Regalia::access($maker, $me)['Level']);
        }
    }

    public function testWorkForListsOpenAssignmentsAndPicksAndHidesLegends(): void
    {
        $maker = $this->player('maker');
        $officer = $this->officer();
        $recipient = $this->player('recipient');
        $done = $this->player('done');
        $legend = $this->player('legend');
        $picker = $this->player('picker');
        $legendPicker = $this->player('legendpicker');

        $open = $this->assign($officer, $recipient, $maker, 'hood');
        Regalia::markDone($maker, $this->assign($officer, $done, $maker, 'belt'));
        $this->assign($officer, $legend, $maker, 'sash');
        $this->fixture->setLegend($legend, 2020);
        Regalia::addMaker($picker, $maker);
        Regalia::addMaker($legendPicker, $maker);
        $this->fixture->setLegend($legendPicker, 2020);

        $work = Regalia::workFor($maker);
        $this->assertCount(1, $work['Jobs']);
        $this->assertSame($open, $work['Jobs'][0]['AssignmentId']);
        $this->assertSame($recipient, $work['Jobs'][0]['MundaneId']);
        $this->assertNotSame('', $work['Jobs'][0]['Persona']);
        $this->assertSame('hood', $work['Jobs'][0]['Piece']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} /', $work['Jobs'][0]['ExpiresAt']);
        $this->assertCount(1, $work['PickedBy']);
        $this->assertSame($picker, $work['PickedBy'][0]['MundaneId']);
        $this->assertNotSame('', $work['PickedBy'][0]['Persona']);

        $this->assertSame(['Jobs' => [], 'PickedBy' => []], Regalia::workFor(0));
        $this->assertSame('none', Regalia::access($maker, $legend)['Level']);
    }
}

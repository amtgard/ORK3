<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'model/model.Regalia.php';
require_once DIR_UI . 'controller/controller.Regalia.php';

/**
 * Regalia jobs: sending a court item to its maker, everything that ends a job,
 * the maker's own actions, jobs made for oneself, and what a recipient must
 * never be able to tell. Items themselves are in CourtRegaliaItemTest.
 */
final class RegaliaJobTest extends TestCase
{
    private RegaliaFixture $fixture;
    private Court $court;
    private int $park = 0;
    private int $kingdom = 0;
    private int $courtId = 0;
    private int $officer = 0;
    private int $maker = 0;
    private int $wearer = 0;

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
        $this->officer = $this->standing($this->fixture->addParkOfficer($this->park));
        $this->maker = $this->player('maker');
        $this->wearer = $this->player();
    }

    protected function tearDown(): void
    {
        if (isset($this->fixture)) {
            $this->fixture->cleanup();
        }
    }

    private function standing(int $id, int $penaltyBox = 0, int $suspended = 0): int
    {
        $this->set('mundane', "mundane_id = {$id}", "penalty_box = {$penaltyBox}, suspended = {$suspended}");

        return $id;
    }

    private function player(string $suffix = 'wearer'): int
    {
        return $this->standing($this->fixture->addPlayer($this->park, $suffix)['mundane_id']);
    }

    private function set(string $table, string $where, string $sets): void
    {
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "{$table} SET {$sets} WHERE {$where}");
    }

    private function line(int $recipient = 0): int
    {
        return $this->fixture->addCourtLine($this->courtId, $recipient ?: $this->wearer);
    }

    /** An Assigned item on a line of its own. @return array{int, int} line, item */
    private function item(string $piece = 'belt', int $maker = 0, int $recipient = 0): array
    {
        $line = $this->line($recipient);
        $maker = $maker ?: $this->maker;
        // The line's columns match its one item, as every write leaves them.
        $this->set('court_award', "court_award_id = {$line}", "regalia_maker_id = {$maker}, regalia_status = " . Court::REGALIA_ASSIGNED);

        return [$line, $this->fixture->addItem($line, $piece, ['maker_id' => $maker, 'status' => Court::REGALIA_ASSIGNED])];
    }

    /** item(), sent by the officer. @return array{int, int, int} line, item, job */
    private function sent(string $piece = 'belt', int $maker = 0): array
    {
        [$line, $item] = $this->item($piece, $maker);
        $this->assertSame(0, RegaliaCourt::send($this->officer, $item, $maker ?: $this->maker, $piece)['Status']);

        return [$line, $item, $this->jobOf($item)];
    }

    private function jobOf(int $item): int
    {
        return (int) $this->fixture->value('regalia_assignment', 'assignment_id', "item_id = {$item} ORDER BY assignment_id DESC");
    }

    /** @return array<string, mixed> */
    private function job(int $id): array
    {
        return $this->fixture->pdo()->query('SELECT * FROM ' . DB_PREFIX . "regalia_assignment WHERE assignment_id = {$id}")->fetch(PDO::FETCH_ASSOC);
    }

    private function version(int $line): int
    {
        return (int) $this->fixture->value('court_award', 'row_version', "court_award_id = {$line}");
    }

    /** @return array{int, int} maker, status */
    private function itemRow(int $item): array
    {
        return array_map('intval', $this->fixture->pdo()->query('SELECT maker_id, status FROM ' . DB_PREFIX . "court_regalia_item WHERE item_id = {$item}")->fetch(PDO::FETCH_NUM));
    }

    private function persona(int $id): string
    {
        return (string) $this->fixture->value('mundane', 'persona', "mundane_id = {$id}");
    }

    /** @return list<array{type: string, message: string, link: string}> oldest first */
    private function notices(int $id): array
    {
        return $this->fixture->pdo()->query('SELECT type, message, link FROM ' . DB_PREFIX . "notification WHERE mundane_id = {$id} ORDER BY notification_id")->fetchAll(PDO::FETCH_ASSOC);
    }

    private function save(int $id, array $fields): array
    {
        $saved = Regalia::save($id, $id, ['Fields' => $fields]);
        $this->assertSame(0, $saved['Status'], (string) json_encode($saved));

        return $saved;
    }

    // ---- Sending -----------------------------------------------------------

    public function testSendingGivesTheMakerThatPieceForSixMonthsAndTellsThem(): void
    {
        $this->save($this->wearer, ['head' => '22', 'hood_drape' => '30', 'chest' => '40', 'sash_loop' => '60']);
        $ka = $this->fixture->pdo()->query('SELECT kingdomaward_id, name FROM ' . DB_PREFIX . "kingdomaward WHERE kingdom_id = {$this->kingdom} AND name <> '' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $this->set('court', "court_id = {$this->courtId}", "court_date = '2027-03-14', name = 'Spring Crown Court'");
        [$line, $item] = $this->item('hood');
        $this->set('court_award', "court_award_id = {$line}", 'kingdomaward_id = ' . (int) $ka['kingdomaward_id']);
        $stamp = $this->court->getCourtState($this->courtId)['version'];
        $version = $this->version($line);

        $sent = RegaliaCourt::send($this->officer, $item, $this->maker, 'hood');

        $this->assertSame(0, $sent['Status']);
        $this->assertStringContainsString($this->persona($this->maker) . ' can see these sizes until ', $sent['Message']);
        $this->assertSame(['open', substr((string) $this->job($this->jobOf($item))['expires_at'], 0, 10)], [
            $sent['Regalia']['Items'][0]['Sent'], $sent['Regalia']['Items'][0]['SentUntil'],
        ]);
        $this->assertSame([[
            'type' => 'regalia_assigned',
            'message' => "You've been asked to make regalia for {$this->persona($this->wearer)}: Hood ({$ka['name']}, Spring Crown Court, Mar 14). Please keep it a surprise.",
            'link' => UIR . 'Regalia/work',
        ]], $this->notices($this->maker));
        $this->assertSame([], $this->notices($this->wearer));

        $view = Regalia::view($this->maker, $this->wearer);
        $this->assertSame(['assigned', ['hood']], [$view['Access']['Level'], $view['Access']['Pieces']]);
        $this->assertSame(RegaliaCatalog::fieldsFor(['hood']), $view['VisibleKeys']);
        $this->assertSame(['head', 'hood_drape'], array_keys($view['Values']), 'never the chest or the sash');

        // Unsaved notes on the line must not go stale, but a peer's planner must notice.
        $this->assertSame($version, $this->version($line));
        $this->assertNotSame($stamp, $this->court->getCourtState($this->courtId)['version']);
    }

    public function testASashJobNeverShowsTheChest(): void
    {
        $this->save($this->wearer, ['chest' => '40', 'sash_loop' => '60']);
        $this->sent('sash');

        $this->assertSame(['sash_loop'], array_keys(Regalia::view($this->maker, $this->wearer)['Values']));
    }

    public function testSendingAgainExtendsWithoutANotice(): void
    {
        [, $item, $job] = $this->sent();
        foreach (['1 DAY', '-1 DAY'] as $left) {
            $this->set('regalia_assignment', "assignment_id = {$job}", "expires_at = NOW() + INTERVAL {$left}");
            $this->assertSame(0, RegaliaCourt::send($this->officer, $item, $this->maker, 'belt')['Status']);
            $this->assertSame(1, $this->fixture->count('regalia_assignment', "assignment_id = {$job} AND expires_at > NOW() + INTERVAL 5 MONTH"));
        }
        $this->assertSame(1, $this->fixture->count('regalia_assignment', "item_id = {$item}"));
        $this->assertCount(1, $this->notices($this->maker));

        // Stopped, it is sent anew.
        $stamp = $this->court->getCourtState($this->courtId)['version'];
        $this->assertSame('ended', RegaliaCourt::stopSharing($this->officer, $item)['Regalia']['Items'][0]['Sent']);
        $this->assertNotSame($stamp, $this->court->getCourtState($this->courtId)['version']);
        RegaliaCourt::send($this->officer, $item, $this->maker, 'belt');
        $this->assertCount(2, $this->notices($this->maker));
    }

    public function testEachRefusalGrantsNothing(): void
    {
        [$line, $item] = $this->item();
        $other = $this->player('other');
        $refused = function (int $status, int $uid, int $item, int $maker, string $piece, string $why): void {
            $reply = RegaliaCourt::send($uid, $item, $maker, $piece);
            $this->assertSame($status, $reply['Status'], $why);
            $this->assertNotSame('', $reply['Error'], $why);
        };
        $refused(9, $this->officer, $item, $other, 'belt', 'the maker changed');
        $refused(9, $this->officer, $item, $this->maker, 'sash', 'the piece changed');
        foreach ([$this->maker, $this->wearer, 0] as $uid) {
            $refused(3, $uid, $item, $this->maker, 'belt', 'no authority');
        }
        $refused(3, $this->officer, 2000000000, $this->maker, 'belt', 'no item');

        foreach ([[1, 0], [0, 1]] as $standing) {
            $this->standing($this->maker, ...$standing);
            $refused(1, $this->officer, $item, $this->maker, 'belt', 'not in good standing');
        }
        $this->standing($this->maker);
        foreach ([$this->maker, $this->wearer] as $legend) {
            $this->fixture->setLegend($legend, 2020);
            Legend::clearMemo();
            $refused(1, $this->officer, $item, $this->maker, 'belt', 'a Legend');
            $this->fixture->setLegend($legend, 0, false);
            Legend::clearMemo();
        }
        foreach ([Court::REGALIA_COMPLETE, Court::REGALIA_NOT_NEEDED] as $status) {
            $this->set('court_regalia_item', "item_id = {$item}", "status = {$status}");
            $refused(1, $this->officer, $item, $this->maker, 'belt', "status {$status}");
        }
        $this->set('court_regalia_item', "item_id = {$item}", 'status = 1');
        $this->set('court_award', "court_award_id = {$line}", "status = 'cancelled'");
        $refused(1, $this->officer, $item, $this->maker, 'belt', 'skipped');

        [, $own] = $this->item('belt', $this->wearer);
        $refused(1, $this->officer, $own, $this->wearer, 'belt', 'their own maker');
        [, $unnamed] = $this->item('other');
        $refused(1, $this->officer, $unnamed, $this->maker, 'other', 'unnamed');
        $noMaker = $this->fixture->addItem($line, 'favor');
        $refused(1, $this->officer, $noMaker, 0, 'favor', 'no maker');

        $this->assertSame(0, $this->fixture->count('regalia_assignment', "mundane_id = {$this->wearer}"));
        $this->assertSame([], $this->notices($this->maker));
    }

    public function testACoordinatorSendsWithoutCourtAuthority(): void
    {
        $coordinator = $this->player('coord');
        $this->fixture->pdo()->exec('INSERT INTO ' . DB_PREFIX . "regalia_coordinator (kingdom_id, mundane_id, appointed_by) VALUES ({$this->kingdom}, {$coordinator}, 0)");
        [, $item] = $this->item();

        $this->assertSame(0, RegaliaCourt::send($coordinator, $item, $this->maker, 'belt')['Status']);
        $this->assertSame(3, RegaliaCourt::stopSharing($this->maker, $item)['Status']);
        $this->assertSame(0, RegaliaCourt::stopSharing($coordinator, $item)['Status']);
    }

    // ---- The end of a job --------------------------------------------------

    /** @return iterable<string, array{string, string}> */
    public static function endings(): iterable
    {
        yield 'maker changed' => ['maker', 'maker_changed'];
        yield 'maker cleared' => ['nomaker', 'maker_changed'];
        yield 'piece changed' => ['piece', 'piece_changed'];
        yield 'item removed' => ['remove', 'item_removed'];
        yield 'item complete' => ['complete', 'done'];
        yield 'item not needed' => ['notneeded', 'not_needed'];
        yield 'maker done' => ['done', 'done'];
        yield 'stop sharing' => ['stop', 'removed'];
        yield 'removed from the sheet' => ['removejob', 'removed'];
        yield 'maker declines' => ['decline', 'declined'];
        yield 'line skipped' => ['skip', 'court_cancelled'];
        yield 'line set to cancelled' => ['cancel', 'court_cancelled'];
        yield 'court closed unresolved' => ['unresolved', 'court_cancelled'];
        yield 'line removed or passed to local' => ['removeline', 'court_removed'];
        yield 'recipient becomes a Legend' => ['legendwearer', 'legend'];
        yield 'maker becomes a Legend' => ['legendmaker', 'legend'];
    }

    #[DataProvider('endings')]
    public function testEveryEndOfAccess(string $event, string $reason): void
    {
        [$line, $item, $job] = $this->sent();
        $v = $this->version($line);
        match ($event) {
            'maker' => RegaliaCourt::updateItem($this->officer, $item, ['MakerId' => $this->player('new')], $v),
            'nomaker' => RegaliaCourt::updateItem($this->officer, $item, ['MakerId' => 0], $v),
            'piece' => RegaliaCourt::updateItem($this->officer, $item, ['Piece' => 'sash'], $v),
            'remove' => RegaliaCourt::removeItem($this->officer, $item, $v),
            'complete' => RegaliaCourt::updateItem($this->officer, $item, ['Status' => 2], $v),
            'notneeded' => RegaliaCourt::setLineStatus($this->officer, $line, 5, $v),
            'done' => Regalia::markDone($this->maker, $job),
            'stop' => RegaliaCourt::stopSharing($this->officer, $item),
            'removejob' => Regalia::remove($this->officer, $job),
            'decline' => Regalia::decline($this->maker, $job),
            'skip' => $this->court->skipAward($line),
            'cancel' => $this->court->setAwardStatus($line, 'cancelled'),
            'unresolved' => $this->court->cancelUnresolved($this->courtId),
            'removeline' => $this->court->removeAward($line),
            'legendwearer' => Legend::convert($this->fixture->addKingdomOfficer($this->kingdom, $this->park), $this->wearer, 2020),
            'legendmaker' => Legend::convert($this->fixture->addKingdomOfficer($this->kingdom, $this->park), $this->maker, 2020),
        };

        // Read before access(), which would end a stale job by itself.
        $row = $this->job($job);
        $this->assertNotNull($row['ended_at']);
        $this->assertSame($reason, $row['end_reason']);
        $this->assertSame('none', Regalia::access($this->maker, $this->wearer)['Level']);
        $this->assertSame([], Regalia::workFor($this->maker)['Jobs']);
    }

    public function testNotingALabelMovingGrantingAndFinalizingChangeNothing(): void
    {
        [$line, $item, $job] = $this->sent();
        $before = $this->job($job);

        $changed = RegaliaCourt::updateItem($this->officer, $item, ['Notes' => 'brass buckle'], 0);
        $this->assertSame('', $changed['Message']);
        $this->assertSame(['ok' => true], $this->court->moveAward($line, $this->fixture->addCourt($this->kingdom, $this->park)));
        $this->set('court_award', "court_award_id = {$line}", "status = 'staged'");
        $this->assertTrue($this->court->claimStagedForGrant($line));
        $this->set('court', "court_id = {$this->courtId}", "status = 'complete'");
        RegaliaCourt::syncLines([$line]);

        $this->assertSame(['belt'], Regalia::access($this->maker, $this->wearer)['Pieces']);
        $this->assertSame($before, $this->job($job));
        $this->assertSame('brass buckle', Regalia::workFor($this->maker)['Jobs'][0]['Note']);
    }

    public function testChangingTheMakerSaysWhoLostTheSizesAndPuttingThemBackRestoresNothing(): void
    {
        [, $item] = $this->sent();
        $next = $this->player('next');

        $changed = RegaliaCourt::updateItem($this->officer, $item, ['MakerId' => $next], 0);
        $this->assertSame("{$this->persona($this->maker)} can no longer see these sizes. Send it to {$this->persona($next)} when ready.", $changed['Message']);
        $this->assertSame('none', $changed['Regalia']['Items'][0]['Sent']);

        $back = RegaliaCourt::updateItem($this->officer, $item, ['MakerId' => $this->maker], 1);
        $this->assertSame(['', 'ended'], [$back['Message'], $back['Regalia']['Items'][0]['Sent']]);
        $this->assertSame('none', Regalia::access($this->maker, $this->wearer)['Level']);
    }

    public function testFinishingOneOfTwoSashesLeavesTheOther(): void
    {
        [$first, , $job] = $this->sent('sash');
        [$second, $other, $kept] = $this->sent('sash');

        $this->assertSame(['Status' => 0], Regalia::markDone($this->maker, $job));

        $this->assertNull($this->job($kept)['ended_at']);
        $this->assertSame([[1, 0], $this->maker], [[$this->version($first), $this->version($second)], $this->itemRow($other)[0]]);
        $this->assertSame(['sash'], Regalia::access($this->maker, $this->wearer)['Pieces']);
        $this->assertSame(Court::REGALIA_COMPLETE, (int) $this->fixture->value('court_award', 'regalia_status', "court_award_id = {$first}"));
    }

    /** A court change that ran no hook, or a row from before items, must not leave access open. */
    public function testAccessEndsAStaleJobByItself(): void
    {
        foreach (["maker_id = {$this->officer}" => 'maker_changed', "piece = 'sash'" => 'piece_changed', 'status = 2' => 'done', 'status = 5' => 'not_needed'] as $sets => $reason) {
            [, $item, $job] = $this->sent();
            $this->set('court_regalia_item', "item_id = {$item}", $sets);
            $this->assertSame('none', Regalia::access($this->maker, $this->wearer)['Level']);
            $this->assertSame($reason, $this->job($job)['end_reason']);
        }
        [, , $job] = $this->sent();
        $this->set('regalia_assignment', "assignment_id = {$job}", 'item_id = 0');
        $this->assertSame([], Regalia::jobsFor($this->maker, $this->wearer));
        $this->assertSame('item_removed', $this->job($job)['end_reason']);

        // Nor may the maker finish an item that has since gone to somebody else.
        [$line, $item, $job] = $this->sent();
        $this->set('court_regalia_item', "item_id = {$item}", "maker_id = {$this->officer}");
        $this->assertSame(1, Regalia::markDone($this->maker, $job)['Status']);
        $this->assertSame([[$this->officer, 1], 0], [$this->itemRow($item), $this->version($line)]);
    }

    // ---- The maker ---------------------------------------------------------

    public function testAnExpiredJobCanNoLongerBeActedOn(): void
    {
        [, $item, $job] = $this->sent();
        $this->set('regalia_assignment', "assignment_id = {$job}", 'expires_at = NOW() - INTERVAL 1 DAY');

        foreach (['started', 'markDone', 'decline'] as $action) {
            $this->assertSame('That assignment has already ended.', Regalia::{$action}($this->maker, $job)['Error'], $action);
        }
        $this->assertSame([$this->maker, Court::REGALIA_ASSIGNED], $this->itemRow($item));
    }

    public function testAJobSaysWhatItIsForAndTracksItsItem(): void
    {
        $this->set('court', "court_id = {$this->courtId}", "court_date = '2027-03-14'");
        [$line, $item, $job] = $this->sent('hood');
        $manual = Regalia::assign($this->officer, $this->wearer, $this->maker, 'favor', '', 'blue')['AssignmentId'];

        $jobs = Regalia::workFor($this->maker)['Jobs'];
        $this->assertSame([$job, $manual], array_column($jobs, 'AssignmentId'), 'dated courts first');
        $this->assertSame(
            ['AssignmentId', 'MundaneId', 'Persona', 'Piece', 'Name', 'Note', 'AwardName', 'CourtName', 'CourtDate', 'Status', 'Readiness', 'SizesChanged', 'ExpiresAt', 'AskedAt', 'IsSelf', 'KeepsAccess'],
            array_keys($jobs[0])
        );
        $this->assertSame(['Legend Fixture Court', '2027-03-14', 1, ['Head', 'Shoulder to shoulder over the head']], [
            $jobs[0]['CourtName'], $jobs[0]['CourtDate'], $jobs[0]['Status'], $jobs[0]['Readiness']['Missing'],
        ]);
        $this->assertSame(['', '', '', null, 'blue', 'fits_anyone'], [
            $jobs[1]['AwardName'], $jobs[1]['CourtName'], $jobs[1]['CourtDate'], $jobs[1]['Status'], $jobs[1]['Note'], $jobs[1]['Readiness']['State'],
        ]);

        $this->assertSame(['Status' => 0], Regalia::started($this->maker, $job));
        $this->assertSame([[$this->maker, Court::REGALIA_IN_PROGRESS], 1], [$this->itemRow($item), $this->version($line)]);
        $this->assertNull($this->job($job)['ended_at']);
        $this->assertSame(1, Regalia::started($this->maker, $manual)['Status']);
        foreach ([$this->officer, $this->wearer, 0] as $uid) {
            foreach (['started', 'markDone', 'decline', 'askOfficer'] as $action) {
                $this->assertSame(3, Regalia::$action($uid, $job)['Status'], $action);
            }
        }
        $this->assertSame(['Status' => 0], Regalia::markDone($this->maker, $manual));
        $this->assertSame(1, Regalia::markDone($this->maker, $manual)['Status']);
        $this->assertSame(1, $this->version($line));
    }

    public function testDecliningHandsItBackAndTellsTheSender(): void
    {
        [$line, $item, $job] = $this->sent('hood');

        $this->assertSame(['Status' => 0], Regalia::decline($this->maker, $job));

        $this->assertSame([[0, Court::REGALIA_PENDING], 1], [$this->itemRow($item), $this->version($line)]);
        $this->assertSame([[
            'type' => 'regalia_declined',
            'message' => "{$this->persona($this->maker)} cannot make {$this->persona($this->wearer)}'s hood. It needs another maker.",
            'link' => UIR . 'Court/detail/' . $this->courtId,
        ]], $this->notices($this->officer));
        $this->assertSame([], $this->notices($this->wearer));

        // A manual job's sender is sent to the sheet; one who left office is not told.
        $manual = Regalia::assign($this->officer, $this->wearer, $this->maker, 'other', 'Big Lamp')['AssignmentId'];
        $second = Regalia::assign($this->officer, $this->wearer, $this->maker, 'belt')['AssignmentId'];
        Regalia::decline($this->maker, $manual);
        $notice = $this->notices($this->officer)[1];
        $this->assertStringContainsString("'s Big Lamp. ", $notice['message']);
        $this->assertSame(UIR . 'Regalia/profile/' . $this->wearer, $notice['link']);
        $this->leaveOffice($this->officer);
        $this->assertSame(['Status' => 0], Regalia::decline($this->maker, $second));
        $this->assertCount(2, $this->notices($this->officer));
    }

    private function leaveOffice(int $officer): void
    {
        $this->fixture->pdo()->exec('DELETE FROM ' . DB_PREFIX . "authorization WHERE mundane_id = {$officer}");
    }

    public function testAskingTheOfficerOncePerJob(): void
    {
        $this->save($this->wearer, ['hood_drape' => '30']);
        [, , $job] = $this->sent('hood');

        $this->assertSame(['Status' => 0], Regalia::askOfficer($this->maker, $job));
        $wearer = $this->persona($this->wearer);
        $this->assertSame([[
            'type' => 'regalia_ask',
            'message' => "{$this->persona($this->maker)} needs sizes to make {$wearer}'s hood: Head. Please do not tell {$wearer} what it is for.",
            'link' => UIR . 'Court/detail/' . $this->courtId,
        ]], $this->notices($this->officer));
        $this->assertNotNull(Regalia::workFor($this->maker)['Jobs'][0]['AskedAt']);
        $this->assertSame(1, Regalia::askOfficer($this->maker, $job)['Status']);

        [, , $ready] = $this->sent('favor');
        $this->assertSame(1, Regalia::askOfficer($this->maker, $ready)['Status'], 'nothing is missing');
        [, , $orphan] = $this->sent('belt');
        $this->leaveOffice($this->officer);
        $this->assertSame(
            "The officer who sent this no longer looks after this player. Ask your kingdom's officers.",
            Regalia::askOfficer($this->maker, $orphan)['Error']
        );
        $this->assertNull($this->job($orphan)['asked_at']);
        $this->assertCount(1, $this->notices($this->officer));
    }

    public function testASizeChangedSinceTheSheetWasOpened(): void
    {
        $this->save($this->wearer, ['sash_loop' => '60', 'chest' => '40']);
        [, , $job] = $this->sent('sash');
        $changed = fn (): bool => Regalia::jobsFor($this->maker, $this->wearer)[0]['SizesChanged'];
        $this->assertFalse($changed(), 'never opened');

        Regalia::markSeen($this->officer, $this->wearer);
        $this->assertNull($this->job($job)['seen_at']);
        Regalia::markSeen($this->maker, $this->wearer);
        $this->assertFalse($changed());
        $this->set('regalia_assignment', "assignment_id = {$job}", 'seen_at = NOW() - INTERVAL 1 DAY');
        $this->set('regalia_value', "mundane_id = {$this->wearer}", 'updated_at = NOW() - INTERVAL 2 DAY');
        $this->assertFalse($changed());
        $this->set('regalia_value', "mundane_id = {$this->wearer} AND field_key = 'chest'", 'updated_at = NOW()');
        $this->assertFalse($changed(), 'a sash does not use the chest');
        $this->set('regalia_value', "mundane_id = {$this->wearer} AND field_key = 'sash_loop'", 'updated_at = NOW()');
        $this->assertTrue($changed());
    }

    /** access() stops at the first rule that lets someone in; jobsFor() says what they are making. */
    public function testAnOfficerOrPickedMakerWithAJobSeesTheJobToo(): void
    {
        $picked = $this->player('picked');
        Regalia::addMaker($this->wearer, $picked);
        $second = $this->standing($this->fixture->addParkOfficer($this->park, 'second'));
        foreach ([$picked, $second] as $viewer) {
            $before = Regalia::access($viewer, $this->wearer);
            [, , $job] = $this->sent('hood', $viewer);
            $this->assertSame($before, Regalia::access($viewer, $this->wearer));
            $this->assertSame([$job], array_column(Regalia::jobsFor($viewer, $this->wearer), 'AssignmentId'));
        }
        $this->assertSame([], Regalia::jobsFor($this->wearer, $this->wearer));
        $this->assertSame([], Regalia::jobsFor($this->player('stranger'), $this->wearer));
        $this->standing($picked, 0, 1);
        $this->assertSame([], Regalia::jobsFor($picked, $this->wearer));
    }

    // ---- Self jobs ---------------------------------------------------------

    public function testASelfJobIsAListEntryAndNeverAccess(): void
    {
        [$line, $item] = $this->item('hood', $this->officer);

        $sent = RegaliaCourt::send($this->officer, $item, $this->officer, 'hood');
        $this->assertSame(['On your work list.', 'self', true], [$sent['Message'], $sent['Regalia']['Items'][0]['Sent'], $sent['Regalia']['Items'][0]['Mine']]);
        $job = $this->jobOf($item);
        $this->assertSame([], $this->notices($this->officer));
        $jobs = Regalia::workFor($this->officer)['Jobs'];
        $this->assertSame([[$job], true], [array_column($jobs, 'AssignmentId'), $jobs[0]['IsSelf']]);
        $this->assertSame([1, 1], [Regalia::decline($this->officer, $job)['Status'], Regalia::askOfficer($this->officer, $job)['Status']]);
        $this->assertSame(['Status' => 0], Regalia::started($this->officer, $job));
        $this->assertSame(1, $this->version($line));

        $this->leaveOffice($this->officer);
        $this->assertSame('none', Regalia::access($this->officer, $this->wearer)['Level']);
        $this->assertSame([], Regalia::workFor($this->officer)['Jobs']);
        $this->assertSame([], Regalia::jobsFor($this->officer, $this->wearer));
        $this->assertSame(3, Regalia::markDone($this->officer, $job)['Status']);

        // Another officer sends it for real.
        $second = $this->fixture->addParkOfficer($this->park, 'second');
        $this->assertSame('open', RegaliaCourt::send($second, $item, $this->officer, 'hood')['Regalia']['Items'][0]['Sent']);
        $this->assertSame([$job, $second], [$this->jobOf($item), (int) $this->job($job)['created_by']]);
        $this->assertSame(['hood'], Regalia::access($this->officer, $this->wearer)['Pieces']);
        $this->assertCount(1, $this->notices($this->officer));
    }

    public function testSendingToYourselfNeverChangesAJobSomeoneGaveYou(): void
    {
        $second = $this->standing($this->fixture->addParkOfficer($this->park, 'second'));
        [, $item, $job] = $this->sent('hood', $second);
        $before = $this->job($job);

        $this->assertSame('This is already on your work list.', RegaliaCourt::send($second, $item, $second, 'hood')['Message']);
        $this->assertSame($before, $this->job($job));
        $this->assertSame(1, $this->fixture->count('regalia_assignment', "item_id = {$item}"));
        $this->assertSame(1, Regalia::assign($second, $this->wearer, $second, 'belt')['Status']);
    }

    /** Their access would otherwise outlast the office that lets them renew. */
    public function testAMakerWhoIsAnOfficerCannotRenewAJobSomeoneGaveThem(): void
    {
        $second = $this->standing($this->fixture->addParkOfficer($this->park, 'second'));
        [, , $job] = $this->sent('hood', $second);
        $before = $this->job($job);

        $this->assertSame(1, Regalia::renew($second, $job)['Status']);
        $this->assertSame($before, $this->job($job));
        $this->assertSame(['Status' => 0], Regalia::renew($this->officer, $job));
    }

    public function testASelfJobNeverStandsInTheWayOfAGivenOne(): void
    {
        $second = $this->standing($this->fixture->addParkOfficer($this->park, 'second'));
        foreach (['renew', 'send'] as $how) {
            [, $item, $given] = $this->sent('hood', $second);
            $this->set('regalia_assignment', "assignment_id = {$given}", 'expires_at = NOW() - INTERVAL 1 DAY');
            $this->assertSame('On your work list.', RegaliaCourt::send($second, $item, $second, 'hood')['Message']);
            $own = $this->jobOf($item);
            $this->assertNotSame($given, $own);

            $reply = $how === 'renew' ? Regalia::renew($this->officer, $given) : RegaliaCourt::send($this->officer, $item, $second, 'hood');

            $this->assertSame(0, $reply['Status'], $how);
            $this->assertSame(1, $this->fixture->count('regalia_assignment', "assignment_id = {$given} AND ended_at IS NULL AND expires_at > NOW()"), $how);
        }
        // A real send replaces the maker's own entry, so the piece is listed once.
        $this->assertSame('removed', $this->job($own)['end_reason']);
        $this->assertSame(1, $this->fixture->count('regalia_assignment', "item_id = {$item} AND ended_at IS NULL"));
    }

    public function testASuspendedMakerIsNotToldTheSizesAreComplete(): void
    {
        $this->sent('hood');
        $told = count($this->notices($this->maker));
        $this->standing($this->maker, 0, 1);

        $this->assertContains('hood', $this->save($this->wearer, ['head' => '22', 'hood_drape' => '30'])['Unlocked']);

        $this->assertCount($told, $this->notices($this->maker));
    }

    /** A conversion ends every job; one written just after it would reopen if the status were undone. */
    public function testAJobWaitingOnALegendConversionIsRefused(): void
    {
        [, $item] = $this->item('hood');
        $calls = [
            "RegaliaCourt::send({$this->officer}, {$item}, {$this->maker}, 'hood')",
            "Regalia::assign({$this->officer}, {$this->wearer}, {$this->maker}, 'belt')",
        ];
        foreach ($calls as $call) {
            $this->fixture->pdo()->beginTransaction();
            $this->set('mundane', "mundane_id = {$this->wearer}", 'is_legend = 1');
            $child = proc_open(
                [PHP_BINARY, '-r', "require 'tests/bootstrap.php'; fwrite(STDERR, 'ready'); echo json_encode({$call});"],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                dirname(__DIR__, 2)
            );
            $ready = '';
            while (!str_contains($ready, 'ready') && !feof($pipes[2])) {
                $ready .= (string) fread($pipes[2], 1024);
            }
            usleep(700000);
            $waited = proc_get_status($child)['running'];
            $this->fixture->pdo()->commit();
            $reply = json_decode((string) strstr((string) stream_get_contents($pipes[1]), '{'), true);
            proc_close($child);
            $this->set('mundane', "mundane_id = {$this->wearer}", 'is_legend = 0');

            $this->assertTrue($waited, $call);
            $this->assertContains($reply['Status'] ?? null, [1, 3], $call);
            $this->assertSame(0, $this->fixture->count('regalia_assignment', "mundane_id = {$this->wearer}"), $call);
        }
    }

    // ---- Surprises ---------------------------------------------------------

    public function testTheMakerIsToldOnceWhenTheSizesAreCompleteAndThePlayerSeesNoSign(): void
    {
        $twin = $this->player('twin');
        $this->sent('hood');
        $this->sent('belt');
        $strip = static function (array $saved): array {
            foreach ($saved['Values'] as &$value) {
                unset($value['UpdatedAt'], $value['CheckedAt']);
            }

            return $saved;
        };

        foreach ([['head' => '22'], ['hood_drape' => '30'], ['hood_drape' => '31']] as $fields) {
            $this->assertSame($strip($this->save($twin, $fields)), $strip($this->save($this->wearer, $fields)));
        }

        $sizes = array_values(array_filter($this->notices($this->maker), static fn (array $n): bool => $n['type'] === 'regalia_sizes'));
        $this->assertSame([[
            'type' => 'regalia_sizes',
            'message' => "{$this->persona($this->wearer)}'s sizes for the hood you are making are complete.",
            'link' => UIR . 'Regalia/work',
        ]], $sizes);
        $this->assertSame([], $this->notices($this->wearer));
    }

    public function testPickingOrDroppingAMakerWithASecretJobAnswersTheSame(): void
    {
        $plain = $this->player('plain');
        $this->sent();
        foreach (['addMaker', 'removeMaker'] as $action) {
            $this->assertSame(Regalia::$action($this->wearer, $plain), Regalia::$action($this->wearer, $this->maker), $action);
        }
        $this->assertSame(['belt'], Regalia::access($this->maker, $this->wearer)['Pieces']);
    }

    public function testThePlayersOwnPageIsTheSameWithAJobOpen(): void
    {
        $this->save($this->wearer, ['head' => '22']);
        $before = $this->page($this->wearer)->data;
        $this->sent('hood');

        $this->assertSame($before, $this->page($this->wearer)->data);
        $this->assertArrayNotHasKey('Jobs', $before);
        $sheet = $this->page($this->maker)->data;
        $this->assertSame(['hood'], array_column($sheet['Jobs'], 'Piece'));
        $this->assertSame(1, $this->fixture->count('regalia_assignment', "maker_id = {$this->maker} AND seen_at IS NOT NULL"));
    }

    private function page(int $viewer): Controller_Regalia
    {
        $page = (new ReflectionClass(Controller_Regalia::class))->newInstanceWithoutConstructor();
        $page->session = (object) ['user_id' => $viewer];
        $page->data = [];
        $page->Regalia = new Model_Regalia();
        $page->profile((string) $this->wearer);

        return $page;
    }

    /** The officer marking the maker a Legend is the one the regalia is for. */
    public function testNoLegendLabelNamesARecipientOrAPiece(): void
    {
        $this->set('court', "court_id = {$this->courtId}", "court_date = CURDATE() + INTERVAL 30 DAY, name = 'Spring Crown Court'");
        $officer = $this->fixture->addKingdomOfficer($this->kingdom, $this->park);
        $line = $this->line($officer);
        $future = $this->fixture->addItem($line, 'circlet', ['maker_id' => $this->maker, 'status' => Court::REGALIA_ASSIGNED]);
        $finished = $this->fixture->addItem($line, 'hood', ['maker_id' => $this->maker, 'status' => Court::REGALIA_COMPLETE]);
        $past = $this->fixture->addCourt($this->kingdom, $this->park);
        $this->set('court', "court_id = {$past}", 'court_date = CURDATE() - INTERVAL 30 DAY');
        $held = $this->fixture->addItem($this->fixture->addCourtLine($past, $this->wearer), 'sash', ['maker_id' => $this->maker, 'status' => Court::REGALIA_ASSIGNED]);
        $admin = $this->fixture->addKingdomOfficer($this->kingdom, $this->park, 'second');

        $date = date('F j, Y', strtotime((string) $this->fixture->value('court', 'court_date', "court_id = {$this->courtId}")));
        $want = [['Type' => 'court_regalia_item', 'Label' => "Making regalia for Spring Crown Court ({$date})", 'Id' => $future]];
        $replies = [
            Legend::preview($officer, $this->maker)['Items'],
            Legend::convert($officer, $this->maker, 2020)['Cleared'],
            Legend::cleared($admin, $this->maker)['Cleared'],
        ];
        $this->assertSame([0, 0], $this->itemRow($future));
        $replies[] = Legend::undo($officer, $this->maker)['Cleared'];

        foreach ($replies as $items) {
            $this->assertEquals($want, array_map(static fn (array $i): array => array_intersect_key($i, $want[0]), $items));
        }
        $this->assertSame([[$this->maker, 2], [$this->maker, 1]], [$this->itemRow($finished), $this->itemRow($held)]);
        $this->assertSame([0, 1, $this->maker], [
            (int) $this->fixture->value('court_award', 'regalia_status', "court_award_id = {$line}"),
            $this->version($line),
            (int) $this->fixture->value('court_award', 'regalia_maker_id', "court_award_id = {$line}"),
        ]);
    }

    public function testAMakerOnAnUpcomingCourtIsRecognised(): void
    {
        $wearer = $this->player();
        $item = $this->item('hood', $this->maker, $wearer);
        $this->assertFalse(RegaliaCourt::makesForUpcoming($this->maker, $wearer), 'the court has no date');

        $this->set('court', "court_id = {$this->courtId}", 'court_date = CURDATE() + INTERVAL 30 DAY');
        $this->assertTrue(RegaliaCourt::makesForUpcoming($this->maker, $wearer));
        $this->assertFalse(RegaliaCourt::makesForUpcoming($this->maker + 100000, $wearer));

        $this->set('court', "court_id = {$this->courtId}", 'court_date = CURDATE() - INTERVAL 1 DAY');
        $this->assertFalse(RegaliaCourt::makesForUpcoming($this->maker, $wearer), 'the court has passed');

        $this->set('court', "court_id = {$this->courtId}", "court_date = CURDATE(), status = 'complete'");
        $this->assertFalse(RegaliaCourt::makesForUpcoming($this->maker, $wearer), 'the court is finished');

        $this->set('court', "court_id = {$this->courtId}", "status = 'draft'");
        $this->set('court_regalia_item', 'item_id = ' . $item[1], 'status = ' . Court::REGALIA_COMPLETE);
        $this->assertFalse(RegaliaCourt::makesForUpcoming($this->maker, $wearer), 'the piece is done');
    }
}

<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The pieces of regalia on a Court Planner line: the locked write path, the
 * mirror on court_award, the court hooks, and the CourtAjax endpoints. Sending
 * a piece to its maker is in RegaliaJobTest.
 */
final class CourtRegaliaItemTest extends TestCase
{
    private RegaliaFixture $fixture;
    private Court $court;
    private int $park = 0;
    private int $kingdom = 0;
    private int $courtId = 0;
    private int $officer = 0;

    /** @var list<int> */
    private array $recIds = [];

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        unset($_SESSION['is_authorized_mundane_id']);
        Legend::clearMemo();
        $this->fixture = RegaliaFixture::create();
        $this->fixture->pdo()->exec('SET NAMES utf8mb4');
        $this->court = new Court();
        $this->park = $this->fixture->firstParkId();
        $this->kingdom = $this->fixture->kingdomIdForPark($this->park);
        $this->courtId = $this->fixture->addCourt($this->kingdom, $this->park);
        $this->officer = $this->fixture->addParkOfficer($this->park);
    }

    protected function tearDown(): void
    {
        if (!isset($this->fixture)) {
            return;
        }
        foreach ($this->recIds as $id) {
            $this->fixture->pdo()->exec('DELETE FROM ' . DB_PREFIX . 'recommendations WHERE recommendations_id = ' . $id);
        }
        $this->fixture->cleanup();
    }

    private function player(string $suffix = 'wearer'): int
    {
        $id = $this->fixture->addPlayer($this->park, $suffix)['mundane_id'];
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "mundane SET penalty_box = 0, suspended = 0 WHERE mundane_id = {$id}");

        return $id;
    }

    private function line(int $recipient = 0, string $status = 'planned'): int
    {
        return $this->fixture->addCourtLine($this->courtId, $recipient ?: $this->player(), 0, $status);
    }

    /** @param array<string, int|string> $values */
    private function setLine(int $line, array $values): void
    {
        foreach ($values as $column => $value) {
            $this->fixture->pdo()->prepare('UPDATE ' . DB_PREFIX . "court_award SET {$column} = ? WHERE court_award_id = ?")->execute([$value, $line]);
        }
    }

    private function version(int $line): int
    {
        return (int) $this->fixture->value('court_award', 'row_version', "court_award_id = {$line}");
    }

    /** @return array{int, ?int} regalia_status, regalia_maker_id */
    private function mirror(int $line): array
    {
        $maker = $this->fixture->value('court_award', 'regalia_maker_id', "court_award_id = {$line}");

        return [(int) $this->fixture->value('court_award', 'regalia_status', "court_award_id = {$line}"), $maker === null ? null : (int) $maker];
    }

    /** @return list<array{0: string, 1: string, 2: int, 3: int, 4: string}> piece, label, maker, status, notes */
    private function items(int $line): array
    {
        return array_map(
            static fn (array $r): array => [$r[0], $r[1], (int) $r[2], (int) $r[3], $r[4]],
            $this->fixture->pdo()->query('SELECT piece, label, maker_id, status, notes FROM ' . DB_PREFIX . "court_regalia_item WHERE court_award_id = {$line} ORDER BY sort_order, item_id")->fetchAll(PDO::FETCH_NUM)
        );
    }

    /** @param array<string, mixed> $item */
    private function add(int $line, array $item): array
    {
        return RegaliaCourt::addItem($this->officer, $line, $item, $this->version($line));
    }

    /** @return iterable<string, array{list<array{int, int}>, int, int}> items as [status, maker 1 or 2], then the mirror */
    public static function mirrorRows(): iterable
    {
        yield 'all not needed, no maker' => [[[5, 0], [5, 0]], 5, 0];
        yield 'all not needed, first named maker' => [[[5, 0], [5, 2], [5, 1]], 5, 2];
        yield 'pending wins' => [[[2, 1], [4, 1], [1, 2], [0, 0]], 0, 1];
        yield 'then assigned' => [[[2, 0], [4, 2], [1, 1]], 1, 2];
        yield 'then in progress' => [[[2, 1], [4, 2]], 4, 1];
        yield 'then complete' => [[[2, 1], [2, 2]], 2, 1];
        yield 'not needed is ignored' => [[[5, 0], [2, 1]], 2, 1];
    }

    /** @param list<array{int, int}> $items */
    #[DataProvider('mirrorRows')]
    public function testTheMirrorFollowsTheItems(array $items, int $status, int $maker): void
    {
        $makers = [0, $this->player('one'), $this->player('two')];
        $line = $this->line();
        $last = 0;
        foreach ($items as [$itemStatus, $who]) {
            $last = $this->fixture->addItem($line, 'favor', ['status' => $itemStatus, 'maker_id' => $makers[$who]]);
        }

        // Any item write renews it.
        $this->assertSame(0, RegaliaCourt::updateItem($this->officer, $last, ['Notes' => 'x'], 0)['Status']);

        $this->assertSame([$status, $makers[$maker] ?: null], $this->mirror($line));
        $this->assertSame(1, $this->version($line));
    }

    public function testALineWithoutItemsIsNotChosenOrNotNeeded(): void
    {
        $line = $this->line();
        $this->assertSame(['Choose which piece first.', 1], [
            RegaliaCourt::setLineStatus($this->officer, $line, Court::REGALIA_COMPLETE, 0)['Error'],
            RegaliaCourt::setLineStatus($this->officer, $line, Court::REGALIA_ASSIGNED, 0)['Status'],
        ]);
        $this->assertSame(1, RegaliaCourt::setLineStatus($this->officer, $line, 3, 0)['Status']);
        $this->assertSame(0, $this->version($line));

        $this->assertSame(['Status' => 5, 'Items' => []], RegaliaCourt::setLineStatus($this->officer, $line, 5, 0)['Regalia']);
        $this->assertSame([5, null], $this->mirror($line));

        // Adding a piece takes Not Needed back; removing the last one is "Not chosen".
        $added = $this->add($line, ['Piece' => 'belt']);
        $this->assertSame([0, null], $this->mirror($line));
        $removed = RegaliaCourt::removeItem($this->officer, $added['Regalia']['Items'][0]['ItemId'], $added['RowVersion']);
        $this->assertSame(['Status' => 0, 'Items' => []], $removed['Regalia']);
        $this->assertSame([0, null], $this->mirror($line));
    }

    public function testAddUpdateAndRemoveAnswerTheWholeLine(): void
    {
        $line = $this->line();
        $maker = $this->player('maker');

        $added = $this->add($line, ['Piece' => 'other', 'Label' => ' Lantern ', 'MakerId' => (string) $maker, 'Notes' => "red \u{1F525}"]);
        $this->assertSame([0, 1, ''], [$added['Status'], $added['RowVersion'], $added['Message']]);
        $item = $added['Regalia']['Items'][0];
        $this->assertSame(['other', 'Lantern', 'Lantern', $maker, Court::REGALIA_ASSIGNED, "red \u{1F525}", 'none'], [
            $item['Piece'], $item['Label'], $item['Name'], $item['MakerId'], $item['Status'], $item['Notes'], $item['Sent'],
        ]);
        $this->assertSame([Court::REGALIA_ASSIGNED, $maker], $this->mirror($line));

        // Clearing the maker of an Assigned piece; a changed piece loses its own name.
        $cleared = RegaliaCourt::updateItem($this->officer, $item['ItemId'], ['MakerId' => '', 'Piece' => 'hood'], 1);
        $this->assertSame([0, 2], [$cleared['Status'], $cleared['RowVersion']]);
        $this->assertSame([['hood', '', 0, Court::REGALIA_PENDING, "red \u{1F525}"]], $this->items($line));

        // Other statuses do not move with the maker.
        RegaliaCourt::updateItem($this->officer, $item['ItemId'], ['Status' => '4'], 2);
        RegaliaCourt::updateItem($this->officer, $item['ItemId'], ['MakerId' => $maker], 3);
        $this->assertSame([Court::REGALIA_IN_PROGRESS, $maker], $this->mirror($line));

        $this->assertSame(0, RegaliaCourt::removeItem($this->officer, $item['ItemId'], 4)['Status']);
        $this->assertSame([], $this->items($line));
    }

    public function testAStaleVersionOrARepeatedPostWritesNothing(): void
    {
        $line = $this->line();
        $item = ['Piece' => 'belt'];
        $first = RegaliaCourt::addItem($this->officer, $line, $item, 0);
        $this->assertSame(0, $first['Status']);
        $id = $first['Regalia']['Items'][0]['ItemId'];

        foreach ([
            RegaliaCourt::addItem($this->officer, $line, $item, 0),
            RegaliaCourt::updateItem($this->officer, $id, ['Piece' => 'sash'], 0),
            RegaliaCourt::removeItem($this->officer, $id, 0),
            RegaliaCourt::setLineStatus($this->officer, $line, 2, 0),
            RegaliaCourt::updateItem($this->officer, 2000000000, ['Piece' => 'sash'], 0),
            RegaliaCourt::addItem($this->officer, 2000000000, $item, 0),
        ] as $i => $stale) {
            $this->assertSame(9, $stale['Status'], (string) $i);
        }
        $this->assertSame([['belt', '', 0, 0, '']], $this->items($line));
        $this->assertSame(1, $this->version($line));
    }

    public function testBadInputWritesNothing(): void
    {
        $line = $this->line();
        $legend = $this->fixture->addPlayer($this->park, 'legend', 2001)['mundane_id'];
        foreach ([
            [], ['Piece' => 'crown jewels'], ['Piece' => ['belt']], ['Piece' => 'belt', 'MakerId' => 999999999], ['Piece' => 'belt', 'MakerId' => ['1']],
            ['Piece' => 'other', 'Label' => str_repeat('a', 61)], ['Piece' => 'belt', 'Notes' => str_repeat('a', 501)],
            ['Piece' => 'belt', 'Notes' => "\xff"], ['Piece' => 'belt', 'MakerId' => $legend], ['Piece' => 'belt', 'sort_order' => 1],
        ] as $i => $bad) {
            $this->assertSame(1, $this->add($line, $bad)['Status'], (string) $i);
        }
        $this->assertSame([[], 0], [$this->items($line), $this->version($line)]);

        $item = $this->fixture->addItem($line, 'belt');
        foreach ([[], ['Piece' => 'nope'], ['Status' => 3], ['Status' => 'x'], ['MakerId' => $legend]] as $i => $bad) {
            $this->assertSame(1, RegaliaCourt::updateItem($this->officer, $item, $bad, 0)['Status'], (string) $i);
        }

        // A Legend may be credited on a court already held.
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "court SET court_date = '2020-01-01' WHERE court_id = {$this->courtId}");
        $this->assertSame(0, RegaliaCourt::updateItem($this->officer, $item, ['MakerId' => $legend], 0)['Status']);
    }

    public function testAThirteenthPieceIsRefused(): void
    {
        $line = $this->line();
        for ($i = 0; $i < RegaliaCourt::MAX_ITEMS; $i++) {
            $this->assertSame(0, $this->add($line, ['Piece' => 'favor'])['Status']);
        }
        $this->assertSame(1, $this->add($line, ['Piece' => 'favor'])['Status']);
        $this->assertCount(12, $this->items($line));
    }

    public function testRegaliaLeftInTheColumnsBecomesAnItem(): void
    {
        $maker = $this->player('maker');
        $line = $this->line();
        $this->setLine($line, ['regalia_maker_id' => $maker, 'regalia_status' => 4]);

        $this->add($line, ['Piece' => 'belt']);

        $this->assertSame([['other', '', $maker, 4, ''], ['belt', '', 0, 0, '']], $this->items($line));
        $this->assertSame([0, $maker], $this->mirror($line));

        // A status without a maker is kept too; "Not chosen" and Not Needed are not items.
        foreach ([[2, 2], [0, 1], [5, 1]] as [$status, $count]) {
            $line = $this->line();
            $this->setLine($line, ['regalia_status' => $status]);
            $this->add($line, ['Piece' => 'belt']);
            $this->assertCount($count, $this->items($line), "status {$status}");
        }
        // A refused write adopts nothing.
        $line = $this->line();
        $this->setLine($line, ['regalia_maker_id' => $maker]);
        $this->add($line, ['Piece' => 'belt', 'MakerId' => 999999999]);
        $this->assertSame([], $this->items($line));
    }

    /** Old code edits the columns of a line already backfilled, before the new code is live. */
    public function testAnOldEditOfAOneItemLineIsKeptByTheNextWriteOrHook(): void
    {
        [$before, $after] = [$this->player('before'), $this->player('after')];
        $next = [
            'write' => fn (int $line, int $item): bool => RegaliaCourt::updateItem($this->officer, $item, ['Notes' => 'n'], 0)['Status'] === 0,
            'skip' => fn (int $line, int $item): bool => $this->court->skipAward($line),
        ];
        foreach ($next as $how => $do) {
            $line = $this->line();
            $item = $this->fixture->addItem($line, 'other', ['maker_id' => $before, 'status' => 1]);
            $this->setLine($line, ['regalia_maker_id' => $after, 'regalia_status' => 4]);

            $this->assertTrue($do($line, $item), $how);

            $this->assertSame([4, $after], $this->mirror($line), $how);
            $this->assertSame([$after, 4], [(int) $this->fixture->value('court_regalia_item', 'maker_id', "item_id = {$item}"), (int) $this->fixture->value('court_regalia_item', 'status', "item_id = {$item}")], $how);
        }
    }

    /** Two officers each adding a first piece to different lines must not deadlock. */
    public function testReadingALinesItemsDoesNotBlockAnotherLinesFirstPiece(): void
    {
        global $DB;
        [$mine, $theirs] = [$this->line(), $this->line()];
        $read = new ReflectionMethod(RegaliaCourt::class, 'lineItems');
        $DB->BeginTrans();
        try {
            $this->assertSame([], $read->invoke(null, $mine));
            $this->fixture->pdo()->exec('SET innodb_lock_wait_timeout = 1');
            $this->assertGreaterThan(0, $this->fixture->addItem($theirs, 'belt'));
        } finally {
            $DB->RollbackTrans();
        }
    }

    /** A maker changed between a Legend's list and its write keeps the credit. */
    public function testClearingALegendsItemsLeavesAnotherMakersCredit(): void
    {
        [$legend, $other] = [$this->player('legend'), $this->player('other')];
        $line = $this->line();
        $item = $this->fixture->addItem($line, 'belt', ['maker_id' => $other, 'status' => 1]);

        RegaliaCourt::clearMakers([$item], $legend);
        $this->assertSame([['belt', '', $other, 1, '']], $this->items($line));
        RegaliaCourt::clearMakers([$item], $other);
        $this->assertSame([['belt', '', 0, 0, '']], $this->items($line));
    }

    public function testNamingAMakerGivesNoAccessAndNoNotice(): void
    {
        $recipient = $this->player();
        $maker = $this->player('maker');
        $line = $this->line($recipient);
        $item = $this->add($line, ['Piece' => 'belt', 'MakerId' => $maker])['Regalia']['Items'][0]['ItemId'];
        RegaliaCourt::updateItem($this->officer, $item, ['Piece' => 'sash'], 1);

        $this->assertSame(0, $this->fixture->count('regalia_assignment', "maker_id = {$maker}"));
        $this->assertSame(0, $this->fixture->count('notification', "mundane_id IN ({$maker}, {$recipient})"));
        $this->assertSame('none', Regalia::access($maker, $recipient)['Level']);
    }

    /** A second write waits for the first one's locks, then is refused as stale. */
    public function testASecondWriteWaitsAndIsThenStale(): void
    {
        global $DB;
        $line = $this->line();

        $DB->BeginTrans();
        try {
            // Inside this transaction the write commits only with it, so its locks stay held.
            $this->assertSame(0, RegaliaCourt::addItem($this->officer, $line, ['Piece' => 'belt'], 0)['Status']);
            $child = proc_open(
                [PHP_BINARY, '-r', 'require "tests/bootstrap.php"; fwrite(STDERR, "ready"); echo json_encode(RegaliaCourt::addItem('
                    . "{$this->officer}, {$line}, ['Piece' => 'sash'], 0));"],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                dirname(__DIR__, 2)
            );
            $ready = '';
            while (!str_contains($ready, 'ready') && !feof($pipes[2])) {
                $ready .= (string) fread($pipes[2], 1024);
            }
            usleep(700000);
            $this->assertTrue(proc_get_status($child)['running'], 'the second write waits');
        } finally {
            $DB->CommitTrans();
        }
        $reply = json_decode((string) strstr((string) stream_get_contents($pipes[1]), '{'), true);
        proc_close($child);

        $this->assertSame(9, $reply['Status'] ?? null);
        $this->assertSame([['belt', '', 0, 0, '']], $this->items($line));
        $this->assertSame(1, $this->version($line));
    }

    public function testOnlyThoseWhoMaySendSeeSentStateAndReadiness(): void
    {
        $recipient = $this->officerPlayer();
        $line = $this->line($recipient);
        Regalia::save($recipient, $recipient, ['Fields' => ['head' => '22']]);
        $this->fixture->addItem($line, 'hood', ['maker_id' => $this->officer, 'status' => 1]);
        $private = ['Sent', 'SentUntil', 'Mine', 'WillSee', 'Readiness'];

        $item = RegaliaCourt::itemsFor($this->officer, [$line])[$line][0];
        $this->assertSame(['none', null, true], [$item['Sent'], $item['SentUntil'], $item['Mine']]);
        $this->assertSame(['Head', 'Shoulder to shoulder over the head', 'Base of neck', 'Around shoulders and arms'], $item['WillSee']);
        $this->assertSame(['State' => 'missing', 'Missing' => ['Shoulder to shoulder over the head']], $item['Readiness']);

        // The recipient is an officer of the same park; a stranger has no authority at all.
        foreach ([$recipient, $this->player('stranger'), 0] as $viewer) {
            $item = RegaliaCourt::itemsFor($viewer, [$line])[$line][0];
            $this->assertSame([], array_intersect($private, array_keys($item)), (string) $viewer);
            $this->assertSame('Hood', $item['Name']);
        }
        $this->assertArrayNotHasKey('Readiness', RegaliaCourt::pieceOptions($recipient, $line)[0]);
        $bare = $this->line();
        $this->assertSame([$bare => []], RegaliaCourt::itemsFor($this->officer, [$bare]));
    }

    private function officerPlayer(): int
    {
        return $this->fixture->addParkOfficer($this->park, 'recipientofficer');
    }

    public function testPieceOptionsPutWhatTheAwardSuggestsFirst(): void
    {
        $ka = $this->awardSuggesting(true);
        $line = $this->line();
        $this->setLine($line, ['kingdomaward_id' => $ka['id']]);

        $options = RegaliaCourt::pieceOptions($this->officer, $line);

        $this->assertCount(count(RegaliaCatalog::PIECES), $options);
        $this->assertSame($ka['pieces'][0], $options[0]['Piece']);
        $this->assertTrue($options[0]['Suggested']);
        $this->assertSame(['Piece', 'Label', 'Group', 'Suggested', 'Common', 'Readiness'], array_keys($options[0]));
        $firstRare = array_search(false, array_map(static fn (array $o): bool => $o['Suggested'] || $o['Common'], $options), true);
        $this->assertSame([], array_filter(array_slice($options, $firstRare), static fn (array $o): bool => $o['Suggested'] || $o['Common']));
    }

    /** @return array{id: int, pieces: list<string>} a kingdom award that suggests a piece, or suggests none */
    private function awardSuggesting(bool $some): array
    {
        $rows = $this->fixture->pdo()->query('SELECT kingdomaward_id FROM ' . DB_PREFIX . "kingdomaward WHERE kingdom_id = {$this->kingdom} ORDER BY kingdomaward_id")->fetchAll(PDO::FETCH_COLUMN);
        $line = $this->line();
        foreach ($rows as $id) {
            $this->setLine($line, ['kingdomaward_id' => $id]);
            $suggested = array_values(array_filter($this->court->getCourtAwards($this->courtId, 0), static fn (array $a): bool => $a['CourtAwardId'] === $line))[0]['Suggested'];
            if ((bool) $suggested['Pieces'] === $some) {
                $this->court->removeAward($line);

                return ['id' => (int) $id, 'pieces' => $suggested['Pieces']];
            }
        }
        $this->markTestSkipped('No suitable kingdom award.');
    }

    public function testBulkTouchesOnlyOpenLinesNobodySettled(): void
    {
        $some = $this->awardSuggesting(true);
        $none = $this->awardSuggesting(false);
        $lines = [];
        foreach (['suggested' => $some, 'plain' => $none] as $kind => $ka) {
            foreach (['open' => 'planned', 'skipped' => 'cancelled', 'given' => 'given', 'notneeded' => 'planned', 'made' => 'planned', 'item' => 'planned'] as $case => $status) {
                $lines["{$kind} {$case}"] = $line = $this->line(0, $status);
                $this->setLine($line, ['kingdomaward_id' => $ka['id']] + match ($case) {
                    'notneeded' => ['regalia_status' => 5],
                    'made' => ['regalia_maker_id' => $this->officer],
                    default => [],
                });
                if ($case === 'item') {
                    $this->fixture->addItem($line, 'gloves');
                }
            }
        }
        $versions = fn (): array => array_map($this->version(...), $lines);

        $this->assertSame(['Status' => 0, 'Changed' => 1], RegaliaCourt::bulk($this->officer, $this->courtId, 'add_suggested'));
        $this->assertSame($some['pieces'], array_column($this->items($lines['suggested open']), 0));
        $this->assertSame(['suggested open' => 1], array_filter($versions()));

        $this->assertSame(['Status' => 0, 'Changed' => 1], RegaliaCourt::bulk($this->officer, $this->courtId, 'rest_not_needed'));
        $this->assertSame([5, null], $this->mirror($lines['plain open']));
        $this->assertSame(['suggested open' => 1, 'plain open' => 1], array_filter($versions()));

        $this->assertSame(0, RegaliaCourt::bulk($this->officer, $this->courtId, 'add_suggested')['Changed']);
        $this->assertSame(1, RegaliaCourt::bulk($this->officer, $this->courtId, 'everything')['Status']);
    }

    public function testCarryingAPlannedLineMovesItsPiecesAndJobs(): void
    {
        $recipient = $this->player();
        $maker = $this->player('maker');
        $legend = $this->fixture->addPlayer($this->park, 'legend', 2001)['mundane_id'];
        $from = $this->line($recipient);
        $this->fixture->addItem($from, 'other', ['label' => "Lamp \u{1F525}", 'maker_id' => $maker, 'status' => 2, 'notes' => 'brass']);
        $this->fixture->addItem($from, 'belt', ['maker_id' => $legend, 'status' => 1]);
        $this->fixture->addItem($from, 'favor', ['maker_id' => $legend, 'status' => 4]);
        $sash = $this->fixture->addItem($from, 'sash', ['maker_id' => $maker, 'status' => 1]);
        RegaliaCourt::send($this->officer, $sash, $maker, 'sash');
        $to = $this->line($recipient);

        RegaliaCourt::copyItems($from, $to);

        $copied = [['other', "Lamp \u{1F525}", $maker, 2, 'brass'], ['belt', '', 0, 0, ''], ['favor', '', 0, 4, ''], ['sash', '', $maker, 1, '']];
        $this->assertSame($copied, $this->items($to));
        $this->assertSame([0, $maker], $this->mirror($to));
        // Moved, not doubled: one list of pieces, and the job follows its piece.
        $this->assertSame([[], [0, null]], [$this->items($from), $this->mirror($from)]);
        $this->assertSame(1, $this->fixture->count('regalia_assignment', "maker_id = {$maker}"));
        $this->assertSame(1, $this->fixture->count('regalia_assignment', "court_award_id = {$to} AND item_id = {$sash} AND ended_at IS NULL"));

        RegaliaCourt::copyItems($from, $to);
        $this->assertSame($copied, $this->items($to), 'a second copy adds nothing');

        // Targets that already say something, or are for somebody else.
        foreach ([['regalia_status' => 5], ['regalia_maker_id' => $maker], ['mundane_id' => $maker]] as $settled) {
            $line = $this->line($recipient);
            $this->setLine($line, $settled);
            RegaliaCourt::copyItems($to, $line);
            $this->assertSame([[], 0], [$this->items($line), $this->version($line)], (string) json_encode($settled));
        }
    }

    public function testCarryingASkippedLineCopiesAndNotNeededCarriesToo(): void
    {
        $recipient = $this->player();
        $skipped = $this->line($recipient, 'cancelled');
        $this->fixture->addItem($skipped, 'belt');
        $to = $this->line($recipient);
        RegaliaCourt::copyItems($skipped, $to);
        $this->assertSame([$this->items($skipped), 1], [$this->items($to), count($this->items($to))]);

        $ruledOut = $this->line($recipient);
        $this->setLine($ruledOut, ['regalia_status' => Court::REGALIA_NOT_NEEDED]);
        $next = $this->line($recipient);
        RegaliaCourt::copyItems($ruledOut, $next);
        $this->assertSame([[Court::REGALIA_NOT_NEEDED, null], []], [$this->mirror($next), $this->items($next)]);
    }

    public function testClosingPageTextNeedsNoVersionAndNothingElseGoesWithoutOne(): void
    {
        $line = $this->line();
        $item = $this->fixture->addItem($line, 'other', ['label' => 'Lamp']);
        $this->assertSame(0, RegaliaCourt::updateItem($this->officer, $item, ['Notes' => 'brass'], null)['Status']);
        $this->assertSame(0, RegaliaCourt::updateItem($this->officer, $item, ['Label' => 'Lantern'], null)['Status']);
        $this->assertSame([['other', 'Lantern', 0, 0, 'brass']], $this->items($line));
        $this->assertSame(0, $this->version($line));
        $this->assertSame(9, RegaliaCourt::updateItem($this->officer, $item, ['Status' => 2], null)['Status']);
    }

    public function testCreditsNameTheMakersAndNothingElse(): void
    {
        $maker = $this->player('maker');
        $line = $this->line();
        $this->fixture->addItem($line, 'hood', ['maker_id' => $maker, 'notes' => 'secret']);
        $this->fixture->addItem($line, 'belt');
        $this->fixture->addItem($line, 'other', ['maker_id' => $maker]);
        $this->fixture->addItem($line, 'gloves', ['maker_id' => $maker, 'status' => Court::REGALIA_NOT_NEEDED]);
        $persona = (string) $this->fixture->value('mundane', 'persona', "mundane_id = {$maker}");

        $this->assertSame([$line => [
            ['Name' => 'Hood', 'MakerId' => $maker, 'Maker' => $persona],
            ['Name' => 'Regalia', 'MakerId' => $maker, 'Maker' => $persona],
        ]], RegaliaCourt::credits([$line, $this->line()]));
    }

    // ---- The court ---------------------------------------------------------

    public function testThePlannerPayloadCarriesRegaliaAndSuggestions(): void
    {
        $line = $this->line();
        $bare = $this->line();
        $this->fixture->addItem($line, 'belt');

        $rows = array_column($this->court->getCourtAwards($this->courtId, $this->officer), null, 'CourtAwardId');

        $this->assertSame('Belt', $rows[$line]['Regalia']['Items'][0]['Name']);
        $this->assertArrayHasKey('Sent', $rows[$line]['Regalia']['Items'][0]);
        $this->assertSame(['Status' => 0, 'Items' => []], $rows[$bare]['Regalia']);
        $this->assertSame(['Pieces', 'Also'], array_keys($rows[$line]['Suggested']));
        $this->assertSame([], array_intersect(['RegaliaMakerId', 'RegaliaMakerPersona'], array_keys($rows[$line])));
    }

    public function testThePlannerLoadsAndPollsWhenItemsCannotBeRead(): void
    {
        global $DB;
        $real = $DB;
        $line = $this->line();
        $DB = new class () {
            public function Clear(): void
            {
            }

            public function DataSet(string $sql): never
            {
                throw new RuntimeException('read failed');
            }
        };
        $log = ini_set('error_log', '/dev/null');
        try {
            $rows = $this->court->getCourtAwards($this->courtId, 0);
            $state = $this->court->getCourtState($this->courtId);
        } finally {
            $DB = $real;
            ini_set('error_log', (string) $log);
        }
        $this->assertSame([$line, null], [$rows[0]['CourtAwardId'], $rows[0]['Regalia']]);
        $this->assertNotSame('', $state['version']);
    }

    /** @return array{line: int, add: callable(): array} */
    private function recommended(int $recipient): array
    {
        $ka = $this->awardSuggesting(true);
        $award = (int) $this->fixture->value('kingdomaward', 'award_id', "kingdomaward_id = {$ka['id']}");
        $this->fixture->pdo()->prepare(
            'INSERT INTO ' . DB_PREFIX . 'recommendations
             (mundane_id, kingdomaward_id, award_id, rank, recommended_by_id, date_recommended, mask_giver, reason, monarchy_only, passed_to_local)
             VALUES (?, ?, ?, 1, ?, CURDATE(), 0, ?, 0, 0)'
        )->execute([$recipient, $ka['id'], $award, $recipient, 'Regalia item fixture.']);
        $rec = $this->recIds[] = (int) $this->fixture->pdo()->lastInsertId();
        $add = fn (): array => $this->court->addAward($this->courtId, $this->kingdom, $recipient, $ka['id'], 1, $rec, 0, '', '', true, $this->officer);
        $added = $add();
        $this->assertSame($ka['pieces'], $added['Suggested']['Pieces']);
        $this->assertNotSame('', $added['AwardGroup']);
        $this->assertSame(['Status' => 0, 'Items' => []], $added['Regalia']);

        return ['line' => $added['CourtAwardId'], 'add' => $add];
    }

    public function testAddingAnAwardAnswersItsRegaliaAndARevivedLineStartsClean(): void
    {
        ['line' => $line, 'add' => $add] = $this->recommended($this->player());
        $this->add($line, ['Piece' => 'belt', 'MakerId' => $this->player('maker')]);

        $again = $add();
        $this->assertTrue($again['AlreadyOnCourt']);
        $this->assertSame('Belt', $again['Regalia']['Items'][0]['Name'], 'a repeat add leaves the pieces alone');

        $this->assertTrue($this->court->skipAward($line));
        $this->assertCount(1, $this->items($line), 'a skipped line keeps its pieces, so an undo has them');

        $revived = $add();
        $this->assertSame([$line, false], [$revived['CourtAwardId'], $revived['AlreadyOnCourt']]);
        $this->assertSame(['Status' => 0, 'Items' => []], $revived['Regalia']);
        $this->assertSame([], $this->items($line));
    }

    public function testRemovingALineDropsItsItemsAndMovingOneKeepsThem(): void
    {
        $maker = $this->player('maker');
        $recipient = $this->player();
        $moved = $this->line($recipient);
        $sent = $this->add($moved, ['Piece' => 'belt', 'MakerId' => $maker])['Regalia']['Items'][0]['ItemId'];
        RegaliaCourt::send($this->officer, $sent, $maker, 'belt');
        $this->assertSame('assigned', Regalia::access($maker, $recipient)['Level']);
        $target = $this->fixture->addCourt($this->kingdom, $this->park);
        $this->assertSame(['ok' => true], $this->court->moveAward($moved, $target));
        $this->assertCount(1, $this->items($moved));
        $this->assertSame([1, $maker], $this->mirror($moved));
        $this->assertSame('assigned', Regalia::access($maker, $recipient)['Level'], 'the open job moves with its piece');

        $removed = $this->line();
        $item = $this->add($removed, ['Piece' => 'belt'])['Regalia']['Items'][0]['ItemId'];
        $this->assertSame($this->courtId, RegaliaCourt::courtIdOfItem($item));
        $this->assertTrue($this->court->removeAward($removed));
        $this->assertSame([], $this->items($removed));
        $this->assertSame(0, RegaliaCourt::courtIdOfItem($item));
    }

    /** Released lines hold regalia in their columns alone: no court hook may clear it. */
    public function testCourtHooksLeaveABareLinesColumnsAlone(): void
    {
        $maker = $this->player('maker');
        $line = $this->line();
        $this->setLine($line, ['regalia_maker_id' => $maker, 'regalia_status' => 4]);

        $this->assertTrue($this->court->skipAward($line));

        $this->assertSame([4, $maker], $this->mirror($line));
        $this->assertSame(1, $this->version($line));
    }

    public function testALinesStatusFinishesItsPiecesAndEndsTheirJobs(): void
    {
        $recipient = $this->player();
        $maker = $this->player('maker');
        $line = $this->line($recipient);
        $item = $this->fixture->addItem($line, 'belt', ['maker_id' => $maker, 'status' => 1]);
        $this->fixture->addItem($line, 'favor');
        RegaliaCourt::send($this->officer, $item, $maker, 'belt');
        $this->assertSame(['status' => 9, 'stale' => true], $this->court->setAwardTrackingStatus($line, 'regalia', 2, 7, $this->officer));
        $set = $this->court->setAwardTrackingStatus($line, 'regalia', 2, 0, $this->officer);
        $this->assertSame([0, 2, 1], [$set['status'], $set['newStatus'], $set['RowVersion']]);
        $this->assertSame([2, 2], array_column($this->items($line), 3));
        $job = $this->fixture->pdo()->query('SELECT end_reason, ended_by FROM ' . DB_PREFIX . "regalia_assignment WHERE item_id = {$item}")->fetch(PDO::FETCH_NUM);
        $this->assertSame(['done', $this->officer], [$job[0], (int) $job[1]]);
        $this->assertSame('none', Regalia::access($maker, $recipient)['Level']);
    }

    // ---- CourtAjax ---------------------------------------------------------

    /** One CourtAjax request, in a child process because its replies exit. */
    private function endpoint(string $action, array $post, ?int $uid = null, array $server = []): array
    {
        $out = [];
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/Support/court_update_award_driver.php') . ' '
            . escapeshellarg((string) json_encode(['uid' => $uid ?? $this->officer, 'action' => $action, 'post' => array_map('strval', $post), 'server' => $server])) . ' 2>/dev/null', $out);
        $reply = json_decode((string) end($out), true);
        $this->assertIsArray($reply, $action . ': ' . implode("\n", $out));

        return $reply;
    }

    public function testTheItemEndpoints(): void
    {
        $line = $this->line();
        $maker = $this->player('maker');

        $added = $this->endpoint('regalia_item_add', ['CourtAwardId' => $line, 'Piece' => 'belt', 'MakerId' => $maker, 'RowVersion' => 0]);
        $this->assertSame(['status', 'RowVersion', 'message', 'Regalia'], array_keys($added));
        $this->assertSame([0, 1, '', 1], [$added['status'], $added['RowVersion'], $added['message'], $added['Regalia']['Status']]);
        $item = $added['Regalia']['Items'][0]['ItemId'];

        $updated = $this->endpoint('regalia_item_update', ['ItemId' => $item, 'Status' => 4, 'Notes' => 'brass', 'RowVersion' => 1]);
        $this->assertSame([4, 'brass'], [$updated['Regalia']['Status'], $updated['Regalia']['Items'][0]['Notes']]);
        $this->assertSame(9, $this->endpoint('regalia_item_update', ['ItemId' => $item, 'Status' => 2, 'RowVersion' => 1])['status']);
        $this->assertSame(1, $this->endpoint('regalia_item_update', ['ItemId' => $item, 'RowVersion' => 2])['status']);

        $pieces = $this->endpoint('regalia_piece_options', ['CourtAwardId' => $line])['Pieces'];
        $this->assertCount(count(RegaliaCatalog::PIECES), $pieces);

        $removed = $this->endpoint('regalia_item_remove', ['ItemId' => $item, 'RowVersion' => 2]);
        $this->assertSame([0, []], [$removed['status'], $removed['Regalia']['Items']]);
        $this->assertSame(9, $this->endpoint('regalia_item_remove', ['ItemId' => $item, 'RowVersion' => 3])['status']);

        $bulk = $this->endpoint('regalia_bulk', ['CourtId' => $this->courtId, 'Action' => 'rest_not_needed']);
        $this->assertSame(['status' => 0, 'Changed' => 1], $bulk);
    }

    public function testTheItemEndpointsNeedAPostFromThisSiteByAnOfficerOfThatCourt(): void
    {
        $line = $this->line();
        $item = $this->fixture->addItem($line, 'belt');
        $stranger = $this->player('stranger');
        foreach (['regalia_item_add', 'regalia_item_update', 'regalia_item_remove', 'regalia_bulk', 'regalia_piece_options'] as $action) {
            $post = ['CourtId' => $this->courtId, 'CourtAwardId' => $line, 'ItemId' => $item, 'Piece' => 'sash', 'Action' => 'rest_not_needed', 'RowVersion' => 0];
            if ($action === 'regalia_item_update') {
                unset($post['CourtAwardId']);
            }
            $this->assertSame(5, $this->endpoint($action, $post, 0)['status'], $action);
            $this->assertSame(3, $this->endpoint($action, $post, $stranger)['status'], $action);
            $this->assertSame(1, $this->endpoint($action, $post, null, ['REQUEST_METHOD' => 'GET'])['status'], $action);
            $this->assertSame(3, $this->endpoint($action, $post, null, ['HTTP_ORIGIN' => 'https://evil.example'])['status'], $action);
        }
        $this->assertSame([['belt', '', 0, 0, '']], $this->items($line));
        $this->assertSame(0, $this->version($line));
    }

    public function testPrepopulateCarriesThePiecesAndASecondPressAddsNothing(): void
    {
        $recipient = $this->player();
        $maker = $this->player('maker');
        ['line' => $line] = $this->recommended($recipient);
        $this->add($line, ['Piece' => 'sash', 'MakerId' => $maker]);
        $edited = $this->line($this->player('edited'));
        $ka = (int) $this->fixture->value('court_award', 'kingdomaward_id', "court_award_id = {$line}");
        $this->setLine($edited, ['kingdomaward_id' => $ka, 'rank' => 2]);
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "court SET status = 'complete', court_date = '2999-01-01' WHERE court_id = {$this->courtId}");
        $next = $this->fixture->addCourt($this->kingdom, $this->park);

        $this->assertSame(['status' => 0, 'added' => 2], $this->endpoint('prepopulate_from_last_court', ['CourtId' => $next]));

        $new = (int) $this->fixture->value('court_award', 'court_award_id', "court_id = {$next} AND mundane_id = {$recipient}");
        $this->assertSame([['sash', '', $maker, 1, '']], $this->items($new));

        // Its rank edited, the recommendation's line no longer matches by honor: it
        // is handed back as already here, and neither counted nor copied to.
        $this->setLine($new, ['rank' => 3]);
        $this->fixture->pdo()->exec('DELETE FROM ' . DB_PREFIX . "court_regalia_item WHERE court_award_id = {$new}");
        $this->setLine($new, ['regalia_status' => 0, 'regalia_maker_id' => 0]);
        $this->assertSame(['status' => 0, 'added' => 0], $this->endpoint('prepopulate_from_last_court', ['CourtId' => $next]));
        $this->assertSame([], $this->items($new));
    }
}

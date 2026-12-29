<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * CourtAjax/update_award and set_award_tracking_status once regalia is a list of
 * items: what a planner tab left open through the deploy may still save, and
 * that a line's other fields save whatever happens to its regalia.
 */
final class CourtUpdateAwardOldTabTest extends TestCase
{
    private const OLD_TAB = 'This page is out of date. Reload it to change regalia.';

    private RegaliaFixture $fixture;
    private int $park = 0;
    private int $courtId = 0;
    private int $officer = 0;
    private int $maker = 0;
    private int $line = 0;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->fixture = RegaliaFixture::create();
        $this->park = $this->fixture->firstParkId();
        $this->courtId = $this->fixture->addCourt($this->fixture->kingdomIdForPark($this->park), $this->park);
        $this->officer = $this->fixture->addParkOfficer($this->park);
        $this->maker = $this->fixture->addPlayer($this->park, 'maker')['mundane_id'];
        $this->line = $this->fixture->addCourtLine($this->courtId, $this->fixture->addPlayer($this->park, 'wearer')['mundane_id']);
    }

    protected function tearDown(): void
    {
        if (isset($this->fixture)) {
            $this->fixture->cleanup();
        }
    }

    /** One request, in a child process because CourtAjax replies exit. */
    private function endpoint(string $action, array $post, bool $itemsUnreadable = false): array
    {
        $out = [];
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/Support/court_update_award_driver.php') . ' '
            . escapeshellarg((string) json_encode([
                'uid' => $this->officer,
                'action' => $action,
                'post' => array_map('strval', ['CourtAwardId' => $this->line] + $post),
                'itemsUnreadable' => $itemsUnreadable,
            ])) . ' 2>/dev/null', $out);
        $reply = json_decode((string) end($out), true);
        $this->assertIsArray($reply, $action . ': ' . implode("\n", $out));

        return $reply;
    }

    private function column(string $column): mixed
    {
        return $this->fixture->value('court_award', $column, "court_award_id = {$this->line}");
    }

    /** @return array{Maker: int, Status: int} */
    private function item(int $id): array
    {
        return [
            'Maker' => (int) $this->fixture->value('court_regalia_item', 'maker_id', "item_id = {$id}"),
            'Status' => (int) $this->fixture->value('court_regalia_item', 'status', "item_id = {$id}"),
        ];
    }

    public function testAnOldTabThatChangedNoRegaliaSavesTheOtherFields(): void
    {
        $item = RegaliaCourt::addItem($this->officer, $this->line, ['Piece' => 'hood', 'MakerId' => $this->maker], 0)['Regalia']['Items'][0]['ItemId'];

        $reply = $this->endpoint('update_award', ['Notes' => 'Bring the banner', 'RegaliaMakerId' => $this->maker, 'RegaliaGarments' => '["sash"]', 'RowVersion' => 1]);

        $this->assertSame(0, $reply['status']);
        $this->assertArrayNotHasKey('RegaliaMakerId', $reply);
        $this->assertSame(['Bring the banner', 2], [$this->column('notes'), (int) $this->column('row_version')]);
        $this->assertSame(['Maker' => $this->maker, 'Status' => 1], $this->item($item));
        $this->assertSame(1, $this->fixture->count('court_regalia_item', "court_award_id = {$this->line}"));

        // On a line with no regalia the old page sends 0.
        $this->endpoint('regalia_item_remove', ['ItemId' => $item, 'RowVersion' => 2]);
        $this->assertSame(0, $this->endpoint('update_award', ['Notes' => 'Later', 'RegaliaMakerId' => 0, 'RowVersion' => 3])['status']);
        $this->assertSame('Later', $this->column('notes'));
    }

    public function testAnOldTabThatChangedTheMakerSavesNothing(): void
    {
        $item = RegaliaCourt::addItem($this->officer, $this->line, ['Piece' => 'hood', 'MakerId' => $this->maker], 0)['Regalia']['Items'][0]['ItemId'];

        foreach ([0, $this->officer] as $sent) {
            $this->assertSame(
                ['status' => 1, 'error' => self::OLD_TAB],
                $this->endpoint('update_award', ['Notes' => 'Bring the banner', 'RegaliaMakerId' => $sent, 'RowVersion' => 1])
            );
        }

        $this->assertSame(['', 1], [(string) $this->column('notes'), (int) $this->column('row_version')]);
        $this->assertSame(['Maker' => $this->maker, 'Status' => 1], $this->item($item));
    }

    public function testNotesSaveWhenItemsCannotBeRead(): void
    {
        $this->fixture->addItem($this->line, 'hood');

        $this->assertSame(0, $this->endpoint('update_award', ['Notes' => 'Bring the banner', 'RowVersion' => 0], true)['status']);
        $this->assertSame('Bring the banner', $this->column('notes'));

        // The switch does stop item reads: a regalia write fails, and says so.
        $this->assertSame(
            ['status' => 1, 'error' => 'That could not be saved, so nothing was changed. Please try again.'],
            $this->endpoint('set_award_tracking_status', ['Type' => 'regalia', 'Status' => 5, 'RowVersion' => 1], true)
        );
        $this->assertSame(1, (int) $this->column('row_version'));
    }

    public function testALinesRegaliaStatusThroughTheEndpoint(): void
    {
        $version = 0;
        foreach ([1, 2, 4] as $status) {
            $this->assertSame(
                ['status' => 1, 'error' => 'Choose which piece first.'],
                $this->endpoint('set_award_tracking_status', ['Type' => 'regalia', 'Status' => $status, 'RowVersion' => $version])
            );
        }
        foreach ([5, 0] as $status) {
            $this->assertSame(
                ['status' => 0, 'newStatus' => $status, 'RowVersion' => ++$version, 'Regalia' => ['Status' => $status, 'Items' => []]],
                $this->endpoint('set_award_tracking_status', ['Type' => 'regalia', 'Status' => $status, 'RowVersion' => $version - 1])
            );
        }

        $items = [$this->fixture->addItem($this->line, 'hood', ['maker_id' => $this->maker]), $this->fixture->addItem($this->line, 'belt')];
        $reply = $this->endpoint('set_award_tracking_status', ['Type' => 'regalia', 'Status' => 4, 'RowVersion' => $version]);
        $this->assertSame([0, 4, [4, 4]], [$reply['status'], $reply['newStatus'], array_column($reply['Regalia']['Items'], 'Status')]);
        foreach ($items as $item) {
            $this->assertSame(4, $this->item($item)['Status']);
        }
    }
}

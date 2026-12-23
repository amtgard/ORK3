<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'model/model.Regalia.php';
require_once DIR_UI . 'controller/controller.Regalia.php';
require_once DIR_UI . 'controller/controller.RegaliaAjax.php';

/**
 * The Regalia Desk: who may open it, which pieces it lists, its counts, and the
 * group reminder. The reminder runs on a park nobody has attended lately, so
 * only this test's players are ever active there or sent anything.
 */
final class RegaliaDeskTest extends TestCase
{
    private const TOO_FEW = 'Too few people to remind without singling someone out. Mention it at your next park day.';
    private const MESSAGE = 'A few sizes are missing from your regalia profile. Three are enough to get started. Everyone here with missing sizes gets this message.';

    private RegaliaFixture $fixture;
    private int $park = 0;
    private int $kingdom = 0;
    private int $courtId = 0;
    private int $officer = 0;
    private int $kofficer = 0;
    private int $coord = 0;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        unset($_SESSION['is_authorized_mundane_id']);
        Legend::clearMemo();
        $this->fixture = RegaliaFixture::create();
        $this->park = (int) $this->fixture->pdo()->query(
            'SELECT p.park_id FROM ' . DB_PREFIX . 'park p WHERE p.kingdom_id > 0 AND NOT EXISTS (
                 SELECT 1 FROM ' . DB_PREFIX . 'mundane m JOIN ' . DB_PREFIX . 'attendance a ON a.mundane_id = m.mundane_id
                 WHERE m.park_id = p.park_id AND a.date >= CURDATE() - INTERVAL 7 MONTH)
             ORDER BY p.park_id LIMIT 1'
        )->fetchColumn();
        $this->assertGreaterThan(0, $this->park, 'the test database needs a park with no recent attendance');
        $this->kingdom = $this->fixture->kingdomIdForPark($this->park);
        $this->courtId = $this->fixture->addCourt($this->kingdom, $this->park);
        $this->officer = $this->standing($this->fixture->addParkOfficer($this->park));
        $this->kofficer = $this->standing($this->fixture->addKingdomOfficer($this->kingdom, $this->park));
        $this->coord = $this->coordinator($this->kingdom, $this->park);
    }

    protected function tearDown(): void
    {
        if (!isset($this->fixture)) {
            return;
        }
        foreach ([$this->officer, $this->kofficer] as $sender) {
            $this->fixture->pdo()->exec('DELETE FROM ' . DB_PREFIX . "regalia_reminder WHERE sent_by = {$sender}");
        }
        foreach ($this->attendance as $id) {
            $this->fixture->pdo()->exec('DELETE FROM ' . DB_PREFIX . "attendance WHERE attendance_id = {$id}");
        }
        $this->fixture->cleanup();
    }

    /** @var list<int> */
    private array $attendance = [];

    private function set(string $table, string $where, string $sets): void
    {
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "{$table} SET {$sets} WHERE {$where}");
    }

    private function standing(int $id): int
    {
        $this->set('mundane', "mundane_id = {$id}", 'penalty_box = 0, suspended = 0, active = 1');

        return $id;
    }

    private function player(string $suffix = 'wearer', int $park = 0): int
    {
        return $this->standing($this->fixture->addPlayer($park ?: $this->park, $suffix)['mundane_id']);
    }

    private function coordinator(int $kingdom, int $park): int
    {
        $id = $this->player('coord', $park);
        $this->fixture->pdo()->exec(
            'INSERT INTO ' . DB_PREFIX . "regalia_coordinator (kingdom_id, mundane_id, appointed_by) VALUES ({$kingdom}, {$id}, {$id})"
        );

        return $id;
    }

    private function item(int $recipient, int $courtId = 0, array $item = [], string $lineStatus = 'planned'): int
    {
        $line = $this->fixture->addCourtLine($courtId ?: $this->courtId, $recipient, 0, $lineStatus);

        return $this->fixture->addItem($line, (string) ($item['piece'] ?? 'hood'), $item);
    }

    /** @return array<int, array<string, mixed>> desk rows by item id */
    private function desk(int $uid, string $scope = 'kingdom', int $id = 0): array
    {
        $desk = RegaliaDesk::jobs($uid, $scope, $id ?: ($scope === 'park' ? $this->park : $this->kingdom));
        $this->assertSame(0, $desk['Status'], (string) json_encode($desk));

        return array_column($desk['Jobs'], null, 'ItemId');
    }

    private function counts(int $uid): array
    {
        return RegaliaDesk::jobs($uid, 'park', $this->park)['Counts'];
    }

    public function testTheViewersOwnItemIsNeitherListedNorCounted(): void
    {
        $this->item($this->player());
        $rows = $this->desk($this->coord);
        $counts = $this->counts($this->officer);
        $mine = $this->item($this->officer);

        $this->assertArrayNotHasKey($mine, $this->desk($this->officer, 'park'));
        $this->assertSame($counts, $this->counts($this->officer));

        $own = $this->item($this->coord);
        $this->assertArrayNotHasKey($own, $this->desk($this->coord));
        $this->assertCount(count($rows) + 1, $this->desk($this->coord), 'only the officer\'s line was added');
    }

    public function testAnItemTheViewerIsMakingIsNotCountedAsNotSent(): void
    {
        $maker = $this->player('maker');
        $wearer = $this->player();
        $before = $this->counts($this->officer);
        $needs = $this->item($wearer);
        $sendable = $this->item($wearer, 0, ['piece' => 'belt', 'maker_id' => $maker, 'status' => Court::REGALIA_IN_PROGRESS]);
        $mine = $this->item($wearer, 0, ['piece' => 'sash', 'maker_id' => $this->officer, 'status' => Court::REGALIA_ASSIGNED]);
        $after = $this->counts($this->officer);

        $this->assertSame(1, $after['NeedsMaker'] - $before['NeedsMaker']);
        $this->assertSame(1, $after['NotSent'] - $before['NotSent']);
        $this->assertSame(1, $after['InProgress'] - $before['InProgress']);
        $this->assertSame(3, $after['WaitingSizes'] - $before['WaitingSizes']);
        $rows = $this->desk($this->officer, 'park');
        $this->assertTrue($rows[$mine]['Mine']);
        $this->assertSame('none', $rows[$sendable]['Sent']);
        $this->assertSame('missing', $rows[$needs]['Readiness']['State']);
        $this->assertTrue($rows[$needs]['CanPlan']);
    }

    public function testOnlyThisKingdomsActiveCoordinatorsAndOfficersOpenTheDesk(): void
    {
        $this->assertTrue(RegaliaDesk::canOpenDesk($this->coord, 'kingdom', $this->kingdom));
        $this->assertTrue(RegaliaDesk::canOpenDesk($this->kofficer, 'kingdom', $this->kingdom));
        $this->assertTrue(RegaliaDesk::canOpenDesk($this->kofficer, 'park', $this->park));
        $this->assertTrue(RegaliaDesk::canOpenDesk($this->officer, 'park', $this->park));
        $this->assertFalse(RegaliaDesk::canOpenDesk($this->officer, 'kingdom', $this->kingdom));
        $this->assertFalse(RegaliaDesk::canOpenDesk($this->coord, 'park', $this->park));
        $this->assertFalse(RegaliaDesk::canOpenDesk($this->player(), 'kingdom', $this->kingdom));
        $this->assertFalse(RegaliaDesk::canOpenDesk($this->coord, 'unit', $this->kingdom));
        $this->assertSame([$this->kingdom], RegaliaDesk::desksFor($this->coord));

        $elsewhere = $this->fixture->parkOutsideKingdom($this->kingdom);
        $foreign = $this->coordinator($this->fixture->kingdomIdForPark($elsewhere), $elsewhere);
        $this->assertFalse(RegaliaDesk::canOpenDesk($foreign, 'kingdom', $this->kingdom));
        $this->assertSame(3, RegaliaDesk::jobs($foreign, 'kingdom', $this->kingdom)['Status']);
        $this->assertSame(3, RegaliaDesk::reminder($foreign, 'kingdom', $this->kingdom, false)['Status']);
        $this->assertSame(3, RegaliaDesk::sizes($foreign, 'kingdom', $this->kingdom)['Status']);

        $this->set('mundane', "mundane_id = {$this->coord}", 'suspended = 1');
        $this->assertFalse(RegaliaDesk::canOpenDesk($this->coord, 'kingdom', $this->kingdom), 'suspended');
        $this->set('mundane', "mundane_id = {$this->coord}", "suspended = 0, park_id = {$elsewhere}, kingdom_id = " . $this->fixture->kingdomIdForPark($elsewhere));
        $this->assertFalse(RegaliaDesk::canOpenDesk($this->coord, 'kingdom', $this->kingdom), 'moved away');
        $this->assertSame([], RegaliaDesk::desksFor($this->coord));
    }

    public function testEachDeskListsItsOwnCourtsAndOnlyUnfinishedPieces(): void
    {
        $wearer = $this->player();
        $atKingdom = $this->fixture->addCourt($this->kingdom, 0);
        $old = $this->fixture->addCourt($this->kingdom, $this->park);
        $recent = $this->fixture->addCourt($this->kingdom, $this->park);
        $this->set('court', "court_id = {$old}", 'court_date = CURDATE() - INTERVAL 7 MONTH');
        $this->set('court', "court_id = {$recent}", 'court_date = CURDATE() - INTERVAL 5 MONTH');

        $here = $this->item($wearer);
        $kingdomOnly = $this->item($wearer, $atKingdom);
        $lapsed = $this->item($wearer, $old);
        $past = $this->item($wearer, $recent);
        $skipped = $this->item($wearer, 0, [], 'cancelled');
        $done = $this->item($wearer, 0, ['status' => Court::REGALIA_COMPLETE]);
        $unneeded = $this->item($wearer, 0, ['status' => Court::REGALIA_NOT_NEEDED]);

        $mine = [$here, $kingdomOnly, $lapsed, $past, $skipped, $done, $unneeded];
        $listed = fn (array $rows): array => array_values(array_intersect($mine, array_keys($rows)));
        $this->assertSame([$here, $past], $listed($this->desk($this->officer, 'park')));
        $this->assertSame([$here, $kingdomOnly, $past], $listed($this->desk($this->coord)));
    }

    // ---- The group reminder -------------------------------------------------

    private function attend(int $id, string $when = 'CURDATE() - INTERVAL 1 MONTH'): int
    {
        $this->fixture->pdo()->exec(
            'INSERT INTO ' . DB_PREFIX . "attendance (mundane_id, class_id, date, date_year, date_month, date_week3, date_week6, park_id, kingdom_id,
                 event_id, event_calendardetail_id, credits, persona, flavor, note, by_whom_id, entered_at)
             VALUES ({$id}, 1, {$when}, 2026, 1, 1, 1, {$this->park}, {$this->kingdom}, 0, 0, 1, '', '', '', 0, NOW())"
        );
        $this->attendance[] = (int) $this->fixture->pdo()->lastInsertId();

        return $id;
    }

    private function active(): int
    {
        return $this->attend($this->player());
    }

    private function notices(): int
    {
        return $this->fixture->count('notification', "type = 'regalia_reminder' AND mundane_id IN (SELECT mundane_id FROM " . DB_PREFIX . "mundane WHERE park_id = {$this->park})");
    }

    private function records(): int
    {
        return $this->fixture->count('regalia_reminder', "park_id = {$this->park}");
    }

    public function testTheReminderSkipsEveryoneItShould(): void
    {
        $eligible = [$this->active(), $this->active(), $this->active(), $this->active(), $this->active()];
        Regalia::save($eligible[0], $eligible[0], ['Fields' => ['head' => '22', 'hood_drape' => '30']]);

        $optedOut = $this->active();
        Regalia::save($optedOut, $optedOut, ['NoReminders' => '1']);
        $legend = $this->active();
        $this->fixture->setLegend($legend, 2020);
        $suspended = $this->active();
        $this->set('mundane', "mundane_id = {$suspended}", 'suspended = 1');
        $inactive = $this->active();
        $this->set('mundane', "mundane_id = {$inactive}", 'active = 0');
        $this->attend($this->player(), 'CURDATE() - INTERVAL 7 MONTH');
        $complete = $this->active();
        Regalia::save($complete, $complete, ['Fields' => ['head' => '22', 'hood_drape' => '30', 'sash_loop' => '60']]);

        // Active: the five, the opted out and the complete one.
        $this->assertSame(['Status' => 0, 'Given' => 1, 'Active' => 7], RegaliaDesk::sizes($this->officer, 'park', $this->park));

        $preview = RegaliaDesk::reminder($this->officer, 'park', $this->park, false);
        $this->assertSame(['Status' => 0, 'Recipients' => 5, 'Message' => self::MESSAGE], $preview);
        $this->assertSame([0, 0], [$this->notices(), $this->records()], 'a preview writes nothing');

        $sent = RegaliaDesk::reminder($this->officer, 'park', $this->park, true);
        $this->assertSame([0, 5], [$sent['Status'], $sent['Recipients']]);
        $this->assertNotEmpty($sent['LastSentAt']);
        $this->assertSame([5, 1], [$this->notices(), $this->records()]);
        foreach ($eligible as $id) {
            $this->assertSame(
                UIR . 'Regalia/profile/' . $id,
                $this->fixture->value('notification', 'link', "mundane_id = {$id} AND type = 'regalia_reminder'")
            );
        }

        // Within 60 days, by anyone, for the same park.
        foreach ([[$this->officer, false], [$this->kofficer, true]] as [$who, $send]) {
            $again = RegaliaDesk::reminder($who, 'park', $this->park, $send);
            $this->assertSame([1, 0, $sent['LastSentAt']], [$again['Status'], $again['Recipients'], $again['LastSentAt']]);
        }
        $this->assertSame([5, 1], [$this->notices(), $this->records()]);

        $this->set('regalia_reminder', "park_id = {$this->park}", 'sent_at = NOW() - INTERVAL 61 DAY');
        $this->assertSame(0, RegaliaDesk::reminder($this->officer, 'park', $this->park, false)['Status']);
    }

    public function testAReminderForFewerThanFiveIsRefused(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $this->active();
        }
        foreach ([false, true] as $send) {
            $r = RegaliaDesk::reminder($this->officer, 'park', $this->park, $send);
            $this->assertSame([1, 0, self::TOO_FEW], [$r['Status'], $r['Recipients'], $r['Message']]);
        }
        $this->assertSame([0, 0], [$this->notices(), $this->records()]);
    }

    // ---- The page and its endpoint -----------------------------------------

    private function page(int $viewer, string $arg): Controller_Regalia
    {
        $page = (new ReflectionClass(Controller_Regalia::class))->newInstanceWithoutConstructor();
        $page->session = (object) ['user_id' => $viewer];
        $page->data = [];
        $page->Regalia = new Model_Regalia();
        $page->desk($arg);

        return $page;
    }

    private function html(Controller_Regalia $page): string
    {
        return (static function (string $tpl, array $data): string {
            extract($data);
            ob_start();
            include $tpl;

            return (string) ob_get_clean();
        })(DIR_UI . 'template/revised-frontend/' . basename($page->template), $page->data);
    }

    /** A maker who listed a piece for themselves was given no sizes, so an officer may still send it. */
    public function testAPieceOnItsMakersOwnListCanBeSentByAnotherOfficer(): void
    {
        $item = $this->item($this->player(), 0, ['maker_id' => $this->coord, 'status' => Court::REGALIA_ASSIGNED]);
        $this->assertSame(0, RegaliaCourt::send($this->coord, $item, $this->coord, 'hood')['Status']);
        $row = function (int $viewer, int $item): string {
            $html = $this->html($this->page($viewer, "park/{$this->park}"));
            $this->assertSame(1, preg_match('#<tr data-item-id="' . $item . '".*?</tr>#s', $html, $m));

            return $m[0];
        };

        $seen = $row($this->officer, $item);
        $this->assertStringContainsString('On their work list', $seen);
        $this->assertStringContainsString('rg-desk-send', $seen);
        $this->assertStringNotContainsString('rg-desk-stop', $seen);
        $this->assertSame(0, RegaliaCourt::send($this->officer, $item, $this->coord, 'hood')['Status']);

        $own = $this->item($this->player(), 0, ['maker_id' => $this->officer, 'status' => Court::REGALIA_ASSIGNED]);
        $this->assertSame(0, RegaliaCourt::send($this->officer, $own, $this->officer, 'hood')['Status']);
        $mine = $row($this->officer, $own);
        $this->assertStringContainsString('On your work list', $mine);
        $this->assertStringContainsString('Take it off', $mine);
        $this->assertStringNotContainsString('Stop sharing', $mine);
        $this->assertStringNotContainsString('rg-desk-send', $mine);
    }

    public function testThePageSplitsTheRouteAndRendersTheDesk(): void
    {
        $maker = $this->player('maker');
        $wearer = $this->player();
        $item = $this->item($wearer, 0, ['maker_id' => $maker, 'status' => Court::REGALIA_ASSIGNED]);

        $page = $this->page($this->coord, "kingdom/{$this->kingdom}");
        $html = $this->html($page);

        $this->assertStringContainsString('Regalia Desk', $html);
        $this->assertStringContainsString('data-item-id="' . $item . '"', $html);
        $this->assertStringContainsString('active players have given the starter sizes.', $html);
        $this->assertStringContainsString('rg-desk-send', $html);
        $this->assertStringNotContainsString('title="', $html);
    }

    public function testTheReminderEndpointSplitsItsRoute(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->active();
        }
        $ajax = (new ReflectionClass(RegaliaDeskAjaxProbe::class))->newInstanceWithoutConstructor();
        $ajax->session = (object) ['user_id' => $this->officer];
        $ajax->Regalia = new Model_Regalia();
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['Preview' => '1'];
        try {
            $ajax->remind("park/{$this->park}");
        } finally {
            unset($_SERVER['REQUEST_METHOD']);
            $_POST = [];
        }

        $this->assertSame(['status' => 0, 'recipients' => 5, 'message' => self::MESSAGE], $ajax->sent);
        $this->assertSame(0, $this->records());
    }
}

/** The endpoint with its reply kept instead of printed. */
final class RegaliaDeskAjaxProbe extends Controller_RegaliaAjax
{
    /** @var array<string, mixed> */
    public array $sent = [];

    protected function isSameOrigin(): bool
    {
        return true;
    }

    protected function jsonOut(array $payload): void
    {
        $this->sent = $payload;
    }
}

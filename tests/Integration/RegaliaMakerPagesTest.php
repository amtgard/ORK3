<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'model/model.Regalia.php';
require_once DIR_UI . 'controller/controller.Regalia.php';
require_once DIR_UI . 'controller/controller.Recommendations.php';

/**
 * What makers and everyone else read: the recipient's sheet, the maker's work
 * list, and the regalia credits on the public court report, award details and
 * the Recommendations Manager dot.
 */
final class RegaliaMakerPagesTest extends TestCase
{
    private const SURPRISE = 'Keep this a surprise unless the officer says otherwise.';

    private RegaliaFixture $fixture;
    private int $park = 0;
    private int $kingdom = 0;
    private int $courtId = 0;
    private int $officer = 0;
    private int $maker = 0;
    private int $wearer = 0;
    /** @var list<int> */
    private array $awardsIds = [];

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
        $this->courtId = $this->court('2027-03-14', 'Spring Crown Court');
        $this->officer = $this->standing($this->fixture->addParkOfficer($this->park));
        $this->maker = $this->player('maker');
        $this->wearer = $this->player();
    }

    protected function tearDown(): void
    {
        if (isset($this->fixture)) {
            foreach ($this->awardsIds as $id) {
                $this->fixture->pdo()->exec('DELETE FROM ' . DB_PREFIX . "awards WHERE awards_id = {$id}");
            }
            $this->fixture->cleanup();
        }
    }

    // ---- The sheet -----------------------------------------------------------

    public function testATwoPieceMakerSeesSharedSizesOnceAndNothingFromOtherPieces(): void
    {
        $this->save($this->wearer, ['head' => '22', 'hood_drape' => '30', 'chest' => '40', 'sash_loop' => '60']);
        $this->sent('hood');
        $this->sent('circlet');

        $html = $this->sheet($this->maker);

        $this->assertSame(1, substr_count($html, 'data-measure="head"'));
        $this->assertSame(1, substr_count($html, 'data-measure="hood_drape"'));
        $this->assertStringNotContainsString('data-measure="chest"', $html);
        $this->assertStringNotContainsString('data-measure="sash_loop"', $html);
        $this->assertStringContainsString('To make', $html);
        $this->assertStringContainsString(self::SURPRISE, $html);
        $this->assertStringContainsString('id="piece-hood"', $html);
        $this->assertStringContainsString('id="piece-circlet"', $html);
        $this->assertStringContainsString('Spring Crown Court', $html);
        $this->assertStringContainsString('Used for', $html);
        $this->assertStringContainsString('Body measurements. No ease or seam allowance added.', $html);
        $this->assertStringContainsString('Please destroy this sheet when you finish.', $html);
        $this->assertStringContainsString('class="rg-fig"', $html);
        $this->assertStringNotContainsString('id="rg-assignments"', $html);
    }

    public function testMissingSizesComeFirstWithCautionsTipsAndWhatToAvoid(): void
    {
        $this->save($this->wearer, ['waist' => '34', 'chest' => '40', 'avoid_materials' => 'wool', 'fav_colors' => 'blue', 'general_notes' => 'left arm <b>']);
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "regalia_value SET checked_at = NOW() - INTERVAL 3 YEAR WHERE mundane_id = {$this->wearer} AND field_key = 'chest'");
        [, $item] = $this->sent('belt');
        $this->sent('surcoat');
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "court_regalia_item SET notes = 'red <silk>' WHERE item_id = {$item}");

        $html = $this->sheet($this->maker);

        $this->assertLessThan(strpos($html, 'data-measure="waist"'), strpos($html, 'data-measure="head"'), 'missing required sizes first');
        $this->assertLessThan(strpos($html, 'data-measure="chest"'), strpos($html, 'data-measure="hip"'));
        $this->assertLessThan(strpos($html, 'data-measure="head"'), strpos($html, '>Avoid<'), 'materials to avoid come before the sizes');
        $this->assertStringContainsString('Measured without garb. Allow extra.', $html);
        $this->assertStringContainsString('Cut the body to the larger of chest and hips.', $html);
        $this->assertStringContainsString('Over 2 years old', $html);
        $this->assertStringContainsString('red &lt;silk&gt;', $html);
        $this->assertStringContainsString('left arm &lt;b&gt;', $html);
        $this->assertStringContainsString('Wool', $html);
        $this->assertStringContainsString('Would also help', $html);
    }

    public function testAPickedMakerOrOfficerSeesToMakeOnlyWithAJob(): void
    {
        $this->save($this->wearer, ['head' => '22', 'chest' => '40']);
        $picked = $this->player('picked');
        Regalia::addMaker($this->wearer, $picked);
        $second = $this->standing($this->fixture->addParkOfficer($this->park, 'second'));

        foreach ([$picked, $second] as $viewer) {
            $html = $this->sheet($viewer);
            $this->assertStringNotContainsString('To make', $html);
            $this->assertStringNotContainsString(self::SURPRISE, $html);
            $this->assertStringContainsString('data-measure="chest"', $html, 'everything on file');

            $this->sent('hood', $viewer);
            $html = $this->sheet($viewer);
            $this->assertStringContainsString('To make', $html);
            $this->assertStringContainsString(self::SURPRISE, $html);
            $this->assertStringContainsString('data-measure="chest"', $html);
        }
        $this->assertStringContainsString('Give a maker a job', $this->sheet($second));
        $this->assertStringNotContainsString('Give a maker a job', $this->sheet($picked));
    }

    // ---- The work list -------------------------------------------------------

    public function testTheWorkListOrdersByCourtDateAndSaysWhatEachJobNeeds(): void
    {
        $this->save($this->wearer, ['head' => '22']);
        $undated = $this->court('0000-00-00', 'Someday Court');
        $soon = $this->court(date('Y-m-d', strtotime('+26 days')), 'Soon Court');
        $past = $this->court(date('Y-m-d', strtotime('-2 days')), 'Past Court');
        [, , $someday] = $this->sent('sash', 0, $undated);
        $manual = Regalia::assign($this->officer, $this->wearer, $this->maker, 'favor')['AssignmentId'];
        [, , $later] = $this->sent('circlet', 0, $soon);
        [, , $gone] = $this->sent('belt', 0, $past);

        $page = $this->page($this->maker, 'work');
        $this->assertSame([$gone, $later, $someday, $manual], array_column($page->data['Work']['Jobs'], 'AssignmentId'), 'undated last');
        $this->assertSame([false], array_values(array_unique(array_column($page->data['Work']['Jobs'], 'KeepsAccess'))));
        $html = $this->render($page);

        foreach (['No court', 'Court has passed', '26 days', 'Missing 1: sash loop', 'No sizes needed', 'Ready', 'Not started', 'Needed by', 'Ask the officer', 'I cannot make this'] as $text) {
            $this->assertStringContainsString($text, $html, $text);
        }
        $this->assertStringNotContainsString('Access ends', $this->row($html, $later));
        $this->assertStringNotContainsString('Ask the officer', $this->row($html, $later), 'nothing is missing');
        $this->assertStringContainsString('rg-work-started', $this->row($html, $later));
        $this->assertStringNotContainsString('rg-work-started', $this->row($html, $manual), 'nothing to start without a court');
        $this->assertStringNotContainsString('rg-changed', $html);

        Regalia::started($this->maker, $later);
        Regalia::markSeen($this->maker, $this->wearer);
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "regalia_assignment SET seen_at = NOW() - INTERVAL 1 DAY, expires_at = NOW() + INTERVAL 5 DAY WHERE assignment_id = {$later}");
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "regalia_value SET updated_at = NOW() - INTERVAL 2 DAY, checked_at = NOW() - INTERVAL 2 YEAR WHERE mundane_id = {$this->wearer}");
        $this->assertSame(0, Regalia::recheck($this->wearer)['Status']);
        $html = $this->render($this->page($this->maker, 'work'));
        $this->assertStringNotContainsString('rg-changed', $html, '"Still right?" is not a change');
        $this->assertStringContainsString('In progress', $this->row($html, $later));
        $this->assertStringContainsString('Access ends', $this->row($html, $later));
        $this->assertStringNotContainsString('rg-work-started', $this->row($html, $later));

        $this->save($this->wearer, ['head' => '23']);
        $this->assertStringContainsString('rg-changed', $this->row($this->render($this->page($this->maker, 'work')), $later));
    }

    public function testASelfJobAndAPickedMakerKeepTheirViewAfterDone(): void
    {
        [, $item] = $this->item('hood', $this->officer);
        RegaliaCourt::send($this->officer, $item, $this->officer, 'hood');

        $page = $this->page($this->officer, 'work');
        $this->assertSame([true], array_values(array_unique(array_column($page->data['Work']['Jobs'], 'KeepsAccess'))));
        $html = $this->render($page);
        $this->assertStringContainsString('data-keeps="1"', $html);
        $this->assertStringNotContainsString('rg-work-ask', $html);
        $this->assertStringNotContainsString('rg-work-decline', $html);

        Regalia::addMaker($this->wearer, $this->maker);
        $this->sent('belt');
        $page = $this->page($this->maker, 'work');
        $this->assertSame([true], array_values(array_unique(array_column($page->data['Work']['Jobs'], 'KeepsAccess'))));
        $this->assertStringContainsString('rg-work-picked-table', $this->render($page));
    }

    public function testAnEmptyWorkListSaysWhatWillAppear(): void
    {
        $this->assertStringContainsString(
            'No jobs right now. When an officer sends you one, it appears here with its sizes and court date.',
            $this->render($this->page($this->maker, 'work'))
        );
    }

    // ---- Credits -------------------------------------------------------------

    public function testTheCourtReportNamesPiecesAndCarriesNoNotesOrStatus(): void
    {
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "court SET status = 'complete' WHERE court_id = {$this->courtId}");
        $line = $this->fixture->addCourtLine($this->courtId, $this->wearer, 0, 'given');
        $this->fixture->addItem($line, 'hood', ['maker_id' => $this->maker, 'status' => Court::REGALIA_IN_PROGRESS, 'notes' => 'secret note']);
        $this->fixture->addItem($line, 'other', ['maker_id' => $this->officer]);
        $this->fixture->addItem($line, 'belt', ['notes' => 'nobody']);

        $award = (new Court())->getCourtReportDetail($this->courtId)['Awards'][0];

        $this->assertSame([
            ['Name' => 'Hood', 'MakerId' => $this->maker, 'Maker' => $this->persona($this->maker)],
            ['Name' => 'Regalia', 'MakerId' => $this->officer, 'Maker' => $this->persona($this->officer)],
        ], $award['RegaliaCredits']);
        $this->assertArrayNotHasKey('RegaliaMakerPersona', $award);
        $this->assertStringNotContainsString('secret note', (string) json_encode($award));
    }

    public function testAwardDetailsListOneRowForEachPiece(): void
    {
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "court SET status = 'complete' WHERE court_id = {$this->courtId}");
        $line = $this->fixture->addCourtLine($this->courtId, $this->wearer, 0, 'given');
        $this->fixture->pdo()->exec(
            'INSERT INTO ' . DB_PREFIX . "awards (kingdomaward_id, mundane_id, date, court_award_id) VALUES (1, {$this->wearer}, '2027-03-14', {$line})"
        );
        $this->awardsIds[] = $awardsId = (int) $this->fixture->pdo()->lastInsertId();
        $provenance = fn (): array => (new AwardProvenance())->award_provenance($awardsId, 0)['Court'];

        $this->assertSame([], $provenance()['Regalia']);
        $this->fixture->addItem($line, 'sash', ['maker_id' => $this->maker]);
        $this->fixture->addItem($line, 'circlet', ['maker_id' => $this->officer]);
        $this->assertSame(['Sash', 'Circlet'], array_column($provenance()['Regalia'], 'Name'));
        $this->assertSame([$this->maker, $this->officer], array_column($provenance()['Regalia'], 'MakerId'));
    }

    public function testTheRecommendationDotCountsPieces(): void
    {
        $line = $this->fixture->addCourtLine($this->courtId, $this->wearer);
        $rec = 900000000 + $line;
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "court_award SET recommendations_id = {$rec} WHERE court_award_id = {$line}");
        $dot = function () use ($rec): array {
            $court = (new Court())->getRecommendationCourtMap($this->kingdom, $this->park)[$rec][0];
            $this->assertArrayNotHasKey('RegaliaMakerId', $court);

            return rmCourtTracking($court, Court::trackingStatusDefinitions());
        };

        $this->assertStringContainsString('Regalia: Not chosen', $dot()['tip']);
        $this->assertSame('pending', $dot()['state']);

        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "court_award SET regalia_status = 1, scroll_status = 2 WHERE court_award_id = {$line}");
        $this->fixture->addItem($line, 'sash');
        $this->assertStringContainsString('Regalia: Assigned', $dot()['tip']);
        $this->assertSame('working', $dot()['state']);

        $this->fixture->addItem($line, 'hood');
        $this->fixture->addItem($line, 'belt');
        $this->assertStringContainsString('Regalia (3 pieces): Assigned', $dot()['tip']);
    }

    // -------------------------------------------------------------------------

    private function court(string $date, string $name): int
    {
        $id = $this->fixture->addCourt($this->kingdom, $this->park);
        $this->fixture->pdo()->prepare('UPDATE ' . DB_PREFIX . 'court SET court_date = ?, name = ? WHERE court_id = ?')->execute([$date, $name, $id]);

        return $id;
    }

    private function standing(int $id): int
    {
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "mundane SET penalty_box = 0, suspended = 0 WHERE mundane_id = {$id}");

        return $id;
    }

    private function player(string $suffix = 'wearer'): int
    {
        return $this->standing($this->fixture->addPlayer($this->park, $suffix)['mundane_id']);
    }

    private function persona(int $id): string
    {
        return (string) $this->fixture->value('mundane', 'persona', "mundane_id = {$id}");
    }

    private function save(int $id, array $fields): void
    {
        $saved = Regalia::save($id, $id, ['Fields' => $fields, 'Confirm' => array_keys($fields)]);
        $this->assertSame(0, $saved['Status'], (string) json_encode($saved));
    }

    /** @return array{int, int} line, item */
    private function item(string $piece, int $maker = 0, int $courtId = 0): array
    {
        $line = $this->fixture->addCourtLine($courtId ?: $this->courtId, $this->wearer);
        $maker = $maker ?: $this->maker;
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "court_award SET regalia_maker_id = {$maker}, regalia_status = 1 WHERE court_award_id = {$line}");

        return [$line, $this->fixture->addItem($line, $piece, ['maker_id' => $maker, 'status' => Court::REGALIA_ASSIGNED])];
    }

    /** @return array{int, int, int} line, item, job */
    private function sent(string $piece, int $maker = 0, int $courtId = 0): array
    {
        [$line, $item] = $this->item($piece, $maker, $courtId);
        $this->assertSame(0, RegaliaCourt::send($this->officer, $item, $maker ?: $this->maker, $piece)['Status']);

        return [$line, $item, (int) $this->fixture->value('regalia_assignment', 'assignment_id', "item_id = {$item}")];
    }

    private function page(int $viewer, string $action = 'profile'): Controller_Regalia
    {
        $page = (new ReflectionClass(Controller_Regalia::class))->newInstanceWithoutConstructor();
        $page->session = (object) ['user_id' => $viewer];
        $page->data = [];
        $page->Regalia = new Model_Regalia();
        $action === 'work' ? $page->work() : $page->profile((string) $this->wearer);

        return $page;
    }

    private function render(Controller_Regalia $page): string
    {
        return (static function (string $tpl, array $data): string {
            extract($data);
            ob_start();
            include $tpl;

            return (string) ob_get_clean();
        })(DIR_UI . 'template/revised-frontend/' . basename($page->template), $page->data);
    }

    private function sheet(int $viewer): string
    {
        $page = $this->page($viewer);
        $this->assertSame('../revised-frontend/Regalia_sheet.tpl', $page->template);

        return $this->render($page);
    }

    /** One job's table row on the work list. */
    private function row(string $html, int $job): string
    {
        $this->assertSame(1, preg_match('/<tr data-assignment-id="' . $job . '".*?<\/tr>/s', $html, $m), "row {$job}");

        return $m[0];
    }
}

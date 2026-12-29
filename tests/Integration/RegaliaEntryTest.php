<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'model/model.Regalia.php';
require_once DIR_UI . 'controller/controller.Regalia.php';
require_once DIR_UI . 'controller/controller.Player.php';

/** The ways in: the introduction on a player's first visit, and the My Amtgard card. */
final class RegaliaEntryTest extends TestCase
{
    private const NOTICE = 'By entering measurements into this tool, you grant officers in your park and kingdom permission to see this information. '
        . 'If your measurements are needed for creation of any regalia, you also grant those officers permission to share this information with relevant crafters.';

    private RegaliaFixture $fixture;
    private int $park = 0;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        unset($_SESSION['is_authorized_mundane_id']);
        Legend::clearMemo();
        $this->fixture = RegaliaFixture::create();
        $this->park = $this->fixture->firstParkId();
    }

    protected function tearDown(): void
    {
        if (isset($this->fixture)) {
            $this->fixture->cleanup();
        }
    }

    private function player(string $suffix = 'wearer'): int
    {
        return $this->fixture->addPlayer($this->park, $suffix)['mundane_id'];
    }

    private static function render(string $tpl, array $data): string
    {
        extract($data);
        ob_start();
        include DIR_UI . 'template/revised-frontend/' . $tpl;

        return (string) ob_get_clean();
    }

    private function page(int $viewer, int $player): string
    {
        $page = (new ReflectionClass(Controller_Regalia::class))->newInstanceWithoutConstructor();
        $page->session = (object) ['user_id' => $viewer];
        $page->data = [];
        $page->Regalia = new Model_Regalia();
        $page->profile((string) $player);

        return self::render(basename($page->template), $page->data);
    }

    public function testTheIntroductionOpensForAnOwnerWithNoMeasurements(): void
    {
        $me = $this->player();
        $html = $this->page($me, $me);

        $this->assertStringContainsString('id="rg-intro"', $html);
        $this->assertStringContainsString('role="dialog"', $html);
        $this->assertSame(1, preg_match('#<p class="rg-notice rg-intro-notice">(.*?)</p>#s', $html, $m));
        $this->assertSame(self::NOTICE, html_entity_decode($m[1]));
        $order = [
            'My Regalia Sizes</h2>',
            'Record your sizes once, and whoever makes your regalia can get the fit right. You will need a soft tape measure, or string and a ruler.',
            'Three sizes are enough for a circlet, a hood and a sash.',
            'rg-intro-notice',
            'data-slot="units-start"',
            '>Start measuring</button>',
            '>Show me the full list</button>',
            '>Not now</button>',
        ];
        $at = strpos($html, 'id="rg-intro"');
        foreach ($order as $needle) {
            $next = strpos($html, $needle, $at);
            $this->assertNotFalse($next, $needle);
            $at = $next;
        }
        $this->assertSame(2, substr_count($html, self::NOTICE), 'the fit and privacy note repeats it');

        // Style alone is not a measurement.
        Regalia::save($me, $me, ['Fields' => ['general_notes' => 'Green']]);
        $this->assertStringContainsString('id="rg-intro"', $this->page($me, $me));
    }

    public function testNoIntroductionOnceAMeasurementIsSavedOrForOtherViewers(): void
    {
        $me = $this->player();
        $officer = $this->fixture->addParkOfficer($this->park);
        $this->assertStringNotContainsString('rg-intro', $this->page($officer, $me));

        Regalia::save($me, $me, ['Fields' => ['head' => '22']]);
        $html = $this->page($me, $me);
        $this->assertStringNotContainsString('rg-intro', $html);
        $this->assertSame(1, substr_count($html, self::NOTICE));
    }

    /** @return iterable<string, array{array<string, mixed>, list<string>}> */
    public static function cards(): iterable
    {
        yield 'none' => [['State' => 'none', 'Done' => 0], ['Three sizes cover a circlet, a hood and a sash.', 'Add my sizes']];
        yield 'one of three' => [['State' => 'started', 'Done' => 1, 'Total' => 3, 'Missing' => ['hood_drape', 'sash_loop'], 'Unlocks' => ['hood', 'sash']], ['1 of 3 starter sizes done.', '2 more unlock a hood and a sash.', 'Finish']];
        yield 'two of three' => [['State' => 'started', 'Done' => 2, 'Total' => 3, 'Missing' => ['sash_loop'], 'Unlocks' => ['sash']], ['2 of 3 starter sizes done.', '1 more unlocks a sash.', 'Finish']];
        yield 'old' => [['State' => 'old', 'Done' => 3, 'Last' => '2025-12-04'], ['Are your sizes still right?', 'Last checked Dec 2025.', 'Check them']];
        yield 'failed read' => [['State' => 'unread'], ['Your sizes could not be loaded just now.', 'Open my sizes']];
        yield 'complete' => [['State' => 'done', 'Done' => 3], ['Your starter sizes are in.', 'Edit sizes and style']];
    }

    /**
     * @param array<string, mixed> $card
     * @param list<string> $copy
     */
    #[DataProvider('cards')]
    public function testTheCardSaysWhereThePlayerStands(array $card, array $copy): void
    {
        $html = self::render('_regalia_card.tpl', ['RegaliaCard' => $card, 'RegaliaJobCount' => 0, 'RegaliaUid' => 7]);

        foreach ($copy as $line) {
            $this->assertStringContainsString($line, $html);
        }
        $this->assertStringContainsString('Regalia Preferences', $html);
        $this->assertStringNotContainsString('Not now', $html);
        $this->assertStringContainsString('Regalia/profile/7', $html);
        $this->assertStringNotContainsString('Regalia work', $html);
    }

    public function testNoCardAndNoJobsRendersNothingAndJobsAreCounted(): void
    {
        $this->assertSame('', trim(self::render('_regalia_card.tpl', ['RegaliaCard' => null, 'RegaliaJobCount' => 0, 'RegaliaUid' => 7])));
        $this->assertStringContainsString('Regalia work: 3 open jobs', self::render('_regalia_card.tpl', ['RegaliaCard' => null, 'RegaliaJobCount' => 3, 'RegaliaUid' => 7]));
        $this->assertStringContainsString('Regalia work: 1 open job<', self::render('_regalia_card.tpl', ['RegaliaCard' => null, 'RegaliaJobCount' => 1, 'RegaliaUid' => 7]));
    }

    /** The section is always there for a living player; null is a Legend's, and hides it. */
    public function testAFailedReadKeepsTheSection(): void
    {
        $page = (new ReflectionClass(Controller_Player::class))->newInstanceWithoutConstructor();
        $page->Regalia = new class () {
            public function starter_card(int $uid): ?array
            {
                throw new RuntimeException('no table');
            }
        };
        $log = ini_set('error_log', '/dev/null');
        try {
            $data = (new ReflectionMethod($page, 'regaliaDashboard'))->invoke($page, 7);
        } finally {
            ini_set('error_log', (string) $log);
        }

        $this->assertStringContainsString('Regalia/profile/7', self::render('_regalia_card.tpl', $data));
    }

    public function testAStartedCardNamesWhatIsMissing(): void
    {
        $me = $this->player();
        Regalia::save($me, $me, ['Fields' => ['head' => '22']]);
        $this->assertSame(['State' => 'started', 'Done' => 1, 'Total' => 3, 'Missing' => ['hood_drape', 'sash_loop'], 'Unlocks' => ['hood', 'sash']], Regalia::starterCard($me));
    }

    public function testTheSizesLinkIsForSomeoneElseWhoMayReadASavedSize(): void
    {
        $me = $this->player();
        $officer = $this->fixture->addParkOfficer($this->park);
        $stranger = $this->player('stranger');
        $this->assertFalse(Regalia::sheetLink($officer, $me), 'nothing saved');

        Regalia::save($me, $me, ['Fields' => ['general_notes' => 'Green']]);
        $this->assertFalse(Regalia::sheetLink($officer, $me), 'style is not a size');

        Regalia::save($me, $me, ['Fields' => ['head' => '22']]);
        $this->assertTrue(Regalia::sheetLink($officer, $me));
        $this->assertFalse(Regalia::sheetLink($me, $me), 'their own way in is My Amtgard');
        $this->assertFalse(Regalia::sheetLink($stranger, $me));
        $this->assertFalse(Regalia::sheetLink(0, $me));
    }
}

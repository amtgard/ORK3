<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'controller/controller.BattleGame.php';
require_once DIR_UI . 'model/model.BattleGame.php';

/** Quick add (BattleGame/create) and the full form (BattleGame/create/full). */
final class BattleGameQuickAddTest extends TestCase
{
    use BattleGameFieldFixture;

    private const PREFIX = 'BGLTEST starter ';

    /** @var array<string, int> */
    private array $o;

    protected function setUp(): void
    {
        $this->setUpBattleGameFieldFixture();
        $this->o = $this->shareOrg();
    }

    protected function tearDown(): void
    {
        $this->bglSweepStrays();   // starter games have no owner: found by title only
        $this->tearDownBattleGameFieldFixture();
    }

    /** @return array{html: string, data: array<string, mixed>, template: string} */
    private function create(int $uid, ?string $p = null, array $get = [], ?callable $tweak = null): array
    {
        $ctl = (new ReflectionClass(Controller_BattleGame::class))->newInstanceWithoutConstructor();
        $ctl->BattleGame = new Model_BattleGame();
        $ctl->session = (object) ['user_id' => $uid];
        $ctl->data = ['BattleGameCsrf' => str_repeat('c', 64), 'BglEnabled' => true, 'BglUid' => $uid];
        $ctl->template = '';
        $saved = $_GET;
        $_GET = $get;
        try {
            $ctl->create($p);
            if ($tweak !== null) {
                $ctl->data = $tweak($ctl->data);
            }
            extract($ctl->data);
            ob_start();
            include DIR_UI . 'template/default/' . $ctl->template;
            return ['html' => (string) ob_get_clean(), 'data' => $ctl->data, 'template' => $ctl->template];
        } finally {
            $_GET = $saved;
        }
    }

    public function testCreateIsQuickAddAndCreateFullIsTheForm(): void
    {
        $quick = $this->create($this->o['owner']);
        $this->assertSame('BattleGame_new.tpl', $quick['template']);
        $this->assertStringContainsString('id="bglq-title"', $quick['html']);
        $this->assertStringNotContainsString('id="bgl-form"', $quick['html']);
        $this->assertSame('New Battle Game', $quick['data']['page_title']);
        $this->assertSame($this->o['A'], $quick['data']['BglConfig']['home_park']['id']);
        $this->assertStringContainsString('id="bglq-share"', $quick['html']);
        $this->assertStringContainsString('My games', $quick['html']);

        $full = $this->create($this->o['owner'], 'full');
        $this->assertSame('BattleGame_edit.tpl', $full['template']);
        $this->assertStringContainsString('id="bgl-form"', $full['html']);
        $this->assertStringNotContainsString('id="bglq-title"', $full['html']);
        $this->assertArrayNotHasKey('starters', $full['data']['BglConfig']);
    }

    public function testEveryQuestionIsThereAndNoneIsPreselected(): void
    {
        $html = $this->create($this->o['owner'])['html'];
        foreach (['summary', 'rules', 'players', 'teams-kind', 'count', 'deaths-other', 'back', 'win-other', 'mode-kind', 'save', 'more',
            'r-teams-two', 'r-teams-ffa', 'r-teams-attack', 'r-teams-other', 'r-deaths-one', 'r-deaths-count', 'r-deaths-other',
            'r-win-last', 'r-win-flag', 'r-win-points', 'r-win-hold', 'r-win-other', 'r-mode-ditch', 'r-mode-militia',
            'r-mode-full_class_no_magic', 'r-mode-full_class', 'r-mode-other'] as $id) {
            $this->assertStringContainsString('id="bglq-' . $id . '"', $html, $id);
        }
        preg_match_all('/\sid="([^"]+)"/', $html, $all);
        $this->assertSame([], array_keys(array_filter(array_count_values($all[1]), static fn ($n) => $n > 1)), 'no id twice');
        $this->assertDoesNotMatchRegularExpression('/<input type="radio"[^>]*\schecked/', $html);
        preg_match('~<select id="bglq-teams-kind".*?</select>~s', $html, $m);
        $this->assertSame(7, preg_match_all('~<option value="[a-z_]+"~', $m[0]));
        preg_match('~<select id="bglq-back".*?</select>~s', $html, $m);
        $this->assertSame(8, preg_match_all('~<option value="[a-z_]+"~', $m[0]));
    }

    public function testAnOwnerPresetIsKeptOnlyForSomeoneWhoKeepsThatParksGames(): void
    {
        $want = ['owner' => 'park:' . $this->o['A']];
        foreach ([null, 'full'] as $p) {
            $officer = $this->create($this->o['parkOfficer'], $p, $want)['data']['BglConfig'];
            $this->assertSame(['type' => 'park', 'id' => $this->o['A']], $officer['preset_owner']);
            $this->assertNull($this->create($this->o['aMate'], $p, $want)['data']['BglConfig']['preset_owner']);
        }
        $html = $this->create($this->o['parkOfficer'], null, $want)['html'];
        $this->assertMatchesRegularExpression('/<option value="park:' . $this->o['A'] . '" selected>/', $html);
        $this->assertStringContainsString('Who keeps this game?', $html);
        $this->assertMatchesRegularExpression('/id="bglq-share"[^>]*>Save and share with BGLTEST/', $html);
    }

    public function testStartersAreOfferedOnlyWhenThereAreSome(): void
    {
        $doc = json_decode((string) file_get_contents(__DIR__ . '/../../tools/battlegame/starter-games.json'), true)['games'][0]['doc'];
        $doc['core']['title'] = self::PREFIX . $doc['core']['title'];
        $r = (new BattleGame())->importStandard($doc, 0, null);
        $this->assertSame(0, $r['Status'], (string) json_encode($r));
        $html = $this->create($this->o['owner'])['html'];
        $this->assertStringContainsString('id="bglq-start"', $html);
        $this->assertStringContainsString('>Like ' . htmlspecialchars($doc['core']['title'], ENT_QUOTES, 'UTF-8') . '</option>', $html);

        // None imported (the shared database may hold a real starter set, so the list is emptied here).
        $none = $this->create($this->o['owner'], null, [], static function (array $data): array {
            $data['BglConfig']['starters'] = [];
            return $data;
        });
        $this->assertStringNotContainsString('id="bglq-start"', $none['html']);
        $this->assertStringNotContainsString('id="bglq-copy"', $none['html']);
    }

    public function testNoHomeParkMeansNoShareButton(): void
    {
        $page = $this->create($this->o['homeless']);
        $this->assertNull($page['data']['BglConfig']['home_park']);
        $this->assertStringNotContainsString('id="bglq-share"', $page['html']);
        $this->assertMatchesRegularExpression('/class="bgl-btn bgl-btn-primary" id="bglq-save"/', $page['html']);
    }

    public function testAReadOnlyAccountIsRefusedOnBoth(): void
    {
        $uid = $this->player('readonly', $this->o['A'], $this->o['K'], ['suspended' => 1]);
        foreach ([null, 'full'] as $p) {
            $html = $this->create($uid, $p)['html'];
            $this->assertStringContainsString('Your account can&#039;t create battle games right now.', $html);
            $this->assertStringNotContainsString('id="bglq-title"', $html);
            $this->assertStringNotContainsString('id="bgl-form"', $html);
        }
    }

    public function testAQuickDocumentSavesAndSharesWithThePark(): void
    {
        $rows = json_decode((string) file_get_contents(__DIR__ . '/../fixtures/battlegames/quick-docs.json'), true);
        $model = new Model_BattleGame();
        // One of each shape: two teams, attack and defend, everyone for themselves, a role structure, custom lives.
        foreach ([0, 1, 3, 15, 30, 70, 115] as $i) {
            $doc = $rows[$i]['doc'];
            $doc['core']['title'] = 'BGLTEST quick ' . $i;
            $r = $model->create($this->o['owner'], $doc);
            $this->assertSame(0, $r['Status'], $i . ': ' . json_encode($r));
            $this->trackGame((int) $r['Id']);
            $s = $model->set_visibility((int) $r['Id'], $this->o['owner'], 'park');
            $this->assertSame(0, $s['Status'], $i . ': ' . json_encode($s));
            $stored = $model->get((int) $r['Id'], $this->o['owner'])['Game'];
            foreach ($doc['objectives'][0]['params'] as $key => $value) {
                $this->assertSame($value, $stored['objectives'][0]['params'][$key], "$i $key");
            }
            $sides = in_array($doc['core']['team_structure'], ['two_team', 'asymmetric_attack_defense'], true) ? ['red', 'blue'] : [];
            $this->assertSame($sides, array_column($stored['teams'], 'color'), "$i colors");
            foreach ($stored['teams'] as $t) {
                $this->assertSame('unstated', $t['size_mode'], "$i split");
            }
            $this->assertStringNotContainsString('even', BattleGameCatalog::summaryLine($stored['core'], $stored['modes'], $stored['teams'], $stored['objectives']));
            $this->assertSame($doc['modes'][0]['mode'] === 'ditch' ? 'none' : 'unset', $stored['core']['projectiles'], "$i archery");
        }
    }
}

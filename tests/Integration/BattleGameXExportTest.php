<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'controller/controller.BattleGame.php';
require_once DIR_UI . 'controller/controller.BattleGameX.php';
require_once DIR_UI . 'model/model.BattleGame.php';
require_once DIR_UI . 'model/model.BattleGameX.php';

/** CA-10: who may download what, and what a download leaves out. */
final class BattleGameXExportTest extends TestCase
{
    use BattleGameFieldFixture;

    private const SLUG = 'abcdefghij012345';

    /** @var array<string, int> */
    private array $o;

    protected function setUp(): void
    {
        $this->setUpBattleGameFieldFixture();
        $this->o = $this->shareOrg();
        BattleGameFeatures::override(['export' => true] + array_fill_keys(array_keys(BattleGameFeatures::FLAGS), false));
    }

    protected function tearDown(): void
    {
        BattleGameFeatures::override(null);
        $this->tearDownBattleGameFieldFixture();
    }

    private function full(int $owner, array $core = [], array $sql = []): int
    {
        $g = $this->completeGame($owner, $core, $sql);
        $this->child('teams', $g, ['name' => 'Reds', 'color' => 'red']);
        $this->child('teams', $g, ['name' => 'Blues', 'color' => 'blue']);
        return $g;
    }

    private function layout(int $gameId, ?int $fieldId = null): void
    {
        $now = date('Y-m-d H:i:s');
        $this->bglInsert('battlegame_layout', ['battlegame_id' => $gameId, 'sort' => 0, 'name' => 'Main field', 'kind' => 'generic', 'grid_w' => 20, 'grid_h' => 14,
            'doc' => json_encode(['v' => 1, 'grid' => ['w' => 20, 'h' => 14], 'layers' => []]), 'doc_schema' => 1, 'element_count' => 0, 'needs_review' => 0,
            'site_rules' => '', 'acks' => json_encode([['rule' => 'x', 'by' => 'SECRET ACK']]), 'rev' => 1, 'created_at' => $now, 'updated_at' => $now,
            'base_field_id' => $fieldId, 'base_version' => $fieldId === null ? null : 1]);
    }

    private function page(string $param, int $uid): array
    {
        $ctl = (new ReflectionClass(Controller_BattleGameX::class))->newInstanceWithoutConstructor();
        $ctl->BattleGame = new Model_BattleGame();
        $ctl->BattleGameX = new Model_BattleGameX();
        $ctl->session = (object) ($uid > 0 ? ['user_id' => $uid] : []);
        $ctl->data = ['BglEnabled' => true, 'BglUid' => $uid];
        $ctl->template = '';
        $ctl->export($param);
        return $ctl->data + ['template' => $ctl->template];
    }

    public function testAPrivateGameIsNotFoundForAnotherPlayerAndTheOwnerGetsAFile(): void
    {
        $g = $this->full($this->o['owner']);
        $x = new Model_BattleGameX();
        foreach (['md', 'json', 'easygard'] as $f) {
            $this->assertSame(1, $x->export_get($g, $this->o['aMate'], null, $f)['Status'], $f);
            $this->assertSame(1, $x->export_get($g, 0, null, $f)['Status'], $f);
            $this->assertSame(0, $x->export_get($g, $this->o['owner'], null, $f)['Status'], $f);
        }
        $this->assertSame('BattleGameX_notfound.tpl', $this->page($g . '/md', $this->o['aMate'])['template']);
        $this->assertSame('BattleGameX_notfound.tpl', $this->page($g . '/md', 0)['template']);
        $this->assertSame(1, $x->export_get(99999999, $this->o['owner'], null, 'md')['Status']);
        $this->assertSame(1, $x->export_get($g, $this->o['owner'], null, 'pdf')['Status'], 'an unknown format is a miss');
    }

    public function testFilesCarryTheRightTypeAndNameAndTheOwnersMarkdownSource(): void
    {
        $g = $this->full($this->o['owner'], ['title' => '<script>Hunt!', 'rules_md' => "# Rules\n\n**Be kind**"], ['visibility' => 'public']);
        $x = new Model_BattleGameX();
        $md = $x->export_get($g, $this->o['aMate'], null, 'md');
        $this->assertSame('text/markdown; charset=utf-8', $md['Type']);
        $this->assertSame('script-hunt.md', $md['File']);
        $this->assertStringContainsString('**Be kind**', $md['Body'], 'a viewer who cannot edit still gets the source text of what they can read');
        $js = $x->export_get($g, 0, null, 'json');
        $this->assertSame('application/json; charset=utf-8', $js['Type']);
        $this->assertSame('script-hunt.json', $js['File']);
        $d = json_decode($js['Body'], true);
        $this->assertSame('ork-battlegame', $d['format']);
        $this->assertSame('<script>Hunt!', $d['game']['core']['title']);
        $this->assertSame(['Reds', 'Blues'], array_column($d['game']['teams'], 'name'));
        $txt = $x->export_get($g, 0, null, 'easygard');
        $this->assertSame('text/plain; charset=utf-8', $txt['Type']);
        $this->assertSame('script-hunt.txt', $txt['File']);
        $this->assertStringContainsString('Teams: Reds, Blues', $txt['Body']);
    }

    public function testASlugExportWorksSignedOutAndOnlyForThatGame(): void
    {
        $g = $this->full($this->o['owner'], [], ['share_slug' => self::SLUG]);
        $other = $this->full($this->o['owner']);
        $x = new Model_BattleGameX();
        $this->assertSame(0, $x->export_get($g, 0, self::SLUG, 'json')['Status']);
        $this->assertSame(1, $x->export_get($other, 0, self::SLUG, 'json')['Status'], 'a link opens its own game only');
        $this->assertSame(1, $x->export_get($g, 0, 'zzzzzzzzzzzzzzzz', 'json')['Status'], 'a wrong link');
        $this->assertSame(1, $x->export_get($g, 0, null, 'json')['Status'], 'no link, no access');
        $json = $x->export_get($g, 0, self::SLUG, 'json')['Body'];
        $this->assertStringNotContainsString(self::SLUG, $json, 'the file never carries the link');
        $this->assertStringNotContainsString('share_slug', $json);
        $this->assertStringNotContainsString('owner_mundane_id', $json);
    }

    public function testAnExportOfAGameThatIsLaterHiddenIsGoneAndNothingIsWritten(): void
    {
        $g = $this->full($this->o['owner'], [], ['visibility' => 'public']);
        $x = new Model_BattleGameX();
        $before = (string) $this->pdo->query('SELECT updated_at FROM ' . DB_PREFIX . 'battlegame WHERE battlegame_id = ' . $g)->fetchColumn();
        $this->assertSame(0, $x->export_get($g, $this->o['outsider'], null, 'md')['Status']);
        $this->assertSame($before, (string) $this->pdo->query('SELECT updated_at FROM ' . DB_PREFIX . 'battlegame WHERE battlegame_id = ' . $g)->fetchColumn());
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "battlegame SET visibility = 'private' WHERE battlegame_id = " . $g);
        $this->assertSame(1, $x->export_get($g, $this->o['outsider'], null, 'md')['Status']);
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "battlegame SET visibility = 'public', status = 'removed' WHERE battlegame_id = " . $g);
        $this->assertSame(1, $x->export_get($g, $this->o['outsider'], null, 'md')['Status'], 'a removed game');
    }

    public function testLayoutsComeThroughTheLayoutReadAndAPrivateBaseNeverNamesItself(): void
    {
        $g = $this->full($this->o['owner'], [], ['visibility' => 'public']);
        $field = $this->fieldRowInsert($this->o['owner'], ['name' => 'BGLTEST Secret Hall', 'address' => '12 Hidden Road', 'notes' => 'gate code 4321']);
        $this->layout($g, $field);
        $this->layout($g);
        $x = new Model_BattleGameX();
        $d = json_decode($x->export_get($g, $this->o['outsider'], null, 'json')['Body'], true);
        $this->assertCount(2, $d['layouts']);
        $json = json_encode($d);
        foreach (['Secret Hall', '12 Hidden Road', '4321', 'SECRET ACK', 'field_id', 'site_rules'] as $needle) {
            $this->assertStringNotContainsString($needle, $json, $needle);
        }
        $this->assertSame(['name', 'kind', 'doc', 'base'], array_keys($d['layouts'][0]));
        $this->assertSame(['grid', 'doc'], array_keys($d['layouts'][0]['base']));
        $this->assertNull($d['layouts'][1]['base']);
        $md = $x->export_get($g, $this->o['outsider'], null, 'md')['Body'];
        $this->assertStringContainsString('Main field', $md);
        $this->assertStringNotContainsString('Secret Hall', $md);
    }

    public function testTheMenuSlotEscapesAndIsEmptyWhenOff(): void
    {
        $ctx = ['game' => ['id' => 12, 'via_slug' => true], 'uid' => 0, 'slug' => self::SLUG];
        $html = BattleGameFeatures::render('game_view_actions', $ctx);
        $this->assertStringContainsString('BattleGameX/export/s/' . self::SLUG . '/md', $html);
        $this->assertStringContainsString('/json"', $html);
        $this->assertStringContainsString('/easygard"', $html);
        $plain = BattleGameFeatures::render('game_view_actions', ['game' => ['id' => 12], 'uid' => 1, 'slug' => self::SLUG]);
        $this->assertStringContainsString('BattleGameX/export/12/md', $plain);
        $this->assertStringNotContainsString(self::SLUG, $plain, 'a link is never put in a page that was not opened by it');
        $bad = BattleGameFeatures::render('game_view_actions', ['game' => ['id' => 12, 'via_slug' => true], 'slug' => '"><script>']);
        $this->assertStringNotContainsString('<script>', $bad);
        $this->assertSame('', BattleGameFeatures::render('game_view_actions', ['game' => ['id' => 0]]));
        BattleGameFeatures::allOff();
        $this->assertStringNotContainsString('export', BattleGameFeatures::render('game_view_actions', $ctx));
        $this->assertSame('BattleGameX_notfound.tpl', $this->page('12/md', 0)['template'], 'flag off: the route is not there');
        $this->assertSame([], array_filter(BattleGameFeatures::clientAddons('game_view'), static fn($a) => $a['name'] === 'export'));
    }
}

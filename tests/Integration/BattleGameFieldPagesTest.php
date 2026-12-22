<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'controller/controller.BattleGame.php';
require_once DIR_UI . 'model/model.BattleGame.php';

/**
 * Phase 5, Tasks 5 and 9: the field pages as the controller and templates render them (list, view, editor),
 * with hostile text in every user-controlled place. Pages run without PHP warnings; a hidden field answers as
 * a missing one; nothing is echoed unescaped.
 */
final class BattleGameFieldPagesTest extends TestCase
{
    use BattleGameFieldFixture;

    /** @var array<string, int> */
    private array $o;

    protected function setUp(): void
    {
        $this->setUpBattleGameFieldFixture();
        $this->o = $this->shareOrg();
    }

    protected function tearDown(): void
    {
        $this->tearDownBattleGameFieldFixture();
    }

    /** @return array{0: string, 1: array} the rendered HTML and the controller's data */
    private function page(string $method, string $param, int $uid, array $get = []): array
    {
        $ctl = (new ReflectionClass(Controller_BattleGame::class))->newInstanceWithoutConstructor();
        $ctl->BattleGame = new Model_BattleGame();
        $ctl->session = (object) ($uid > 0 ? ['user_id' => $uid] : []);
        $ctl->data = ['BattleGameCsrf' => str_repeat('c', 64), 'BglEnabled' => true];
        $ctl->template = '';
        $saved = $_GET;
        $_GET = $get;
        $warnings = [];
        set_error_handler(static function ($no, $str, $file, $line) use (&$warnings) {
            // class.Authorization.php:1024 notices an undefined $sufficient for admin rows (older code, not touched here).
            if (stripos($str, 'deprecated') === false && !str_contains($str, 'Undefined variable $sufficient')) {
                $warnings[] = "$str @ $file:$line";
            }
            return true;
        });
        try {
            $ctl->$method($param);
            $data = $ctl->data;
            extract($data);
            ob_start();
            include DIR_UI . 'template/default/' . $ctl->template;
            $html = (string) ob_get_clean();
        } finally {
            restore_error_handler();
            $_GET = $saved;
        }
        $this->assertSame([], $warnings, "$method $param as $uid");
        return [$html, $data];
    }

    private function hostileField(): int
    {
        $id = $this->fieldRowInsert($this->o['parkOfficer'], [
            'name' => 'BGLTEST <b>Hostile</b> "field"', 'visibility' => 'park', 'scope_park_id' => $this->o['A'], 'scope_kingdom_id' => $this->o['K'],
            'owner_type' => 'park', 'owner_id' => $this->o['A'], 'notes' => "line one\n<script>alert(2)</script>", 'address' => '1 "Main" St <i>',
        ], 'field-valid-l-shape');
        $this->pdo->exec("INSERT INTO ork_battlegame_field_rule (field_id, rule, value_int, value_text, note) VALUES ($id, 'no_projectiles', NULL, '', 'City <ordinance>'), ($id, 'quiet_hours', NULL, 'after <9pm>', '')");
        $dirty = $this->mapDoc('field-label-script-text');
        $this->pdo->exec('UPDATE ork_battlegame_field_version SET doc = ' . $this->pdo->quote(json_encode($dirty)) . " WHERE field_id = $id");
        return $id;
    }

    public function testFieldViewEscapesEverythingUserControlled(): void
    {
        $id = $this->hostileField();
        [$html, $data] = $this->page('field', (string) $id, $this->o['parkOfficer']);
        $this->assertStringNotContainsString('<b>Hostile</b>', $html);
        $this->assertStringContainsString('BGLTEST &lt;b&gt;Hostile&lt;/b&gt; &quot;field&quot;', $html);
        $this->assertStringNotContainsString('<script>alert(2)</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(2)&lt;/script&gt;', $html);
        $this->assertStringContainsString('City &lt;ordinance&gt;', $html);
        $this->assertStringContainsString('Quiet hours: after &lt;9pm&gt;', $html);
        $this->assertStringContainsString('1 &quot;Main&quot; St &lt;i&gt;', $html);
        // The embedded config cannot close its script tag: hex-escaped JSON.
        $this->assertMatchesRegularExpression('/window\.BglConfig = \{/', $html);
        $config = substr($html, (int) strpos($html, 'window.BglConfig = '), 200000);
        $config = substr($config, 0, (int) strpos($config, '</script>'));
        $this->assertStringNotContainsString('<script>alert(1)</script>', $config);
        $this->assertStringContainsString('\\u003Cscript\\u003Ealert(1)\\u003C\\/script\\u003E', $config);
        $this->assertStringNotContainsString('share_slug', $config, 'a bare slug never reaches the page');
        $this->assertTrue($data['no_index'] ?? false, 'a park-shared field is not for search engines');
        // The manager sees every control.
        foreach (['bgm-clone', 'bgm-export', 'bgm-delete', 'bgm-share', 'bgm-history', 'fieldedit/' . $id] as $needle) {
            $this->assertStringContainsString($needle, $html, $needle);
        }
    }

    public function testAParkMateSeesTheMapButNoManagement(): void
    {
        $id = $this->hostileField();
        [$html] = $this->page('field', (string) $id, $this->o['aMate']);
        $this->assertStringContainsString('bgm-clone', $html);
        $this->assertStringContainsString('bgm-export', $html);
        foreach (['bgm-delete', 'id="bgm-share"', 'bgm-history', 'bgm-unshare', 'fieldedit/'] as $needle) {
            $this->assertStringNotContainsString($needle, $html, $needle);
        }
        $this->assertStringNotContainsString('&quot;can_manage&quot;:true', $html);
        $this->assertStringContainsString('"can_manage":false', $html);
    }

    public function testAnOfficerOfTheParkSeesUnshareAndAnAdminRemove(): void
    {
        $id = $this->hostileField();
        $this->assertStringContainsString('bgm-unshare', $this->page('field', (string) $id, $this->o['kingOfficer'])[0]);
        $this->assertStringNotContainsString('bgm-remove', $this->page('field', (string) $id, $this->o['kingOfficer'])[0]);
        $pub = $this->fieldRowInsert($this->o['owner'], ['visibility' => 'public']);
        [$html] = $this->page('field', (string) $pub, $this->o['admin']);
        $this->assertStringContainsString('bgm-remove', $html);
        $this->assertStringContainsString('bgm-unshare', $html);
    }

    public function testHiddenMissingAndDeletedFieldsRenderTheSameNotFound(): void
    {
        $priv = $this->fieldRowInsert($this->o['owner']);
        $gone = $this->fieldRowInsert($this->o['owner'], ['status' => 'deleted', 'visibility' => 'public']);
        $same = $this->page('field', '99999999', $this->o['aMate'])[0];
        $this->assertStringContainsString('Field not found.', $same);
        $this->assertSame($same, $this->page('field', (string) $priv, $this->o['aMate'])[0]);
        $this->assertSame($same, $this->page('field', (string) $priv, 0)[0]);
        $this->assertSame($same, $this->page('field', (string) $gone, $this->o['owner'])[0]);
        $this->assertSame($same, $this->page('field', (string) $priv, $this->o['admin'])[0], 'an admin reads no private field');
        $this->assertSame($same, $this->page('f', 'zzzzzzzzzzzzzzzz', 0)[0]);
        $this->assertSame($same, $this->page('f', 'not a slug', 0)[0]);
    }

    public function testShareLinkPageIsNoIndexAndOlderVersionsAreForManagers(): void
    {
        $id = $this->hostileField();
        $this->pdo->exec("UPDATE ork_battlegame_field SET share_slug = 'abcdefghij012345' WHERE field_id = $id");
        [$html, $data] = $this->page('f', 'abcdefghij012345', 0);
        $this->assertStringContainsString('BGLTEST &lt;b&gt;Hostile', $html);
        $this->assertTrue($data['no_index']);
        $this->assertStringContainsString('"slug":"abcdefghij012345"', $html, 'the page that was opened by the link keeps it for clone');
        // An older version: refused to non-managers as a missing field, readable by managers.
        $this->bglInsert('battlegame_field_version', ['field_id' => $id, 'version' => 2, 'doc' => json_encode($this->mapDoc()), 'doc_schema' => 1, 'change_note' => 'v2', 'created_by' => $this->o['parkOfficer'], 'created_at' => date('Y-m-d H:i:s')]);
        $this->pdo->exec("UPDATE ork_battlegame_field SET current_version = 2 WHERE field_id = $id");
        $this->assertStringContainsString('Field not found.', $this->page('field', (string) $id, $this->o['aMate'], ['version' => '1'])[0]);
        $this->assertStringContainsString('You are looking at version 1', $this->page('field', (string) $id, $this->o['parkOfficer'], ['version' => '1'])[0]);
        $this->assertStringContainsString('Field not found.', $this->page('field', (string) $id, $this->o['parkOfficer'], ['version' => '99'])[0]);
        $this->assertStringNotContainsString('You are looking at version', $this->page('field', (string) $id, $this->o['parkOfficer'], ['version' => '1; DROP'])[0], 'a bad version parameter means the current one');
    }

    /** Review n5 (and I1): the visibility list fits the owner; the editor gets the revision to post. */
    public function testKingdomFieldDoesNotOfferParkVisibilityAndEditorCarriesRev(): void
    {
        $king = $this->fieldRowInsert($this->o['kingOfficer'], ['owner_type' => 'kingdom', 'owner_id' => $this->o['K']]);
        [$html] = $this->page('field', (string) $king, $this->o['kingOfficer']);
        $this->assertStringContainsString('<option value="kingdom"', $html);
        $this->assertStringNotContainsString('<option value="park"', $html);
        $parkOwned = $this->fieldRowInsert($this->o['parkOfficer'], ['owner_type' => 'park', 'owner_id' => $this->o['A']]);
        $this->assertStringContainsString('<option value="park"', $this->page('field', (string) $parkOwned, $this->o['parkOfficer'])[0]);
        $this->pdo->exec("UPDATE ork_battlegame_field SET rev = 7 WHERE field_id = $king");
        [$editor, $data] = $this->page('fieldedit', (string) $king, $this->o['kingOfficer']);
        $this->assertSame(7, $data['BglConfig']['field']['rev']);
        $this->assertStringContainsString('"rev":7', $editor);
    }

    public function testEditorPageNeedsManagementAndEmbedsTheDocumentSafely(): void
    {
        $id = $this->hostileField();
        [$html] = $this->page('fieldedit', (string) $id, $this->o['parkOfficer']);
        $this->assertStringContainsString('id="bgm-root"', $html);
        $this->assertStringContainsString('bgm-editor.js', $html);
        $this->assertStringNotContainsString('<script>alert(1)</script>', substr($html, (int) strpos($html, 'window.BglConfig'), 200000));
        $this->assertStringContainsString('You can&#039;t edit this field.', $this->page('fieldedit', (string) $id, $this->o['aMate'])[0]);
        $this->assertStringContainsString('Field not found.', $this->page('fieldedit', (string) $this->fieldRowInsert($this->o['owner']), $this->o['aMate'])[0]);
        [$new, $data] = $this->page('fieldedit', 'new', $this->o['parkOfficer']);
        $this->assertStringContainsString('"field":null', $new);
        $owners = array_column($data['BglConfig']['owners'], 'type');
        $this->assertContains('park', $owners);
        $sus = $this->player('susp', $this->o['A'], $this->o['K'], ['suspended' => 1]);
        $this->assertStringContainsString("Your account can&#039;t make fields right now.", $this->page('fieldedit', 'new', $sus)[0]);
    }

    public function testFieldListShowsOnlyWhatTheViewerMaySeeAndEscapesNames(): void
    {
        $mine = $this->hostileField();
        $secret = $this->fieldRowInsert($this->o['owner'], ['name' => 'BGLTEST secret field']);
        [$html, $data] = $this->page('fields', '', $this->o['aMate'], ['scope' => 'all']);
        $this->assertStringContainsString('BGLTEST &lt;b&gt;Hostile&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('secret field', $html);
        $this->assertStringNotContainsString('<b>Hostile', $html);
        $this->assertTrue($data['no_index']);
        [$mineHtml] = $this->page('fields', '', $this->o['owner'], ['scope' => 'mine']);
        $this->assertStringContainsString('secret field', $mineHtml);
        // A bad scope falls back to Mine; a made-up admin scope is not offered to a plain player.
        [, $d2] = $this->page('fields', '', $this->o['aMate'], ['scope' => 'removed']);
        $this->assertSame('mine', $d2['Scope']);
        [, $d3] = $this->page('fields', '', $this->o['admin'], ['scope' => 'held']);
        $this->assertSame('held', $d3['Scope']);
        [$q] = $this->page('fields', '', $this->o['aMate'], ['scope' => 'all', 'q' => '"><script>']);
        $this->assertStringNotContainsString('<script>', $q);
        $this->assertStringContainsString('value="&quot;&gt;&lt;script&gt;"', $q);
        // The Reports-tab links: a park and a kingdom.
        [, $d4] = $this->page('fields', '', $this->o['aMate'], ['scope' => 'all', 'park_id' => (string) $this->o['A']]);
        $this->assertContains((int) $mine, array_column($d4['Result']['Rows'], 'id'));
        [, $d5] = $this->page('fields', '', $this->o['outsider'], ['scope' => 'kingdom', 'scope_kingdom_id' => (string) $this->o['K']]);
        $this->assertSame(0, $d5['Result']['Total'], 'a park share is not a kingdom share');
        $this->assertSame((int) $this->o['K'], $d5['KingdomId']);
        $this->assertNotSame('', $d5['KingdomName']);
    }
}

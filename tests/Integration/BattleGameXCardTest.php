<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'controller/controller.BattleGame.php';
require_once DIR_UI . 'controller/controller.BattleGameX.php';
require_once DIR_UI . 'model/model.BattleGame.php';
require_once DIR_UI . 'model/model.BattleGameX.php';

/** CA-01: the card page. Visibility, the QR rule, escaping, the flag. */
final class BattleGameXCardTest extends TestCase
{
    use BattleGameFieldFixture;

    private const SLUG = 'abcdefghij012345';

    /** @var array<string, int> */
    private array $o;

    protected function setUp(): void
    {
        $this->setUpBattleGameFieldFixture();
        $this->o = $this->shareOrg();
        BattleGameFeatures::override(['card' => true] + array_fill_keys(array_keys(BattleGameFeatures::FLAGS), false));
    }

    protected function tearDown(): void
    {
        BattleGameFeatures::override(null);
        $this->tearDownBattleGameFieldFixture();
    }

    private function layout(int $gameId, string $name = 'Main field'): int
    {
        $now = date('Y-m-d H:i:s');
        return $this->bglInsert('battlegame_layout', ['battlegame_id' => $gameId, 'sort' => 0, 'name' => $name, 'kind' => 'generic', 'grid_w' => 40, 'grid_h' => 30,
            'doc' => json_encode(['v' => 1, 'grid' => ['w' => 40, 'h' => 30], 'layers' => []]), 'doc_schema' => 1, 'element_count' => 0, 'needs_review' => 0,
            'site_rules' => 'no_projectiles', 'acks' => json_encode([['rule' => 'no_projectiles', 'by' => 'SECRET ACK']]), 'rev' => 1, 'created_at' => $now, 'updated_at' => $now]);
    }

    /** @return array{0: string, 1: array} template output and the controller data */
    private function card(string $param, int $uid, array $get = []): array
    {
        $ctl = (new ReflectionClass(Controller_BattleGameX::class))->newInstanceWithoutConstructor();
        $ctl->BattleGame = new Model_BattleGame();
        $ctl->BattleGameX = new Model_BattleGameX();
        $ctl->session = (object) ($uid > 0 ? ['user_id' => $uid] : []);
        $ctl->data = ['BglEnabled' => true, 'BglUid' => $uid];
        $ctl->template = '';
        $saved = $_GET;
        $_GET = $get;
        try {
            $ctl->card($param);
        } finally {
            $_GET = $saved;
        }
        extract($ctl->data);
        ob_start();
        include DIR_UI . 'template/default/' . $ctl->template;
        return [(string) ob_get_clean(), $ctl->data + ['template' => $ctl->template]];
    }

    private function full(int $owner, array $core = [], array $sql = []): int
    {
        $g = $this->completeGame($owner, $core, $sql);
        $this->child('teams', $g, ['name' => 'Reds', 'color' => 'red']);
        $this->child('teams', $g, ['name' => 'Blues', 'color' => 'blue']);
        return $g;
    }

    public function testAPrivateGameIsNotFoundForAnotherPlayerAndTheOwnerSeesIt(): void
    {
        $g = $this->full($this->o['owner']);
        [$html, $d] = $this->card((string) $g, $this->o['aMate']);
        $this->assertSame('BattleGameX_notfound.tpl', $d['template']);
        $this->assertStringContainsString('Battle game not found.', $html);
        $this->assertStringNotContainsString('BGLTEST objective', $html);
        [$html, $d] = $this->card((string) $g, $this->o['owner']);
        $this->assertSame('BattleGameX_card.tpl', $d['template']);
        $this->assertStringContainsString('BGLTEST objective', $html);
        $this->assertStringContainsString('Reds', $html);
        $this->assertTrue($d['no_index']);
    }

    public function testAnUnknownGameAndABadSlugAreNotFound(): void
    {
        $this->assertSame('BattleGameX_notfound.tpl', $this->card('99999999', $this->o['owner'])[1]['template']);
        $this->assertSame('BattleGameX_notfound.tpl', $this->card('s/' . self::SLUG, 0)[1]['template']);
        $this->assertSame('BattleGameX_notfound.tpl', $this->card('s/BAD', 0)[1]['template']);
    }

    public function testALinkHolderGetsTheCardAndAQrOfTheLink(): void
    {
        $g = $this->full($this->o['owner'], [], ['share_slug' => self::SLUG]);
        [$html, $d] = $this->card('s/' . self::SLUG, 0);
        $this->assertSame('BattleGameX_card.tpl', $d['template']);
        $this->assertStringContainsString('<img src="data:image/png;base64,', $html);
        $this->assertSame(self::SLUG, $d['Card']['ShareSlug']);
        $this->assertStringContainsString('card/s/' . self::SLUG, (string) (new BattleGameCardSlots())::actions(['game' => ['id' => $g, 'via_slug' => true], 'slug' => self::SLUG]));
    }

    public function testAGameWithoutALinkHasNoQr(): void
    {
        $g = $this->full($this->o['owner'], [], ['visibility' => 'public']);
        [$html, $d] = $this->card((string) $g, $this->o['aMate']);
        $this->assertStringNotContainsString('data:image/png', $html);
        $this->assertNull($d['Card']['Qr']);
        [$html] = $this->card((string) $g, $this->o['owner']);
        $this->assertStringNotContainsString('data:image/png', $html, 'the owner has no link either');
    }

    public function testAPublicGameOpenedByIdHasNoQrEvenWithALinkForAViewerWhoIsNotTheOwner(): void
    {
        $g = $this->full($this->o['owner'], [], ['visibility' => 'public', 'share_slug' => self::SLUG]);
        [$html] = $this->card((string) $g, $this->o['aMate']);
        $this->assertStringNotContainsString('data:image/png', $html, 'a viewer who did not present the link is not handed it');
        [$html] = $this->card((string) $g, $this->o['owner']);
        $this->assertStringContainsString('data:image/png;base64,', $html, 'the owner may print their own link');
    }

    public function testATitleWithMarkupIsEscaped(): void
    {
        $g = $this->full($this->o['owner'], ['summary' => '<script>alert(2)</script>'], ['title' => '<script>alert(1)</script>']);
        [$html] = $this->card((string) $g, $this->o['owner']);
        $this->assertStringNotContainsString('<script>alert(', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    }

    public function testTheLayoutIsDrawnWithoutAcknowledgementsOrSiteRules(): void
    {
        $g = $this->full($this->o['owner']);
        $this->layout($g);
        [$html] = $this->card((string) $g, $this->o['owner']);
        $this->assertStringContainsString('id="bgx-map"', $html);
        $this->assertStringContainsString('Main field', $html);
        $this->assertStringNotContainsString('SECRET ACK', $html);
        $this->assertStringNotContainsString('"acks"', $html);
        $r = BattleGameCard::forPage($g, $this->o['owner'], null, '', 0, 'http://x/');
        $this->assertSame(['id', 'name', 'doc', 'base_doc'], array_keys($r['Layout']));
    }

    public function testTheModeAndLayoutQueryAreHonouredAndAJunkOneIsIgnored(): void
    {
        $g = $this->full($this->o['owner']);
        [$html] = $this->card((string) $g, $this->o['owner'], ['mode' => '"><script>', 'layout' => 'x']);
        $this->assertStringNotContainsString('<script>"', $html);
        $this->assertStringContainsString('<option value="ditch">', $html);
        [$html] = $this->card((string) $g, $this->o['owner'], ['mode' => 'ditch']);
        $this->assertStringContainsString('<option value="ditch" selected>', $html);
    }

    public function testTheCardIsNotFoundWhenTheAdditionIsOff(): void
    {
        $g = $this->full($this->o['owner']);
        BattleGameFeatures::allOff();
        [$html, $d] = $this->card((string) $g, $this->o['owner']);
        $this->assertSame('BattleGameX_notfound.tpl', $d['template']);
        $this->assertStringContainsString('switched off right now', $html);
    }

    public function testTheGamePageGetsTheCardLinkOnlyWhenOn(): void
    {
        $this->assertCount(1, BattleGameFeatures::slots()['game_view_actions'] ?? []);
        $link = BattleGameFeatures::render('game_view_actions', ['game' => ['id' => 5], 'slug' => null]);
        $this->assertStringContainsString('BattleGameX/card/5', $link);
        $this->assertStringContainsString('Game card', $link);
        BattleGameFeatures::allOff();
        $this->assertSame('', BattleGameFeatures::render('game_view_actions', ['game' => ['id' => 5], 'slug' => null]));
    }
}

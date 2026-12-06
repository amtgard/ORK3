<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Player profile "Public staff pages" consent controls (org structure T8).
 *
 * - Controller_Player::org_consent_page_data() gives the profile page the
 *   viewer's OWN consent values and a CSRF token, and only on their own
 *   profile (never another player's values, never a token elsewhere).
 * - _pn_org_consent.tpl renders the two tri-state controls with the
 *   'default' / '1' / '0' values the endpoint expects, and nothing when the
 *   page data is absent (anyone not on their own profile).
 * - Playernew_index.tpl wires it up only for the own profile.
 *
 * The full profile action cannot run in PHPUnit (it renders and redirects);
 * the static method holds the branching and the wrapper is source-checked.
 */
final class PlayerOrgConsentTest extends TestCase
{
    private OrgFixture $fixture;

    private Model_OrgStructure $org;

    private int $me;

    private int $other;

    public static function setUpBeforeClass(): void
    {
        require_once DIR_UI . 'model/model.OrgStructure.php';
        require_once DIR_UI . 'controller/controller.Player.php';
        require_once DIR_UI . 'controller/controller.PlayerAjax.php';
    }

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->fixture = OrgFixture::create();
        $this->org = new Model_OrgStructure();
        $this->me = $this->fixture->createPlayer('pocme');
        $this->other = $this->fixture->createPlayer('pocother');
    }

    protected function tearDown(): void
    {
        if (isset($this->fixture)) {
            $this->fixture->cleanup();
        }
    }

    private function save(int $uid, array $post): array
    {
        return Controller_PlayerAjax::org_consent_payload($this->org, $uid, $post, true, true);
    }

    private function renderPartial(?array $consent): string
    {
        $OrgConsent = $consent;
        ob_start();
        include DIR_TEMPLATE . 'revised-frontend/_pn_org_consent.tpl';

        return (string) ob_get_clean();
    }

    /* ------------------------------------------------------- page data */

    public function testOwnProfileGetsOwnValuesAndToken(): void
    {
        $this->assertTrue($this->save($this->me, ['name' => '1', 'email' => '0'])['ok']);
        $this->assertTrue($this->save($this->other, ['name' => '0', 'email' => '1'])['ok']);

        $d = Controller_Player::org_consent_page_data($this->org, $this->me, $this->me, 'tok123');
        $this->assertSame(['name' => 1, 'email' => 0], $d['OrgConsent']);
        $this->assertSame('tok123', $d['OrgConsentCsrf']);
    }

    public function testNoValuesOrTokenOnAnotherPlayersProfileOrAnonymous(): void
    {
        $this->assertTrue($this->save($this->other, ['name' => '1', 'email' => '1'])['ok']);

        $none = ['OrgConsent' => null, 'OrgConsentCsrf' => ''];
        $this->assertSame($none, Controller_Player::org_consent_page_data($this->org, $this->me, $this->other, 'tok'));
        $this->assertSame($none, Controller_Player::org_consent_page_data($this->org, 0, $this->other, 'tok'));
        $this->assertSame($none, Controller_Player::org_consent_page_data($this->org, 0, 0, 'tok'));
        $this->assertSame($none, Controller_Player::org_consent_page_data($this->org, $this->me, $this->me, ''), 'no token, no controls');
    }

    public function testPageDataOnlyEverReadsTheSessionUser(): void
    {
        $spy = new class () {
            /** @var int[] */
            public array $asked = [];

            public function own_consent($mid): array
            {
                $this->asked[] = (int) $mid;

                return ['name' => null, 'email' => 1];
            }
        };
        Controller_Player::org_consent_page_data($spy, $this->me, $this->other, 'tok');
        Controller_Player::org_consent_page_data($spy, 0, $this->other, 'tok');
        $this->assertSame([], $spy->asked, 'nothing read off the own profile');

        $d = Controller_Player::org_consent_page_data($spy, $this->me, $this->me, 'tok');
        $this->assertSame([$this->me], $spy->asked);
        $this->assertSame(['name' => null, 'email' => 1], $d['OrgConsent']);
    }

    public function testEachStateRoundTripsIncludingBackToDefaultNull(): void
    {
        foreach ([['1', 1], ['0', 0], ['default', null]] as [$sent, $expect]) {
            $r = $this->save($this->me, ['name' => $sent, 'email' => $sent]);
            $this->assertTrue($r['ok'], json_encode($r));
            $d = Controller_Player::org_consent_page_data($this->org, $this->me, $this->me, 'tok');
            $this->assertSame(['name' => $expect, 'email' => $expect], $d['OrgConsent'], "state $sent");
        }
        $raw = $this->fixture->rawConsent($this->me);
        $this->assertNotNull($raw, 'the row stays; values are NULL, not 0');
        $this->assertNull($raw['name_consent']);
        $this->assertNull($raw['email_consent']);
        $this->assertNull($this->fixture->rawConsent($this->other), 'the other player is untouched');
    }

    public function testProfileActionWiresOwnConsentThroughTheModel(): void
    {
        $src = (string) file_get_contents(DIR_UI . 'controller/controller.Player.php');
        $this->assertMatchesRegularExpression(
            '/self::org_consent_page_data\(\s*\$this->OrgStructure,\s*\$uid,\s*\(int\)\$id,\s*\$uid > 0 && \$uid === \(int\)\$id \? \$this->_csrfToken\(\) : \'\'\s*\)/',
            $src
        );
        $this->assertStringNotContainsString('OrgManage', $src, 'controllers reach libs only through models');
    }

    /* -------------------------------------------------------- template */

    public function testPartialRendersBothTriStateControls(): void
    {
        $html = $this->renderPartial(['name' => null, 'email' => null]);
        $this->assertStringContainsString('Public staff pages', $html);
        $this->assertStringContainsString('Share my real name on public staff pages', $html);
        $this->assertStringContainsString('Share my email on public staff pages', $html);
        foreach (['name', 'email'] as $f) {
            foreach (['default', '1', '0'] as $v) {
                $this->assertStringContainsString('name="pn-orgc-' . $f . '" value="' . $v . '"', $html, "$f=$v");
            }
            $this->assertMatchesRegularExpression('/name="pn-orgc-' . $f . '" value="default" checked/', $html, "$f defaults");
        }
        foreach (['Default', 'Share', "Don't share"] as $label) {
            $this->assertStringContainsString('<span>' . htmlspecialchars($label) . '</span>', $html);
        }
        // The copy says plainly what Default means, and that the persona is always shown.
        $this->assertStringContainsString('persona is always shown', $html);
        $this->assertStringContainsString('shown if you hold a public office, like a seat on the Board of Directors, and hidden otherwise', $html);
        $this->assertStringContainsString('email is never shown unless you choose Share', $html);
        $this->assertStringNotContainsString(' title=', $html);
    }

    public function testPartialReflectsStoredChoices(): void
    {
        $html = $this->renderPartial(['name' => 1, 'email' => 0]);
        $this->assertMatchesRegularExpression('/name="pn-orgc-name" value="1" checked/', $html);
        $this->assertMatchesRegularExpression('/name="pn-orgc-email" value="0" checked/', $html);
        $this->assertSame(2, substr_count($html, ' checked'));
        $this->assertStringContainsString('data-field="name" data-current="1"', $html);
        $this->assertStringContainsString('data-field="email" data-current="0"', $html);
    }

    public function testPartialRendersNothingWithoutOwnConsentData(): void
    {
        $this->assertSame('', trim($this->renderPartial(null)));
    }

    public function testProfileTemplateGatesSectionOnOwnProfile(): void
    {
        $tpl = (string) file_get_contents(DIR_TEMPLATE . 'revised-frontend/Playernew_index.tpl');
        $this->assertStringContainsString("<?php if (\$isOwnProfile) { include __DIR__ . '/_pn_org_consent.tpl'; } ?>", $tpl);
        $this->assertSame(1, substr_count($tpl, '_pn_org_consent.tpl'));
        $this->assertStringContainsString(
            "orgConsentEnabled: <?= (!empty(\$isOwnProfile) && is_array(\$OrgConsent ?? null) && !empty(\$OrgConsentCsrf)) ? 'true' : 'false' ?>",
            $tpl
        );
        $this->assertStringContainsString('if (!PnConfig.orgConsentEnabled) return;', $tpl);
        $this->assertStringContainsString("PnConfig.uir + 'PlayerAjax/setorgconsent'", $tpl);
        $this->assertStringContainsString("'X-CSRF-Token': PnConfig.orgConsentCsrf", $tpl);
        $this->assertStringContainsString("'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'", $tpl);
        $this->assertStringContainsString('html[data-theme="dark"] .pn-orgc-opt input:checked + span', $tpl);
    }
}

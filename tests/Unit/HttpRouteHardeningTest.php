<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Route hardening for HTTP reachability fails on PR #492 Rev3:
 * Admin/tournament missing method, Authorization/*_auth string path segments,
 * Kingdom/recommendations_panel bare id.
 */
final class HttpRouteHardeningTest extends TestCase
{
    public function testAdminTournamentActionExistsWithOptionalId(): void
    {
        require_once DIR_UI . 'controller/controller.Admin.php';

        $this->assertTrue(method_exists(Controller_Admin::class, 'tournament'));
        $method = new ReflectionMethod(Controller_Admin::class, 'tournament');
        // Bare Admin/tournament must not trip index.php required_parameter_count → 500.
        $this->assertSame(0, $method->getNumberOfRequiredParameters());
    }

    public function testAuthorizationAuthActionsAcceptOptionalRequest(): void
    {
        require_once DIR_UI . 'controller/controller.Authorization.php';

        foreach (['add_auth', 'del_auth'] as $name) {
            $this->assertTrue(method_exists(Controller_Authorization::class, $name));
            $method = new ReflectionMethod(Controller_Authorization::class, $name);
            $this->assertSame(0, $method->getNumberOfRequiredParameters());
        }
    }

    public function testAuthorizationDomainRejectsStringRequest(): void
    {
        // Documents why Controller_Authorization must not forward path segments:
        // AddAuthorization expects an array request (Token, MundaneId, …).
        $auth = new Authorization();
        $this->expectException(TypeError::class);
        $auth->AddAuthorization('1');
    }

    public function testRecommendationsPanelMissingIdRedirectsNotHttp400(): void
    {
        $source = file_get_contents(DIR_UI . 'controller/controller.Kingdom.php');
        $this->assertNotFalse($source);
        // Bare Kingdom/recommendations_panel must degrade like profile(), not 400.
        $this->assertStringContainsString(
            "recommendations_panel(\$kingdom_id = null)",
            $source
        );
        $panelPos = strpos($source, 'function recommendations_panel');
        $this->assertNotFalse($panelPos);
        $snippet = substr($source, $panelPos, 500);
        $this->assertStringContainsString("header('Location: ' . UIR)", $snippet);
        $this->assertStringNotContainsString('http_response_code(400)', $snippet);
    }

    /** @return array<string> every award_photo_* action on PlayerAjax */
    private function awardPhotoActions(): array
    {
        require_once DIR_UI . 'controller/controller.PlayerAjax.php';
        $actions = preg_grep('/^award_photo_/', get_class_methods(Controller_PlayerAjax::class));
        $this->assertCount(6, $actions);

        return $actions;
    }

    public function testAwardPhotoActionsAcceptNoPathSegment(): void
    {
        foreach ($this->awardPhotoActions() as $name) {
            $this->assertTrue(method_exists(Controller_PlayerAjax::class, $name));
            $method = new ReflectionMethod(Controller_PlayerAjax::class, $name);
            $this->assertTrue($method->isPublic());
            // Bare PlayerAjax/award_photo_* must not trip required_parameter_count -> 500.
            $this->assertSame(0, $method->getNumberOfRequiredParameters());
        }
    }

    public function testAwardPhotoEndpointsRequirePostLoginAndCsrf(): void
    {
        $source = file_get_contents(DIR_UI . 'controller/controller.PlayerAjax.php');
        $this->assertNotFalse($source);
        $start = strpos($source, 'function award_photo_upload');
        $this->assertNotFalse($start);
        $snippet = substr($source, $start);

        $this->assertMatchesRegularExpression('/REQUEST_METHOD[\'"]\]\s*\?\?\s*[\'"]{2}\)?\s*!==\s*[\'"]POST[\'"]/', $snippet);
        $this->assertMatchesRegularExpression('/[\'"]status[\'"]\s*=>\s*5\s*,\s*[\'"]error[\'"]\s*=>\s*[\'"]Not logged in[\'"]/', $snippet);
        $this->assertStringContainsString('HTTP_X_CSRF_TOKEN', $snippet);
        $this->assertMatchesRegularExpression('/AwardPhoto\s*::\s*csrfValid\s*\(/', $snippet);
        $this->assertMatchesRegularExpression('/[\'"]status[\'"]\s*=>\s*3\b/', $snippet);

        // Every endpoint runs the gate before touching the model.
        foreach ($this->awardPhotoActions() as $name) {
            $body = substr($snippet, (int) strpos($snippet, 'function ' . $name));
            $this->assertSame(1, preg_match('/awardPhotoGate\s*\(\s*\)/', $body, $g, PREG_OFFSET_CAPTURE), $name);
            $this->assertSame(1, preg_match('/\$this\s*->\s*Award\s*->/', $body, $m, PREG_OFFSET_CAPTURE), $name);
            $this->assertLessThan($m[0][1], $g[0][1], $name . ' must gate before calling the model');
        }
    }

    public function testAwardPhotoServiceNoAuthorizationIsNotReportedAsLoggedOut(): void
    {
        $source = file_get_contents(DIR_UI . 'controller/controller.PlayerAjax.php');
        $this->assertNotFalse($source);
        $start = strpos($source, 'function awardPhotoReply');
        $this->assertNotFalse($start);
        $snippet = substr($source, $start, 1500);
        // Service Status 5 (no authorization) must be remapped: status 5 on this
        // endpoint means "not logged in" and sends the user to the login page.
        $this->assertMatchesRegularExpression('/\$status\s*===\s*5\s*\)\s*\{\s*\$status\s*=\s*4\s*;/', $snippet);
    }

    public function testAwardPhotoIsNotExposedThroughTheJsonServiceWhitelist(): void
    {
        $source = file_get_contents(ORK3_ROOT . '/orkservice/Json/index.php');
        $this->assertNotFalse($source);
        $this->assertStringNotContainsStringIgnoringCase('awardphoto', $source);
    }

    public function testRecommendFormPhotoIsWiredEndToEnd(): void
    {
        $tplDir = DIR_UI . 'template/revised-frontend/';
        $ctl   = file_get_contents(DIR_UI . 'controller/controller.Player.php');
        $tpl   = file_get_contents($tplDir . 'Playernew_index.tpl');
        $field = file_get_contents($tplDir . '_rec_photo_field.tpl');
        $modal = file_get_contents($tplDir . '_award_info_modal.tpl');
        foreach ([$ctl, $tpl, $field, $modal] as $source) {
            $this->assertNotFalse($source);
        }

        // Profile: a plain multipart form that includes the shared field partial.
        $this->assertMatchesRegularExpression('/id="pn-recommend-form".{0,300}?enctype="multipart\/form-data"/', $tpl);
        $this->assertMatchesRegularExpression('/\$rpfPrefix = \'pn-rec\';.*include __DIR__ \. \'\/_rec_photo_field\.tpl\'/', $tpl);
        $this->assertMatchesRegularExpression('/type="file"\s+name="Photo"/', $field);
        $this->assertStringContainsString('name="PhotoCaption"', $field);
        $this->assertStringContainsString('htmlspecialchars($RecPhotoNotice)', $tpl);

        // The photo scripts load before their consumers.
        $this->assertLessThan(strpos($modal, 'src="<?= HTTP_TEMPLATE ?>revised-frontend/script/award-info-modal.js'), strpos($modal, 'src="<?= HTTP_TEMPLATE ?>revised-frontend/script/award-photos.js'));

        // Kingdom + Park recommend modals share the field.
        foreach (['Kingdomnew_index.tpl' => 'kn-rec', 'Parknew_index.tpl' => 'pk-rec'] as $file => $prefix) {
            $this->assertStringContainsString("\$rpfPrefix = '" . $prefix . "';", (string) file_get_contents($tplDir . $file));
        }

        $start = strrpos($ctl, "case 'addrecommendation'");
        $this->assertNotFalse($start);
        $end = strpos($ctl, "case 'deleterecommendation'", $start);
        $body = substr($ctl, $start, $end === false ? 3500 : $end - $start);
        $this->assertStringContainsString('attachRecommendationPhoto(', $body);
        // A failed photo must not reopen the form (rec_error) or invite a second submit.
        $this->assertStringContainsString('rec_photo_notice', $body);
        $start = strpos($ctl, 'function attachRecommendationPhoto');
        $this->assertNotFalse($start);
        $attach = substr($ctl, $start, strpos($ctl, "\n    }\n", $start) - $start);
        $this->assertMatchesRegularExpression("/Award\\s*->\\s*award_photo_upload/", $attach);
        // Viewer comes from the session token, never from the request.
        $this->assertDoesNotMatchRegularExpression('/RequestedBy/', $body . $attach);
    }

    public function testArtisanTaggingClientIsWired(): void
    {
        $tplDir = DIR_UI . 'template/revised-frontend/';
        $photo = (string) file_get_contents($tplDir . 'script/award-photos.js');
        $page  = (string) file_get_contents($tplDir . 'Playernew_portfolio.tpl');
        $grid  = (string) file_get_contents($tplDir . 'script/artisan-portfolio.js');
        $field = (string) file_get_contents($tplDir . '_rec_photo_field.tpl');
        $modal = (string) file_get_contents($tplDir . '_award_info_modal.tpl');
        $js    = (string) file_get_contents($tplDir . 'script/revised.js');

        // Every endpoint the client posts to is a public action on PlayerAjax.
        require_once DIR_UI . 'controller/controller.PlayerAjax.php';
        foreach (['award_photo_edit', 'award_photo_approve_tag', 'award_photo_untag_me', 'award_photo_hide', 'portfolio_items'] as $action) {
            $this->assertStringContainsString($action, $photo . $grid);
            $this->assertTrue((new ReflectionMethod(Controller_PlayerAjax::class, $action))->isPublic(), $action);
        }
        // Artisans is sent only for a changed selection; absent, the server defaults.
        $this->assertMatchesRegularExpression('/type="hidden" name="PhotoArtisans" disabled/', $field);
        foreach (['kn-rec', 'pk-rec'] as $prefix) {
            $this->assertStringContainsString("setRecipient('" . $prefix . "'", $js);
        }
        foreach (['data-viewer', 'data-kid', 'data-max-artisans'] as $attr) {
            $this->assertStringContainsString($attr, $modal);
        }

        // A name typed but not picked blocks all three recommend submits.
        foreach (['pn-rec', 'kn-rec', 'pk-rec'] as $prefix) {
            $this->assertStringContainsString("checkField('" . $prefix . "')", $js);
        }
        // Both places that publish a rec photo say who will see it, in one sentence.
        $this->assertStringContainsString('even if the recommendation is Monarchy Only', $photo);

        // Contribution notes: posted under the two agreed names, the profile's plain
        // form included.
        $this->assertStringContainsString("'ArtisanNotes'", $photo);
        $this->assertMatchesRegularExpression('/type="hidden" name="PhotoArtisanNotes" disabled/', $field);

        // The portfolio page: shared modal + scripts first, and no photo Kind (it
        // would hint where a photo came from).
        $this->assertLessThan(strpos($page, 'revised-frontend/script/artisan-portfolio.js'), strpos($page, '_award_info_modal.tpl'));
        $this->assertStringNotContainsString("'Kind'", $page);
    }
}

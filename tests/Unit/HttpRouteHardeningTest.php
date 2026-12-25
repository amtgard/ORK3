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

    public function testAwardPhotoActionsAcceptNoPathSegment(): void
    {
        require_once DIR_UI . 'controller/controller.PlayerAjax.php';

        foreach (['award_photo_upload', 'award_photo_delete'] as $name) {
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

        // Both endpoints run the gate before touching the model.
        foreach (['award_photo_upload', 'award_photo_delete'] as $name) {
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
        $js    = file_get_contents($tplDir . 'script/revised.js');
        $photo = file_get_contents($tplDir . 'script/award-photos.js');
        $svc   = file_get_contents(ORK3_ROOT . '/system/lib/ork3/class.Player.php');
        foreach ([$ctl, $tpl, $field, $modal, $js, $photo, $svc] as $source) {
            $this->assertNotFalse($source);
        }

        // Profile: a plain multipart form that includes the shared field partial.
        $this->assertMatchesRegularExpression('/id="pn-recommend-form".{0,300}?enctype="multipart\/form-data"/', $tpl);
        $this->assertMatchesRegularExpression('/\$rpfPrefix = \'pn-rec\';.*include __DIR__ \. \'\/_rec_photo_field\.tpl\'/', $tpl);
        $this->assertMatchesRegularExpression('/type="file"\s+name="Photo"/', $field);
        $this->assertMatchesRegularExpression('/name="PhotoCaption"\s+id="[^"]*(<\?=.*?\?>)?[^"]*"\s+maxlength="140"/', $field);
        $this->assertStringContainsString('htmlspecialchars($RecPhotoNotice)', $tpl);

        // The chosen photo goes through the one client pipeline, loaded before its consumers.
        $this->assertStringContainsString('ornAwardPhotos.prepare(photo', $js);
        $this->assertMatchesRegularExpression('/resizeImageToLimit\s*\(\s*file\s*,\s*UPLOAD_LIMIT/', $photo);
        $this->assertStringNotContainsString('resizeImageToLimit(photo', $js);
        $this->assertLessThan(strpos($modal, 'src="<?= HTTP_TEMPLATE ?>revised-frontend/script/award-info-modal.js'), strpos($modal, 'src="<?= HTTP_TEMPLATE ?>revised-frontend/script/award-photos.js'));

        // Kingdom + Park recommend modals share the field and attach after the save.
        foreach (['Kingdomnew_index.tpl' => 'kn-rec', 'Parknew_index.tpl' => 'pk-rec'] as $file => $prefix) {
            $this->assertStringContainsString("\$rpfPrefix = '" . $prefix . "';", (string) file_get_contents($tplDir . $file));
            $this->assertStringContainsString("ornAttachRecPhoto('" . $prefix . "', photo, data.recId", $js);
        }

        $start = strrpos($ctl, "case 'addrecommendation'");
        $this->assertNotFalse($start);
        $end = strpos($ctl, "case 'deleterecommendation'", $start);
        $body = substr($ctl, $start, $end === false ? 3500 : $end - $start);
        $this->assertMatchesRegularExpression("/Award\\s*->\\s*award_photo_upload/", $body);
        // A failed photo must not reopen the form (rec_error) or invite a second submit.
        $this->assertMatchesRegularExpression('/recommendation was saved, but the photo could not be added/i', $body);
        $this->assertStringContainsString('rec_photo_notice', $body);
        // Viewer comes from the session token, never from the request.
        $this->assertDoesNotMatchRegularExpression('/RequestedBy/', $body);

        $this->assertMatchesRegularExpression("/\\\$added\\[\\s*'RecommendationsId'\\s*\\]/", $svc);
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
        foreach (['award_photo_tags', 'award_photo_untag_me', 'portfolio_items'] as $action) {
            $this->assertStringContainsString($action, $photo . $grid);
            $this->assertTrue((new ReflectionMethod(Controller_PlayerAjax::class, $action))->isPublic(), $action);
        }
        // Artisans is sent only for a changed selection; absent, the server defaults.
        $this->assertStringContainsString('madeBy.changed() ? madeBy.ids().join', $photo);
        $this->assertMatchesRegularExpression('/type="hidden" name="PhotoArtisans" disabled/', $field);
        $this->assertStringContainsString('artisans: photo.artisans', $js);
        foreach (['kn-rec', 'pk-rec'] as $prefix) {
            $this->assertStringContainsString("setRecipient('" . $prefix . "'", $js);
        }
        foreach (['data-viewer', 'data-kid', 'data-max-artisans'] as $attr) {
            $this->assertStringContainsString($attr, $modal);
        }

        // The portfolio page: shared modal + scripts first, and Kind only for a
        // viewer with controls (it would otherwise hint where a photo came from).
        $this->assertLessThan(strpos($page, 'revised-frontend/script/artisan-portfolio.js'), strpos($page, '_award_info_modal.tpl'));
        $this->assertStringContainsString("unset(\$it['Kind'])", $page);
        $this->assertStringNotContainsString("\$it['Kind'] ?>", $page);
    }
}

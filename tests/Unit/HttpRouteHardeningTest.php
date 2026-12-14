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
}

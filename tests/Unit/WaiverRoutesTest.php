<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Route hardening for the waiver signing flow (Waiver/*, QR/waiver): every
 * action must be reachable with no path segment, and the sensitive pages must
 * keep their headers.
 */
final class WaiverRoutesTest extends TestCase
{
    private const ACTIONS = ['sign', 't', 'check', 'done', 'start', 'webhook'];

    public function testWaiverActionsAcceptNoArguments(): void
    {
        require_once DIR_UI . 'controller/controller.Waiver.php';
        foreach (self::ACTIONS as $name) {
            $this->assertTrue(method_exists(Controller_Waiver::class, $name), $name);
            $m = new ReflectionMethod(Controller_Waiver::class, $name);
            $this->assertTrue($m->isPublic(), $name);
            $this->assertSame(0, $m->getNumberOfRequiredParameters(), $name);
        }
    }

    public function testLoggedInUserWinsOverASignToken(): void
    {
        require_once DIR_UI . 'controller/controller.Waiver.php';
        // Token names someone else: the logged-in user is the actor, not via token.
        $this->assertSame(['MundaneId' => 5, 'ViaToken' => false], Controller_Waiver::pickPlayer(5, 9));
        // Token names the same player: still that player.
        $this->assertSame(['MundaneId' => 5, 'ViaToken' => true], Controller_Waiver::pickPlayer(5, 5));
        // Logged in, no token.
        $this->assertSame(['MundaneId' => 5, 'ViaToken' => false], Controller_Waiver::pickPlayer(5, null));
        // Anonymous: the token is used; with no token, nobody.
        $this->assertSame(['MundaneId' => 9, 'ViaToken' => true], Controller_Waiver::pickPlayer(0, 9));
        $this->assertNull(Controller_Waiver::pickPlayer(0, null));
    }

    public function testSignTokenIsClearedAtDoneLoginAndLogout(): void
    {
        $w = (string)file_get_contents(DIR_UI . 'controller/controller.Waiver.php');
        $this->assertStringContainsString('clearSignToken()', $this->methodSource($w, 'done'));
        $this->assertStringContainsString('clearSignToken()', $this->methodSource($w, 'sign'));
        $login = (string)file_get_contents(DIR_UI . 'model/model.Login.php');
        $this->assertStringContainsString('unset($this->session->waiver_token)', $this->methodSource($login, 'login'));
        $this->assertStringContainsString('unset($this->session->waiver_token)', $this->methodSource($login, 'logout'));
        foreach (['Login', 'SelfReg', 'Recovery'] as $c) {
            $this->assertStringContainsString('unset($this->session->waiver_token)', (string)file_get_contents(DIR_UI . "controller/controller.$c.php"), $c);
        }
    }

    public function testQrWaiverActionAcceptsNoArguments(): void
    {
        require_once DIR_UI . 'controller/controller.QR.php';
        $m = new ReflectionMethod(Controller_QR::class, 'waiver');
        $this->assertTrue($m->isPublic());
        $this->assertSame(0, $m->getNumberOfRequiredParameters());
        $pngFor = new ReflectionMethod(Controller_QR::class, 'pngFor');
        $this->assertTrue($pngFor->isPrivate());
    }

    public function testSignAndTokenPagesSendNoReferrerHeader(): void
    {
        $src = (string)file_get_contents(DIR_UI . 'controller/controller.Waiver.php');
        $this->assertStringContainsString('Referrer-Policy: no-referrer', $this->methodSource($src, 'noCacheHeaders'));
        foreach (['sign', 't'] as $name) {
            $this->assertStringContainsString('noCacheHeaders()', $this->methodSource($src, $name), $name);
        }
    }

    public function testWebhookAlwaysAnswers200(): void
    {
        $src = (string)file_get_contents(DIR_UI . 'controller/controller.Waiver.php');
        $body = $this->methodSource($src, 'webhook');
        $this->assertStringContainsString('http_response_code(200)', $body);
        $this->assertStringContainsString("echo 'ok'", $body);
    }

    public function testWebhookPassesHeadersAndReadsOneMebibyte(): void
    {
        $src = (string)file_get_contents(DIR_UI . 'controller/controller.Waiver.php');
        $body = $this->methodSource($src, 'webhook');
        $this->assertStringContainsString('1048576', $body);
        $this->assertSame(1, preg_match('/handle_webhook\(\$m\[1\], \(int\)\$m\[2\], \$m\[3\], \$raw, \$post, \$this->requestHeaders\(\)\)/', $body));
        $hdr = $this->methodSource($src, 'requestHeaders');
        $this->assertStringContainsString('strtolower', $hdr);
        $this->assertStringContainsString('CONTENT_TYPE', $hdr);
    }

    public function testSignerNameOnlyInOfficerBranchOfCard(): void
    {
        $tpl = (string)file_get_contents(DIR_TEMPLATE . 'revised-frontend/Playernew_index.tpl');
        $start = strpos($tpl, '$_pnWaiverCard = function');
        $end = strpos($tpl, "return ob_get_clean();", $start);
        $card = substr($tpl, $start, $end - $start);
        $officer = strpos($card, 'if ($asOfficer && $_wvOfficer)');
        $this->assertNotFalse($officer);
        $this->assertStringNotContainsString('SignerName', substr($card, 0, $officer));
        $sign = (string)file_get_contents(DIR_TEMPLATE . 'revised-frontend/Waiver_sign.tpl');
        $this->assertStringNotContainsString('SignerName', $sign);
        $this->assertStringContainsString('SendsName', $sign);
    }

    private function methodSource(string $src, string $name): string
    {
        $pos = strpos($src, 'function ' . $name . '(');
        $this->assertNotFalse($pos, $name);
        $next = strpos($src, "\n    public function ", $pos + 10);
        $next2 = strpos($src, "\n    private function ", $pos + 10);
        $ends = array_filter([$next, $next2], static fn($v) => $v !== false);
        $end = $ends ? min($ends) : strlen($src);
        return substr($src, $pos, $end - $pos);
    }
}

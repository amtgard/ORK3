<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Wiring checks for the officer waiver endpoints and the Expire Waivers routes. */
final class WaiverAjaxRoutesTest extends TestCase
{
    private static function src(string $rel): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/' . $rel);
    }

    public function testActionsTakeNoRequiredParameters(): void
    {
        require_once dirname(__DIR__, 2) . '/orkui/controller/controller.WaiverAjax.php';
        foreach (['kingdom'] as $m) {
            $this->assertSame(0, (new ReflectionMethod('Controller_WaiverAjax', $m))->getNumberOfRequiredParameters(), $m);
        }
    }

    public function testEveryActionIsHandled(): void
    {
        $src = self::src('orkui/controller/controller.WaiverAjax.php');
        foreach (['config', 'saveconfig', 'test', 'rotatewebhook', 'preview', 'roster'] as $a) {
            $this->assertStringContainsString("\$action === '$a'", $src, $a);
        }
    }

    public function testMutationsArePostOnly(): void
    {
        $src = self::src('orkui/controller/controller.WaiverAjax.php');
        $this->assertStringContainsString("\$_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'", $src);
        foreach (['saveconfig', 'test', 'rotatewebhook', 'preview'] as $a) {
            $this->assertMatchesRegularExpression("/action === '$a'\\) \\{\\s+\\\$this->postOnly\\(\\);/", $src, $a);
        }
    }

    public function testNoApprovalQueueOrAttestRoutes(): void
    {
        $src = self::src('orkui/controller/controller.WaiverAjax.php');
        foreach (["'pending'", "'approve'", "'reject'"] as $gone) {
            $this->assertStringNotContainsString("\$action === $gone", $src, $gone);
        }
        $this->assertStringNotContainsString('function attest', self::src('orkui/controller/controller.Waiver.php'));
    }

    public function testConfigReplyNeverReadsSecrets(): void
    {
        $src = self::src('orkui/controller/controller.WaiverAjax.php');
        $this->assertStringNotContainsString('api_key', $src);
        $this->assertStringNotContainsString('Secrets', $src);
    }

    public function testExpireRoutesExist(): void
    {
        foreach (['KingdomAjax', 'ParkAjax'] as $c) {
            $src = self::src("orkui/controller/controller.$c.php");
            $this->assertStringContainsString("'expirewaiverspreview'", $src, $c);
            $this->assertStringContainsString("'expirewaivers'", $src, $c);
            $this->assertStringContainsString("'resetwaivers'", $src, $c);
            $this->assertStringContainsString('POST required', $src, $c);
            $this->assertStringContainsString('ExpectedCount', $src, $c);
        }
        $this->assertStringContainsString("'ParkIds'", self::src('orkui/controller/controller.KingdomAjax.php'));
        $this->assertStringNotContainsString('ParkIds', self::src('orkui/controller/controller.ParkAjax.php'));
    }
}

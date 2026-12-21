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
    private const ACTIONS = ['sign', 't', 'check', 'attest', 'done', 'start', 'webhook'];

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

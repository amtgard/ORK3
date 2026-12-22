<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Review gatekeeper-17: a page opened by its share link must not leak the slug (the secret) in an outbound Referer header. */
final class BattleGameXReferrerPolicyTest extends TestCase
{
    private static function body(string $src, string $method): string
    {
        $start = strpos($src, 'function ' . $method . '(');
        self::assertNotFalse($start, $method . ' exists');
        if (preg_match('/\n    (?:public|private|protected)(?: static)? function /', $src, $m, PREG_OFFSET_CAPTURE, $start + 10)) {
            return substr($src, $start, $m[0][1] - $start);
        }
        return substr($src, $start);
    }

    public function testShareLinkPagesSendNoReferrer(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/orkui/controller/controller.BattleGameX.php');
        $this->assertStringContainsString("header('Referrer-Policy: no-referrer');", self::body($src, 'noReferrer'));
        foreach (['card', 'run', 'c'] as $m) {
            $this->assertStringContainsString('$this->noReferrer();', self::body($src, $m), $m . ' by share link must not leak its slug');
        }
    }
}

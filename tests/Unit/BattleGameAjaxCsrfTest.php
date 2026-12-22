<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * A stale CSRF token (status 3) carries a fresh token when the caller is signed in, so the page can retry once
 * (review map-engineer-09). The refusal itself is pinned in BattleGamePureTest::testDecideCsrf.
 */
final class BattleGameAjaxCsrfTest extends TestCase
{
    public function testRefusalBodyFromDecideCsrfFlagsCsrf(): void
    {
        $src = (string) file_get_contents(__DIR__ . '/../../orkui/controller/controller.BattleGameAjax.php');
        $this->assertMatchesRegularExpression("/return \\['status' => 3, 'csrf' => true,/", $src);
    }

    public function testConstructorAddsFreshTokenOnlyForSignedInCsrfRefusals(): void
    {
        $src = (string) file_get_contents(__DIR__ . '/../../orkui/controller/controller.BattleGameAjax.php');
        $this->assertMatchesRegularExpression(
            "/!empty\\(\\\$verdict\\['csrf'\\]\\) && \\\$this->sessionUid\\(\\) > 0\\) \\{\\s*\\\$verdict\\['csrf_token'\\] = \\\$this->BattleGame->csrf_token\\(\\);/",
            $src
        );
    }

    public function testDecideCsrfStaysPureAndTokenFree(): void
    {
        require_once DIR_UI . 'controller/controller.BattleGameAjax.php';
        $m = new ReflectionMethod('Controller_BattleGameAjax', 'decideCsrf');
        $m->setAccessible(true);
        $o = (new ReflectionClass('Controller_BattleGameAjax'))->newInstanceWithoutConstructor();
        $body = $m->invoke($o, 'create', 5, 'wrong', str_repeat('a', 64));
        $this->assertSame(3, $body['status']);
        $this->assertTrue($body['csrf']);
        $this->assertArrayNotHasKey('csrf_token', $body);
        $this->assertNull($m->invoke($o, 'create', 0, null, ''));
    }
}

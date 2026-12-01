<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * U-P3-2: on a write without admin:write, PolicySupport masks the global-admin grant in `\Ork3::$Lib->authorization`,
 * `->authorizationgate` and what Context::domain hands out. The one path the mask cannot see is a handler or support
 * class that builds its own Authorization or AuthorizationGate; this guard keeps src/V2 free of it.
 */
final class AdminMaskGuardTest extends TestCase
{
    public function testNoV2CodeBuildsItsOwnAuthorizationObject(): void
    {
        $root = dirname(__DIR__, 4) . '/orkservice/Api/src/V2';
        $hits = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $src = (string) file_get_contents($file->getPathname());
            if (preg_match('/new\s+\\\\?Authorization(Gate)?\s*\(|Lib->authorization(gate)?\s*=(?!=)|extends\s+\\\\?Authorization(Gate)?\b/i', $src, $m) === 1) {
                $hits[] = substr($file->getPathname(), strlen($root) + 1) . ': ' . $m[0];
            }
        }
        $this->assertSame([], $hits, 'use $ctx->domain(\Authorization::class) or PolicySupport; never a private Authorization');
    }

    /** Only the policy engine may lift or reset the mask: unmasked(), beginRequest() and useFacts() lift it. */
    public function testNothingButThePolicyEngineCanLiftTheMask(): void
    {
        $root = dirname(__DIR__, 4) . '/orkservice/Api/src';
        $allowed = ['Policy/PolicyEngine.php', 'Policy/PolicySupport.php'];
        $hits = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            $rel = substr($file->getPathname(), strlen($root) + 1);
            if ($file->getExtension() !== 'php' || in_array($rel, $allowed, true)) {
                continue;
            }
            if (preg_match('/\b(unmasked|beginRequest|useFacts)\s*\(/', (string) file_get_contents($file->getPathname()), $m) === 1) {
                $hits[] = $rel . ': ' . $m[0];
            }
        }
        $this->assertSame([], $hits);
    }

    public function testTheGuardPatternCatchesTheForms(): void
    {
        $re = '/new\s+\\\\?Authorization(Gate)?\s*\(|Lib->authorization(gate)?\s*=(?!=)|extends\s+\\\\?Authorization(Gate)?\b/i';
        foreach (['new \Authorization()', 'new Authorization ()', 'new \AuthorizationGate()', '\Ork3::$Lib->authorization = $x', 'class X extends \Authorization {'] as $bad) {
            $this->assertSame(1, preg_match($re, $bad), $bad);
        }
        foreach (['$ctx->domain(\Authorization::class)', '\Ork3::$Lib->authorization->HasAuthority(', '$a === \Ork3::$Lib->authorization == $b'] as $ok) {
            $this->assertSame(0, preg_match($re, $ok), $ok);
        }
    }
}

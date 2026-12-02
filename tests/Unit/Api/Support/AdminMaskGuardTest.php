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
    /** `new \Authorization` / `new AuthorizationGate` with or without parentheses, a Lib slot assignment, a subclass. */
    private const PATTERN = '/new\s+\\\\?Authorization(Gate)?\b|Lib->authorization(gate)?\s*=(?!=)|extends\s+\\\\?Authorization(Gate)?\b/i';

    /** src/V2 and the API's own data classes (system/lib/ork3/class.ApiData*.php; fix round 2, I1). */
    public function testNoV2OrApiDataCodeBuildsItsOwnAuthorizationObject(): void
    {
        $repo = dirname(__DIR__, 4);
        $files = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($repo . '/orkservice/Api/src/V2', FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
        $data = glob($repo . '/system/lib/ork3/class.ApiData*.php') ?: [];
        $this->assertNotSame([], $data, 'the ApiData classes are scanned');
        $hits = [];
        foreach ([...$files, ...$data] as $path) {
            if (preg_match(self::PATTERN, (string) file_get_contents($path), $m) === 1) {
                $hits[] = substr($path, strlen($repo) + 1) . ': ' . $m[0];
            }
        }
        $this->assertSame([], $hits, 'use $ctx->domain(\Authorization::class) or \Ork3::$Lib->authorization; never a private Authorization');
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

    /**
     * Ruling on W-00.2 concern 1: reads stay unmasked, including the read-only POSTs. Every listed id must be a
     * compiled POST (and only POST), take no idempotency key, and have a policy that grants no authority of its own,
     * so a write route can never be slipped onto the list.
     */
    public function testReadOnlyOperationsAreCompiledPostsWithoutAuthorityOrSideEffectMarkers(): void
    {
        $routes = require dirname(__DIR__, 4) . '/orkservice/Api/generated/routes.v2.php';
        $methods = [];
        foreach ($routes['static'] as $key => $i) {
            $methods[$routes['ops'][$i]['id']][] = strtok($key, ' ');
        }
        foreach ($routes['dynamic'] as $method => $list) {
            foreach ($list as $entry) {
                $methods[$routes['ops'][$entry[2]]['id']][] = $method;
            }
        }
        $byId = array_column($routes['ops'], null, 'id');
        $list = \Ork\Api\Policy\PolicySupport::READ_ONLY_OPERATIONS;
        $this->assertSame(['createMyAuthorizationCheck', 'queryReportsPopulation', 'createReportsPopulationExport', 'queryReportsAwards'], array_keys($list), 'the reviewed list');
        foreach ($list as $id => $why) {
            $this->assertArrayHasKey($id, $byId, "$id is not a compiled operation");
            $this->assertSame(['POST'], array_values(array_unique($methods[$id])), "$id must be a POST");
            $this->assertSame('none', $byId[$id]['idempotency'], "$id declares idempotency, a write marker");
            $this->assertSame(['name' => 'authenticated'], $byId[$id]['policy'], "$id: an authority-bearing policy cannot be exempt");
            $this->assertGreaterThan(20, strlen($why), "$id needs its reason");
        }
    }

    public function testTheGuardPatternCatchesTheForms(): void
    {
        $re = self::PATTERN;
        foreach (['new \Authorization()', 'new Authorization ()', 'new \AuthorizationGate()', 'new \Authorization;', '$a = new Authorization', 'new \AuthorizationGate',
            '\Ork3::$Lib->authorization = $x', 'class X extends \Authorization {'] as $bad) {
            $this->assertSame(1, preg_match($re, $bad), $bad);
        }
        foreach (['$ctx->domain(\Authorization::class)', '\Ork3::$Lib->authorization->HasAuthority(', '$a === \Ork3::$Lib->authorization == $b', 'new AuthorizationFixture()'] as $ok) {
            $this->assertSame(0, preg_match($re, $ok), $ok);
        }
    }
}

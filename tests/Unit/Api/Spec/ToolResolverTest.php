<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Spec;

use Ork\ApiSpec\ToolResolver;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 4) . '/tools/api-spec/src/ToolResolver.php';

/** F-19 / plan rule 9: ORK_API_TOOLS_ROOT, then the local checkout, then the main checkout. */
final class ToolResolverTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/f19-resolver-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->dir);
    }

    private function withRedocly(string $name): string
    {
        $root = $this->dir . '/' . $name;
        mkdir($root . '/node_modules/.bin', 0775, true);
        touch($root . '/node_modules/.bin/redocly');
        return $root;
    }

    public function testFirstRootWithRedoclyWins(): void
    {
        $env = $this->withRedocly('env');
        $local = $this->withRedocly('local');
        $this->assertSame($env . '/node_modules/.bin/redocly', ToolResolver::redocly([$env, $local]));
        $this->assertSame($local . '/node_modules/.bin/redocly', ToolResolver::redocly([$this->dir . '/none', $local]));
    }

    public function testNothingFoundIsNull(): void
    {
        $this->assertNull(ToolResolver::redocly([$this->dir . '/a', $this->dir . '/b']));
        $this->assertNull(ToolResolver::redocly([]));
    }

    public function testRootsPutTheEnvironmentRootFirstThenTheCheckout(): void
    {
        $old = getenv('ORK_API_TOOLS_ROOT');
        putenv('ORK_API_TOOLS_ROOT=' . $this->dir . '/env/');
        try {
            $roots = ToolResolver::roots(dirname(__DIR__, 4));
            $this->assertSame($this->dir . '/env', $roots[0]);
            $this->assertSame(dirname(__DIR__, 4), $roots[1]);
            putenv('ORK_API_TOOLS_ROOT');
            $this->assertSame(dirname(__DIR__, 4), ToolResolver::roots(dirname(__DIR__, 4))[0]);
        } finally {
            putenv($old === false ? 'ORK_API_TOOLS_ROOT' : 'ORK_API_TOOLS_ROOT=' . $old);
        }
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Spec;

use PHPUnit\Framework\TestCase;

/**
 * F-19: `build.php` refuses documentation the standard rejects, and `--check` fails (exit 1) on drift,
 * exits 2 on a tool error. Runs the real script, so it needs swagger-php (ORK_API_TOOLS_ROOT or a local vendor/).
 */
final class BuildCheckTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../../..';

    private string $out;

    protected function setUp(): void
    {
        $this->out = sys_get_temp_dir() . '/f19-build-' . bin2hex(random_bytes(5));
        mkdir($this->out);
    }

    protected function tearDown(): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->out, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() && !$f->isLink() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->out);
    }

    /** @return array{0: int, 1: string, 2: string} exit code, stdout, stderr */
    private function build(string ...$args): array
    {
        $cmd = array_merge([PHP_BINARY, self::ROOT . '/tools/api-spec/build.php'], $args);
        $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        $code = proc_close($p);
        if ($code === 2 && strpos($stderr, 'swagger-php not found') !== false) {
            $this->markTestSkipped('swagger-php is not installed (set ORK_API_TOOLS_ROOT)');
        }
        return [$code, $stdout, $stderr];
    }

    public function testCheckPassesOnAFreshBuildAndFailsOnDrift(): void
    {
        [$code, , $err] = $this->build('--check', '--out=' . $this->out);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('missing on disk', $err, 'generated files are not committed on a task branch');

        $this->assertSame(0, $this->build('--out=' . $this->out)[0]);
        [$code, $out] = $this->build('--check', '--out=' . $this->out);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('check passed', $out);

        file_put_contents($this->out . '/spec/openapi.v2.json', "{}\n");
        [$code, , $err] = $this->build('--check', '--out=' . $this->out);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('spec/openapi.v2.json: differs from a fresh build', $err);
        $this->assertStringContainsString('first at line', $err);
    }

    public function testLintFailureStopsTheNormalBuildBeforeAnythingIsWritten(): void
    {
        $args = ['--src=orkservice/Api/src/V2/OpenApi.php', '--src=tests/fixtures/api-spec-lint', '--nav=tests/fixtures/api-spec-lint/nav', '--out=' . $this->out];
        [$code, , $err] = $this->build(...$args);
        $this->assertSame(1, $code);
        $this->assertSame(1, preg_match_all('/^(OP|PA|RB|RS|SC|DOC|MAP|NAV)-\d\d /m', $err), 'exactly the fixture\'s one violation');
        $this->assertStringContainsString('OP-08 GET /v2/lint-bad-things/{player_id}', $err);
        $this->assertStringContainsString('nothing was written', $err);
        $this->assertSame([], glob($this->out . '/*'), 'a route that fails lint never compiles');

        [$code] = $this->build('--check', ...$args);
        $this->assertSame(1, $code);
    }

    /** A tools root with the real vendor/ (symlinked) and a stand-in redocly that records its arguments. */
    private function fakeToolsRoot(int $exit): string
    {
        $real = getenv('ORK_API_TOOLS_ROOT') ?: self::ROOT;
        $root = $this->out . '/tools-' . $exit;
        mkdir($root . '/node_modules/.bin', 0775, true);
        symlink(rtrim((string) $real, '/') . '/vendor', $root . '/vendor');
        file_put_contents($root . '/node_modules/.bin/redocly', "#!/bin/sh\necho \"\$*\" > \"\$0.args\"\necho 'fake finding' >&2\nexit $exit\n");
        chmod($root . '/node_modules/.bin/redocly', 0755);
        return $root;
    }

    /** @return array{0: int, 1: string, 2: string} */
    private function buildWithToolsRoot(string $toolsRoot, string ...$args): array
    {
        $old = getenv('ORK_API_TOOLS_ROOT');
        putenv('ORK_API_TOOLS_ROOT=' . $toolsRoot);
        try {
            return $this->build(...$args);
        } finally {
            putenv($old === false ? 'ORK_API_TOOLS_ROOT' : 'ORK_API_TOOLS_ROOT=' . $old);
        }
    }

    public function testCheckRunsRedoclyFromTheToolsRootFirstAndItsFailureFailsTheCheck(): void
    {
        $dist = $this->out . '/dist';
        $this->assertSame(0, $this->build('--out=' . $dist)[0]);

        [$code, $out] = $this->buildWithToolsRoot($this->fakeToolsRoot(0), '--check', '--out=' . $dist);
        $this->assertSame(0, $code);
        $fake = $this->out . '/tools-0/node_modules/.bin/redocly';
        $this->assertStringContainsString($fake, $out, 'ORK_API_TOOLS_ROOT wins over the local and main checkouts');
        $args = (string) file_get_contents($fake . '.args');
        $this->assertStringStartsWith('lint ', $args);
        $this->assertStringContainsString('redocly.yaml', $args, 'the repo config is passed');

        [$code, , $err] = $this->buildWithToolsRoot($this->fakeToolsRoot(1), '--check', '--out=' . $dist);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('redocly lint failed', $err);
        $this->assertStringContainsString('fake finding', $err);
    }

    public function testCheckSkipsWithANoticeWhenRedoclyIsNowhere(): void
    {
        $dist = $this->out . '/dist';
        $this->assertSame(0, $this->build('--out=' . $dist)[0]);
        $bare = $this->out . '/bare';
        mkdir($bare);
        symlink(rtrim((string) (getenv('ORK_API_TOOLS_ROOT') ?: self::ROOT), '/') . '/vendor', $bare . '/vendor');
        [$code, $out] = $this->buildWithToolsRoot($bare, '--check', '--out=' . $dist);
        $this->assertSame(0, $code);
        if (strpos($out, 'redocly not found') === false) {
            $this->assertStringContainsString('redocly lint passed', $out, 'a later root supplied redocly; the skip path is covered by ToolResolverTest');
        } else {
            $this->assertStringContainsString('skipping `redocly lint`', $out);
        }
    }

    public function testUnknownArgumentIsAToolError(): void
    {
        $this->assertSame(2, $this->build('--nope')[0]);
    }
}

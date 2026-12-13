<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * H-10 codegen smoke: types generated from the published spec with the pinned openapi-typescript compile, with no
 * warning, under a ten-line client (getPlayer, listPlayerAttendance following links.next, createPlayerNote narrowing on
 * Problem.code). The work is tools/api-spec/codegen-smoke.sh; this test runs it so the PHPUnit run covers it.
 * Dev-only: it needs node, and openapi-typescript and typescript under $ORK_API_TOOLS_ROOT (or this checkout)
 * /node_modules; without them it is skipped (the script exits 2).
 */
final class CodegenSmokeTest extends TestCase
{
    public function testGeneratedTypesCompileUnderTheSmokeClient(): void
    {
        $root = dirname(__DIR__, 3);
        $out = [];
        exec('cd ' . escapeshellarg($root) . ' && sh tools/api-spec/codegen-smoke.sh 2>&1', $out, $code);
        $text = implode("\n", $out);
        if ($code === 2) {
            $this->markTestSkipped('codegen tooling not installed: ' . $text);
        }
        $this->assertSame(0, $code, $text);
        $this->assertStringContainsString('codegen smoke ok', $text);
    }

    public function testPinnedGeneratorVersionIsExact(): void
    {
        $pkg = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/package.json'), true);
        $v = $pkg['devDependencies']['openapi-typescript'] ?? null;
        $this->assertNotNull($v, 'openapi-typescript is a devDependency (decision E4)');
        $this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', $v, 'pinned exactly, no range');
        $this->assertArrayNotHasKey('openapi-typescript', $pkg['dependencies'] ?? [], 'dev-only, never a runtime dependency');
    }
}

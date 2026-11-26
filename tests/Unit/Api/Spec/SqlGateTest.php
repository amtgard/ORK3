<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Spec;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** F-27 gate 5: tools/api-spec/sql-gate.php passes one fixture and fails one fixture per rule. */
final class SqlGateTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../../..';
    private const FIXTURES = self::ROOT . '/tests/fixtures/api-spec/sql-gate';

    /** @return array{0: int, 1: string} */
    private function gate(string ...$files): array
    {
        $p = proc_open(array_merge([PHP_BINARY, self::ROOT . '/tools/api-spec/sql-gate.php'], $files), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        return [proc_close($p), $out];
    }

    /** @return array<string, array{string}> */
    public static function rules(): array
    {
        return ['SQL-01' => ['sql-01'], 'SQL-02' => ['sql-02'], 'SQL-03' => ['sql-03']];
    }

    #[DataProvider('rules')]
    public function testPassingFixtureIsClean(string $rule): void
    {
        [$code, $out] = $this->gate(self::FIXTURES . "/$rule-pass.php");
        $this->assertSame(0, $code, $out);
        $this->assertSame('', $out);
    }

    #[DataProvider('rules')]
    public function testFailingFixtureIsReportedUnderItsRule(string $rule): void
    {
        [$code, $out] = $this->gate(self::FIXTURES . "/$rule-fail.php");
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString(strtoupper($rule) . ' ', $out);
    }

    public function testEveryFindingInTheFailFixturesIsCounted(): void
    {
        $this->assertStringContainsString('4 finding(s)', $this->gate(self::FIXTURES . '/sql-01-fail.php')[1]);
        $this->assertStringContainsString('3 finding(s)', $this->gate(self::FIXTURES . '/sql-02-fail.php')[1]);
        $this->assertStringContainsString('4 finding(s)', $this->gate(self::FIXTURES . '/sql-03-fail.php')[1]);
    }

    public function testUnreadableFileIsAToolError(): void
    {
        $this->assertSame(2, $this->gate(self::FIXTURES . '/missing.php')[0]);
    }

    public function testShippedDomainClassesPass(): void
    {
        $files = glob(self::ROOT . '/system/lib/ork3/class.Api*.php') ?: [];
        if ($files === []) {
            $this->markTestSkipped('no class.Api*.php files yet');
        }
        [$code, $out] = $this->gate(...$files);
        $this->assertSame(0, $code, $out);
    }
}

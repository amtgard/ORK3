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
        return ['SQL-01' => ['sql-01'], 'SQL-02' => ['sql-02'], 'SQL-03' => ['sql-03'], 'SQL-04' => ['sql-04']];
    }

    #[DataProvider('rules')]
    public function testPassingFixtureIsClean(string $rule): void
    {
        [$code, $out] = $this->gate(self::FIXTURES . "/$rule-pass.php");
        $this->assertSame(0, $code, $out);
        $this->assertStringNotContainsString('SQL-0', $out);
    }

    /** @return array<string, array{string}> */
    public static function probes(): array
    {
        return [
            'a by-reference out-parameter' => ['probe-a-byref-fail.php'],
            'b array_push then implode' => ['probe-b-array-push-fail.php'],
            'c destructuring' => ['probe-c-destructuring-fail.php'],
            'd arrow-function parameter shadowing' => ['probe-d-arrow-fn-fail.php'],
            'e reassignment after use in a loop' => ['probe-e-loop-fail.php'],
            'f reference alias (&)' => ['probe-f-ref-alias-fail.php'],
            'g reference to an array element' => ['probe-g-array-element-ref-fail.php'],
            'h variable callable' => ['probe-h-variable-callable-fail.php'],
            'i nested destructuring' => ['probe-i-nested-destructuring-fail.php'],
        ];
    }

    #[DataProvider('probes')]
    public function testReviewerBypassProbesFailClosed(string $file): void
    {
        [$code, $out] = $this->gate(self::FIXTURES . '/' . $file);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('SQL-03', $out);
    }

    public function testOwnLineEscapeCoversOnlyTheNextStatement(): void
    {
        [$code, $out] = $this->gate(self::FIXTURES . '/probe-j-escape-scope-fail.php');
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('SQL-03', $out);
        $this->assertSame(1, substr_count($out, 'SQL-03'), 'only the second query is reported');
    }

    public function testEscapesAreListedWithTheirReason(): void
    {
        [$code, $out] = $this->gate(self::FIXTURES . '/sql-04-pass.php');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('sql-04-pass.php:8: fragment is built by a reviewed, literal-only helper', $out);
        $this->assertStringContainsString('sql-04-pass.php:10: same reviewed fragment, en dash form', $out);
    }

    public function testBareShortAndDocblockEscapesAreViolations(): void
    {
        [$code, $out] = $this->gate(self::FIXTURES . '/sql-04-fail.php');
        $this->assertSame(1, $code);
        $this->assertSame(2, substr_count($out, 'SQL-04'), 'the bare and the too-short escape');
        $this->assertStringNotContainsString('escape ', $out, 'none of the four is honoured');
        $this->assertSame(4, substr_count($out, 'SQL-03'), 'all four statements stay unproven');
    }

    public function testEveryProofPathHasATaintedTwin(): void
    {
        [$code, $out] = $this->gate(self::FIXTURES . '/sql-03-negative-fail.php');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('6 finding(s)', $out);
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
        $this->assertStringContainsString('5 finding(s)', $this->gate(self::FIXTURES . '/sql-01-fail.php')[1]);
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

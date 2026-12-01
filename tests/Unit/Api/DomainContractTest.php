<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * G-22: the plan 3.5 domain signatures, asserted by reflection. The test parses the php block under
 * "### 3.5" of docs/api-v2/plan/02-phase-1-foundation.md (the same source the gate script read), so a drift
 * in either the plan or the class fails here. DB-free: it loads class files, never an instance or a connection.
 * Extra methods on a class (override_config_, flush_pending, run_shutdown_cleanup) are allowed; a method or a
 * parameter the plan lists must exist with the same name, type, order, staticness and return type.
 */
final class DomainContractTest extends TestCase
{
    private const PLAN = __DIR__ . '/../../../docs/api-v2/plan/02-phase-1-foundation.md';
    private const LIB = __DIR__ . '/../../../system/lib/ork3/';

    /** @return array<string, array{0: string, 1: string, 2: bool, 3: string, 4: string}> */
    public static function planned(): array
    {
        $plan = (string) file_get_contents(self::PLAN);
        $start = strpos($plan, "\n### 3.5 ");
        self::assertNotFalse($start, '3.5 heading not found');
        $open = strpos($plan, "```php\n", $start);
        $close = strpos($plan, "\n```", $open + 7);
        $block = substr($plan, $open + 7, $close - $open - 7);

        $rows = [];
        $class = null;
        foreach (explode("\n", $block) as $line) {
            if (preg_match('/^class (\w+)\b/', $line, $m) === 1) {
                $class = $m[1];
                continue;
            }
            if ($class !== null && preg_match('/^}/', $line) === 1) {
                $class = null;
                continue;
            }
            $code = ltrim($line);
            $isCode = $code !== '' && !str_starts_with($code, '//') && !str_starts_with($code, '*') && !str_starts_with($code, '/*');
            if ($class !== null && $isCode && preg_match('/\bfunction\b/', $line) === 1
                && preg_match('/^\s*public (static )?function (\w+)\((.*?)\)(?:: ([\w?]+))?;/', $line) !== 1) {
                throw new \RuntimeException("3.5 line in $class could not be parsed, fix the plan line or the parser: $line");
            }
            if ($class !== null && preg_match('/^\s*public (static )?function (\w+)\((.*?)\)(?:: ([\w?]+))?;/', $line, $m) === 1) {
                $rows["$class::{$m[2]}"] = [$class, $m[2], $m[1] !== '', $m[3], $m[4] ?? ''];
            }
        }
        return $rows;
    }

    /** A plan default: int, quoted string, [], null/true/false or a defined constant. */
    private static function literal(string $text): mixed
    {
        return match (true) {
            preg_match('/^-?\d+$/', $text) === 1 => (int) $text,
            preg_match("/^'(.*)'$/", $text, $m) === 1 => $m[1],
            $text === '[]' => [],
            $text === 'null' => null,
            $text === 'true' => true,
            $text === 'false' => false,
            defined($text) => constant($text),
            default => throw new \RuntimeException("3.5 default $text is not understood by the test"),
        };
    }

    public function testThePlanBlockWasParsed(): void
    {
        $rows = self::planned();
        $this->assertGreaterThanOrEqual(54, count($rows));
        foreach (['ApiKey', 'ApiUsage', 'ApiAudit', 'ApiIdempotency', 'ApiFacts', 'ApiActorSession', 'SessionTokenDigest'] as $c) {
            $this->assertNotEmpty(array_filter($rows, static fn (array $r): bool => $r[0] === $c), "$c has rows");
        }
    }

    #[DataProvider('planned')]
    public function testSignatureMatchesPlan(string $class, string $method, bool $static, string $params, string $return): void
    {
        if (!class_exists($class, false)) {
            if (!class_exists('Ork3', false)) {
                require_once self::LIB . 'class.Ork3.php';
            }
            require_once self::LIB . 'class.' . $class . '.php';
        }
        $m = new \ReflectionMethod($class, $method);
        $this->assertTrue($m->isPublic(), "$class::$method is public");
        $this->assertSame($static, $m->isStatic(), "$class::$method static");

        $expected = [];
        if (trim($params) !== '') {
            foreach (explode(',', $params) as $p) {
                $p = trim($p);
                $parts = explode('=', $p, 2);
                $expected[] = [trim($parts[0]), isset($parts[1]) ? [self::literal(trim($parts[1]))] : []];
            }
        }
        $actual = [];
        foreach ($m->getParameters() as $p) {
            $actual[] = [trim((string) $p->getType() . ' $' . $p->getName()), $p->isDefaultValueAvailable() ? [$p->getDefaultValue()] : []];
        }
        $this->assertSame($expected, $actual, "$class::$method params");

        if ($return !== '') {
            $this->assertSame($return, (string) $m->getReturnType(), "$class::$method return type");
        }
    }
}

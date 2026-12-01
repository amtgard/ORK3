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
            if ($class !== null && preg_match('/^\s*public (static )?function (\w+)\((.*?)\)(?:: ([\w?]+))?;/', $line, $m) === 1) {
                $rows["$class::{$m[2]}"] = [$class, $m[2], $m[1] !== '', $m[3], $m[4] ?? ''];
            }
        }
        return $rows;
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
                $hasDefault = str_contains($p, '=');
                $p = trim(explode('=', $p)[0]);
                $expected[] = [$p, $hasDefault];
            }
        }
        $actual = [];
        foreach ($m->getParameters() as $p) {
            $actual[] = [trim((string) $p->getType() . ' $' . $p->getName()), $p->isDefaultValueAvailable()];
        }
        $this->assertSame($expected, $actual, "$class::$method params");

        if ($return !== '') {
            $this->assertSame($return, (string) $m->getReturnType(), "$class::$method return type");
        }
    }
}

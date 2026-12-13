<?php

declare(strict_types=1);

use Ork\Api\Kernel\Problem;
use Ork\Api\V2\Support\ExplorerSupport as ES;
use PHPUnit\Framework\TestCase;

/** R-20 (P2-24): the flat criteria list rebuilt into the domain tree, its limits, and the refusal mapping. DB-free. */
final class ExplorerSupportTest extends TestCase
{
    private static function g(int $id, ?int $parent, string $op = 'and'): array
    {
        return ['node_id' => $id, 'parent_id' => $parent, 'kind' => 'group', 'op' => $op];
    }

    private static function l(int $id, ?int $parent, string $field = 'total_signins', string $operator = 'gte', array $values = ['1']): array
    {
        return ['node_id' => $id, 'parent_id' => $parent, 'kind' => 'leaf', 'field' => $field, 'operator' => $operator, 'values' => $values];
    }

    private function refusal(array $nodes): array
    {
        try {
            ES::tree($nodes);
        } catch (Problem $e) {
            $this->assertSame(422, $e->status);

            return [$e->errors[0]['field'], $e->errors[0]['code']];
        }
        $this->fail('expected a 422');
    }

    public function testEmptyListMatchesEveryone(): void
    {
        $this->assertSame(['tree' => ['op' => 'AND', 'children' => []], 'paths' => []], ES::tree([]));
    }

    public function testOneRootGroupIsTheRootAndValuesTakeTheOperatorShape(): void
    {
        $out = ES::tree([
            self::g(10, null, 'or'),
            self::l(11, 10, 'last_signin', 'between', ['2026-01-01', '2026-06-30']),
            self::g(12, 10),
            self::l(13, 12, 'home_park', 'in', ['7']),
            ['months' => 6] + self::l(14, 12, 'signins_last_n_months', 'gte', ['3']),
        ]);
        $this->assertSame(['op' => 'OR', 'children' => [
            ['c' => 'last_signin', 'o' => 'between', 'v' => ['2026-01-01', '2026-06-30']],
            ['op' => 'AND', 'children' => [
                ['c' => 'home_park', 'o' => 'in', 'v' => ['7']],
                ['c' => 'signins_last_n_months', 'o' => 'gte', 'v' => '3', 'p' => 6],
            ]],
        ]], $out['tree']);
        $this->assertSame(['' => 0, '0' => 1, '1' => 2, '1.0' => 3, '1.1' => 4], $out['paths']);
    }

    public function testSeveralTopLevelNodesAreAndedInAnImplicitRoot(): void
    {
        $out = ES::tree([self::l(1, null), self::l(2, null, 'active', 'is', ['yes'])]);
        $this->assertSame('AND', $out['tree']['op']);
        $this->assertCount(2, $out['tree']['children']);
        $this->assertSame(['0' => 0, '1' => 1], $out['paths']);
    }

    public function testStructuralRefusalsNameTheNode(): void
    {
        $this->assertSame(['body.criteria[1].node_id', 'duplicate'], $this->refusal([self::g(1, null), self::l(1, null)]));
        $this->assertSame(['body.criteria[1].parent_id', 'unknown_parent'], $this->refusal([self::g(1, null), self::l(2, 9)]));
        $this->assertSame(['body.criteria[1].parent_id', 'invalid_parent'], $this->refusal([self::l(1, null), self::l(2, 1)]));
        $this->assertSame(['body.criteria[0].parent_id', 'invalid_parent'], $this->refusal([self::g(1, 1)]));
        $this->assertSame(['body.criteria', 'cycle'], $this->refusal([self::g(1, 2), self::g(2, 1)]));
        $this->assertSame(['body.criteria[1].parent_id', 'cycle'], $this->refusal([self::l(5, null), self::g(1, 2), self::g(2, 1)]));
        $this->assertSame(['body.criteria[0].op', 'required'], $this->refusal([['node_id' => 1, 'kind' => 'group']]));
        $this->assertSame(['body.criteria[0].field', 'not_allowed'], $this->refusal([self::g(1, null) + ['field' => 'active']]));
        $this->assertSame(['body.criteria[0].operator', 'required'], $this->refusal([['node_id' => 1, 'kind' => 'leaf', 'field' => 'active']]));
        $this->assertSame(['body.criteria[0].op', 'not_allowed'], $this->refusal([self::l(1, null) + ['op' => 'and']]));
    }

    public function testDepthAndRuleLimits(): void
    {
        $deep = [self::g(1, null)];
        for ($i = 2; $i <= 6; $i++) {
            $deep[] = self::g($i, $i - 1);
        }
        $deep[] = self::l(99, 6);
        $this->assertSame('AND', ES::tree($deep)['tree']['op'], 'six levels of groups are allowed');
        $deep[] = self::g(7, 6);
        $this->assertSame(['body.criteria[7]', 'too_deep'], $this->refusal($deep));

        $many = [self::g(1, null)];
        for ($i = 2; $i <= 41; $i++) {
            $many[] = self::l($i, 1);
        }
        $this->assertCount(40, ES::tree($many)['tree']['children']);
        $many[] = self::l(42, 1);
        $this->assertSame(['body.criteria[41]', 'too_many_rules'], $this->refusal($many));
    }

    public function testFailureMapping(): void
    {
        $busy = ES::failure(['Status' => ['Status' => 3], 'Busy' => true], []);
        $this->assertSame([429, 'rate_limited', '5'], [$busy->status, $busy->errorCode, $busy->headers['Retry-After']]);
        $timeout = ES::failure(['Status' => ['Status' => 3], 'TimedOut' => true], []);
        $this->assertSame([503, 'timeout'], [$timeout->status, $timeout->errorCode]);
        $this->assertSame(503, ES::failure(['Status' => ['Status' => 3], 'Timeout' => true], [])->status, 'the award explorer\'s key');
        $rule = ES::failure(['Status' => ['Status' => 4, 'Detail' => 'Unknown criterion'], 'RulePath' => [1, 0]], ['1.0' => 3]);
        $this->assertSame([422, 'body.criteria[3]', 'Unknown criterion'], [$rule->status, $rule->errors[0]['field'], $rule->errors[0]['message']]);
        $rule = ES::failure(['Status' => ['Status' => 4, 'Error' => 'Choose one peerage'], 'Path' => [0]], ['0' => 0]);
        $this->assertSame('Choose one peerage', $rule->errors[0]['message'], 'AwardExplorer puts the message in Error');
        $generic = ES::failure(['Status' => ['Status' => 3, 'Detail' => 'SELECT secret FROM x']], []);
        $this->assertSame(500, $generic->status);
        $this->assertStringNotContainsString('SELECT', (string) $generic->detail . $generic->getMessage());
    }

    public function testCells(): void
    {
        $this->assertNull(ES::cell(null, 'text'));
        $this->assertNull(ES::cell('', 'date'));
        $this->assertSame('12', ES::cell(12, 'number'));
        $this->assertSame('true', ES::cell(1, 'bool'));
        $this->assertSame('false', ES::cell('0', 'bool'));
        $this->assertSame('2026-11-22', ES::cell('2026-11-22 10:00:00', 'date'));
        $this->assertNull(ES::cell('0000-00-00', 'date'));
        $this->assertSame('Lifetime', ES::cell('Lifetime', 'date'));
        $this->assertSame('Sir O\'Brannoc', ES::cell('Sir O\'Brannoc', 'text'));
    }
}

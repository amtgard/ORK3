<?php

declare(strict_types=1);

namespace Ork\Tests\Unit\Api\Kernel;

use Ork\Api\Kernel\DomainResult;
use Ork\Api\Kernel\Problem;
use PHPUnit\Framework\TestCase;

final class DomainResultTest extends TestCase
{
    private function thrown(DomainResult $r): Problem
    {
        try {
            $r->orThrow();
        } catch (Problem $p) {
            return $p;
        }
        $this->fail('Expected Problem');
    }

    public function testFlatAddAwardShape(): void
    {
        // Player::AddAward: Success('') plus AwardId, status is a FLAT int.
        $r = DomainResult::flat(['Status' => 0, 'Error' => 'Success', 'Detail' => '', 'AwardId' => 77]);
        $this->assertTrue($r->isOk());
        $this->assertSame(['AwardId' => 77], $r->payload());
        $this->assertSame('', $r->detail());
        $this->assertSame($r, $r->orThrow());

        // Reading a flat result as nested must not look like success.
        $this->assertFalse(DomainResult::nested(['Status' => 0, 'Error' => 'Success', 'Detail' => ''])->isOk());
        $this->assertSame(500, $this->thrown(DomainResult::nested(['Status' => 0, 'AwardId' => 1]))->status);
    }

    public function testNestedKingdomDetailsShape(): void
    {
        $r = DomainResult::nested([
            'Status' => ['Status' => 0, 'Error' => 'Success', 'Detail' => 'k'],
            'KingdomInfo' => ['KingdomId' => 5, 'KingdomName' => 'Test'],
        ]);
        $this->assertTrue($r->isOk());
        $this->assertSame(['KingdomInfo' => ['KingdomId' => 5, 'KingdomName' => 'Test']], $r->payload());
        $this->assertSame('k', $r->detail());

        // Reading a nested result as flat is not success.
        $this->assertFalse(DomainResult::flat(['Status' => ['Status' => 0]])->isOk());
    }

    public function testRawNullAndFalse(): void
    {
        $this->assertTrue(DomainResult::raw([])->isOk());
        $this->assertTrue(DomainResult::raw(0)->isOk());
        $this->assertSame(['a' => 1], DomainResult::raw(['a' => 1])->payload());
        foreach ([null, false] as $v) {
            $r = DomainResult::raw($v);
            $this->assertFalse($r->isOk());
            $this->assertSame(404, $this->thrown($r)->status);
        }
    }

    /** @return array<string, array{int, int, string}> */
    public static function statuses(): array
    {
        return [
            'unknown' => [1, 500, 'internal_error'],
            'bad token' => [2, 401, 'invalid_token'],
            'processing' => [3, 409, 'conflict'],
            'invalid' => [4, 422, 'validation_failed'],
            'no auth' => [5, 403, 'forbidden'],
            'deprecated' => [6, 410, 'gone'],
            'unmapped' => [99, 500, 'internal_error'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('statuses')]
    public function testStatusMapping(int $status, int $http, string $code): void
    {
        foreach ([DomainResult::flat(['Status' => $status, 'Error' => 'E', 'Detail' => 'd']),
                  DomainResult::nested(['Status' => ['Status' => $status, 'Error' => 'E', 'Detail' => 'd']])] as $r) {
            $this->assertFalse($r->isOk());
            $p = $this->thrown($r);
            $this->assertSame($http, $p->status);
            $this->assertSame($code, $p->errorCode);
        }
    }

    public function testInvalidParameterDetailIsSanitised(): void
    {
        $p = $this->thrown(DomainResult::flat(['Status' => 4, 'Error' => 'Invalid Parameter', 'Detail' => 'Park name is required']));
        $this->assertSame('Park name is required', $p->detail);

        $p = $this->thrown(DomainResult::flat(['Status' => 4, 'Error' => 'Invalid Parameter', 'Detail' => '']));
        $this->assertSame('Invalid Parameter', $p->detail);

        $p = $this->thrown(DomainResult::flat(['Status' => 4, 'Error' => 'x', 'Detail' => str_repeat('a', 500)]));
        $this->assertSame(200, strlen((string) $p->detail));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unsafeTexts')]
    public function testUnsafeTextIsDropped(string $text): void
    {
        $prev = ini_set('error_log', '/dev/null');
        try {
            DomainResult::setRequestId('01TESTREQUESTID');
            $p = $this->thrown(DomainResult::flat(['Status' => 4, 'Error' => 'Invalid Parameter', 'Detail' => $text]));
        } finally {
            ini_set('error_log', (string) $prev);
        }
        $this->assertSame('The request could not be processed.', $p->detail);
    }

    /** @return array<string, array{string}> */
    public static function unsafeTexts(): array
    {
        return [
            'table' => ['Duplicate in ork_mundane row'],
            'select' => ['SELECT x'],
            'update' => ['update y'],
            'insert' => ['Insert into'],
            'newline' => ["line1\nline2"],
            'angle' => ['<script>'],
            'dump' => ['Array ( [0] => 1 )'],
            'sqlstate' => ['SQLSTATE[23000]: Integrity constraint'],
            'dup' => ['Duplicate entry x for key y'],
            'hex' => ['token ' . '0123456789abcdef0123456789abcdef'],
            'from' => ['error FROM here'],
            'where' => ['Where clause'],
        ];
    }

    public function testKeywordOverBlockingAndSafeWords(): void
    {
        $p = $this->thrown(DomainResult::flat(['Status' => 4, 'Error' => 'x', 'Detail' => 'Please select a park from the list']));
        // Documented over-blocking: any keyword followed by whitespace is dropped (spec rule).
        $this->assertSame('The request could not be processed.', $p->detail);
        $p = $this->thrown(DomainResult::flat(['Status' => 4, 'Error' => 'x', 'Detail' => 'Selection is invalid']));
        $this->assertSame('Selection is invalid', $p->detail);
    }

    public function testNonNumericStatusIsAnInternalErrorNotSuccess(): void
    {
        foreach ([DomainResult::flat(['Status' => 'ok', 'Error' => 'x']), DomainResult::nested(['Status' => ['Status' => 'ok']]),
                  DomainResult::flat(['Status' => '', 'Error' => 'x']), DomainResult::flat(['Status' => 1.5])] as $r) {
            $this->assertFalse($r->isOk());
            $this->assertSame(500, $this->thrown($r)->status);
        }
        $this->assertTrue(DomainResult::flat(['Status' => '0'])->isOk(), 'a numeric string is still a status');
        $this->assertSame(404, $this->thrown(DomainResult::flat(['Status' => '-1']))->status);
    }
}

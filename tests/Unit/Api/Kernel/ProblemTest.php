<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Kernel;

use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use PHPUnit\Framework\TestCase;

final class ProblemTest extends TestCase
{
    public function testShapeWithAllFields(): void
    {
        $p = new Problem(422, ErrorCodes::VALIDATION_FAILED, 'log only', 'bad', [['field' => 'body.x', 'code' => 'required', 'message' => 'm']]);
        $a = $p->toArray('REQ1');
        $this->assertSame(['type', 'title', 'status', 'code', 'detail', 'errors', 'request_id'], array_keys($a));
        $this->assertSame('https://ork.amtgard.com/api/v2/problems/validation_failed', $a['type']);
        $this->assertSame(ErrorCodes::TITLES['validation_failed'], $a['title']);
        $this->assertSame('REQ1', $a['request_id']);
    }

    public function testOptionalFieldsOmitted(): void
    {
        $a = (new Problem(404, ErrorCodes::NOT_FOUND, 't'))->toArray('R');
        $this->assertSame(['type', 'title', 'status', 'code', 'request_id'], array_keys($a));
    }

    public function testTitleIsFixedPerCode(): void
    {
        $a = (new Problem(404, ErrorCodes::NOT_FOUND, 'one'))->toArray('R');
        $b = (new Problem(404, ErrorCodes::NOT_FOUND, 'two'))->toArray('R');
        $this->assertSame($a['title'], $b['title']);
        $this->assertSame('one', (new Problem(404, ErrorCodes::NOT_FOUND, 'one'))->getMessage());
    }
}

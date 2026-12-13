<?php

declare(strict_types=1);

use Ork\Api\Auth\Principal;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\V2\Support\Exists;
use PHPUnit\Framework\TestCase;

/** DB-free: an id below 1 is a 404 without any query. The row-backed cases are in Integration/Api/ExistsTest. */
final class ExistsGuardTest extends TestCase
{
    private function ctx(): Context
    {
        return new Context(new Request('GET', '/v2/x', [], [], '', [], '203.0.113.9', 'rid'), new Principal(null, 0, 'none', null, []));
    }

    /** @dataProvider calls */
    public function testNonPositiveIdIs404(string $method, int $id, string $title): void
    {
        try {
            Exists::$method($this->ctx(), $id);
            $this->fail('expected a 404');
        } catch (Problem $p) {
            $this->assertSame(404, $p->status);
            $this->assertSame(ErrorCodes::NOT_FOUND, $p->errorCode);
            $this->assertSame($title, $p->getMessage());
        }
    }

    public static function calls(): array
    {
        $out = [];
        foreach (['kingdom' => 'Kingdom', 'park' => 'Park', 'player' => 'Player', 'unit' => 'Unit', 'publishedEvent' => 'Event'] as $m => $n) {
            foreach ([0, -3] as $id) {
                $out["$m $id"] = [$m, $id, "$n not found"];
            }
        }
        return $out;
    }

    public function testCustomTitle(): void
    {
        try {
            Exists::park($this->ctx(), 0, 'No such park');
            $this->fail('expected a 404');
        } catch (Problem $p) {
            $this->assertSame('No such park', $p->getMessage());
        }
    }
}

<?php

declare(strict_types=1);

use Ork\Api\Kernel\Middleware\Present;
use Ork\Api\Kernel\Presenter;
use Ork\Api\Kernel\Request;
use PHPUnit\Framework\TestCase;

/** DB-free: `links.self` never echoes a capability token (R-10 fix round 1). */
final class PresentSelfLinkTest extends TestCase
{
    private function selfLink(string $path, array $params, array $query = [], ?string $cursor = null): string
    {
        $request = new Request('GET', $path, $query, [], '', [], '127.0.0.1', 'rid');
        $request->params = $params;
        $present = (new ReflectionClass(Present::class))->newInstanceWithoutConstructor();
        $m = new ReflectionMethod(Present::class, 'selfLink');

        return $m->invoke($present, $request, $cursor);
    }

    public function testLinkTokenPathParameterIsRenderedAsItsPlaceholder(): void
    {
        $token = str_repeat('ab12cd', 8);
        $this->assertSame(
            '/api/v2/attendance-links/by-token/{link_token}/sign-ins/me',
            $this->selfLink("/v2/attendance-links/by-token/$token/sign-ins/me", ['link_token' => $token])
        );
        $this->assertSame('/api/v2/attendance-links/by-token/{link_token}', $this->selfLink("/v2/attendance-links/by-token/$token", ['link_token' => $token]));
    }

    public function testOtherPathsAndTheQueryAreUntouched(): void
    {
        $this->assertSame('/api/v2/players/12/attendance?limit=5', $this->selfLink('/v2/players/12/attendance', ['player_id' => 12], ['limit' => '5', '_path' => 'x']));
        $this->assertSame('/api/v2/players/12/attendance?cursor=abc', $this->selfLink('/v2/players/12/attendance', ['player_id' => 12], [], 'abc'));
    }
}

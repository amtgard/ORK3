<?php

declare(strict_types=1);

namespace Ork\Api\Kernel\Middleware;

use Ork\Api\Kernel\Middleware;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Response;

/**
 * 3.10 layer 2: ends the actor session an acts_as_owner key began (BearerAuth, F-17) in a `finally`, on
 * every path including an exception. Ending is idempotent (BearerAuth and ApiActorSession's shutdown
 * hook may end the same token).
 */
final class EndActorSession implements Middleware
{
    /** @var callable fn(string $token): void */
    private $end;

    public function __construct(?callable $end = null)
    {
        $this->end = $end ?? static function (string $token): void {
            (new \ApiActorSession())->end_actor_session($token);
        };
    }

    public function handle(Request $request, callable $next): Response
    {
        try {
            return $next($request);
        } finally {
            $p = $request->principal;
            if ($p !== null && $p->actorVia === 'service_key' && (string) $p->sessionToken !== '') {
                try {
                    ($this->end)((string) $p->sessionToken);
                } catch (\Throwable $e) {
                    error_log('[api-v2] end_actor_session failed: ' . $e->getMessage());
                }
            }
        }
    }
}

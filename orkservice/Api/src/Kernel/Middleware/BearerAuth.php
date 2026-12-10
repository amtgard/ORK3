<?php

declare(strict_types=1);

namespace Ork\Api\Kernel\Middleware;

use Ork\Api\Auth\BearerAuthenticator;
use Ork\Api\Auth\PrincipalFactory;
use Ork\Api\Kernel\Middleware;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Response;

/**
 * 3.10 position 11: Bearer token or acts_as_owner actor; replaces the Principal.
 * An actor session begun here is ended by EndActorSession (F-20) in its finally, and by
 * the ApiActorSession shutdown hook; this layer also ends it when an inner layer throws.
 */
final class BearerAuth implements Middleware
{
    public function __construct(private readonly ?BearerAuthenticator $authenticator = null)
    {
    }

    public function handle(Request $request, callable $next): Response
    {
        $auth = $this->authenticator ?? new BearerAuthenticator();
        $request->principal = $auth->authenticate($request, $request->principal ?? PrincipalFactory::anonymous());
        $token = (string) ($request->principal->sessionToken ?? '');
        try {
            return $next($request);
        } catch (\Throwable $e) {
            if ($request->principal->actorVia === 'service_key') {
                $auth->endActorSession($token);
            }
            throw $e;
        }
    }
}

<?php

declare(strict_types=1);

namespace Ork\Api\Kernel\Middleware;

use Ork\Api\Auth\KeyAuthenticator;
use Ork\Api\Kernel\Middleware;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Response;

/** 3.10 position 10: resolves X-Ork-Key and sets the key-only (or anonymous) Principal. */
final class KeyAuth implements Middleware
{
    public function __construct(private readonly ?KeyAuthenticator $authenticator = null)
    {
    }

    public function handle(Request $request, callable $next): Response
    {
        $request->principal = ($this->authenticator ?? new KeyAuthenticator())->authenticate($request);
        return $next($request);
    }
}

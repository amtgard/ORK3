<?php

declare(strict_types=1);

namespace Ork\Api\Kernel\Middleware;

use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Middleware;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Response;

/**
 * 3.10 position 13: the matched route's scope must be among the principal's effective scopes.
 * Only an explicit 'public' is public; a route without a scope fails closed (a LogicException,
 * rendered as 500), as PolicyCheck does for a route without a policy (F-30 G-16).
 */
final class ScopeCheck implements Middleware
{
    public function handle(Request $request, callable $next): Response
    {
        $scope = $request->route['scope'] ?? null;
        if (!is_string($scope) || $scope === '') {
            throw new \LogicException('Route has no scope');
        }
        if ($scope === 'public') {
            return $next($request);
        }
        $principal = $request->principal;
        if ($principal === null || !$principal->hasKey()) {
            throw new Problem(401, ErrorCodes::KEY_REQUIRED, 'key required', 'This endpoint needs an X-Ork-Key header.', [], ['WWW-Authenticate' => \Ork\Api\Auth\KeyAuthenticator::CHALLENGE]);
        }
        if (!$principal->hasScope($scope)) {
            throw new Problem(403, ErrorCodes::INSUFFICIENT_SCOPE, 'insufficient scope', "The API key lacks the '" . $scope . "' scope.");
        }
        return $next($request);
    }
}

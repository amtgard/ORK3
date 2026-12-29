<?php

declare(strict_types=1);

namespace Ork\Api\Kernel\Middleware;

use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Response;

/** Rejects credentials sent in the query string (they end up in logs); runs inside ErrorBoundary. */
final class CredentialsInQuery implements \Ork\Api\Kernel\Middleware
{
    public function handle(Request $request, callable $next): Response
    {
        if ($request->queryCredentials !== []) {
            throw new Problem(
                400,
                ErrorCodes::CREDENTIALS_IN_QUERY,
                'Credentials in query string',
                'Send credentials in the Authorization or X-ORK-Key header, never in the query string ('
                . implode(', ', $request->queryCredentials) . ').'
            );
        }
        return $next($request);
    }
}

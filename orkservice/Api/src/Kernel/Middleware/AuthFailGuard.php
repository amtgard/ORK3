<?php

declare(strict_types=1);

namespace Ork\Api\Kernel\Middleware;

use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Middleware;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Response;
use Ork\Api\RateLimit\Limiter;

/**
 * Failed-authentication bucket (30/min per IP, 3.10 position 9). Checked before any
 * key or token lookup so guessing costs no database work. A 401 from the layers inside
 * counts as one failure only when it is a credential failure (F-30 G-18): a bad, revoked
 * or expired key, a missing key, a bad or expired token, wrong credentials. `actor_required`
 * is a keyed caller using an actor route without a token, not a guess, and never counts.
 * A 401 Response whose problem code cannot be read is counted.
 */
final class AuthFailGuard implements Middleware
{
    private const CREDENTIAL_CODES = [
        ErrorCodes::INVALID_KEY, ErrorCodes::INVALID_TOKEN, ErrorCodes::TOKEN_EXPIRED, ErrorCodes::INVALID_CREDENTIALS,
    ];

    public function __construct(private readonly Limiter $limiter)
    {
    }

    public function handle(Request $request, callable $next): Response
    {
        // A request without a credential cannot be guessing one: skip the bucket entirely.
        if (($request->headers['authorization'] ?? '') === '' && ($request->headers['x-ork-key'] ?? '') === '') {
            return $next($request);
        }
        $this->limiter->authFailGate($request->clientIp);
        try {
            $response = $next($request);
        } catch (Problem $p) {
            if ($p->status === 401 && self::isCredentialFailure($p->errorCode)) {
                $this->limiter->authFailed($request->clientIp);
            }
            throw $p;
        }
        if ($response->status === 401 && self::isCredentialFailure(self::codeOf($response))) {
            $this->limiter->authFailed($request->clientIp);
        }
        return $response;
    }

    /** null (unknown) counts: only a code shown to be something else is exempt. */
    private static function isCredentialFailure(?string $code): bool
    {
        return $code === null || in_array($code, self::CREDENTIAL_CODES, true) || str_starts_with($code, 'key_');
    }

    private static function codeOf(Response $response): ?string
    {
        if (!is_string($response->body) || $response->body === '') {
            return null;
        }
        $decoded = json_decode($response->body, true);
        return is_array($decoded) && is_string($decoded['code'] ?? null) ? $decoded['code'] : null;
    }
}

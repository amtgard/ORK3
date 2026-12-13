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
 * key or token lookup so guessing costs no database work. Every 401 from the layers inside
 * counts as one failure except a known non-credential refusal (F-30 G-18): `actor_required`
 * is a keyed caller using an actor route without a token, not a guess. A 401 with an empty,
 * unknown or unreadable code counts.
 */
final class AuthFailGuard implements Middleware
{
    /** 401 codes that are not a failed credential and so never count. */
    private const NOT_CREDENTIAL_FAILURES = [ErrorCodes::ACTOR_REQUIRED];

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

    /** null (unreadable) counts: only a code known not to be a credential failure is exempt. */
    private static function isCredentialFailure(?string $code): bool
    {
        return !in_array($code, self::NOT_CREDENTIAL_FAILURES, true);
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

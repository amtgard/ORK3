<?php

declare(strict_types=1);

namespace Ork\Api\Kernel\Middleware;

use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Middleware as MiddlewareContract;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Response;

/**
 * Header presence checks (plan 3.10 position 15): a missing Idempotency-Key on a
 * `required` route is 400, a malformed one on a route that takes keys is 400, and a
 * missing If-Match on an `if_match` route is 428. Handlers compare the tag itself.
 */
final class Preconditions implements MiddlewareContract
{
    public function handle(Request $request, callable $next): Response
    {
        $route = $request->route;
        if ($route === null) {
            return $next($request);
        }

        $mode = (string) ($route['idempotency'] ?? 'none');
        if ($mode === 'required' || $mode === 'optional') {
            $key = $request->header('idempotency-key');
            if ($key === null || $key === '') {
                if ($mode === 'required') {
                    throw new Problem(
                        400,
                        ErrorCodes::IDEMPOTENCY_KEY_REQUIRED,
                        'Idempotency-Key required',
                        'This operation requires an Idempotency-Key header.'
                    );
                }
            } elseif (!self::validKey($key)) {
                throw new Problem(
                    400,
                    ErrorCodes::BAD_REQUEST,
                    'Invalid Idempotency-Key',
                    'Idempotency-Key must be 8 to 128 visible ASCII characters.'
                );
            }
        }

        if (!empty($route['if_match'])) {
            $ifMatch = $request->header('if-match');
            if ($ifMatch === null || trim($ifMatch) === '') {
                throw new Problem(
                    428,
                    ErrorCodes::PRECONDITION_REQUIRED,
                    'If-Match required',
                    'This operation requires an If-Match header carrying the current ETag.'
                );
            }
        }

        return $next($request);
    }

    /** 8 to 128 visible ASCII characters (0x21 to 0x7E, no spaces). */
    public static function validKey(string $key): bool
    {
        return preg_match('/^[\x21-\x7E]{8,128}$/D', $key) === 1;
    }

    /**
     * Does an If-Match header value match the resource's current ETag?
     * `*` matches anything; otherwise the comma-separated list is compared with the
     * strong comparison of RFC 9110 (a W/ tag on either side never matches) unless
     * $allowWeak is true, which ignores the W/ prefix on both sides.
     */
    public static function etagMatches(?string $header, string $current, bool $allowWeak = false): bool
    {
        if ($header === null) {
            return false;
        }
        $header = trim($header);
        if ($header === '' || $current === '') {
            return false;
        }
        if ($header === '*') {
            return true;
        }
        $currentWeak = strncmp($current, 'W/', 2) === 0;
        $currentTag = $currentWeak ? substr($current, 2) : $current;
        if ($currentWeak && !$allowWeak) {
            return false;
        }
        if (preg_match_all('/(W\/)?"([^"]*)"/', $header, $m, PREG_SET_ORDER) === 0) {
            return false;
        }
        foreach ($m as $tag) {
            if ($tag[1] !== '' && !$allowWeak) {
                continue;
            }
            if ('"' . $tag[2] . '"' === $currentTag) {
                return true;
            }
        }
        return false;
    }
}

<?php

declare(strict_types=1);

namespace Ork\Api\Kernel\Middleware;

use Ork\Api\Auth\OriginMatcher;
use Ork\Api\Kernel\Middleware;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Response;

/**
 * CORS for /v2 (overview 6.5). Decides Access-Control-Allow-Origin from
 * $request->principal after $next returns. It never refuses an origin (KeyAuth
 * owns the 403 origin_not_allowed) and never sends Access-Control-Allow-Credentials.
 *
 * preflight() is called by index.php before bootstrap.php, with only autoload.php
 * loaded: it must not touch startup.php, the database or Ork3.
 */
final class Cors implements Middleware
{
    public const ALLOW_METHODS = 'GET, POST, PUT, PATCH, DELETE, OPTIONS';
    public const ALLOW_HEADERS = 'Authorization, X-Ork-Key, X-ORK-Client, Content-Type, Accept, Idempotency-Key, If-Match, If-None-Match';
    public const EXPOSE_HEADERS = 'ETag, Location, Link, RateLimit-Limit, RateLimit-Remaining, RateLimit-Reset, RateLimit-Policy, Retry-After, Deprecation, Sunset, X-Request-Id';
    public const PREFLIGHT_MAX_AGE = '600';

    public function handle(Request $request, callable $next): Response
    {
        $response = $next($request);
        try {
            $this->decorate($request, $response);
        } catch (\Throwable $e) {
            // CORS never throws: a failure here leaves the response without CORS headers.
        }
        return $response;
    }

    private function decorate(Request $request, Response $response): void
    {
        $consulted = false;
        $origin = $this->decide($request, $consulted);
        if ($origin === null) {
            // Decided none: a header set by a layer inside must not survive.
            foreach (array_keys($response->headers) as $name) {
                if (strcasecmp((string) $name, 'Access-Control-Allow-Origin') === 0) {
                    unset($response->headers[$name]);
                }
            }
        } else {
            $response->headers['Access-Control-Allow-Origin'] = $origin;
            $response->headers['Access-Control-Expose-Headers'] = self::EXPOSE_HEADERS;
        }
        if ($consulted || ($origin !== null && $origin !== '*')) {
            $this->addVaryOrigin($response);
        }
    }

    private function addVaryOrigin(Response $response): void
    {
        $vary = [];
        foreach ($response->headers as $name => $value) {
            if (strtolower((string) $name) === 'vary') {
                $vary[] = (string) $value;
                unset($response->headers[$name]);
            }
        }
        $joined = implode(', ', $vary);
        if (stripos($joined, 'origin') === false) {
            $joined = $joined === '' ? 'Origin' : $joined . ', Origin';
        }
        $response->headers['Vary'] = $joined;
    }

    /**
     * The Access-Control-Allow-Origin value, or null for no header.
     *
     * @param bool $consulted set true when an origin allow-list was consulted (response varies by Origin)
     */
    private function decide(Request $request, bool &$consulted): ?string
    {
        $principal = $request->principal;
        if ($principal === null) {
            // Rejected before a principal existed. A request that presented a credential
            // gets no header (it might be a secret key in a browser); a keyless one is public.
            $presented = ($request->headers['x-ork-key'] ?? '') !== '' || ($request->headers['authorization'] ?? '') !== '';
            return $presented ? null : '*';
        }
        if (!$principal->hasKey()) {
            return '*';
        }
        $key = $principal->key ?? [];
        if (($key['key_type'] ?? '') !== 'publishable') {
            return null;
        }
        $allowed = OriginMatcher::allowList($key);
        if ($allowed === []) {
            return '*';
        }
        $consulted = true;
        $origin = $request->headers['origin'] ?? '';
        return OriginMatcher::matches($origin, $allowed) ? $origin : null;
    }

    /** @return array{status:int, headers:array<string,string>} */
    public static function preflightResponse(): array
    {
        $headers = [
            'Access-Control-Allow-Origin' => '*',
            'Access-Control-Allow-Methods' => self::ALLOW_METHODS,
            'Access-Control-Allow-Headers' => self::ALLOW_HEADERS,
            'Access-Control-Expose-Headers' => self::EXPOSE_HEADERS,
            'Access-Control-Max-Age' => self::PREFLIGHT_MAX_AGE,
            'Cache-Control' => 'public, max-age=' . self::PREFLIGHT_MAX_AGE,
        ];
        foreach (SecurityHeaders::HEADERS as $name => $value) {
            $headers[$name] = $value;
        }
        return ['status' => 204, 'headers' => $headers];
    }

    /** Emits the preflight answer. Needs only autoload.php. */
    public static function preflight(): void
    {
        $r = self::preflightResponse();
        http_response_code($r['status']);
        foreach ($r['headers'] as $name => $value) {
            header($name . ': ' . $value);
        }
    }
}

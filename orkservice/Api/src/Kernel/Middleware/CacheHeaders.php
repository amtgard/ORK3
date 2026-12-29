<?php

declare(strict_types=1);

namespace Ork\Api\Kernel\Middleware;

use Ork\Api\Kernel\Middleware;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Response;

/**
 * 3.10 layer 18 (overview section 7): Cache-Control, a weak ETag over the presented body, 304 on
 * If-None-Match, Vary, and the deprecation headers. Problems never reach it (ErrorBoundary renders them
 * outside, always no-store).
 *
 * Cache-Control: `public, max-age=N` only when the route has `cache`, its policy is `public` and the Principal
 * has no actor; `private, max-age=N` for other cached routes with no actor; anything with an actor (a Bearer
 * session or an acts_as_owner key) or a Bearer header `private, no-store`; everything else `no-store`.
 */
final class CacheHeaders implements Middleware
{
    public const VARY = 'Accept-Encoding, Origin, X-Ork-Key, Authorization';

    public function handle(Request $request, callable $next): Response
    {
        $response = $next($request);
        $route = $request->route ?? [];
        $this->deprecation($route, $response);

        if ($response->status < 200 || $response->status > 299) {
            return $response;
        }
        $p = $request->principal;
        $hasActor = $p !== null && $p->hasActor();
        // Any actor (a Bearer session, or an acts_as_owner key that sends no Authorization header) means no-store.
        $bearer = $hasActor || ($p !== null && $p->actorVia === 'session')
            || preg_match('/^\s*Bearer\s/i', (string) ($request->header('authorization') ?? '')) === 1;
        $maxAge = isset($route['cache']) && is_int($route['cache']) && $route['cache'] > 0 ? $route['cache'] : null;
        $policyName = is_array($route['policy'] ?? null) ? ($route['policy']['name'] ?? '') : '';

        if ($bearer) {
            $control = 'private, no-store';
        } elseif ($maxAge !== null && $policyName === 'public') {
            $control = 'public, max-age=' . $maxAge;
        } elseif ($maxAge !== null && ($policyName === 'key' || $policyName === 'public')) {
            $control = 'private, max-age=' . $maxAge;
        } else {
            $control = 'no-store';
        }
        $response->headers = self::without($response->headers, 'Cache-Control');
        $response->headers['Cache-Control'] = $control;
        $response->headers = self::without($response->headers, 'Vary');
        $response->headers['Vary'] = self::VARY;

        $safeRead = ($request->method === 'GET' || $request->method === 'HEAD') && $response->status === 200;
        $isJsonGet = $safeRead && $response->emit === null && $response->body !== null
            && stripos(self::header($response, 'Content-Type'), 'application/json') === 0;
        // A stream carries the ETag its handler computed (the spec file); it is never hashed here.
        $isEtaggedStream = $safeRead && $response->emit !== null && self::header($response, 'ETag') !== '';
        if (!$isJsonGet && !$isEtaggedStream) {
            return $response;
        }
        $etag = self::header($response, 'ETag');
        if ($etag === '') {
            $etag = 'W/"' . sha1((string) $response->body) . '"';
            $response->headers['ETag'] = $etag;
        }
        $ifNoneMatch = $request->header('if-none-match');
        // If-None-Match uses the weak comparison (RFC 9110 13.1.2); If-Match (handlers) stays strong.
        if ($ifNoneMatch !== null && Preconditions::etagMatches($ifNoneMatch, $etag, true)) {
            $headers = [];
            foreach ($response->headers as $name => $value) {
                if (!in_array(strtolower((string) $name), ['content-type', 'content-length'], true)) {
                    $headers[$name] = $value;
                }
            }
            $notModified = new Response(304, $headers, null);
            $notModified->internal = $response->internal;
            return $notModified;
        }
        return $response;
    }

    private function deprecation(array $route, Response $response): void
    {
        if (empty($route['deprecated'])) {
            return;
        }
        $response->headers['Deprecation'] = 'true';
        if (is_string($route['sunset'] ?? null) && $route['sunset'] !== '') {
            $ts = strtotime($route['sunset'] . (strlen($route['sunset']) <= 10 ? ' 00:00:00 UTC' : ''));
            if ($ts !== false) {
                $response->headers['Sunset'] = gmdate('D, d M Y H:i:s', $ts) . ' GMT';
            }
        }
        if (!is_string($route['successor'] ?? null) || $route['successor'] === '') {
            return; // no known successor: no Link rather than a wrong one
        }
        $link = '<' . $route['successor'] . '>; rel="successor-version"';
        $existing = self::header($response, 'Link');
        $response->headers = self::without($response->headers, 'Link');
        $response->headers['Link'] = $existing === '' ? $link : $existing . ', ' . $link;
    }

    private static function header(Response $r, string $name): string
    {
        foreach ($r->headers as $k => $v) {
            if (strcasecmp((string) $k, $name) === 0) {
                return (string) $v;
            }
        }
        return '';
    }

    private static function without(array $headers, string $name): array
    {
        foreach (array_keys($headers) as $k) {
            if (strcasecmp((string) $k, $name) === 0) {
                unset($headers[$k]);
            }
        }
        return $headers;
    }
}

<?php

declare(strict_types=1);

namespace Ork\Api\Kernel\Middleware;

use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Middleware;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Response;

/**
 * Per-route body rules, run right after RouteMatch: the route's max_body and
 * body_types, JSON parsed (depth 32) into $request->body, multipart files exposed
 * only on routes that declare multipart/form-data. A route that declares no
 * body_types accepts no body at all.
 */
final class BodyLimits implements Middleware
{
    public const JSON_DEPTH = 32;
    public const DEFAULT_MAX_BODY = 65536;

    public function handle(Request $request, callable $next): Response
    {
        $route = $request->route ?? [];
        $max = (int) ($route['max_body'] ?? self::DEFAULT_MAX_BODY);
        $types = array_map('strtolower', (array) ($route['body_types'] ?? []));

        $size = strlen($request->rawBody);
        $declared = $request->headers['content-length'] ?? '';
        if (ctype_digit($declared) && (int) $declared > $size) {
            $size = (int) $declared;
        }
        if ($size > $max) {
            throw new Problem(413, ErrorCodes::PAYLOAD_TOO_LARGE, 'Payload too large', 'The request body exceeds the limit of ' . $max . ' bytes for this operation.');
        }

        // the same test as BodyCap: a multipart POST arrives with rawBody '' (PHP parsed it), so its declared size,
        // files or form fields are what show a body is present (W-00.1 review I2)
        $hasBody = $size > 0 || $request->rawBody !== '' || $request->files !== [] || $request->form !== [];
        if (!$hasBody) {
            return $next($request);
        }

        $type = BodyCap::mediaType($request);
        if (!in_array($type, $types, true)) {
            throw new Problem(415, ErrorCodes::UNSUPPORTED_MEDIA_TYPE, 'Unsupported media type', $types === []
                ? 'This operation does not accept a request body.'
                : 'This operation accepts: ' . implode(', ', $types) . '.');
        }

        if ($type === 'application/json' && $request->rawBody !== '') {
            try {
                $request->body = json_decode($request->rawBody, true, self::JSON_DEPTH, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
            } catch (\JsonException $e) {
                throw new Problem(400, ErrorCodes::BAD_REQUEST, 'Bad request', 'The request body is not valid JSON, or nests deeper than ' . self::JSON_DEPTH . ' levels.');
            }
        }

        return $next($request);
    }
}

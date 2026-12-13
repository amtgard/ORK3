<?php

declare(strict_types=1);

namespace Ork\Api\Kernel\Middleware;

use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Middleware;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Response;

/**
 * Pre-routing cap: no body over 6 MiB, and a body is accepted only as JSON or
 * multipart. A request without a body passes whatever its content type says.
 */
final class BodyCap implements Middleware
{
    public const MAX_BYTES = 6 * 1024 * 1024;
    public const TYPES = ['application/json', 'multipart/form-data'];

    public function handle(Request $request, callable $next): Response
    {
        $declared = $request->headers['content-length'] ?? '';
        $size = strlen($request->rawBody);
        if (ctype_digit($declared) && (int) $declared > $size) {
            $size = (int) $declared;
        }
        if ($size > self::MAX_BYTES) {
            throw new Problem(413, ErrorCodes::PAYLOAD_TOO_LARGE, 'Payload too large', 'The request body exceeds 6 MiB.');
        }
        if ($size > 0 || $request->rawBody !== '' || $request->files !== []) {
            $type = self::mediaType($request);
            if (!in_array($type, self::TYPES, true)) {
                throw new Problem(415, ErrorCodes::UNSUPPORTED_MEDIA_TYPE, 'Unsupported media type', 'The request body must be application/json or multipart/form-data.');
            }
        }
        return $next($request);
    }

    /** Lower-case media type without parameters ('' when absent). */
    public static function mediaType(Request $request): string
    {
        $raw = $request->headers['content-type'] ?? '';
        return strtolower(trim(explode(';', $raw, 2)[0]));
    }
}

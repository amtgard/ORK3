<?php

declare(strict_types=1);

namespace Ork\Api\Kernel;

final class Cursor
{
    /** base64url(json) + HMAC over position, operation id and a hash of the normalised filters and sort. */
    public static function encode(array $position, string $operationId, array $filters): string
    {
        throw new \LogicException('not implemented');
    }

    /** Throws Problem 400 invalid_cursor on tamper or mismatch. */
    public static function decode(string $cursor, string $operationId, array $filters): array
    {
        throw new \LogicException('not implemented');
    }
}

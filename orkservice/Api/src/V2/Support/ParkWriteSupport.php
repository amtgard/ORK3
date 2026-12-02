<?php

declare(strict_types=1);

namespace Ork\Api\V2\Support;

use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;

/**
 * Pieces the Parks write resources share (Phase 3 W-07). Static, no SQL, no Context.
 */
final class ParkWriteSupport
{
    /** A 422 naming one body field. The code is a short machine word (`not_found`, `invalid`, `conflict`, `required`). */
    public static function invalid(string $field, string $code, string $message): Problem
    {
        return new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Validation failed', null, [
            ['field' => $field, 'code' => $code, 'message' => $message],
        ]);
    }
}

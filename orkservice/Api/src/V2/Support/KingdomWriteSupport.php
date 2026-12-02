<?php

declare(strict_types=1);

namespace Ork\Api\V2\Support;

use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;

/** Small helpers shared by the three W-06 kingdom write resources. Static, no SQL. */
final class KingdomWriteSupport
{
    /** 422 naming one body field. */
    public static function invalid(string $field, string $code, string $message): Problem
    {
        return new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Validation failed', null, [['field' => $field, 'code' => $code, 'message' => $message]]);
    }

    /** 409 for a state conflict, with the reason as the detail. */
    public static function conflict(string $detail): Problem
    {
        return new Problem(409, ErrorCodes::CONFLICT, 'Conflict', $detail);
    }

    /** The kingdom's row, or 404 (routes whose policy has no fact reference to answer the 404 itself). */
    public static function kingdomRow(Context $ctx, int $kingdomId): array
    {
        $row = $ctx->domain(\ApiDataKingdoms::class)->kingdom_row($kingdomId);
        if ($row === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Kingdom not found');
        }
        return $row;
    }

    /** One text value of a body: trimmed; a value that is empty after trimming is 422 on its field. */
    public static function text(string $field, string $value): string
    {
        $v = trim($value);
        if ($v === '') {
            throw self::invalid($field, 'required', 'This field must not be blank.');
        }
        return $v;
    }
}

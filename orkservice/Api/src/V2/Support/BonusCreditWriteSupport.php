<?php

declare(strict_types=1);

namespace Ork\Api\V2\Support;

use Ork\Api\Kernel\DomainResult;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;

/**
 * Bonus-credit write helpers (W-22). Static, no SQL. `done()` turns an `ApiDataBonusCredits` write result (the standard
 * flat vocabulary, P3-06) into its payload or the Problem it stands for: `Busy` is 503 `busy` with Retry-After, a 422
 * that names its input is a field error on that input, and everything else goes through DomainResult::flat()->orThrow()
 * (-1 404, 3 409 with the domain's sanitised text, 5 403, anything else 500).
 */
final class BonusCreditWriteSupport
{
    /** @param array<string,mixed> $r @return array<string,mixed> */
    public static function done(array $r): array
    {
        if (!empty($r['Busy'])) {
            throw new Problem(503, ErrorCodes::BUSY, 'Busy', 'Another change to this player\'s credit for this category is in progress; retry shortly.', [], [
                'Retry-After' => (string) \ApiDataBonusCredits::BUSY_RETRY_AFTER,
            ]);
        }
        if ((int) ($r['Status'] ?? 1) === 4 && isset($r['Field'])) {
            $message = DomainResult::sanitise((string) ($r['Detail'] ?? $r['Error'] ?? ''));
            throw new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Validation failed', $message, [
                ['field' => (string) $r['Field'], 'code' => 'invalid', 'message' => $message],
            ]);
        }
        return (array) DomainResult::flat($r)->orThrow()->payload();
    }

    public static function invalid(string $field, string $code, string $message): Problem
    {
        return new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Validation failed', null, [['field' => $field, 'code' => $code, 'message' => $message]]);
    }
}

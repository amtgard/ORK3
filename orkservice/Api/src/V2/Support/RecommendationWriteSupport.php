<?php

declare(strict_types=1);

namespace Ork\Api\V2\Support;

use Ork\Api\Kernel\DomainResult;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;

/**
 * The status map of `ApiDataRecommendations` results at the handler boundary (W-15, P3-06). Results are the standard
 * flat shape: 0 success; -1 -> 404; 3 -> 409 with the detail; 4 -> 422 (a field error on `body.<Field>` when the
 * result names its input); 5 -> 403 with the detail; `Busy` (a named lock not granted in time) -> 503 `busy` with
 * Retry-After; anything else -> 500.
 */
final class RecommendationWriteSupport
{
    /** @return array the success result */
    public static function unwrap(array $r, string $notFound = 'Recommendation not found'): array
    {
        if (!empty($r['Busy'])) {
            throw new Problem(503, ErrorCodes::BUSY, 'Busy', 'The same change is already in progress; retry shortly.', [], [
                'Retry-After' => (string) \ApiDataRecommendations::BUSY_RETRY_AFTER,
            ]);
        }
        $status = (int) ($r['Status'] ?? 1);
        $detail = DomainResult::sanitise((string) ($r['Detail'] ?? ''));
        switch ($status) {
            case 0:
                return $r;
            case -1:
                throw new Problem(404, ErrorCodes::NOT_FOUND, $notFound);
            case 3:
                throw new Problem(409, ErrorCodes::CONFLICT, 'Conflict', $detail);
            case 4:
                $errors = isset($r['Field']) ? [['field' => 'body.' . $r['Field'], 'code' => 'invalid', 'message' => $detail]] : [];
                throw new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Validation failed', $detail, $errors);
            case 5:
                throw new Problem(403, ErrorCodes::FORBIDDEN, 'Forbidden', $detail);
            default:
                throw new Problem(500, ErrorCodes::INTERNAL_ERROR, 'Internal error');
        }
    }
}

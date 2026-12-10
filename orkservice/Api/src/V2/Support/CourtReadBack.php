<?php

declare(strict_types=1);

namespace Ork\Api\V2\Support;

use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;

/**
 * The read-back every court write ends with (P3-14, W-16; reused by W-17): the court, or one of its lines, as `GET /courts/{id}`
 * and `GET /courts/{id}/lines` present them to the same caller, through the uncached domain getters of `ApiDataCourts::court_agenda`
 * (never `Context::cached()`), so the body carries the line's NEW `etag` and the viewer's own recommendation masking. A row that
 * is gone after a successful write is a 404 (a concurrent delete), never a 500.
 */
final class CourtReadBack
{
    /** @return array<string,mixed> a mapped Court */
    public static function court(Context $ctx, int $courtId): array
    {
        $a = $ctx->domain(\ApiDataCourts::class)->court_agenda($courtId, $ctx->actorId());
        if ($a === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Court not found');
        }
        return CourtMapping::mapCourt($a['detail'], $a['state'], $a['lines'], $a['notes']);
    }

    /** @return array<string,mixed> a mapped CourtLine of the court (its `etag` is the line's current version) */
    public static function line(Context $ctx, int $courtId, int $lineId): array
    {
        $a = $ctx->domain(\ApiDataCourts::class)->court_agenda($courtId, $ctx->actorId());
        foreach ($a['lines'] ?? [] as $row) {
            if ((int) $row['CourtAwardId'] === $lineId) {
                return CourtMapping::mapLine($row);
            }
        }
        throw new Problem(404, ErrorCodes::NOT_FOUND, 'Court line not found');
    }
}

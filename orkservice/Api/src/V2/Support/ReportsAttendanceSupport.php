<?php

declare(strict_types=1);

namespace Ork\Api\V2\Support;

use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\Policy\EventDraftRule;

/**
 * Existence checks of the attendance report routes (R-12). Everything else a report needs (the guarded and cached run,
 * input validation, the payload reader, the mappers) is `ReportSupport`'s, shared with R-13.
 */
final class ReportsAttendanceSupport
{
    public static function requireKingdom(Context $ctx, int $kingdomId): void
    {
        if ($kingdomId < 1 || $ctx->domain(\ApiFacts::class)->kingdom_scope($kingdomId) === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Kingdom not found');
        }
    }

    public static function requirePark(Context $ctx, int $parkId): void
    {
        if ($parkId < 1 || $ctx->domain(\ApiFacts::class)->park_scope($parkId) === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Park not found');
        }
    }

    /** A published event only (P2-28): a draft or unknown event is 404. */
    public static function requireEvent(Context $ctx, int $eventId): void
    {
        $scope = $eventId > 0 ? $ctx->domain(\ApiFacts::class)->event_scope($eventId) : null;
        if ($scope === null || !EventDraftRule::isPublished((string) $scope['status'])) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Event not found');
        }
    }
}

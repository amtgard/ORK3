<?php

declare(strict_types=1);

namespace Ork\Api\V2\Support;

use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\Policy\EventDraftRule;

/**
 * The one set of "404 when the row is missing" checks for v2 resources (wave 2B review K-1, ruling J-7). Each method
 * returns the row's ApiFacts scope on success, so a caller that needs the parent ids does not fetch them twice, and
 * throws Problem 404 `not_found` otherwise. An id below 1 is a miss without a query.
 *
 * These answer EXISTENCE only. They never decide visibility: a route whose object can be hidden from the caller (a
 * draft event, a private principality) uses EventVisibility / the policy layer, not this class. publishedEvent() is
 * the viewer-independent form (aggregate and cached reports): a draft is 404 for every caller, even its creator.
 *
 * Where the previous copies differed: the park and kingdom checks in four resources skipped the `< 1` guard and
 * queried with 0 or a negative id; the guard is kept here (no query, same 404). The event check compared status to
 * a literal 'published'; this one uses EventDraftRule::isPublished, the single source of the predicate (M-1, J-3).
 * The optional $title keeps a route's own 404 wording.
 */
final class Exists
{
    /** @return array{parent_kingdom_id:int,active:bool} */
    public static function kingdom(Context $ctx, int $kingdomId, string $title = 'Kingdom not found'): array
    {
        return self::found($kingdomId < 1 ? null : $ctx->domain(\ApiFacts::class)->kingdom_scope($kingdomId), $title);
    }

    /** @return array{kingdom_id:int,active:bool} */
    public static function park(Context $ctx, int $parkId, string $title = 'Park not found'): array
    {
        return self::found($parkId < 1 ? null : $ctx->domain(\ApiFacts::class)->park_scope($parkId), $title);
    }

    /** Uses the request-memoised Context::playerScope. @return array<string,mixed> */
    public static function player(Context $ctx, int $playerId, string $title = 'Player not found'): array
    {
        return self::found($ctx->playerScope($playerId), $title);
    }

    /** @return array{type:string,active:bool} */
    public static function unit(Context $ctx, int $unitId, string $title = 'Unit not found'): array
    {
        return self::found($unitId < 1 ? null : $ctx->domain(\ApiFacts::class)->unit_scope($unitId), $title);
    }

    /**
     * A published event only: a draft or unknown event is 404 for every caller.
     *
     * @return array{kingdom_id:int,park_id:int,unit_id:int,owner_player_id:int,status:string}
     */
    public static function publishedEvent(Context $ctx, int $eventId, string $title = 'Event not found'): array
    {
        $scope = $eventId < 1 ? null : $ctx->domain(\ApiFacts::class)->event_scope($eventId);
        if ($scope === null || !EventDraftRule::isPublished($scope['status'] ?? null)) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, $title);
        }
        return $scope;
    }

    /**
     * @param array<string,mixed>|null $scope
     * @return array<string,mixed>
     */
    private static function found(?array $scope, string $title): array
    {
        if ($scope === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, $title);
        }
        return $scope;
    }
}

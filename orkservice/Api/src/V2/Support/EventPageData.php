<?php

declare(strict_types=1);

namespace Ork\Api\V2\Support;

use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\DomainResult;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;

/** The occurrence page bundle read shared by the Events resources (R-05): the occurrence bundle and its staff list. */
final class EventPageData
{
    /**
     * EventPlanning::GetOccurrencePageData (P2-30). It is FLAT on error (InvalidParameter, BadToken, NoAuthorization:
     * `['Status' => int, ...]`) and NESTED on success (`['Status' => Success(), ...]`), so the shape is told apart by
     * `is_array($r['Status'])`. It applies the draft rule itself; the caller ran EventVisibility first, so a refusal
     * here (a race with a status change) is answered 404 like the pre-check, never 401/403. So is BadToken (2) for a
     * caller acting through a key with no session token, whom the domain cannot identify.
     * `MundaneId` is the actor (never a request value); dietary data is never asked for here.
     */
    public static function get(Context $ctx, int $eventId, int $occurrenceId): array
    {
        $r = $ctx->domain(\EventPlanning::class)->GetOccurrencePageData([
            'EventId' => $eventId,
            'EventCalendarDetailId' => $occurrenceId,
            'MundaneId' => $ctx->actorId(),
            'Token' => $ctx->token(),
            'IncludeDietary' => 0,
        ]);
        if (is_array($r) && is_array($r['Status'] ?? null)) {
            return (array) DomainResult::nested($r)->orThrow()->payload();
        }
        $flat = DomainResult::flat($r);
        if (in_array(self::statusOf($r), [2, 4, 5], true)) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Occurrence not found');
        }
        $flat->orThrow();
        return [];
    }

    private static function statusOf(mixed $r): int
    {
        return is_array($r) && is_numeric($r['Status'] ?? null) ? (int) $r['Status'] : 1;
    }


    /**
     * A domain result that is FLAT on error (InvalidParameter, BadToken, NoAuthorization: `['Status' => int, ...]`) and
     * NESTED on success (`['Status' => Success(), ...]`), told apart by `is_array($r['Status'])` (P2-30): the success
     * branch through DomainResult::nested, the error branch through DomainResult::flat.
     */
    public static function mixed(mixed $r): DomainResult
    {
        return is_array($r) && is_array($r['Status'] ?? null) ? DomainResult::nested($r) : DomainResult::flat($r);
    }
}

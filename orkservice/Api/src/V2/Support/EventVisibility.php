<?php

declare(strict_types=1);

namespace Ork\Api\V2\Support;

use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Subject;
use Ork\Api\Kernel\Tier;

/**
 * The one draft rule for every v2 route that shows an event (P2-28). Built by R-05; reused by every task whose
 * routes carry events (R-06 calendar, R-07 weather and live, R-08 search, R-10 occurrence attendance, R-12
 * event-attendance, R-22 /me/rsvps).
 *
 * Two halves, never mixed:
 *
 *   (a) One event (or one occurrence): canView() / visibleEvent() / visibleOccurrence(). A published event is
 *       visible to everyone. A draft is visible only when the website's own predicate,
 *       EventPlanning::IsDraftBlockedForViewer, says the signed-in caller is not blocked: ORK admin, the creator
 *       (ork_event.mundane_id), whoever can manage the event (event authority, staff `manage`), or staff holding
 *       the attendance, schedule or feast flag. This class only gathers that predicate's inputs; it never
 *       re-implements it. Hidden is answered 404 (`not_found`), exactly like a missing row.
 *
 *   (b) Lists: every list query uses the single SQL predicate \ApiDataEvents::PUBLISHED
 *       (`COALESCE(e.status,'published') = 'published'`) inside its own ApiData class, with no "manageable ids"
 *       parameter. Managers see their drafts through the single-event routes. A list built from a domain method
 *       that cannot filter (PlayAmtgard, GetRsvpCountsBatch, ...) drops draft rows with draftEventIds().
 *
 * Inputs come from ApiFacts::event_scope / occurrence_scope (status, owner) and, only for a draft, the actor's
 * admin tier (Context::tierFor(Subject::none()), G-17), EventPlanning::CanManageEventDetail(manage) and the
 * actor's own staff flags (\ApiDataEvents::staff_caps). Answers are memoised per request (per Context).
 *
 * Note: IsDraftBlockedForViewer also accepts an ORK admin by its own HasAuthority check, so an admin sees drafts
 * even on a key without admin:read (the admin tier is capped there, G-17). That is the website's rule and the
 * creator/manager paths usually cover such an admin anyway.
 */
final class EventVisibility
{
    /** @var \WeakMap<Context, array<string,mixed>>|null per-request memo */
    private static ?\WeakMap $memo = null;

    /**
     * Whether the caller may see the event (and, with $occurrenceId, that occurrence of it: staff flags are then
     * those of that occurrence, as on the website's occurrence page). False for an unknown event.
     */
    public static function canView(Context $ctx, int $eventId, int $occurrenceId = 0): bool
    {
        $scope = self::eventScope($ctx, $eventId);
        if ($scope === null) {
            return false;
        }
        return self::allows($ctx, $eventId, $occurrenceId, $scope);
    }

    /**
     * The event's ApiFacts scope (kingdom_id, park_id, unit_id, owner_player_id, status) when the caller may see
     * it; otherwise 404. For public routes with an {event_id} path parameter.
     *
     * @return array{kingdom_id:int,park_id:int,unit_id:int,owner_player_id:int,status:string}
     */
    public static function visibleEvent(Context $ctx, int $eventId, string $title = 'Event not found'): array
    {
        $scope = self::eventScope($ctx, $eventId);
        if ($scope === null || !self::allows($ctx, $eventId, 0, $scope)) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, $title);
        }
        return $scope;
    }

    /**
     * The occurrence's ApiFacts scope (event_id plus the event's fields) when it exists, belongs to $eventId (when
     * given; the P2-04 pair check for public and key routes) and the caller may see its event; otherwise 404.
     *
     * @return array{event_id:int,kingdom_id:int,park_id:int,unit_id:int,owner_player_id:int,status:string}
     */
    public static function visibleOccurrence(Context $ctx, int $occurrenceId, ?int $eventId = null, string $title = 'Occurrence not found'): array
    {
        $scope = $occurrenceId > 0 ? $ctx->domain(\ApiFacts::class)->occurrence_scope($occurrenceId) : null;
        if ($scope === null || ($eventId !== null && $scope['event_id'] !== $eventId)
            || !self::allows($ctx, $scope['event_id'], $occurrenceId, $scope)) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, $title);
        }
        return $scope;
    }

    /** True for a published status ('' and null read as published, the COALESCE of the list predicate). */
    public static function isPublished(?string $status): bool
    {
        return $status === null || $status === '' || $status === 'published';
    }

    /**
     * Of these event ids, the ones the caller may NOT see (drafts that the predicate blocks for this caller), for
     * domain lists that cannot filter in SQL. Unknown ids are not reported (the caller keeps or drops them itself).
     *
     * @param list<int> $eventIds
     * @return array<int,true> hidden event id => true
     */
    public static function hiddenEventIds(Context $ctx, array $eventIds): array
    {
        $hidden = [];
        foreach (array_unique(array_map('intval', $eventIds)) as $id) {
            if ($id <= 0) {
                continue;
            }
            $scope = self::eventScope($ctx, $id);
            if ($scope !== null && !self::allows($ctx, $id, 0, $scope)) {
                $hidden[$id] = true;
            }
        }
        return $hidden;
    }

    // ---- internals --------------------------------------------------------------------------------------------

    private static function allows(Context $ctx, int $eventId, int $occurrenceId, array $scope): bool
    {
        if (self::isPublished($scope['status'] ?? null)) {
            return true;
        }
        $actor = $ctx->actorId();
        if ($actor <= 0) {
            return false;
        }
        $key = 'v:' . $eventId . ':' . $occurrenceId;
        $memo = self::memo($ctx);
        if (array_key_exists($key, $memo)) {
            return $memo[$key];
        }
        $isAdmin = in_array(Tier::ADMIN, $ctx->tierFor(Subject::none()), true);
        $canManage = $isAdmin || (bool) \Ork3::$Lib->eventplanning->CanManageEventDetail($actor, $eventId, $occurrenceId, 'manage');
        $r = \Ork3::$Lib->eventplanning->IsDraftBlockedForViewer([
            'EventStatus' => (string) $scope['status'],
            'CreatorId' => (int) ($scope['owner_player_id'] ?? 0),
            'MundaneId' => $actor,
            'CanManageEvent' => $canManage ? 1 : 0,
            'StaffCaps' => $ctx->domain(\ApiDataEvents::class)->staff_caps($eventId, $occurrenceId, $actor),
        ]);
        // Success() status and an explicit Blocked=false is the only "visible" answer; anything else fails closed.
        $ok = is_array($r) && (int) ($r['Status']['Status'] ?? 1) === 0 && array_key_exists('Blocked', $r) && $r['Blocked'] === false;
        self::remember($ctx, $key, $ok);
        return $ok;
    }

    private static function eventScope(Context $ctx, int $eventId): ?array
    {
        if ($eventId <= 0) {
            return null;
        }
        $key = 'e:' . $eventId;
        $memo = self::memo($ctx);
        if (!array_key_exists($key, $memo)) {
            $memo[$key] = $ctx->domain(\ApiFacts::class)->event_scope($eventId);
            self::remember($ctx, $key, $memo[$key]);
        }
        return $memo[$key];
    }

    private static function memo(Context $ctx): array
    {
        self::$memo ??= new \WeakMap();
        return self::$memo[$ctx] ?? [];
    }

    private static function remember(Context $ctx, string $key, mixed $value): void
    {
        self::$memo ??= new \WeakMap();
        $m = self::$memo[$ctx] ?? [];
        $m[$key] = $value;
        self::$memo[$ctx] = $m;
    }
}

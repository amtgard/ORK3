<?php

declare(strict_types=1);

namespace Ork\Api\V2\Support;

use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;

/**
 * The one draft rule for every v2 route that shows an event (P2-28). Built by R-05; reused by every task whose
 * routes carry events (R-06 calendar, R-07 weather and live, R-08 search, R-10 occurrence attendance, R-12
 * event-attendance, R-22 /me/rsvps).
 *
 * Two halves, never mixed:
 *
 *   (a) One event, or one occurrence: canView() / visibleEvent() / visibleOccurrence(). A published event is visible
 *       to everyone. A draft is visible only when the website's own predicate, EventPlanning::IsDraftBlockedForViewer,
 *       says the signed-in caller is not blocked: ORK admin (the predicate checks that itself), the creator
 *       (ork_event.mundane_id), whoever can manage the event (event authority, staff `manage`), or staff holding the
 *       attendance, schedule or feast flag on ANY occurrence of the event. Visibility is decided per EVENT: an
 *       occurrence is visible exactly when its event is, so /occurrences/{id} and the event's occurrence list agree.
 *       This class only gathers the predicate's inputs; it never re-implements it. Hidden is answered 404
 *       (`not_found`), exactly like a missing row. EventCapPolicy uses draftVisibleTo() so a refused caller of a
 *       hidden draft gets 404 there too, never a 403 that would reveal it.
 *
 *   (b) Lists: published only, for every caller (P2-28b). SQL lists use the single predicate \ApiDataEvents::PUBLISHED
 *       (`COALESCE(e.status,'published') = 'published'`) inside their own ApiData class, with no "manageable ids"
 *       parameter. A list built from a domain method that cannot filter in SQL (PlayAmtgard, ...) keeps only the
 *       ids publishedOnly() returns. Managers see their drafts through the single-event routes.
 *
 * "Published" is exactly the SQL predicate: status NULL or 'published'. Any other value ('draft', '') is a draft.
 * Answers are memoised per request (per Context).
 */
final class EventVisibility
{
    /** @var \WeakMap<Context, array<string,mixed>>|null per-request memo */
    private static ?\WeakMap $memo = null;

    /** Whether the caller may see the event (and so every occurrence of it). False for an unknown event. */
    public static function canView(Context $ctx, int $eventId): bool
    {
        $scope = self::eventScope($ctx, $eventId);
        return $scope !== null && self::allows($ctx, $eventId, $scope);
    }

    /**
     * The event's ApiFacts scope (kingdom_id, park_id, unit_id, owner_player_id, status) when the caller may see it;
     * otherwise 404. For public routes with an {event_id} path parameter.
     *
     * @return array{kingdom_id:int,park_id:int,unit_id:int,owner_player_id:int,status:string}
     */
    public static function visibleEvent(Context $ctx, int $eventId, string $title = 'Event not found'): array
    {
        $scope = self::eventScope($ctx, $eventId);
        if ($scope === null || !self::allows($ctx, $eventId, $scope)) {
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
        if ($scope === null || ($eventId !== null && $scope['event_id'] !== $eventId) || !self::allows($ctx, $scope['event_id'], $scope)) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, $title);
        }
        return $scope;
    }

    /** True only for what the list predicate calls published: NULL or 'published'. */
    public static function isPublished(?string $status): bool
    {
        return $status === null || $status === 'published';
    }

    /**
     * The list filter for domain lists that cannot apply \ApiDataEvents::PUBLISHED in SQL (P2-28b): of these event ids,
     * those that exist and are published, de-duplicated, in input order. Unknown ids are dropped, never passed
     * through. The same for every caller. At most 200 distinct ids.
     *
     * @param list<int> $eventIds
     * @return list<int>
     */
    public static function publishedOnly(Context $ctx, array $eventIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $eventIds), static fn (int $i): bool => $i > 0)));
        if (count($ids) > 200) {
            throw new \InvalidArgumentException('publishedOnly: at most 200 event ids');
        }
        $rows = $ids === [] ? [] : $ctx->domain(\ApiDataEvents::class)->event_rows($ids);
        return array_values(array_filter($ids, static fn (int $id): bool => isset($rows[$id]) && self::isPublished($rows[$id]['status'] ?? null)));
    }

    /**
     * The draft half of the rule without a Context (EventCapPolicy): whether $actor may see this DRAFT event. $scope is
     * ApiFacts::event_scope / occurrence_scope of the event. Asks EventPlanning::IsDraftBlockedForViewer with the
     * actor's manage capability and own staff flags over every occurrence of the event; fails closed.
     */
    public static function draftVisibleTo(int $actor, int $eventId, array $scope): bool
    {
        if ($actor <= 0 || $eventId <= 0) {
            return false;
        }
        $r = \Ork3::$Lib->eventplanning->IsDraftBlockedForViewer([
            'EventStatus' => (string) ($scope['status'] ?? ''),
            'CreatorId' => (int) ($scope['owner_player_id'] ?? 0),
            'MundaneId' => $actor,
            'CanManageEvent' => \Ork3::$Lib->eventplanning->CanManageEventDetail($actor, $eventId, 0, 'manage') ? 1 : 0,
            'StaffCaps' => (new \ApiDataEvents())->staff_caps($eventId, 0, $actor),
        ]);
        // Success() and an explicit Blocked=false is the only "visible" answer; anything else fails closed.
        return is_array($r) && (int) ($r['Status']['Status'] ?? 1) === 0 && array_key_exists('Blocked', $r) && $r['Blocked'] === false;
    }

    // ---- internals --------------------------------------------------------------------------------------------

    private static function allows(Context $ctx, int $eventId, array $scope): bool
    {
        if (self::isPublished($scope['status'] ?? null)) {
            return true;
        }
        $key = 'v:' . $eventId;
        $memo = self::memo($ctx);
        if (!array_key_exists($key, $memo)) {
            $memo[$key] = self::draftVisibleTo($ctx->actorId(), $eventId, $scope);
            self::remember($ctx, $key, $memo[$key]);
        }
        return $memo[$key];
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

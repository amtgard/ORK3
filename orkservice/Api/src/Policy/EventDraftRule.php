<?php

declare(strict_types=1);

namespace Ork\Api\Policy;

/**
 * The one draft rule of P2-28, without a Context: the single copy that EventCapPolicy and
 * the V2 EventVisibility support class both use (R-05). It only gathers the inputs of the website's own predicate,
 * EventPlanning::IsDraftBlockedForViewer, and never re-implements it.
 *
 * "Published" is exactly the list SQL predicate (\ApiDataEvents::PUBLISHED): status NULL or 'published'. Any other
 * value ('draft', '') is a draft.
 */
final class EventDraftRule
{
    public static function isPublished(?string $status): bool
    {
        return $status === null || $status === 'published';
    }

    /**
     * Whether $actor may see this DRAFT event. $scope is ApiFacts::event_scope / occurrence_scope of the event (status,
     * owner_player_id). Inputs: the actor's manage capability (event authority or staff `manage`) and their own staff
     * flags OR-ed over every occurrence of the event; the predicate itself accepts ORK admins and the creator. Fails closed.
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
}

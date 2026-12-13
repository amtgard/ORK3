<?php

declare(strict_types=1);

namespace Ork\Api\Policy\Policies;

use Ork\Api\Kernel\Request;
use Ork\Api\Policy\ActorPolicy;
use Ork\Api\Policy\Decision;
use Ork\Api\Policy\EventDraftRule;
use Ork\Api\Policy\PolicySupport;

/**
 * Authority over the target of an attendance write (same rule as AttendanceAuthority):
 * an existing row (`attendance`), else the first of `occurrence`, `event`, `park`,
 * `kingdom` that names a scope. An event scope takes edit authority on the event or a staff
 * entry with can_attendance (EventPlanning::CanManageEventDetail 'attendance').
 *
 * Draft rule (W-00.2, P3-04): a refusal on an event scope whose event is a DRAFT the actor may not see is 404, as
 * EventCapPolicy answers (EventDraftRule). Attendance staff of a draft occurrence are allowed, as before.
 */
final class AttendanceScopePolicy extends ActorPolicy
{
    public const NAME = 'attendance.scope';

    /** Declared arguments (checked by PolicyEngine; see plan 3.6). */
    public const ARGS = ['required' => [], 'optional' => ['attendance', 'occurrence', 'event', 'park', 'kingdom']];

    protected function authorize(int $actor, array $args, Request $request): Decision
    {
        $facts = PolicySupport::facts();
        $row = ['occurrence' => 0, 'event' => 0, 'park' => 0, 'kingdom' => 0];
        $rowDetail = 0;
        if (PolicySupport::id($args, 'attendance') > 0) {
            $a = $facts->attendance_scope(PolicySupport::id($args, 'attendance'));
            if ($a === null) {
                return Decision::notFound();
            }
            // A stored row is judged by its event, park or kingdom; its occurrence only feeds the staff check (narrower than v1, which accepts staff of any occurrence).
            $row = ['occurrence' => 0, 'event' => $a['event_id'], 'park' => $a['park_id'], 'kingdom' => $a['kingdom_id']];
            $rowDetail = $a['occurrence_id'];
        } else {
            foreach (array_keys($row) as $k) {
                $row[$k] = PolicySupport::id($args, $k);
            }
        }
        if ($row['occurrence'] > 0) {
            $o = $facts->occurrence_scope($row['occurrence']);
            if ($o === null) {
                return Decision::notFound();
            }
            return $this->eventScope($actor, $o['event_id'], $row['occurrence'], $o);
        }
        if ($row['event'] > 0) {
            $e = $facts->event_scope($row['event']);
            if ($e === null) {
                return Decision::notFound();
            }
            return $this->eventScope($actor, $row['event'], $rowDetail, $e);
        }
        if ($row['park'] > 0) {
            return $facts->park_scope($row['park']) === null
                ? Decision::notFound()
                : self::allowIf(PolicySupport::gate($actor, 'Park', $row['park'], 'edit'));
        }
        if ($row['kingdom'] > 0) {
            return $facts->kingdom_scope($row['kingdom']) === null
                ? Decision::notFound()
                : self::allowIf(PolicySupport::gate($actor, 'Kingdom', $row['kingdom'], 'edit'));
        }
        return Decision::notFound();
    }

    /** @param array $scope ApiFacts::event_scope / occurrence_scope of the event (status, owner_player_id) */
    private function eventScope(int $actor, int $eventId, int $occurrence, array $scope): Decision
    {
        if (
            PolicySupport::gate($actor, 'Event', $eventId, 'edit')
            || \Ork3::$Lib->eventplanning->CanManageEventDetail($actor, $eventId, $occurrence, 'attendance')
        ) {
            return Decision::allow();
        }
        if (!EventDraftRule::isPublished($scope['status'] ?? null) && !EventDraftRule::draftVisibleTo($actor, $eventId, $scope)) {
            return Decision::notFound();
        }
        return Decision::deny();
    }
}

<?php

declare(strict_types=1);

namespace Ork\Api\Policy\Policies;

use Ork\Api\Kernel\Request;
use Ork\Api\Policy\ActorPolicy;
use Ork\Api\Policy\Decision;
use Ork\Api\Policy\PolicySupport;
use Ork\Api\V2\Support\EventVisibility;

/**
 * EventPlanning::CanManageEventDetail for `cap` (manage|attendance|schedule|feast|create|edit) on `event`
 * and optional `occurrence`. With only an occurrence the event is the occurrence's own; when both are
 * given the occurrence must belong to the event, else 404. A refusal for an occurrence of a DRAFT event that the actor
 * may not see (Ork\Api\V2\Support\EventVisibility, the one draft rule of P2-28) is also 404, never 403.
 */
final class EventCapPolicy extends ActorPolicy
{
    public const NAME = 'event.cap';

    /** Declared arguments (checked by PolicyEngine; see plan 3.6). */
    public const ARGS = ['required' => ['cap'], 'optional' => ['event', 'occurrence'], 'enum' => ['cap' => ['manage', 'attendance', 'schedule', 'feast', 'create', 'edit']]];

    private const CAPS = ['manage', 'attendance', 'schedule', 'feast', 'create', 'edit'];

    protected function authorize(int $actor, array $args, Request $request): Decision
    {
        $cap = PolicySupport::str($args, 'cap');
        if (!in_array($cap, self::CAPS, true)) {
            return Decision::deny();
        }
        $facts = PolicySupport::facts();
        $event = PolicySupport::id($args, 'event');
        $occurrence = PolicySupport::id($args, 'occurrence');
        if ($occurrence > 0) {
            $scope = $facts->occurrence_scope($occurrence);
            if ($scope === null || ($event > 0 && $scope['event_id'] !== $event)) {
                return Decision::notFound();
            }
            $event = $scope['event_id'];
        } else {
            $scope = $event > 0 ? $facts->event_scope($event) : null;
            if ($scope === null) {
                return Decision::notFound();
            }
        }
        if (\Ork3::$Lib->eventplanning->CanManageEventDetail($actor, $event, $occurrence, $cap)) {
            return Decision::allow();
        }
        // P2-28 / R-05 fix round 1 (I3): a draft the actor may not see is refused like a missing row, so an unknown id, an
        // occurrence under the wrong event and a hidden draft all answer 404. Whoever may see the draft gets the 403.
        if (!EventVisibility::isPublished($scope['status'] ?? null) && !EventVisibility::draftVisibleTo($actor, $event, $scope)) {
            return Decision::notFound();
        }
        return Decision::deny();
    }
}

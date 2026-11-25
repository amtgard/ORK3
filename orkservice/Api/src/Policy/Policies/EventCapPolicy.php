<?php

declare(strict_types=1);

namespace Ork\Api\Policy\Policies;

use Ork\Api\Kernel\Request;
use Ork\Api\Policy\ActorPolicy;
use Ork\Api\Policy\Decision;
use Ork\Api\Policy\PolicySupport;

/**
 * EventPlanning::CanManageEventDetail for `cap` (manage|attendance|schedule|feast|create|edit) on `event`
 * and optional `occurrence`. With only an occurrence the event is the occurrence's own; when both are
 * given the occurrence must belong to the event, else 404.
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
            $o = $facts->occurrence_scope($occurrence);
            if ($o === null || ($event > 0 && $o['event_id'] !== $event)) {
                return Decision::notFound();
            }
            $event = $o['event_id'];
        } elseif ($event <= 0 || $facts->event_scope($event) === null) {
            return Decision::notFound();
        }
        return self::allowIf((bool)\Ork3::$Lib->eventplanning->CanManageEventDetail($actor, $event, $occurrence, $cap));
    }
}

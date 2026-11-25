<?php

declare(strict_types=1);

namespace Ork\Api\Policy\Policies;

/** AuthorizationGate::check on the event `id` with `role` (edit|create|admin). */
final class EventPolicy extends ScopeAuthorityPolicy
{
    public const NAME = 'event';

    protected function target(array $args): array
    {
        return ['Event', 'event_scope'];
    }
}

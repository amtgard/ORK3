<?php

declare(strict_types=1);

namespace Ork\Api\Policy\Policies;

/** AuthorizationGate::check on the event `id` with `role` (edit|create|admin). */
final class EventPolicy extends ScopeAuthorityPolicy
{
    public const NAME = 'event';

    /** Declared arguments (checked by PolicyEngine; see plan 3.6). */
    public const ARGS = ['required' => ['id'], 'optional' => ['role'], 'enum' => ['role' => ['edit', 'create', 'admin']]];

    protected function target(array $args): array
    {
        return ['Event', 'event_scope'];
    }
}

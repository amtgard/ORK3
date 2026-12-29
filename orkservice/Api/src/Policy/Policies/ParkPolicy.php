<?php

declare(strict_types=1);

namespace Ork\Api\Policy\Policies;

/** AuthorizationGate::check on the park `id` with `role` (edit|create|admin). */
final class ParkPolicy extends ScopeAuthorityPolicy
{
    public const NAME = 'park';

    /** Declared arguments (checked by PolicyEngine; see plan 3.6). */
    public const ARGS = ['required' => ['id'], 'optional' => ['role'], 'enum' => ['role' => ['edit', 'create', 'admin']]];

    protected function target(array $args): array
    {
        return ['Park', 'park_scope'];
    }
}

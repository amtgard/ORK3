<?php

declare(strict_types=1);

namespace Ork\Api\Policy\Policies;

/** AuthorizationGate::check on the unit `id` with `role` (edit|create|admin). */
final class UnitPolicy extends ScopeAuthorityPolicy
{
    public const NAME = 'unit';

    protected function target(array $args): array
    {
        return ['Unit', 'unit_scope'];
    }
}

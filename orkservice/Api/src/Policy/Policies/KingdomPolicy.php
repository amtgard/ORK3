<?php

declare(strict_types=1);

namespace Ork\Api\Policy\Policies;

/** AuthorizationGate::check on the kingdom `id` with `role` (edit|create|admin). */
final class KingdomPolicy extends ScopeAuthorityPolicy
{
    public const NAME = 'kingdom';

    protected function target(array $args): array
    {
        return ['Kingdom', 'kingdom_scope'];
    }
}

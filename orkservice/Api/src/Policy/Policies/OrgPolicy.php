<?php

declare(strict_types=1);

namespace Ork\Api\Policy\Policies;

use Ork\Api\Policy\PolicySupport;

/** The same check for routes where the scope type is a parameter: `type` (park|kingdom|event|unit|ork), `id`, `role`. `ork` is the global admin. */
final class OrgPolicy extends ScopeAuthorityPolicy
{
    public const NAME = 'org';

    /** Declared arguments (checked by PolicyEngine; see plan 3.6). */
    public const ARGS = ['required' => ['type', 'id'], 'optional' => ['role'], 'enum' => ['type' => ['park', 'kingdom', 'event', 'unit', 'ork'], 'role' => ['edit', 'create', 'admin']]];

    private const TYPES = [
        'park' => ['Park', 'park_scope'],
        'kingdom' => ['Kingdom', 'kingdom_scope'],
        'event' => ['Event', 'event_scope'],
        'unit' => ['Unit', 'unit_scope'],
        'ork' => ['ork', ''],
    ];

    protected function target(array $args): ?array
    {
        // A type that came from the request and is not listed is a denial, not an error.
        return self::TYPES[PolicySupport::str($args, 'type')] ?? null;
    }
}

<?php

declare(strict_types=1);

namespace Ork\Api\Policy\Policies;

use Ork\Api\Policy\PolicySupport;

/** The same check for routes where the scope type is a parameter: `type` (park|kingdom|event|unit|ork), `id`, `role`. `ork` is the global admin. */
final class OrgPolicy extends ScopeAuthorityPolicy
{
    public const NAME = 'org';

    private const TYPES = [
        'park' => ['Park', 'park_scope'],
        'kingdom' => ['Kingdom', 'kingdom_scope'],
        'event' => ['Event', 'event_scope'],
        'unit' => ['Unit', 'unit_scope'],
        'ork' => ['ork', ''],
    ];

    protected function target(array $args): array
    {
        $type = PolicySupport::str($args, 'type');
        if (!isset(self::TYPES[$type])) {
            throw new \LogicException('Policy org: unknown type ' . $type);
        }
        return self::TYPES[$type];
    }
}

<?php

declare(strict_types=1);

namespace Ork\Api\Kernel;

/**
 * Person-level routes (R-44, overview 6.4): `key` routes whose response exposes where and when named people
 * play, their awards, rosters or profiles. The author declares it with `x-ork-person-level` (the linter's OP-13
 * requires it on every route whose policy includes `key`) and the compiler emits `person_level`. The kernel
 * charges such a route at least cost 5 while the caller has no actor.
 *
 * Only routes whose policy tree includes `key` can be person-level. A `key` route that carries no `person_level`
 * flag (the linter prevents it) fails closed: it is treated as person-level.
 */
final class PersonLevel
{
    public function isPersonLevel(?array $route): bool
    {
        if ($route === null || !self::policyIncludesKey($route['policy'] ?? null)) {
            return false;
        }
        return ($route['person_level'] ?? true) !== false;
    }

    private static function policyIncludesKey(mixed $node): bool
    {
        if (!is_array($node)) {
            return false;
        }
        if (($node['name'] ?? null) === 'key') {
            return true;
        }
        foreach (['all', 'any'] as $combinator) {
            foreach ($node[$combinator] ?? [] as $child) {
                if (self::policyIncludesKey($child)) {
                    return true;
                }
            }
        }
        return false;
    }
}

<?php

declare(strict_types=1);

namespace Ork\Api\Kernel;

/**
 * Rules chosen by a path parameter. One path can serve several entity types (`/v2/banners/{owner_type}/{owner_id}`)
 * while each type keeps its own rule: `x-ork-policy`, and `x-ork-scope` when the scope differs too, are written as
 *
 *     ['by' => 'path.owner_type', 'when' => ['player' => <rule>, 'park' => <rule>, ...]]
 *
 * The Router resolves the rule for the requested type before anything else sees the route, so the scope check, the
 * policy engine and every other layer only ever meet a plain scope and a plain policy. A type with no rule is not a
 * route: 404. Any declaration that slipped past the Router unresolved is refused by ScopeCheck and by PolicyEngine.
 * The linter (OP-20) requires `by` to name a path parameter whose enum is exactly the `when` keys.
 */
final class RouteCases
{
    private const FIELDS = ['scope', 'policy'];

    public static function is(mixed $rule): bool
    {
        return is_array($rule) && array_key_exists('by', $rule);
    }

    /** The route with the rules of the requested type; null when a rule names no such type. */
    public static function resolve(array $op, array $params): ?array
    {
        foreach (self::FIELDS as $field) {
            $rule = $op[$field] ?? null;
            if (!self::is($rule)) {
                continue;
            }
            $type = $params[self::parameter($rule)] ?? null;
            if (!is_string($type) || !isset($rule['when'][$type])) {
                return null;
            }
            $op[$field] = $rule['when'][$type];
        }
        return $op;
    }

    /** The path parameter name a rule is chosen by (`path.owner_type` -> `owner_type`). */
    public static function parameter(array $rule): string
    {
        return is_string($rule['by']) && str_starts_with($rule['by'], 'path.') ? substr($rule['by'], 5) : '';
    }
}

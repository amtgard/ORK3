<?php

declare(strict_types=1);

namespace Ork\Api\Policy;

/**
 * Shared helpers for the policy classes: the authority gate, the request-scoped
 * ApiFacts instance and argument readers. No SQL: every fact comes from ApiFacts
 * or a named domain method.
 */
final class PolicySupport
{
    public const ROLES = ['edit', 'create', 'admin'];

    private static ?object $facts = null;

    /** The ApiFacts instance (rows are memoised for the life of the request). */
    public static function facts(): object
    {
        return self::$facts ??= new \ApiFacts();
    }

    /** Tests inject a fake; null forgets the instance (also used between tests). */
    public static function useFacts(?object $facts): void
    {
        self::$facts = $facts;
    }

    public static function gate(int $actor, string $type, int $id, string $role): bool
    {
        return (bool)\Ork3::$Lib->authorizationgate->check($actor, $type, $id, $role);
    }

    public static function isAdmin(int $actor): bool
    {
        return self::gate($actor, 'admin', 0, 'edit');
    }

    /** null: the account is gone. */
    public static function restricted(int $actor): ?bool
    {
        $state = self::facts()->account_state($actor);
        return $state === null ? null : (bool)$state['restricted_now'];
    }

    /** A resolved argument as a non-negative int (0 when absent or not numeric). */
    public static function id(array $args, string $name): int
    {
        $v = $args[$name] ?? null;
        if (is_int($v)) {
            return max(0, $v);
        }
        if (is_string($v) && ctype_digit($v) && strlen($v) <= 10) {
            return (int)$v;
        }
        return 0;
    }

    public static function str(array $args, string $name, string $default = ''): string
    {
        $v = $args[$name] ?? null;
        return is_string($v) ? $v : $default;
    }

    /** @param list<string> $allowed */
    public static function role(array $args, array $allowed = self::ROLES): string
    {
        $role = self::str($args, 'role', 'edit');
        if (!in_array($role, $allowed, true)) {
            throw new \LogicException('Policy argument role must be one of ' . implode('|', $allowed));
        }
        return $role;
    }

    /**
     * Authority of $role over a player's home scope (park first, which cascades to its
     * kingdom, then the kingdom; a player with neither falls to the global admin check).
     *
     * @param array{park_id:int,kingdom_id:int} $scope
     */
    public static function overHome(int $actor, array $scope, string $role): bool
    {
        if ($scope['park_id'] > 0 && self::gate($actor, 'Park', $scope['park_id'], $role)) {
            return true;
        }
        if ($scope['kingdom_id'] > 0 && self::gate($actor, 'Kingdom', $scope['kingdom_id'], $role)) {
            return true;
        }
        return $scope['park_id'] <= 0 && $scope['kingdom_id'] <= 0 && self::isAdmin($actor);
    }
}

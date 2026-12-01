<?php

declare(strict_types=1);

namespace Ork\Api\Auth;

/** Builds Principals and their effective scope set (overview 5.2). No I/O. */
final class PrincipalFactory
{
    public static function anonymous(): Principal
    {
        return new Principal(null, 0, 'none', null, []);
    }

    /**
     * Key-only principal. Effective scopes are the stored scopes restricted to the known list,
     * minus what the key's type may never hold, minus admin:* unless the key's owner is an admin
     * on this request (the owner losing admin drops the scope's effect).
     */
    public static function forKey(array $key, bool $ownerIsAdmin): Principal
    {
        return new Principal($key, 0, 'none', null, self::effectiveScopes($key, $ownerIsAdmin));
    }

    /** Same key and scopes, with an actor: $via is 'session' (Bearer) or 'service_key' (acts_as_owner). */
    public static function withActor(Principal $p, int $actorId, string $via, ?string $token): Principal
    {
        return new Principal($p->key, $actorId, $via, $token, $p->scopes);
    }

    /** @return list<string> */
    public static function effectiveScopes(array $key, bool $ownerIsAdmin): array
    {
        $stored = $key['scopes'] ?? [];
        if (is_string($stored)) {
            $decoded = json_decode($stored, true);
            $stored = is_array($decoded) ? $decoded : [];
        }
        $acting = !empty($key['acts_as_owner']);
        $publishable = ($key['key_type'] ?? '') === 'publishable';
        $out = [];
        foreach ($stored as $scope) {
            if (!is_string($scope) || !in_array($scope, Scopes::ALL, true)) {
                continue;
            }
            if ($publishable && in_array($scope, Scopes::PUBLISHABLE_FORBIDDEN, true)) {
                continue;
            }
            if ($acting && in_array($scope, Scopes::ACTS_AS_OWNER_FORBIDDEN, true)) {
                continue;
            }
            if (strncmp($scope, 'admin:', 6) === 0 && !$ownerIsAdmin) {
                continue;
            }
            $out[$scope] = true;
        }
        return array_keys($out);
    }

    public static function hasAdminScope(array $key): bool
    {
        $stored = $key['scopes'] ?? [];
        if (is_string($stored)) {
            $decoded = json_decode($stored, true);
            $stored = is_array($decoded) ? $decoded : [];
        }
        foreach ($stored as $scope) {
            if (is_string($scope) && strncmp($scope, 'admin:', 6) === 0) {
                return true;
            }
        }
        return false;
    }
}

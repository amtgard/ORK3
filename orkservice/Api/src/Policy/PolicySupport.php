<?php

declare(strict_types=1);

namespace Ork\Api\Policy;

/**
 * Shared helpers for the policy classes: the authority gate, the request-scoped
 * ApiFacts instance and argument readers. No SQL: every fact comes from ApiFacts
 * or a named domain method.
 *
 * Admin-only authority on writes (Phase 3 W-00.2, ruling P3-22, user decision U-P3-2). On a write (any method but
 * GET and HEAD, except the read-only operations listed in READ_ONLY_OPERATIONS), an allow that rests ONLY on the global-admin grant needs `admin:write` among the key's effective
 * scopes. PolicyEngine::enforce calls beginRequest() first on every request; when the request is a write, has an actor
 * who is a global admin, and the key lacks `admin:write`, the global-admin grant is MASKED for the rest of the request:
 *
 *   - gate() answers from ApiFacts::scoped_authority (HasAuthority without the admin short-circuit), isAdmin() is false;
 *   - `\Ork3::$Lib->authorization` is swapped for a subclass whose HasAuthority does the same, so every domain check a
 *     policy or the handler calls (CanManageEventDetail, Court/QualTest/Survey::canManage, BonusCredit predicates,
 *     HasUnitOfficerAuthority, IsDraftBlockedForViewer, a domain write that re-checks the token) judges the admin by
 *     their own grants only. A `domain` route and a domain check broader than its route's policy are covered too;
 *   - `\Ork3::$Lib->authorizationgate` is swapped the same way, so a handler that asks the gate directly (as
 *     `POST /me/authorization-checks` does) gets the answer the write would get.
 *
 * So the admin keeps exactly the authority of their real grants, nothing is threaded through call sites, and a new
 * policy cannot forget the rule. The mask lasts until the next beginRequest() (one request per PHP process in
 * production) or useFacts(null) (the per-request reset tests use). PolicyEngine answers 403 `insufficient_scope`
 * when the masked tree refuses and the unmasked one would allow. Reads are never masked (P2-28, RT-13).
 */
final class PolicySupport
{
    public const ROLES = ['edit', 'create', 'admin'];

    /** Methods that are reads for the admin-write rule; every other method is a write (as WriteAudit counts them). */
    public const READ_METHODS = ['GET', 'HEAD'];

    /** The scope that lets a global admin's grant act on a write (U-P3-2). */
    public const ADMIN_WRITE_SCOPE = 'admin:write';

    /**
     * Read-only operations sent with a write method: never masked, because U-P3-2 leaves reads unchanged (W-00.2
     * ruling on concern 1). Operation id => why it mutates nothing. A new entry is a deliberate, reviewed decision:
     * only a POST that changes no row (audit and usage rows aside), whose policy carries no authority of its own.
     * AdminMaskGuardTest checks every id is a compiled POST with such a policy and no idempotency.
     */
    public const READ_ONLY_OPERATIONS = [
        'createMyAuthorizationCheck' => 'POST /me/authorization-checks answers whether the caller holds a role; nothing is created',
        'queryReportsPopulation' => 'POST /reports/population/query runs a bounded read-only query (the body is too large for a query string)',
        'createReportsPopulationExport' => 'POST /reports/population/exports streams the same query as .xlsx from a temp file it deletes',
        'queryReportsAwards' => 'POST /reports/awards/query runs a bounded read-only query (the body is too large for a query string)',
    ];

    private static ?object $facts = null;

    /** Whether the global-admin grant is masked for the current request. */
    private static bool $adminMasked = false;

    /** The real `\Ork3::$Lib->authorization` and `->authorizationgate` while they are swapped out. */
    private static ?object $unmaskedAuthorization = null;
    private static ?object $unmaskedGate = null;

    /** The masking subclasses (built once; they hold no per-request state). */
    private static ?object $maskedAuthorization = null;
    private static ?object $maskedGate = null;

    /** A gate of our own, used only when the mask is on and the Lib had no gate to set aside. */
    private static ?object $realGate = null;

    /** The ApiFacts instance (rows are memoised for the life of the request). */
    public static function facts(): object
    {
        return self::$facts ??= new \ApiFacts();
    }

    /** Tests inject a fake; null forgets the instance and lifts the admin mask (the per-request reset). */
    public static function useFacts(?object $facts): void
    {
        self::$facts = $facts;
        if ($facts === null) {
            self::setMask(false);
        }
    }

    /**
     * Sets the admin mask for the request (U-P3-2). Called by PolicyEngine::enforce before anything is evaluated, so
     * every route (PolicyCheck) and every handler-time Context::authorize() is judged the same way.
     */
    public static function beginRequest(\Ork\Api\Auth\Principal $principal, \Ork\Api\Kernel\Request $request): void
    {
        self::setMask(
            !in_array($request->method, self::READ_METHODS, true)
            && !isset(self::READ_ONLY_OPERATIONS[(string)($request->route['id'] ?? '')])
            && $principal->hasActor()
            && !$principal->hasScope(self::ADMIN_WRITE_SCOPE)
            && self::globalAdmin($principal->actorId)
        );
    }

    /** Whether the current request runs with the global-admin grant masked. */
    public static function adminMasked(): bool
    {
        return self::$adminMasked;
    }

    /**
     * Runs $fn with the mask lifted and restores it after, so PolicyEngine can tell "refused" from "refused only
     * because the global-admin grant was masked" (403 insufficient_scope). @internal PolicyEngine only.
     *
     * @template T
     * @param callable():T $fn
     * @return T
     */
    public static function unmasked(callable $fn): mixed
    {
        $was = self::$adminMasked;
        self::setMask(false);
        try {
            return $fn();
        } finally {
            self::setMask($was);
        }
    }

    public static function gate(int $actor, string $type, int $id, string $role): bool
    {
        if (self::$adminMasked) {
            return self::scopedAuthority($actor, $type, $id, $role);
        }
        return (bool)\Ork3::$Lib->authorizationgate->check($actor, $type, $id, $role);
    }

    /**
     * While the mask is on, the masked instance for `Authorization` or `AuthorizationGate` (any letter case), so
     * Context::domain cannot hand a handler an unmasked one; null otherwise. @internal Context::domain.
     */
    public static function maskedDomain(string $class): ?object
    {
        if (!self::$adminMasked) {
            return null;
        }
        return match (strtolower(ltrim($class, '\\'))) {
            'authorization' => self::maskedAuthorization(),
            'authorizationgate' => self::maskedGate(),
            default => null,
        };
    }

    /** A global admin, unless the grant is masked for this request. */
    public static function isAdmin(int $actor): bool
    {
        return !self::$adminMasked && self::globalAdmin($actor);
    }

    /**
     * HasAuthority without the global-admin grant: the `admin` type is always false, any other type is the actor's own
     * grants and their cascade (ApiFacts::scoped_authority). @internal the masked gate and the masked Authorization.
     */
    public static function scopedAuthority(int $actor, string $type, int $id, string $role): bool
    {
        if ($type === 'admin') {
            return false;
        }
        return (bool)self::facts()->scoped_authority($actor, $type, $id, $role);
    }

    /**
     * The real global-admin answer, never masked: the Lib gate when no mask is on, the gate the mask set aside while it
     * is (so a mask left on by an earlier request in the same process cannot hide the admin from beginRequest).
     */
    private static function globalAdmin(int $actor): bool
    {
        if ($actor <= 0) {
            return false;
        }
        $gate = self::$adminMasked
            ? (self::$unmaskedGate ?? (self::$realGate ??= new \AuthorizationGate()))
            : \Ork3::$Lib->authorizationgate;
        return (bool)$gate->check($actor, 'admin', 0, 'edit');
    }

    private static function setMask(bool $on): void
    {
        if ($on === self::$adminMasked) {
            return;
        }
        $lib = \Ork3::$Lib ?? null;
        if ($on) {
            if (is_object($lib)) {
                if (isset($lib->authorization)) {
                    self::$unmaskedAuthorization = $lib->authorization;
                    $lib->authorization = self::maskedAuthorization();
                }
                if (isset($lib->authorizationgate)) {
                    self::$unmaskedGate = $lib->authorizationgate;
                    $lib->authorizationgate = self::maskedGate();
                }
            }
            self::$adminMasked = true;
            return;
        }
        // Put back only a slot that still holds our masked instance: whatever replaced it since stays.
        if (is_object($lib)) {
            if (self::$unmaskedAuthorization !== null && ($lib->authorization ?? null) === self::$maskedAuthorization) {
                $lib->authorization = self::$unmaskedAuthorization;
            }
            if (self::$unmaskedGate !== null && ($lib->authorizationgate ?? null) === self::$maskedGate) {
                $lib->authorizationgate = self::$unmaskedGate;
            }
        }
        self::$unmaskedAuthorization = null;
        self::$unmaskedGate = null;
        self::$adminMasked = false;
    }

    /** An Authorization whose HasAuthority ignores the global-admin grant; every other method is inherited unchanged. */
    private static function maskedAuthorization(): object
    {
        return self::$maskedAuthorization ??= new class () extends \Authorization {
            public function HasAuthority($mundane_id, $type, $id, $role, $visited = array())
            {
                return PolicySupport::scopedAuthority((int)$mundane_id, (string)$type, (int)$id, (string)$role);
            }
        };
    }

    /** An AuthorizationGate whose check ignores the global-admin grant. */
    private static function maskedGate(): object
    {
        return self::$maskedGate ??= new class () extends \AuthorizationGate {
            public function check(int $mundaneId, string $type, $id, ?string $role): bool
            {
                return PolicySupport::scopedAuthority($mundaneId, $type, (int)$id, (string)$role);
            }
        };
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

    /** The `role` argument, or '' when it is not one of $allowed (a request-derived value: the policy denies, never throws). @param list<string> $allowed */
    public static function role(array $args, array $allowed = self::ROLES): string
    {
        $role = self::str($args, 'role', 'edit');
        return in_array($role, $allowed, true) ? $role : '';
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

<?php

declare(strict_types=1);

namespace Ork\Api\Kernel;

use Ork\Api\Policy\PolicySupport;

final class Context
{
    /** The limiter the running kernel was built with (KernelFactory), for handlers that own a bucket (login). */
    private static ?\Ork\Api\RateLimit\Limiter $limiter = null;

    /** The semaphore, result cache and policy engine the running kernel was built with (KernelFactory). */
    private static ?\Ork\Api\RateLimit\Semaphore $semaphore = null;
    private static ?ResultCache $resultCache = null;
    private static ?\Ork\Api\Policy\PolicyEngine $engine = null;

    /** @var array<string,array> memoised officer answers per (actor, scope); one authority check per distinct home park */
    private array $officerMemo = [];
    private ?bool $admin = null;
    /** @var array<int,?array> player_scope rows, shared by tierFor and Present's rule facts */
    private array $playerScopes = [];

    public function __construct(public readonly Request $request, public readonly \Ork\Api\Auth\Principal $principal)
    {
    }

    /** Wired by KernelFactory::middleware; null in a kernel built by hand. */
    public static function useLimiter(?\Ork\Api\RateLimit\Limiter $limiter): void
    {
        self::$limiter = $limiter;
    }

    /** The kernel's rate limiter (same store as the middleware), so a handler's buckets share its state. */
    public function limiter(): \Ork\Api\RateLimit\Limiter
    {
        if (self::$limiter === null) {
            throw new \LogicException('no rate limiter is wired: build the kernel with KernelFactory');
        }
        return self::$limiter;
    }

    /** Wired by KernelFactory::middleware (same Store as the limiter, P2-01). */
    public static function useShared(?\Ork\Api\RateLimit\Semaphore $semaphore, ?ResultCache $resultCache, ?\Ork\Api\Policy\PolicyEngine $engine): void
    {
        self::$semaphore = $semaphore;
        self::$resultCache = $resultCache;
        self::$engine = $engine;
    }

    /** Site-wide concurrency slots for report and explorer routes: `$ctx->semaphore()->guard('report', Limits::REPORT_CONCURRENCY, fn () => ...)`. */
    public function semaphore(): \Ork\Api\RateLimit\Semaphore
    {
        return self::$semaphore ?? throw new \LogicException('no semaphore is wired: build the kernel with KernelFactory');
    }

    /** Server-side cache for viewer-independent report and admin results (P2-34). */
    public function resultCache(): ResultCache
    {
        return self::$resultCache ?? throw new \LogicException('no result cache is wired: build the kernel with KernelFactory');
    }

    /**
     * Runs a policy literal (the shape of `x-ork-policy`, e.g. ['name' => 'player.officer', 'player' => 'path.player_id',
     * 'role' => 'edit']) against this request, for a check that depends on the data (P2-01c). The engine checks the
     * literal against the policy's declared ARGS and refuses with a Problem: 401 actor_required with no actor, 403
     * (or 404 for a hidden row) otherwise. Returns only when the caller is allowed.
     */
    public function authorize(array $policy): void
    {
        $engine = self::$engine ?? new \Ork\Api\Policy\PolicyEngine(new \Ork\Api\Policy\PolicyRegistry());
        $engine->enforce($policy, $this->principal, $this->request);
    }

    public function actorId(): int
    {
        return $this->principal->actorId;
    }

    /** Session token to hand to domain methods; '' if none. */
    public function token(): string
    {
        return (string) ($this->principal->sessionToken ?? '');
    }

    /** new $class() for a system/lib/ork3 class. */
    public function domain(string $class): object
    {
        if ($class === '' || str_contains($class, '\\') || !class_exists($class)) {
            throw new \InvalidArgumentException('not a system/lib/ork3 class: ' . $class);
        }
        return new $class();
    }

    /** ApiFacts::player_scope for the player, memoised for the request. */
    public function playerScope(int $playerId): ?array
    {
        if (!array_key_exists($playerId, $this->playerScopes)) {
            $this->playerScopes[$playerId] = $playerId > 0 ? PolicySupport::facts()->player_scope($playerId) : null;
        }
        return $this->playerScopes[$playerId];
    }

    /**
     * Every Tier the principal holds for the subject, lower ones included (a set: self and officer never
     * imply each other; an admin's set holds all five), e.g. ['public','authenticated','self'].
     * Resolves a player's home park/kingdom through ApiFacts (F-20).
     */
    public function tierFor(Subject $subject): array
    {
        $actor = $this->principal->actorId;
        if ($actor <= 0) {
            return [Tier::PUBLIC];
        }
        $held = [Tier::PUBLIC => true, Tier::AUTHENTICATED => true];

        if ($this->isAdmin($actor)) {
            // G-17 (overview 6.2): the admin tier needs admin:read among the effective scopes, which a publishable
            // key never holds; without it an admin's authority is capped at officer.
            $all = [Tier::PUBLIC, Tier::AUTHENTICATED, Tier::SELF, Tier::OFFICER];
            return $this->principal->hasScope('admin:read') ? [...$all, Tier::ADMIN] : $all;
        }
        if ($subject->kind === 'player' && $subject->id === $actor) {
            $held[Tier::SELF] = true;
        }
        if ($this->isOfficer($actor, $subject)) {
            $held[Tier::OFFICER] = true;
        }
        $out = [];
        foreach ([Tier::PUBLIC, Tier::AUTHENTICATED, Tier::SELF, Tier::OFFICER] as $t) {
            if (isset($held[$t])) {
                $out[] = $t;
            }
        }
        return $out;
    }

    private function isAdmin(int $actor): bool
    {
        return $this->admin ??= PolicySupport::isAdmin($actor);
    }

    private function isOfficer(int $actor, Subject $subject): bool
    {
        switch ($subject->kind) {
            case 'player':
                $scope = $this->playerScope($subject->id);
                if ($scope === null) {
                    return false;
                }
                $memo = 'home:' . $scope['park_id'] . ':' . $scope['kingdom_id'];
                return $this->officerMemo[$memo] ??= PolicySupport::overHome($actor, $scope, 'edit');
            case 'park':
                $type = 'Park';
                break;
            case 'kingdom':
                $type = 'Kingdom';
                break;
            case 'event':
                $type = 'Event';
                break;
            case 'unit':
                $type = 'Unit';
                break;
            default:
                return false;
        }
        return $this->officerMemo[$type . ':' . $subject->id] ??= PolicySupport::gate($actor, $type, $subject->id, 'edit');
    }
}

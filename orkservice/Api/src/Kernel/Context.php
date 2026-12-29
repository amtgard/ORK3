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
    private static ?string $buildVersion = null;

    /** @var array<string,array> memoised officer answers per (actor, scope); one authority check per distinct home park */
    private array $officerMemo = [];
    private ?bool $holdsScopeGrant = null;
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

    /** Wired by KernelFactory::middleware (same Store as the limiter). */
    public static function useShared(?\Ork\Api\RateLimit\Semaphore $semaphore, ?ResultCache $resultCache, ?\Ork\Api\Policy\PolicyEngine $engine): void
    {
        self::$semaphore = $semaphore;
        self::$resultCache = $resultCache;
        self::$engine = $engine;
    }

    /** Tests: pins the build version that keys cached() results; null recomputes it from the generated tables. */
    public static function useBuildVersion(?string $version): void
    {
        self::$buildVersion = $version;
    }

    /**
     * Site-wide concurrency slots for report and explorer routes. Handlers use only
     * `$ctx->semaphore()->guard('report', Limits::REPORT_CONCURRENCY, fn () => ...)`, which answers 503 busy and always releases.
     */
    /** The wired semaphore for static helpers with no Context (UploadReader); null in a kernel built by hand. */
    public static function sharedSemaphore(): ?\Ork\Api\RateLimit\Semaphore
    {
        return self::$semaphore;
    }

    public function semaphore(): \Ork\Api\RateLimit\Semaphore
    {
        return self::$semaphore ?? throw new \LogicException('no semaphore is wired: build the kernel with KernelFactory');
    }

    private function resultCache(): ResultCache
    {
        return self::$resultCache ?? throw new \LogicException('no result cache is wired: build the kernel with KernelFactory');
    }

    /**
     * The one way a handler uses the server-side result cache. Returns the cached value for this
     * operation and these parameters, or runs $compute, stores its result and returns it.
     *
     * - The operation id comes from the matched route, never from the handler, so two operations cannot share a key.
     * - The key includes a build version (a hash of the generated route and schema tables), so a deploy that changes
     *   a result shape never serves the old cached shape.
     * - $ttl is clamped to 1..86400 seconds.
     * - $params must hold every request value that shapes the result (filters, ranges, ids), already validated.
     * - $compute receives no viewer and MUST NOT use $ctx->token() or $ctx->actorId(): the cached payload is shared by
     *   every caller and the Presenter applies the tiers to it afterwards.
     * - Cached data must be plain arrays and scalars (no objects, no invalid UTF-8): anything else is simply not cached.
     * - Run any `authorize()` check BEFORE calling this, so a hit never answers a caller the policy refuses.
     *
     * @param array<mixed> $params
     * @param callable():array<mixed> $compute
     * @return array<mixed>
     */
    public function cached(array $params, int $ttl, callable $compute): array
    {
        $opId = (string) ($this->request->route['id'] ?? '');
        if ($opId === '') {
            throw new \LogicException('cached() needs a matched route');
        }
        $cache = $this->resultCache();
        $key = $opId . '@' . self::buildVersion();
        $hit = $cache->get($key, $params);
        if ($hit !== null) {
            return $hit;
        }
        $data = $compute();
        $cache->set($key, $params, $data, max(1, min(86400, $ttl)));
        return $data;
    }

    private static function buildVersion(): string
    {
        if (self::$buildVersion === null) {
            $dir = dirname(__DIR__, 2) . '/generated/';
            $h = '';
            foreach (['routes.v2.php', 'schemas.v2.php'] as $f) {
                $h .= is_file($dir . $f) ? (string) sha1_file($dir . $f) : '-';
            }
            self::$buildVersion = substr(sha1($h), 0, 12);
        }
        return self::$buildVersion;
    }

    /**
     * Runs a policy literal (the shape of `x-ork-policy`) against this request, for a check that depends on the data. Returns only when the caller is allowed; the engine refuses with a Problem: 401 actor_required with
     * no actor, 403 for a refused actor, 404 for a missing row. Call it BEFORE `cached()`.
     *
     * A request-supplied id MUST be passed as a fact reference, so the engine reads the row and answers 404 for a
     * refused caller exactly as for a missing row (no existence oracle):
     *   $ctx->authorize(['name' => 'kingdom', 'id' => ['fact' => 'park', 'id' => 'query.park_id', 'field' => 'kingdom_id'], 'role' => 'edit']);
     * Never pass an id you resolved yourself as a literal: a refused caller would get 403 for a row that exists and
     * 404 for one that does not. When you cannot use a fact reference, pass `hidden: true`: every refusal (401, 403,
     * 404) is then answered 404 not_found.
     */
    public function authorize(array $policy, bool $hidden = false): void
    {
        $engine = self::$engine ?? throw new \LogicException('no policy engine is wired: build the kernel with KernelFactory');
        try {
            $engine->enforce($policy, $this->principal, $this->request);
        } catch (Problem $e) {
            if ($hidden) {
                throw new Problem(404, ErrorCodes::NOT_FOUND, ErrorCodes::TITLES[ErrorCodes::NOT_FOUND] ?? 'not found');
            }
            throw $e;
        }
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

    /** new $class() for a system/lib/ork3 class (the masked Authorization or AuthorizationGate on a masked write). */
    public function domain(string $class): object
    {
        if ($class === '' || str_contains($class, '\\') || !class_exists($class)) {
            throw new \InvalidArgumentException('not a system/lib/ork3 class: ' . $class);
        }
        // A write whose global-admin grant is masked gets the masked Authorization / AuthorizationGate, whose
        // own methods (AddAuthorization, RemoveAuthorization, check) would otherwise consult the grant through $this.
        return PolicySupport::maskedDomain($class) ?? new $class();
    }

    /** ApiFacts::player_scope for the player, memoised for the request. */
    /**
     * Reads the scope of every listed player not yet known to this context in one batch, so a collection
     * of N players costs one query instead of N. Same values as playerScope() per id; a facts object without
     * `player_scopes` (a test fake) is left to the per-id reads.
     *
     * @param int[] $playerIds
     */
    public function primePlayerScopes(array $playerIds): void
    {
        $missing = [];
        foreach ($playerIds as $id) {
            if ($id > 0 && !array_key_exists($id, $this->playerScopes)) {
                $missing[$id] = true;
            }
        }
        $facts = PolicySupport::facts();
        if (count($missing) < 2 || !method_exists($facts, 'player_scopes')) {
            return;
        }
        $ids = array_keys($missing);
        $scopes = $facts->player_scopes($ids);
        foreach ($ids as $id) {
            $this->playerScopes[$id] = $scopes[$id] ?? null;
        }
    }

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
     * Resolves a player's home park/kingdom through ApiFacts.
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
                // A page of players has many home parks and few kingdoms, so the kingdom is asked first.
                return ($scope['kingdom_id'] > 0 && $this->isOfficer($actor, Subject::kingdom($scope['kingdom_id'])))
                    || ($scope['park_id'] > 0 && $this->isOfficer($actor, Subject::park($scope['park_id'])));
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
        if (($type === 'Park' || $type === 'Kingdom') && !($this->holdsScopeGrant ??= PolicySupport::facts()->holds_scope_grant($actor))) {
            return false;
        }
        return $this->officerMemo[$type . ':' . $subject->id] ??= PolicySupport::gate($actor, $type, $subject->id, 'edit');
    }
}

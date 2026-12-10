<?php

declare(strict_types=1);

namespace Ork\Api\Kernel;

use Ork\Api\Kernel\Middleware\AuthFailGuard;
use Ork\Api\Kernel\Middleware\BearerAuth;
use Ork\Api\Kernel\Middleware\BodyCap;
use Ork\Api\Kernel\Middleware\BodyLimits;
use Ork\Api\Kernel\Middleware\CacheHeaders;
use Ork\Api\Kernel\Middleware\Cors;
use Ork\Api\Kernel\Middleware\CredentialsInQuery;
use Ork\Api\Kernel\Middleware\EndActorSession;
use Ork\Api\Kernel\Middleware\ErrorBoundary;
use Ork\Api\Kernel\Middleware\Idempotency;
use Ork\Api\Kernel\Middleware\IdempotencyReplay;
use Ork\Api\Kernel\Middleware\InputValidation;
use Ork\Api\Kernel\Middleware\KeyAuth;
use Ork\Api\Kernel\Middleware\PolicyCheck;
use Ork\Api\Kernel\Middleware\Preconditions;
use Ork\Api\Kernel\Middleware\Present;
use Ork\Api\Kernel\Middleware\RateLimit;
use Ork\Api\Kernel\Middleware\RequestId;
use Ork\Api\Kernel\Middleware\RouteMatch;
use Ork\Api\Kernel\Middleware\ScopeCheck;
use Ork\Api\Kernel\Middleware\SecurityHeaders;
use Ork\Api\Kernel\Middleware\UsageRecorder;
use Ork\Api\Kernel\Middleware\WriteAudit;
use Ork\Api\Policy\PolicyEngine;
use Ork\Api\Policy\PolicyRegistry;
use Ork\Api\RateLimit\ArrayStore;
use Ork\Api\RateLimit\Limiter;
use Ork\Api\RateLimit\MemcachedStore;
use Ork\Api\RateLimit\Semaphore;
use Ork\Api\RateLimit\Store;

/**
 * The only place that wires dependencies and assembles the middleware onion of plan 3.10.
 *
 * Overrides (tests): routes, schemas, store (rate-limit Store), handlerFactory, usage, audit, idempotency,
 * endActor (callable), limiter (Limiter), logger (callable fn(string): void), engine (PolicyEngine), keyAuthenticator, bearerAuthenticator.
 */
final class KernelFactory
{
    /** Plan 3.10, outer to inner (the handler is the Kernel terminal and is not in the list). */
    public const ORDER = [
        RequestId::class,
        UsageRecorder::class,
        WriteAudit::class,
        EndActorSession::class,
        SecurityHeaders::class,
        Cors::class,
        ErrorBoundary::class,
        CredentialsInQuery::class,
        BodyCap::class,
        RouteMatch::class,
        BodyLimits::class,
        AuthFailGuard::class,
        KeyAuth::class,
        BearerAuth::class,
        RateLimit::class,
        ScopeCheck::class,
        InputValidation::class,
        Preconditions::class,
        IdempotencyReplay::class,
        PolicyCheck::class,
        Idempotency::class,
        CacheHeaders::class,
        Present::class,
    ];

    /** @param array<string,mixed> $o overrides, see the class comment */
    public static function create(array $o = []): Kernel
    {
        $routes = $o['routes'] ?? self::loadTable('routes.v2.php');
        $schemas = $o['schemas'] ?? self::loadTable('schemas.v2.php');
        $handlerFactory = $o['handlerFactory'] ?? static function (array $handler): callable {
            [$class, $method] = $handler;
            return [new $class(), $method];
        };
        return new Kernel($routes, $schemas, self::middleware($routes, $schemas, $o), $handlerFactory);
    }

    /** @return Middleware[] outer to inner */
    public static function middleware(array $routes, array $schemas, array $o = []): array
    {
        $store = $o['store'] ?? self::defaultStore();
        // The limiter, semaphore and result cache log through one logger (override 'logger'; default error_log).
        $logger = $o['logger'] ?? static function (string $line): void {
            error_log($line);
        };
        $limiter = $o['limiter'] ?? new Limiter(
            $store,
            static fn (int $keyId): int => (new \ApiUsage())->calls_today($keyId),
            null,
            $logger
        );
        Context::useLimiter($limiter);
        $personLevel = new PersonLevel();
        // R-44 (overview 6.4): a person-level route costs 5 when the caller has no actor.
        $costFor = static function (Request $r, int $cost) use ($personLevel): int {
            $actor = $r->principal !== null && $r->principal->hasActor();
            return !$actor && $personLevel->isPersonLevel($r->route) ? max($cost, 5) : $cost;
        };
        $engine = $o['engine'] ?? new PolicyEngine(new PolicyRegistry());
        // R-00.2 (P2-01): the semaphore and result cache share the limiter's Store; handlers reach them through Context.
        Context::useShared(new Semaphore($store, \Closure::fromCallable($logger)), new ResultCache($store, \Closure::fromCallable($logger)), $engine);
        // CL-P3B: one Idempotency serves both places; IdempotencyReplay answers a completed record's retry before the policy.
        $idempotency = new Idempotency($o['idempotency'] ?? null);

        return [
            new RequestId(),
            new UsageRecorder($o['usage'] ?? null),
            new WriteAudit($o['audit'] ?? null),
            new EndActorSession($o['endActor'] ?? null),
            new SecurityHeaders(),
            new Cors(),
            new ErrorBoundary(),
            new CredentialsInQuery(),
            new BodyCap(),
            new RouteMatch($routes),
            new BodyLimits(),
            new AuthFailGuard($limiter),
            new KeyAuth($o['keyAuthenticator'] ?? null),
            new BearerAuth($o['bearerAuthenticator'] ?? null),
            new RateLimit($limiter, $costFor),
            new ScopeCheck(),
            new InputValidation(),
            new Preconditions(),
            new IdempotencyReplay($idempotency),
            new PolicyCheck($engine),
            $idempotency,
            new CacheHeaders(),
            new Present(new Presenter($schemas)),
        ];
    }

    private static function defaultStore(): Store
    {
        if (Env::name() === 'TEST') {
            return new ArrayStore();
        }
        return new MemcachedStore(\Ork3::$Lib->ghettocache->memcache);
    }

    /** @return array<mixed> */
    private static function loadTable(string $file): array
    {
        $path = dirname(__DIR__, 2) . '/generated/' . $file;
        if (!is_file($path)) {
            throw new \RuntimeException('compiled table missing: ' . $file . ' (run tools/api-spec/build.php)');
        }
        $table = require $path;
        if (!is_array($table)) {
            throw new \RuntimeException('compiled table is not an array: ' . $file);
        }
        return $table;
    }
}

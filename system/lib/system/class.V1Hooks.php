<?php

/**
 * Ordered hook registry for the v1 JSON endpoints (JsonServer bridge and
 * JSONService).
 *
 * A hook is any object that implements either or both of
 *
 *     before_dispatch(string $class, string $method): ?array
 *         Return a bridge error envelope to short-circuit the call, or null
 *         to let it continue. The first hook that returns an envelope wins;
 *         later hooks do not run.
 *
 *     after_dispatch(string $class, string $method, float $seconds, int $outcome): void
 *         Observe a finished call. $outcome is 200 for a successful envelope
 *         and 400 for a bridge or domain error (see outcomeOf()). Every hook
 *         runs, in registration order.
 *
 * Hooks run in registration order. A hook that throws is skipped and never
 * affects the v1 response (before: treated as "continue"; after: ignored).
 * The v1 wire format is frozen, so nothing here may change a response body
 * except an envelope a hook deliberately returns from before_dispatch.
 *
 * To add a hook, put it in its own file and add it to defaults() below, in
 * the position it must run. Ordering matters: a hook that resolves request
 * state (V-03 key check) must come before one that consumes it (usage
 * recording, which reads context('key_id')).
 */
class V1Hooks
{
    public const OK = 200;
    public const ERROR = 400;

    /** @var list<object>|null null until first use, then defaults() */
    private static ?array $hooks = null;

    /** @var array<string,mixed> */
    private static array $context = [];

    /**
     * The production hook list, in run order.
     *
     * @return list<object>
     */
    private static function defaults(): array
    {
        return [
            new V1KeyCheck(),
            new V1FrozenMethods(),
            new V1UsageHook(),
            new V1Deprecation(),
        ];
    }

    /** @return list<object> */
    public static function hooks(): array
    {
        if (self::$hooks === null) {
            self::$hooks = self::defaults();
        }
        return self::$hooks;
    }

    /** Append a hook after those already registered. */
    public static function register(object $hook): void
    {
        self::$hooks = [...self::hooks(), $hook];
    }

    /**
     * Replace the whole list (tests). Pass null to restore the defaults.
     *
     * @param list<object>|null $hooks
     */
    public static function setHooks(?array $hooks): void
    {
        self::$hooks = $hooks === null ? null : array_values($hooks);
    }

    /** Per-request state shared between hooks (e.g. 'key_id' set by a key check). */
    public static function setContext(string $key, mixed $value): void
    {
        self::$context[$key] = $value;
    }

    public static function context(string $key, mixed $default = null): mixed
    {
        return array_key_exists($key, self::$context) ? self::$context[$key] : $default;
    }

    public static function resetContext(): void
    {
        self::$context = [];
    }

    /**
     * Run before-dispatch hooks; returns the first envelope returned, else null.
     */
    public static function before(string $class, string $method): ?array
    {
        foreach (self::hooks() as $hook) {
            if (!method_exists($hook, 'before_dispatch')) {
                continue;
            }
            try {
                $envelope = $hook->before_dispatch($class, $method);
            } catch (Throwable $e) {
                continue;
            }
            if (is_array($envelope)) {
                return $envelope;
            }
        }
        return null;
    }

    /**
     * Run every after-dispatch hook, in order, swallowing failures.
     */
    public static function after(string $class, string $method, float $seconds, int $outcome): void
    {
        foreach (self::hooks() as $hook) {
            if (!method_exists($hook, 'after_dispatch')) {
                continue;
            }
            try {
                $hook->after_dispatch($class, $method, $seconds, $outcome);
            } catch (Throwable $e) {
                // Hooks must never cost a caller their response.
            }
        }
    }

    /**
     * Classify a finished bridge envelope: ERROR for a bridge error
     * (Code 2), a falsy or non-zero flat Status, a failing nested domain
     * Status, or a non-zero Code; OK otherwise. The flat success form
     * (Status 0) and the nested form (Status.Status 0) are successes, so
     * this does not read the bridge's inverted Code on flat results.
     */
    public static function outcomeOf(mixed $envelope): int
    {
        try {
            if (!is_array($envelope)) {
                return self::OK;
            }
            if (($envelope['Code'] ?? null) === Errors::CLASS_ERROR) {
                return self::ERROR;
            }
            $status = $envelope['Status'] ?? true;
            if (is_array($status)) {
                return !empty($status['Status']) ? self::ERROR : self::OK;
            }
            if ($status === false) {
                return self::ERROR;
            }
            if (is_int($status) || (is_string($status) && ctype_digit($status))) {
                return (int)$status !== 0 ? self::ERROR : self::OK;
            }
            return self::OK;
        } catch (Throwable $e) {
            return self::OK;
        }
    }
}

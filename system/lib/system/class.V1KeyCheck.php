<?php

/**
 * v1 honours in-app API keys when presented (API v2 Phase 5, V-03).
 *
 * Only an X-Ork-Key value that starts with `ork_` is looked at; anything else
 * (no header, or a legacy edge key) leaves the call exactly as it was. A
 * presented ork_ key is verified with ApiKey::verify_key:
 *
 *   valid            the key id goes into V1Hooks context 'key_id' (so the usage
 *                    hook attributes the call, a limited one included) and the
 *                    key's per-minute limit is applied, in the same bucket the
 *                    v2 API uses;
 *   not valid        HTTP 401 and a bridge error envelope, ClassCode 7
 *                    'Invalid API key' (unknown, malformed, wrong secret,
 *                    pending, revoked, suspended and expired alike, so the
 *                    response does not say which);
 *   over the limit   HTTP 429 and ClassCode 8 'API key rate limit exceeded'.
 *
 * A refusal puts its HTTP status in V1Hooks context 'http_status', so usage
 * rows count it as a 401 or a 429.
 *
 * The envelope also carries Success=false and Detail so a JSONService caller
 * (which echoes the envelope as is) gets its usual error shape. The raw key is
 * never logged, stored or put into the hook context. If verification itself
 * fails (database or cache down) the call continues as an unkeyed call.
 */
class V1KeyCheck
{
    public const HEADER_PREFIX = 'ork_';
    public const CLASS_CODE_INVALID = 7;
    public const CLASS_CODE_LIMITED = 8;
    public const MESSAGE_INVALID = 'Invalid API key';
    public const MESSAGE_LIMITED = 'API key rate limit exceeded';

    /** @var callable|null fn(string): ?array */
    private $verify;
    /** @var object|null Ork\Api\RateLimit\Limiter */
    private $limiter;
    private static ?object $sharedLimiter = null;

    public function __construct(?callable $verify = null, ?object $limiter = null)
    {
        $this->verify = $verify;
        $this->limiter = $limiter;
    }

    public function before_dispatch(string $class, string $method): ?array
    {
        V1Hooks::setContext('key_id', 0);
        V1Hooks::setContext('http_status', 0);
        $presented = trim((string)($_SERVER['HTTP_X_ORK_KEY'] ?? ''));
        if (strncmp($presented, self::HEADER_PREFIX, strlen(self::HEADER_PREFIX)) !== 0) {
            return null;
        }
        $key = $this->verify($presented);
        if ($key === null || (string)($key['state'] ?? '') !== 'active') {
            return $this->refuse(401, self::CLASS_CODE_INVALID, self::MESSAGE_INVALID);
        }
        $id = (int)($key['api_key_id'] ?? 0);
        if ($id <= 0) {
            return $this->refuse(401, self::CLASS_CODE_INVALID, self::MESSAGE_INVALID);
        }
        // A valid key's calls are its own, the limited ones included (as on v2).
        V1Hooks::setContext('key_id', $id);
        $retry = $this->overLimit($key, $id);
        if ($retry !== null) {
            return $this->refuse(429, self::CLASS_CODE_LIMITED, self::MESSAGE_LIMITED, $retry);
        }
        try {
            (new ApiKey())->touch_last_used($id, substr((string)($_SERVER['HTTP_X_ORK_CLIENT'] ?? ''), 0, 40));
        } catch (Throwable $e) {
            // last-used is bookkeeping only
        }
        return null;
    }

    /** Valid key record, or null when the key is not valid. Throws when verification is unavailable. */
    private function verify(string $presented): ?array
    {
        if ($this->verify !== null) {
            return ($this->verify)($presented);
        }
        return (new ApiKey())->verify_key($presented);
    }

    /** Seconds until the window resets when the key is over its per-minute limit, else null. Fails open. */
    private function overLimit(array $key, int $id): ?int
    {
        try {
            $limiter = $this->limiter();
            $type = (string)($key['key_type'] ?? 'publishable');
            $defaults = \Ork\Api\RateLimit\Limits::forKeyType($type);
            $perMinute = (int)($key['rate_per_minute'] ?? 0) ?: $defaults['minute'];
            $hit = $limiter->hitMinute('key', (string)$id, $perMinute, 1);
            return $hit['allowed'] ? null : max(1, (int)$hit['reset']);
        } catch (Throwable $e) {
            return null;
        }
    }

    private function limiter(): object
    {
        if ($this->limiter !== null) {
            return $this->limiter;
        }
        if (self::$sharedLimiter === null) {
            require_once dirname(__DIR__, 3) . '/orkservice/Api/autoload.php';
            $store = \Ork\Api\Kernel\Env::name() === 'TEST'
                ? new \Ork\Api\RateLimit\ArrayStore()
                : new \Ork\Api\RateLimit\MemcachedStore(\Ork3::$Lib->ghettocache->memcache);
            self::$sharedLimiter = new \Ork\Api\RateLimit\Limiter($store);
        }
        return self::$sharedLimiter;
    }

    /** Forget the shared limiter (tests). */
    public static function resetLimiter(): void
    {
        self::$sharedLimiter = null;
    }

    private function refuse(int $http, int $classCode, string $message, ?int $retryAfter = null): array
    {
        // The usage hook records the real status (401 or 429), not the generic 400.
        V1Hooks::setContext('http_status', $http);
        try {
            if (!headers_sent()) {
                http_response_code($http);
                if ($retryAfter !== null) {
                    header('Retry-After: ' . $retryAfter);
                }
            }
        } catch (Throwable $e) {
            // the envelope is still the answer
        }
        return [
            'Result' => null,
            'Status' => false,
            'Code' => Errors::CLASS_ERROR,
            'ClassCode' => $classCode,
            'ErrorMessage' => $message,
            'Trace' => null,
            'Success' => false,
            'Detail' => $message,
        ];
    }
}

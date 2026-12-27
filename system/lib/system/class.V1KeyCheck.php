<?php

/**
 * v1 honours in-app API keys when presented (API v2 Phase 5, V-03).
 *
 * Only an X-Ork-Key value that starts with `ork_` is looked at; anything else
 * (no header, or a legacy edge key) leaves the call exactly as it was. A
 * presented ork_ key is verified with ApiKey::verify_key:
 *
 *   valid            the key id goes into V1Hooks context 'key_id' (so the usage
 *                    hook attributes the call, a limited one included) and v2's
 *                    limits are applied (Limiter::enforce, H-13 F-3): the key-wide
 *                    minute bucket the v2 API shares, the per-address sub-limits
 *                    of a publishable key, and the daily quota;
 *   not valid        HTTP 401 and a bridge error envelope, ClassCode 7
 *                    'Invalid API key' (unknown, malformed, wrong secret,
 *                    pending, revoked, suspended and expired alike, and a
 *                    call from outside the key's IP allow-list, from an
 *                    origin it does not allow, or with a secret key in a
 *                    browser, so the response does not say which);
 *   over a limit     HTTP 429 and ClassCode 8 'API key rate limit exceeded'.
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
        // H-13 F-3: the key's IP allow-list holds on v1 too (refused like any invalid key, so v1 is no validity oracle).
        if (!self::ipAllowed($key, (string)($_SERVER['REMOTE_ADDR'] ?? ''))) {
            return $this->refuse(401, self::CLASS_CODE_INVALID, self::MESSAGE_INVALID);
        }
        if (!self::originAllowed($key, $id)) {
            return $this->refuse(401, self::CLASS_CODE_INVALID, self::MESSAGE_INVALID);
        }
        // A valid key's calls are its own, the limited ones included (as on v2).
        V1Hooks::setContext('key_id', $id);
        $retry = $this->overLimit($key);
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

    /**
     * Seconds to wait when a limit refuses the call, else null. The same limits as v2 (`Limiter::enforce`, H-13 F-3): the
     * key-wide minute bucket v2 shares, the per-address sub-limits inside a publishable key (with the refund, so one
     * address cannot drain the shared bucket) and the key's daily quota. Fails open.
     */
    private function overLimit(array $key): ?int
    {
        try {
            $this->limiter()->enforce(
                \Ork\Api\Auth\PrincipalFactory::forKey($key, false),
                (string)($_SERVER['REMOTE_ADDR'] ?? '')
            );
            return null;
        } catch (\Ork\Api\Kernel\Problem $p) {
            if ($p->status !== 429) {
                return null;
            }
            return max(1, (int)($p->headers['Retry-After'] ?? 60));
        } catch (Throwable $e) {
            return null;
        }
    }

    /** The key's IP allow-list (as KeyAuthenticator::checkIp): empty allows any address, an unreadable list none. */
    private static function ipAllowed(array $key, string $ip): bool
    {
        $ranges = $key['allowed_ips'] ?? [];
        if (is_string($ranges)) {
            $ranges = json_decode($ranges, true);
        }
        if (!is_array($ranges)) {
            return false;
        }
        if ($ranges === []) {
            return true;
        }
        self::loadApi();
        foreach ($ranges as $cidr) {
            if (is_string($cidr) && \Ork\Api\Auth\KeyAuthenticator::ipInCidr($ip, $cidr)) {
                return true;
            }
        }
        return false;
    }

    /** The key's origin rules, the ones v2 applies; a refusal is recorded as there. */
    private static function originAllowed(array $key, int $keyId): bool
    {
        $origin = trim((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
        self::loadApi();
        $event = \Ork\Api\Auth\OriginMatcher::refusal($key, $origin);
        if ($event === null) {
            return true;
        }
        try {
            (new ApiAudit())->write_event($event, [
                'api_key_id' => $keyId, 'operation' => 'v1', 'status' => 401,
                'ip' => (string)($_SERVER['REMOTE_ADDR'] ?? ''), 'detail' => ['origin' => substr($origin, 0, 190)],
            ]);
        } catch (Throwable $e) {
            // auditing never changes the decision
        }
        return false;
    }

    private static function loadApi(): void
    {
        require_once dirname(__DIR__, 3) . '/orkservice/Api/autoload.php';
    }

    private function limiter(): object
    {
        self::loadApi();
        if ($this->limiter !== null) {
            return $this->limiter;
        }
        if (self::$sharedLimiter === null) {
            $store = \Ork\Api\Kernel\Env::name() === 'TEST'
                ? new \Ork\Api\RateLimit\ArrayStore()
                : new \Ork\Api\RateLimit\MemcachedStore(\Ork3::$Lib->ghettocache->memcache);
            self::$sharedLimiter = new \Ork\Api\RateLimit\Limiter(
                $store,
                static fn (int $keyId): int => (new \ApiUsage())->calls_today($keyId)
            );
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

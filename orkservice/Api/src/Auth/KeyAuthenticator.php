<?php

declare(strict_types=1);

namespace Ork\Api\Auth;

use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;

/**
 * Resolves X-Ork-Key into a key-only Principal (overview 5.1, 5.2). Domain access goes through
 * injectable callables so the DB-free suite can drive every branch; the defaults call the
 * system/lib/ork3 domain classes lazily (a request never loads them unless it presents a key).
 */
final class KeyAuthenticator
{
    public const CHALLENGE = 'X-Ork-Key';

    /** @var callable fn(): bool */
    private $pepperOk;
    /** @var callable fn(string): ?array */
    private $verify;
    /** @var callable fn(int $id, string $client): void */
    private $touch;
    /** @var callable fn(int $ownerId): ?array  ApiFacts::account_state (fresh read) */
    private $accountState;
    /** @var callable fn(int $ownerId): bool */
    private $isAdmin;
    /** @var callable fn(string $event, array $fields): void */
    private $audit;

    public function __construct(
        ?callable $pepperOk = null,
        ?callable $verify = null,
        ?callable $touch = null,
        ?callable $accountState = null,
        ?callable $isAdmin = null,
        ?callable $audit = null
    ) {
        $this->pepperOk = $pepperOk ?? static fn (): bool => \ApiKey::pepper_ok();
        $this->verify = $verify ?? static fn (string $k): ?array => (new \ApiKey())->verify_key($k);
        $this->touch = $touch ?? static function (int $id, string $client): void {
            (new \ApiKey())->touch_last_used($id, $client);
        };
        // A new ApiFacts per call: it memoises, and restriction must be read live (R-30).
        $this->accountState = $accountState ?? static fn (int $id): ?array => (new \ApiFacts())->account_state($id);
        $this->isAdmin = $isAdmin ?? static fn (int $id): bool => $id > 0
            && (new \AuthorizationGate())->check($id, AUTH_ADMIN, 0, AUTH_CREATE);
        $this->audit = $audit ?? static function (string $event, array $fields): void {
            (new \ApiAudit())->write_event($event, $fields);
        };
    }

    /** @throws Problem */
    public function authenticate(Request $request): Principal
    {
        $presented = trim((string) ($request->headers['x-ork-key'] ?? ''));
        if ($presented === '') {
            return PrincipalFactory::anonymous();
        }
        if (!($this->pepperOk)()) {
            throw new Problem(503, ErrorCodes::UNAVAILABLE, 'key pepper not configured', 'The service is temporarily unavailable.');
        }
        $key = ($this->verify)($presented);
        if ($key === null) {
            throw $this->refuse(401, ErrorCodes::INVALID_KEY, 'The API key is not valid.');
        }
        switch ((string) ($key['state'] ?? '')) {
            case 'active':
                break;
            case 'revoked':
                throw $this->refuse(401, ErrorCodes::KEY_REVOKED, 'The API key has been revoked.');
            case 'expired':
                throw $this->refuse(401, ErrorCodes::KEY_EXPIRED, 'The API key has expired.');
            case 'suspended':
                throw new Problem(403, ErrorCodes::KEY_SUSPENDED, 'key suspended', 'The API key is suspended.');
            default:
                // pending or unknown: never usable
                throw $this->refuse(401, ErrorCodes::INVALID_KEY, 'The API key is not valid.');
        }
        $keyId = (int) ($key['api_key_id'] ?? 0);

        if (!empty($key['acts_as_owner'])) {
            $this->checkActingInvariants($request, $key, $keyId);
        }
        $this->checkOrigin($request, $key, $keyId);
        $this->checkIp($request, $key);

        // Owner state is read (fresh, every request) only where 5.2 makes it matter: an acting key
        // is the owner's standing credential, and admin:* and idp:integration need an owner who is
        // still an admin and not restricted (R-30, Phase 3 gate F-1). Any other key does not depend
        // on its owner's account state.
        $owner = (int) ($key['owner_mundane_id'] ?? 0);
        $acting = !empty($key['acts_as_owner']);
        $hasAdminScope = PrincipalFactory::hasAdminScope($key);
        $ownerIsAdmin = false;
        if ($acting || $hasAdminScope) {
            $state = $owner > 0 ? ($this->accountState)($owner) : null;
            if ($state === null || !empty($state['restricted_now'])) {
                throw new Problem(403, ErrorCodes::ACCOUNT_RESTRICTED, 'key owner restricted', 'The key owner\'s account is restricted.');
            }
            $ownerIsAdmin = $hasAdminScope && ($this->isAdmin)($owner);
        }

        // Phase 3 gate F-4: a respondent route (RouteMatch runs first) leaves no minute-precise last_used_at or client label on
        // the key row, which would date a player's answering; every other route records the key's use.
        if (($request->route['audit'] ?? null) !== 'respondent') {
            ($this->touch)($keyId, substr((string) ($request->headers['x-ork-client'] ?? ''), 0, 40));
        }
        return PrincipalFactory::forKey($key, $ownerIsAdmin);
    }

    private function checkOrigin(Request $request, array $key, int $keyId): void
    {
        $origin = trim((string) ($request->headers['origin'] ?? ''));
        if ($origin === '') {
            return;
        }
        if (($key['key_type'] ?? '') !== 'publishable') {
            // A server credential in a browser: refuse and flag it so the key can be rotated.
            $this->writeAudit('key.secret_in_browser', $request, $keyId, ['origin' => substr($origin, 0, 190)]);
            throw new Problem(403, ErrorCodes::ORIGIN_NOT_ALLOWED, 'secret key in browser', 'A secret key must not be used from a browser.');
        }
        $allowed = OriginMatcher::allowList($key);
        if ($allowed !== [] && !OriginMatcher::matches($origin, $allowed)) {
            $this->writeAudit('origin.denied', $request, $keyId, ['origin' => substr($origin, 0, 190)]);
            throw new Problem(403, ErrorCodes::ORIGIN_NOT_ALLOWED, 'origin not allowed', 'This origin may not use the API key.');
        }
    }

    /**
     * Overview 5.2 (D11): an acting key is secret, has a non-empty, readable IP allow-list and an
     * expiry no more than 365 days out.
     * The domain enforces this when the key is written; a row that breaks it anyway (a hand edit,
     * a bad migration, a corrupt allow-list) is refused here too, as if it were not a key, and
     * recorded so it can be found and fixed (F-30 G-09). Checked before the owner's state is read.
     */
    private function checkActingInvariants(Request $request, array $key, int $keyId): void
    {
        $reasons = [];
        if (($key['key_type'] ?? '') !== 'secret') {
            $reasons[] = 'not_secret';
        }
        $ranges = self::allowedIps($key);
        if ($ranges === null || $ranges === [] || in_array(\ApiKey::DENY_ALL_RANGE, $ranges, true)) {
            $reasons[] = 'no_allowed_ips';
        }
        $expires = $key['expires_at'] ?? null;
        $at = is_string($expires) && trim($expires) !== '' ? strtotime($expires . ' UTC') : false;
        if ($at === false || $at <= 0) {
            $reasons[] = 'no_expiry';
        } elseif ($at > time() + \ApiKey::ACTING_MAX_DAYS * 86400) {
            $reasons[] = 'expiry_too_far';
        }
        if ($reasons === []) {
            return;
        }
        $this->writeAudit('key.acting_invalid', $request, $keyId, ['reasons' => $reasons], 401);
        throw $this->refuse(401, ErrorCodes::INVALID_KEY, 'The API key is not valid.');
    }

    /**
     * The key's IP allow-list: a list (empty means any address), or null when the stored value
     * cannot be read, which callers treat as deny-all.
     *
     * @return array<mixed>|null
     */
    private static function allowedIps(array $key): ?array
    {
        $ranges = $key['allowed_ips'] ?? [];
        if (is_string($ranges)) {
            $ranges = json_decode($ranges, true);
        }
        return is_array($ranges) ? $ranges : null;
    }

    private function checkIp(Request $request, array $key): void
    {
        $ranges = self::allowedIps($key);
        if ($ranges === null) {
            // An allow-list that cannot be read denies every address, never none.
            throw new Problem(403, ErrorCodes::IP_NOT_ALLOWED, 'ip not allowed', 'This address may not use the API key.');
        }
        if ($ranges === []) {
            return;
        }
        foreach ($ranges as $cidr) {
            if (is_string($cidr) && self::ipInCidr($request->clientIp, $cidr)) {
                return;
            }
        }
        throw new Problem(403, ErrorCodes::IP_NOT_ALLOWED, 'ip not allowed', 'This address may not use the API key.');
    }

    /** IPv4 and IPv6 CIDR (a bare address is a /32 or /128). Malformed input never matches. */
    public static function ipInCidr(string $ip, string $cidr): bool
    {
        $parts = explode('/', trim($cidr), 2);
        $addr = @inet_pton($ip);
        $net = @inet_pton($parts[0]);
        if ($addr === false || $net === false || strlen($addr) !== strlen($net)) {
            // an IPv4-mapped IPv6 client address against an IPv4 range
            if ($addr !== false && $net !== false && strlen($addr) === 16 && strlen($net) === 4
                && strncmp($addr, "\0\0\0\0\0\0\0\0\0\0\xff\xff", 12) === 0) {
                $addr = substr($addr, 12);
            } else {
                return false;
            }
        }
        $bits = strlen($net) * 8;
        if (count($parts) === 2) {
            if ($parts[1] === '' || !ctype_digit($parts[1])) {
                return false;
            }
            $prefix = (int) $parts[1];
            if ($prefix > $bits) {
                return false;
            }
        } else {
            $prefix = $bits;
        }
        $full = intdiv($prefix, 8);
        if ($full > 0 && substr($addr, 0, $full) !== substr($net, 0, $full)) {
            return false;
        }
        $rest = $prefix % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;
        return (ord($addr[$full]) & $mask) === (ord($net[$full]) & $mask);
    }

    private function refuse(int $status, string $code, string $detail): Problem
    {
        return new Problem($status, $code, $code, $detail, [], ['WWW-Authenticate' => self::CHALLENGE]);
    }

    private function writeAudit(string $event, Request $request, int $keyId, array $detail, int $status = 403): void
    {
        try {
            ($this->audit)($event, [
                'api_key_id' => $keyId,
                'request_id' => $request->requestId,
                'ip' => $request->clientIp,
                'operation' => $request->method . ' ' . $request->redactedPath(),
                'status' => $status,
                'detail' => $detail,
            ]);
        } catch (\Throwable $e) {
            // auditing never changes the decision
        }
    }
}

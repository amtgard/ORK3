<?php

declare(strict_types=1);

namespace Ork\Api\Auth;

use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;

/**
 * Resolves the acting player: a Bearer session token, or the owner of an acts_as_owner key
 * through an ephemeral actor session (overview 5.2, 5.3). Domain access is injectable.
 */
final class BearerAuthenticator
{
    public const CHALLENGE = 'Bearer';

    /** @var callable fn(string $token): int */
    private $authorize;
    /** @var callable fn(int $playerId): ?array */
    private $accountState;
    /** @var callable fn(string $token): ?array  ApiFacts::session_meta */
    private $sessionMeta;
    /** @var callable fn(array $key): string  ApiActorSession::begin_actor_session */
    private $beginActor;
    /** @var callable fn(string $token): void */
    private $endActor;
    /** @var callable fn(): int  ORK_API_SESSION_MAX_AGE_DAYS */
    private $maxAgeDays;
    /** @var callable fn(): int */
    private $now;

    public function __construct(
        ?callable $authorize = null,
        ?callable $accountState = null,
        ?callable $sessionMeta = null,
        ?callable $beginActor = null,
        ?callable $endActor = null,
        ?callable $maxAgeDays = null,
        ?callable $now = null
    ) {
        $this->authorize = $authorize ?? static fn (string $t): int => (int) \Ork3::$Lib->authorization->IsAuthorized($t);
        $this->accountState = $accountState ?? static fn (int $id): ?array => (new \ApiFacts())->account_state($id);
        $this->sessionMeta = $sessionMeta ?? static fn (string $t): ?array => (new \ApiFacts())->session_meta($t);
        // One ApiActorSession instance for begin and end: its shutdown hook ends what a crash leaves.
        $actor = null;
        $this->beginActor = $beginActor ?? static function (array $key) use (&$actor): string {
            $actor ??= new \ApiActorSession();
            return $actor->begin_actor_session($key);
        };
        $this->endActor = $endActor ?? static function (string $token): void {
            (new \ApiActorSession())->end_actor_session($token);
        };
        $this->maxAgeDays = $maxAgeDays ?? static fn (): int => defined('ORK_API_SESSION_MAX_AGE_DAYS') ? (int) ORK_API_SESSION_MAX_AGE_DAYS : 180;
        $this->now = $now ?? static fn (): int => time();
    }

    /** The raw Authorization header value, or '' when absent. */
    public static function presented(Request $request): bool
    {
        return trim((string) ($request->headers['authorization'] ?? '')) !== '';
    }

    /**
     * @param Principal $keyPrincipal the key-only principal set by KeyAuth
     * @throws Problem
     */
    public function authenticate(Request $request, Principal $keyPrincipal): Principal
    {
        $header = trim((string) ($request->headers['authorization'] ?? ''));
        $acting = $keyPrincipal->hasKey() && !empty($keyPrincipal->key['acts_as_owner']);

        if ($header === '') {
            return $acting ? $this->actAsOwner($keyPrincipal) : $keyPrincipal;
        }
        if (!$keyPrincipal->hasKey()) {
            throw new Problem(401, ErrorCodes::KEY_REQUIRED, 'key required', 'A Bearer token needs an X-Ork-Key header.', [], ['WWW-Authenticate' => KeyAuthenticator::CHALLENGE]);
        }
        if ($acting) {
            throw new Problem(400, ErrorCodes::BAD_REQUEST, 'bearer with acting key', 'A key that acts as its owner cannot be combined with a Bearer token.');
        }

        if (!preg_match('/^Bearer ([0-9a-f]{32})$/i', $header, $m) || !preg_match('/^[0-9a-f]{32}$/', $m[1])) {
            throw $this->invalidToken();
        }
        $token = $m[1];
        $actorId = ($this->authorize)($token);
        if ($actorId <= 0) {
            throw $this->invalidToken();
        }
        $state = ($this->accountState)($actorId);
        if ($state === null || !empty($state['restricted_now'])) {
            throw new Problem(403, ErrorCodes::ACCOUNT_RESTRICTED, 'account restricted', 'The account is restricted.');
        }
        $days = ($this->maxAgeDays)();
        if ($days > 0) {
            $meta = ($this->sessionMeta)($token);
            $created = $meta === null ? false : strtotime((string) $meta['created']);
            if ($created === false || $created < ($this->now)() - $days * 86400) {
                throw new Problem(401, ErrorCodes::TOKEN_EXPIRED, 'token expired', 'The session is too old; sign in again.', [], ['WWW-Authenticate' => self::CHALLENGE]);
            }
        }
        return PrincipalFactory::withActor($keyPrincipal, $actorId, 'session', $token);
    }

    /** Ends an actor session begun by authenticate(); idempotent. */
    public function endActorSession(string $token): void
    {
        if ($token !== '') {
            ($this->endActor)($token);
        }
    }

    private function actAsOwner(Principal $p): Principal
    {
        $token = ($this->beginActor)($p->key);
        if ($token === '') {
            // KeyAuth already refused a restricted owner; this is a failure to write the session.
            throw new Problem(503, ErrorCodes::UNAVAILABLE, 'actor session unavailable', 'The service is temporarily unavailable.');
        }
        return PrincipalFactory::withActor($p, (int) $p->key['owner_mundane_id'], 'service_key', $token);
    }

    private function invalidToken(): Problem
    {
        return new Problem(401, ErrorCodes::INVALID_TOKEN, 'invalid token', 'The Bearer token is not valid.', [], ['WWW-Authenticate' => self::CHALLENGE]);
    }
}

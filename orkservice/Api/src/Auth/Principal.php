<?php

declare(strict_types=1);

namespace Ork\Api\Auth;

final class Principal
{
    /**
     * @param array|null $key ork_api_key row or null
     * @param int $actorId 0 = no actor
     * @param string $actorVia 'none' | 'session' | 'service_key'
     * @param array $scopes effective scopes after overview 5.2 rules
     */
    public function __construct(
        public readonly ?array $key,
        public readonly int $actorId,
        public readonly string $actorVia,
        public readonly ?string $sessionToken,
        public readonly array $scopes
    ) {
    }

    public function hasKey(): bool
    {
        return $this->key !== null;
    }

    public function hasActor(): bool
    {
        return $this->actorId > 0;
    }

    public function hasScope(string $scope): bool
    {
        // `public` is implicit: every principal holds it (overview 5.4).
        return $scope === 'public' || in_array($scope, $this->scopes, true);
    }

    /** 0 when there is no key. */
    public function keyId(): int
    {
        return $this->key === null ? 0 : (int) ($this->key['api_key_id'] ?? 0);
    }
}

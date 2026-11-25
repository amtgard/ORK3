<?php

declare(strict_types=1);

namespace Ork\Api\Kernel;

/**
 * Decides, from the compiled route entry alone, whether a route is person-level (R-44, overview 6.4:
 * person-level `key` routes cost 5 when there is no actor). The route table has no flag for it, so a
 * route is person-level when any of these holds:
 *   1. its path names a player (a `player_id` path parameter);
 *   2. its policy tree takes a `player` argument (self, self_or_officer, player.officer, key with player);
 *   3. its response schema carries a named player visibility rule (`player.given_name`, `player.surname`,
 *      `player.email`), so a list of players is covered although its path names none.
 * This is a static approximation of "the response subject is a player" (WriteAudit uses the runtime
 * Subject instead). Memoised per operation id.
 */
final class PersonLevel
{
    /** @var array<string,bool> */
    private array $memo = [];

    public function __construct(private readonly array $schemas)
    {
    }

    public function isPersonLevel(?array $route): bool
    {
        if ($route === null) {
            return false;
        }
        $id = (string) ($route['id'] ?? '');
        if ($id !== '' && isset($this->memo[$id])) {
            return $this->memo[$id];
        }
        $result = isset($route['params']['properties']['player_id'])
            || $this->policyHasPlayer($route['policy'] ?? null)
            || $this->schemaHasPlayerRule((string) ($route['response']['schema'] ?? ''));
        if ($id !== '') {
            $this->memo[$id] = $result;
        }
        return $result;
    }

    private function policyHasPlayer(mixed $node): bool
    {
        if (!is_array($node)) {
            return false;
        }
        if (array_key_exists('player', $node)) {
            return true;
        }
        foreach (['all', 'any'] as $combinator) {
            foreach ($node[$combinator] ?? [] as $child) {
                if ($this->policyHasPlayer($child)) {
                    return true;
                }
            }
        }
        return false;
    }

    private function schemaHasPlayerRule(string $schema): bool
    {
        return $schema !== '' && isset($this->schemas[$schema]) && $this->nodeHasPlayerRule($this->schemas[$schema], 0);
    }

    private function nodeHasPlayerRule(array $node, int $depth): bool
    {
        if ($depth > 12) {
            return false;
        }
        if (is_string($node['visibility'] ?? null) && strncmp($node['visibility'], 'player.', 7) === 0) {
            return true;
        }
        foreach ($node['properties'] ?? [] as $child) {
            if (is_array($child) && $this->nodeHasPlayerRule($child, $depth + 1)) {
                return true;
            }
        }
        return is_array($node['items'] ?? null) && $this->nodeHasPlayerRule($node['items'], $depth + 1);
    }
}

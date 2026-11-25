<?php

declare(strict_types=1);

namespace Ork\Api\Policy\Policies;

use Ork\Api\Kernel\Request;
use Ork\Api\Policy\ActorPolicy;
use Ork\Api\Policy\Decision;
use Ork\Api\Policy\PolicySupport;

/** The actor is player `player`; when `player` is a fact reference, another player's row is 404. */
final class SelfPolicy extends ActorPolicy
{
    public const NAME = 'self';

    /** Declared arguments (checked by PolicyEngine; see plan 3.6). */
    public const ARGS = ['required' => ['player'], 'optional' => []];

    protected function authorize(int $actor, array $args, Request $request): Decision
    {
        $player = PolicySupport::id($args, 'player');
        if ($player <= 0) {
            return Decision::notFound();
        }
        if ($actor === $player) {
            return Decision::allow();
        }
        // "Own row" rules (the player came from a fact reference) answer 404 for someone else's row.
        return in_array('player', $args['_facts'] ?? [], true) ? Decision::notFound() : Decision::deny();
    }
}

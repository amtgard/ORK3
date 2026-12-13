<?php

declare(strict_types=1);

namespace Ork\Api\Policy\Policies;

use Ork\Api\Kernel\Request;
use Ork\Api\Policy\ActorPolicy;
use Ork\Api\Policy\Decision;
use Ork\Api\Policy\PolicySupport;

/** The actor is player `player`; when `player` is a parentless fact reference, another player's row is 404 (PolicyEngine). */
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
        // "Own row" rules (the player came from a parentless fact) answer 404 for someone else's row (PolicyEngine).
        return self::allowIf($actor === $player);
    }
}

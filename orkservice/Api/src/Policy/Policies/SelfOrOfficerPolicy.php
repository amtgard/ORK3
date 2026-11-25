<?php

declare(strict_types=1);

namespace Ork\Api\Policy\Policies;

use Ork\Api\Kernel\Request;
use Ork\Api\Policy\ActorPolicy;
use Ork\Api\Policy\Decision;
use Ork\Api\Policy\PolicySupport;

/** The actor is `player`, or has edit authority over the player's home park or kingdom, or is ORK admin. */
final class SelfOrOfficerPolicy extends ActorPolicy
{
    public const NAME = 'self_or_officer';

    /** Declared arguments (checked by PolicyEngine; see plan 3.6). */
    public const ARGS = ['required' => ['player'], 'optional' => []];

    protected function authorize(int $actor, array $args, Request $request): Decision
    {
        $player = PolicySupport::id($args, 'player');
        $scope = $player > 0 ? PolicySupport::facts()->player_scope($player) : null;
        if ($scope === null) {
            return Decision::notFound();
        }
        return self::allowIf($actor === $player || PolicySupport::overHome($actor, $scope, 'edit'));
    }
}

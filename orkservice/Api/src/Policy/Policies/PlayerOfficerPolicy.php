<?php

declare(strict_types=1);

namespace Ork\Api\Policy\Policies;

use Ork\Api\Kernel\Request;
use Ork\Api\Policy\ActorPolicy;
use Ork\Api\Policy\Decision;
use Ork\Api\Policy\PolicySupport;

/** Park-level authority of `role` (edit|create) over the player's home park; cascades to kingdom and admin. */
final class PlayerOfficerPolicy extends ActorPolicy
{
    public const NAME = 'player.officer';

    /** Declared arguments (checked by PolicyEngine; see plan 3.6). */
    public const ARGS = ['required' => ['player'], 'optional' => ['role'], 'enum' => ['role' => ['edit', 'create']]];

    protected function authorize(int $actor, array $args, Request $request): Decision
    {
        $player = PolicySupport::id($args, 'player');
        $role = PolicySupport::role($args, ['edit', 'create']);
        if ($role === '') {
            return Decision::deny();
        }
        $scope = $player > 0 ? PolicySupport::facts()->player_scope($player) : null;
        if ($scope === null) {
            return Decision::notFound();
        }
        return self::allowIf(PolicySupport::overHome($actor, $scope, $role));
    }
}

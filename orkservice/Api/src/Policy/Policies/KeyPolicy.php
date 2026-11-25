<?php

declare(strict_types=1);

namespace Ork\Api\Policy\Policies;

use Ork\Api\Auth\Principal;
use Ork\Api\Kernel\Request;
use Ork\Api\Policy\Decision;
use Ork\Api\Policy\Policy;
use Ork\Api\Policy\PolicySupport;

/**
 * Any valid app key, no actor needed. When the arguments name a player (`player`), a
 * restricted player is 404 where the website hides that player from logged-out
 * visitors (overview 6.2). The one exception is the player themself or an officer of
 * the player's home scope, who is signed in and may see the profile on the site.
 */
final class KeyPolicy implements Policy
{
    public const NAME = 'key';

    public function decide(Principal $principal, array $args, Request $request): Decision
    {
        if (!$principal->hasKey()) {
            return Decision::unauthenticated('key_required');
        }
        if (!array_key_exists('player', $args)) {
            return Decision::allow();
        }
        $player = PolicySupport::id($args, 'player');
        $scope = $player > 0 ? PolicySupport::facts()->player_scope($player) : null;
        if ($scope === null) {
            return Decision::notFound();
        }
        if (!$scope['restricted']) {
            return Decision::allow();
        }
        $actor = $principal->actorId;
        if ($actor > 0 && PolicySupport::restricted($actor) === false
            && ($actor === $player || PolicySupport::overHome($actor, $scope, 'edit'))) {
            return Decision::allow();
        }
        return Decision::notFound();
    }
}

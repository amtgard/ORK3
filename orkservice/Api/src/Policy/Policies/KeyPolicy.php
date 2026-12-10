<?php

declare(strict_types=1);

namespace Ork\Api\Policy\Policies;

use Ork\Api\Auth\Principal;
use Ork\Api\Kernel\Request;
use Ork\Api\Policy\Decision;
use Ork\Api\Policy\Policy;
use Ork\Api\Policy\PolicySupport;

/**
 * Any valid app key, no actor needed. The website hides nothing about a restricted player except
 * the given name, surname, email and name search, so `key` does not hide the profile: field
 * visibility is the presenter's named rules (player.given_name, player.surname, player.email).
 * When `player` is named it must exist (404).
 */
final class KeyPolicy implements Policy
{
    public const NAME = 'key';

    /** Declared arguments (checked by PolicyEngine; see plan 3.6). */
    public const ARGS = ['required' => [], 'optional' => ['player']];

    public function decide(Principal $principal, array $args, Request $request): Decision
    {
        if (!$principal->hasKey()) {
            return Decision::unauthenticated('key_required');
        }
        if (!array_key_exists('player', $args)) {
            return Decision::allow();
        }
        $player = PolicySupport::id($args, 'player');
        return $player > 0 && PolicySupport::facts()->player_scope($player) !== null ? Decision::allow() : Decision::notFound();
    }
}

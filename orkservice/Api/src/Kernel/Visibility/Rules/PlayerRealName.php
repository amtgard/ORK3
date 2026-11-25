<?php

declare(strict_types=1);

namespace Ork\Api\Kernel\Visibility\Rules;

use Ork\Api\Kernel\Tier;

/**
 * Named rule 'player.real_name': may the viewer see a player's real (given/surname) name?
 *
 * Self, officer and admin viewers always may. Anyone else may when the player's scope
 * facts allow it (show_given or show_surname) and the player is not restricted.
 */
final class PlayerRealName
{
    public const NAME = 'player.real_name';

    /** @param string[] $viewerTiers @param array<string,mixed> $ruleFacts */
    public static function allows(array $viewerTiers, array $ruleFacts): bool
    {
        if (array_intersect([Tier::SELF, Tier::OFFICER, Tier::ADMIN], $viewerTiers) !== []) {
            return true;
        }
        if (!empty($ruleFacts['restricted'])) {
            return false;
        }
        return !empty($ruleFacts['show_given']) || !empty($ruleFacts['show_surname']);
    }
}

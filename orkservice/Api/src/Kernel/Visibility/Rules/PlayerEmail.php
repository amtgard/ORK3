<?php

declare(strict_types=1);

namespace Ork\Api\Kernel\Visibility\Rules;

use Ork\Api\Kernel\Tier;

/**
 * Named rule 'player.email': may the viewer see a player's email address?
 *
 * Self, officer and admin viewers always may. An authenticated viewer may when the
 * player's scope facts set show_email and the player is neither restricted nor a Legend
 * (website parity: no public mailto on a memorial, Playernew_index.tpl:143). Anonymous
 * viewers never may.
 */
final class PlayerEmail
{
    public const NAME = 'player.email';

    /** @param string[] $viewerTiers @param array<string,mixed> $ruleFacts */
    public static function allows(array $viewerTiers, array $ruleFacts): bool
    {
        if (array_intersect([Tier::SELF, Tier::OFFICER, Tier::ADMIN], $viewerTiers) !== []) {
            return true;
        }
        if (!in_array(Tier::AUTHENTICATED, $viewerTiers, true) || !empty($ruleFacts['restricted']) || !empty($ruleFacts['is_legend'])) {
            return false;
        }
        return !empty($ruleFacts['show_email']);
    }
}

<?php

declare(strict_types=1);

namespace Ork\Api\Kernel\Visibility\Rules;

use Ork\Api\Kernel\Tier;

/**
 * Named rules 'player.given_name' and 'player.surname': may the viewer see a player's
 * real given name / surname? The two opt-ins are independent.
 *
 * Self, officer and admin always may. Anyone else must be authenticated (website parity:
 * a login is required), the player must not be restricted, and the player must have opted
 * in to that specific name (show_given / show_surname).
 */
final class PlayerRealName
{
    public const GIVEN = 'player.given_name';
    public const SURNAME = 'player.surname';

    /** @param string[] $viewerTiers @param array<string,mixed> $ruleFacts */
    public static function given(array $viewerTiers, array $ruleFacts): bool
    {
        return self::allows($viewerTiers, $ruleFacts, 'show_given');
    }

    /** @param string[] $viewerTiers @param array<string,mixed> $ruleFacts */
    public static function surname(array $viewerTiers, array $ruleFacts): bool
    {
        return self::allows($viewerTiers, $ruleFacts, 'show_surname');
    }

    private static function allows(array $viewerTiers, array $ruleFacts, string $optIn): bool
    {
        if (array_intersect([Tier::SELF, Tier::OFFICER, Tier::ADMIN], $viewerTiers) !== []) {
            return true;
        }
        if (!in_array(Tier::AUTHENTICATED, $viewerTiers, true) || !empty($ruleFacts['restricted'])) {
            return false;
        }
        return !empty($ruleFacts[$optIn]);
    }
}

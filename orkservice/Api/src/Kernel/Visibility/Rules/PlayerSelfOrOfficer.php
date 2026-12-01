<?php

declare(strict_types=1);

namespace Ork\Api\Kernel\Visibility\Rules;

use Ork\Api\Kernel\Tier;

/**
 * Named rule 'player.self_or_officer': visible to the player themself, to an officer with
 * authority over the player's home park or kingdom, and to an admin. The tier set already
 * encodes those three facts (Context::tierFor); nobody else sees the field.
 */
final class PlayerSelfOrOfficer
{
    public const NAME = 'player.self_or_officer';

    /** @param string[] $viewerTiers @param array<string,mixed> $ruleFacts */
    public static function allows(array $viewerTiers, array $ruleFacts): bool
    {
        return array_intersect([Tier::SELF, Tier::OFFICER, Tier::ADMIN], $viewerTiers) !== [];
    }
}

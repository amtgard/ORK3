<?php

declare(strict_types=1);

namespace Ork\Api\V2\Support;

/**
 * The one allow-list of `Officer.role` values (wave 2A review, ruling J-2), shared by the kingdom and park officer
 * lists and, later, the officer directory. The domain's office names map to the five API values; any other office
 * name is dropped, so a role outside the schema enum can never be emitted.
 */
final class OfficerRoles
{
    private const ROLES = ['Monarch' => 'monarch', 'Regent' => 'regent', 'Prime Minister' => 'prime_minister', 'Champion' => 'champion', 'GMR' => 'gmr'];

    /** The API role for a domain office name, or null when the office is not one of the five. */
    public static function map(mixed $officerRole): ?string
    {
        return self::ROLES[(string) $officerRole] ?? null;
    }
}

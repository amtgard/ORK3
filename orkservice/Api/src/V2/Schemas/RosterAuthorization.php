<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * One authorization grant in an org's authorization roster (GET /v2/reports/rosters/authorizations). Attributes only.
 * Only officers with edit authority over the org reach the route. Each row is evaluated against its holder (P2-16):
 * real names are officer tier over that holder's home park or kingdom. The username is never mapped (P2-22).
 */
#[OA\Schema(
    schema: 'RosterAuthorization',
    description: 'A grant held over the org: the role, the holder and the office it backs, if any.',
    required: ['authorization_id', 'role', 'player_id', 'persona', 'officer_role'],
    properties: [
        new OA\Property(property: 'authorization_id', type: 'integer', format: 'int64', description: 'Grant id.', example: 77, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'role', type: 'string', enum: ['edit', 'create', 'admin'], description: 'The role granted over the org.', example: 'edit', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', description: 'Player id of the holder.', example: 12, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'persona', type: 'string', description: 'Persona of the holder.', example: 'Bob the Bold', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'officer_role', type: ['string', 'null'], enum: ['monarch', 'regent', 'prime_minister', 'champion', 'gmr', null], description: 'The office this grant backs; null for a grant that is not an office.', example: 'monarch', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'given_name', type: ['string', 'null'], description: 'Real given name. Officer over the holder\'s home park or kingdom, or admin.', example: 'Robert', x: ['ork-visibility' => 'officer']),
        new OA\Property(property: 'surname', type: ['string', 'null'], description: 'Real surname. Officer over the holder\'s home park or kingdom, or admin.', example: 'Smith', x: ['ork-visibility' => 'officer']),
    ]
)]
final class RosterAuthorization
{
}

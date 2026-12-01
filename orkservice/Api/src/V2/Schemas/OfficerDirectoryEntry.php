<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * One held office in the officer directory (GET /v2/reports/officer-directory). Attributes only. Office, org and
 * persona are public; the real names and the email are admin only (the website shows them only to ORK admins;
 * the admin tier needs `admin:read` among the key's effective scopes, P2-09). The username is never mapped.
 */
#[OA\Schema(
    schema: 'OfficerDirectoryEntry',
    description: 'An office held at a kingdom seat or a park, and its holder. Real names and email are for admins only.',
    required: ['org_type', 'kingdom_id', 'kingdom_name', 'park_id', 'park_name', 'role', 'player_id', 'persona'],
    properties: [
        new OA\Property(property: 'org_type', type: 'string', enum: ['kingdom', 'park'], description: 'Whether the office is a kingdom seat or a park office.', example: 'park', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_id', type: 'integer', format: 'int64', description: 'The kingdom (or principality) of the office; for a park office, the park\'s kingdom.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_name', type: 'string', description: 'Name of that kingdom.', example: 'Rising Winds', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_id', type: ['integer', 'null'], format: 'int64', description: 'The park of a park office; null for a kingdom seat.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_name', type: ['string', 'null'], description: 'Name of that park; null for a kingdom seat.', example: 'Dragonspire', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'role', type: 'string', enum: ['monarch', 'regent', 'prime_minister', 'champion', 'gmr'], description: 'The office held.', example: 'monarch', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', description: 'Player id of the officer.', example: 12, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'persona', type: 'string', description: 'Officer persona.', example: 'Bob the Bold', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'given_name', type: ['string', 'null'], description: 'Real given name. Admin only.', example: 'Robert', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'surname', type: ['string', 'null'], description: 'Real surname. Admin only.', example: 'Smith', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'email', type: ['string', 'null'], description: 'Email address. Admin only.', example: 'bob@example.org', x: ['ork-visibility' => 'admin']),
    ]
)]
final class OfficerDirectoryEntry
{
}

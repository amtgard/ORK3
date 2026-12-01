<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'PlayerOfficerRole',
    description: 'An office a player holds (GET /v2/players/{player_id}/officer-roles).',
    required: [],
    properties: [
        new OA\Property(property: 'role', type: 'string', description: 'Office name as the website shows it.', example: 'Monarch', x: ['ork-visibility' => 'player.self_or_officer']),
        new OA\Property(property: 'entity_type', type: 'string', description: 'Kind of unit: a park title (e.g. Park), Principality or Kingdom.', example: 'Park', x: ['ork-visibility' => 'player.self_or_officer']),
        new OA\Property(property: 'entity_name', type: ['string', 'null'], description: 'Name of the park or kingdom.', example: 'Mists of Avalon', x: ['ork-visibility' => 'player.self_or_officer']),
    ]
)]
final class PlayerOfficerRole
{
}

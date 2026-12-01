<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'PlayerBeltlineLink',
    description: 'A peer or associate relationship on a beltline (inside PlayerBeltline): the other player, the title and the date.',
    required: [],
    properties: [
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', description: 'The other player.', example: 44, x: ['ork-visibility' => 'player.self_or_officer']),
        new OA\Property(property: 'persona', type: 'string', description: 'Persona of the other player.', example: 'Sir Reeve', x: ['ork-visibility' => 'player.self_or_officer']),
        new OA\Property(property: 'title_name', type: 'string', description: 'Title of the relationship (Squire, Page, ...).', example: 'Squire', x: ['ork-visibility' => 'player.self_or_officer']),
        new OA\Property(property: 'peerage', type: 'string', enum: ['none','knight','squire','man_at_arms','page','lords_page','master','paragon','apprentice','kingdom_level_award'], description: 'Peerage of the title.', example: 'squire', x: ['ork-visibility' => 'player.self_or_officer']),
        new OA\Property(property: 'date', type: ['string', 'null'], format: 'date', description: 'Date it began; null when unknown.', example: '2025-04-01', x: ['ork-visibility' => 'player.self_or_officer']),
    ]
)]
final class PlayerBeltlineLink
{
}

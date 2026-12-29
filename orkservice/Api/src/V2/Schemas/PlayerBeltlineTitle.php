<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'PlayerBeltlineTitle',
    description: 'A title or peerage a player holds, for the beltline (inside PlayerBeltline).',
    required: [],
    properties: [
        new OA\Property(property: 'title_name', type: 'string', description: 'Name of the title.', example: 'Knight of the Flame', x: ['ork-visibility' => 'player.self_or_officer']),
        new OA\Property(property: 'officer_role', type: 'string', enum: ['none','kingdom','park','principality','bod','other_officer'], description: 'Office the title marks, or none.', example: 'none', x: ['ork-visibility' => 'player.self_or_officer']),
        new OA\Property(property: 'peerage', type: 'string', enum: ['none','knight','squire','man_at_arms','page','lords_page','master','paragon','apprentice','kingdom_level_award'], description: 'Peerage of the title.', example: 'knight', x: ['ork-visibility' => 'player.self_or_officer']),
        new OA\Property(property: 'is_title', type: 'boolean', description: 'True when it is a title.', example: true, x: ['ork-visibility' => 'player.self_or_officer']),
    ]
)]
final class PlayerBeltlineTitle
{
}

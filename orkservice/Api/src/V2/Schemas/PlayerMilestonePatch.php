<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Body of PATCH /v2/players/{player_id}/milestones/{milestone_id} (W-01.3). Attributes only. PATCH merge semantics:
 * an absent property is left unchanged; none can be cleared.
 */
#[OA\Schema(
    schema: 'PlayerMilestonePatch',
    description: 'Changes to a custom milestone; absent properties are left unchanged.',
    additionalProperties: false,
    example: ['description' => 'Ran my first quest as a reeve'],
    properties: [
        new OA\Property(property: 'description', type: 'string', description: 'What happened (plain text, checked for offensive words).', minLength: 1, maxLength: 500, example: 'Ran my first quest as a reeve'),
        new OA\Property(property: 'milestone_date', type: 'string', format: 'date', description: 'When it happened.', example: '2024-05-18'),
        new OA\Property(property: 'icon', type: 'string', description: 'A FontAwesome icon class (`fa-…`).', pattern: '^fa-[a-z0-9-]+$', maxLength: 50, example: 'fa-dragon'),
    ]
)]
final class PlayerMilestonePatch
{
}

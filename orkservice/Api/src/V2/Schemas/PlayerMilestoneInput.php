<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of POST /v2/players/{player_id}/milestones (W-01.3). Attributes only. */
#[OA\Schema(
    schema: 'PlayerMilestoneInput',
    description: 'A new custom milestone on your profile timeline.',
    required: ['description', 'milestone_date'],
    additionalProperties: false,
    example: ['description' => 'Ran my first quest', 'milestone_date' => '2024-05-18', 'icon' => 'fa-dragon'],
    properties: [
        new OA\Property(property: 'description', type: 'string', description: 'What happened (plain text, checked for offensive words).', minLength: 1, maxLength: 500),
        new OA\Property(property: 'milestone_date', type: 'string', format: 'date', description: 'When it happened.'),
        new OA\Property(property: 'icon', type: 'string', description: 'A FontAwesome icon class (`fa-…`); `fa-star` when left out.', pattern: '^fa-[a-z0-9-]+$', maxLength: 50, default: 'fa-star'),
    ]
)]
final class PlayerMilestoneInput
{
}

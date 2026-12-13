<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'PlayerMilestone',
    description: 'One milestone on a player\'s timeline (GET /v2/players/{player_id}/milestones): a first sign-in, a knighthood, a title, an office or a custom entry.',
    required: ['type', 'date', 'icon', 'description', 'milestone_id'],
    properties: [
        new OA\Property(property: 'type', type: 'string', enum: ['first_signin','knight','master','paragon','title','officer','became_associate','took_associate','custom'], description: 'Kind of milestone.', example: 'knight', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'date', type: ['string', 'null'], format: 'date', description: 'Date of the milestone; null when unknown.', example: '2020-05-02', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'icon', type: 'string', description: 'Icon name (a FontAwesome class) the website shows.', example: 'fa-shield-alt', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'description', type: 'string', description: 'Plain-text description of the milestone.', example: 'Earned Knight of the Flame', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'milestone_id', type: ['integer', 'null'], format: 'int64', description: 'Id of a custom milestone; null for a computed one.', example: 12, x: ['ork-visibility' => 'public']),
    ]
)]
final class PlayerMilestone
{
}

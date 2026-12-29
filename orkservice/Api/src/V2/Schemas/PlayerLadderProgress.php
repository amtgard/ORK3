<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'PlayerLadderProgress',
    description: 'A player\'s progress on one ladder award (GET /v2/players/{player_id}/ladder-progress).',
    required: ['award_id', 'name', 'short_name', 'rank', 'max_rank', 'has_master', 'approximate', 'player_award_ids'],
    properties: [
        new OA\Property(property: 'award_id', type: 'integer', format: 'int64', description: 'Catalogue award id of the ladder.', example: 12, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'name', type: 'string', description: 'Display name of the ladder.', example: 'Order of the Rose', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'short_name', type: 'string', description: 'Name without the leading "Order of".', example: 'Rose', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'rank', type: 'integer', description: 'Highest rank reached, capped at the ladder maximum.', example: 4, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'max_rank', type: 'integer', description: 'The ladder\'s maximum rank.', example: 10, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'has_master', type: 'boolean', description: 'True when the player holds the ladder\'s Master award.', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'approximate', type: 'boolean', description: 'True when the rank is inferred from the count of awards rather than a recorded rank.', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'player_award_ids', type: 'array', items: new OA\Items(type: 'integer', format: 'int64', example: 9001), description: 'Ids of the player\'s award records that count toward this ladder.', example: [9001, 9002], x: ['ork-visibility' => 'public']),
    ]
)]
final class PlayerLadderProgress
{
}

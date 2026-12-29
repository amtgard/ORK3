<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'PlayerBeltline',
    description: 'A player\'s beltline (GET /v2/players/{player_id}/beltline): who they are a squire, page or person-at-arms to, who they have taken, and the titles they hold.',
    required: [],
    properties: [
        new OA\Property(property: 'peers', type: 'array', items: new OA\Items(ref: '#/components/schemas/PlayerBeltlineLink'), description: 'Players the subject is an associate to (their knight, master or similar).', example: [], x: ['ork-visibility' => 'player.self_or_officer']),
        new OA\Property(property: 'associates', type: 'array', items: new OA\Items(ref: '#/components/schemas/PlayerBeltlineLink'), description: 'Players the subject has taken as squire, page or person-at-arms.', example: [], x: ['ork-visibility' => 'player.self_or_officer']),
        new OA\Property(property: 'titles', type: 'array', items: new OA\Items(ref: '#/components/schemas/PlayerBeltlineTitle'), description: 'Titles and peerages the subject holds.', example: [], x: ['ork-visibility' => 'player.self_or_officer']),
    ]
)]
final class PlayerBeltline
{
}

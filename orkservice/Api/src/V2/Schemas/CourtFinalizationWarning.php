<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** One cluster warning of a finalize answer (W-17.3). Attributes only. Every property is `authenticated`: the route's policy (court.manage) is the gate. */
#[OA\Schema(
    schema: 'CourtFinalizationWarning',
    description: 'An honour granted by finalize whose other recommendations were not all closed. The grant stands.',
    properties: [
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', description: 'The recipient.', example: 7002, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'kingdom_award_id', type: 'integer', format: 'int64', description: 'The kingdom award granted.', example: 412, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'rank', type: 'integer', description: 'The rank granted.', example: 3, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'code', type: 'string', enum: ['failed', 'remaining'], description: '`failed`: closing them failed; `remaining`: recommendations you can see are still open afterwards, because they were made after the court\'s date or could not be closed.', example: 'failed', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'detail', type: 'string', description: 'What to do about it.', example: 'The award was recorded, but its other recommendations could not be closed. Close them in the recommendations list.', x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class CourtFinalizationWarning
{
}

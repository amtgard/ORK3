<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of POST /v2/courts/{court_id}/lines/{line_id}/artisans (W-16.3). Attributes only. */
#[OA\Schema(
    schema: 'CourtArtisanInput',
    description: 'An artisan to credit on a court line.',
    required: ['player_id'],
    additionalProperties: false,
    example: ['player_id' => 7004, 'contribution' => 'Calligraphy'],
    properties: [
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'The artisan.', example: 7004),
        new OA\Property(property: 'contribution', type: 'string', maxLength: 255, default: '', description: 'What the artisan made or did.', example: 'Calligraphy'),
    ]
)]
final class CourtArtisanInput
{
}

<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * A second (a supporting voice) on a recommendation (R-15). Attributes only. Seconds are read only after the
 * recommendation itself passed RecommendationVisibility and the kingdom gate; the website's recommendations panel shows
 * the supporter and the notes to everyone who may see the recommendation, so the fields are `public`.
 */
#[OA\Schema(
    schema: 'RecommendationSecond',
    description: 'A player\'s second on a recommendation, with their notes.',
    required: ['second_id', 'supporter_id', 'supporter_persona', 'notes', 'created_at', 'updated_at'],
    properties: [
        new OA\Property(property: 'second_id', type: 'integer', format: 'int64', description: 'Second id.', example: 9120, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'supporter_id', type: 'integer', format: 'int64', description: 'Player id of the supporter.', example: 4412, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'supporter_persona', type: ['string', 'null'], description: 'Persona of the supporter; null when unknown.', example: 'Alys of the Vale', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'notes', type: ['string', 'null'], description: 'The supporter\'s notes; null when empty.', example: 'Saw it myself.', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'created_at', type: ['string', 'null'], format: 'date-time', description: 'When the second was given.', example: '2026-10-05T14:00:00Z', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'updated_at', type: ['string', 'null'], format: 'date-time', description: 'When the notes were last edited; null when never.', example: null, x: ['ork-visibility' => 'public']),
    ]
)]
final class RecommendationSecond
{
}

<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Body of POST /v2/players/{player_id}/dues (W-04, P3-27). Attributes only. No identity or scope field: the park and
 * kingdom are the player's own (the domain stamps them), and who entered the dues is the actor.
 */
#[OA\Schema(
    schema: 'PlayerDuesInput',
    description: 'A new dues payment. Send `dues_from` and exactly one of `terms`, `months` or `dues_for_life: true`.',
    required: ['dues_from'],
    additionalProperties: false,
    example: ['dues_from' => '2026-11-01', 'terms' => 1],
    properties: [
        new OA\Property(property: 'dues_from', type: 'string', format: 'date', description: 'Date the dues were paid, which starts the paid period. At most one year in the future.', example: '2026-11-01'),
        new OA\Property(property: 'terms', type: 'integer', minimum: 1, maximum: 24, description: 'Number of the kingdom\'s dues periods paid (its `DuesPeriod`, for example six months each). 409 when the kingdom has no dues period configured.', example: 1),
        new OA\Property(property: 'months', type: 'integer', minimum: 1, maximum: 60, description: 'Number of calendar months paid, whatever the kingdom\'s dues period is.', example: 6),
        new OA\Property(property: 'dues_for_life', type: 'boolean', default: false, description: 'True for dues for life (then send neither `terms` nor `months`). Any officer with edit authority over the player\'s park may enter them, as on the website.', example: false),
    ]
)]
final class PlayerDuesInput
{
}

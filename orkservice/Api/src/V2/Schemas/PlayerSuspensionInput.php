<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Body of PUT /v2/players/{player_id}/suspension. Attributes only. Who suspended and when the suspension started are
 * not inputs: the server fills them from the signed-in actor and the server date (P3-25a, P3-10).
 */
#[OA\Schema(
    schema: 'PlayerSuspensionInput',
    description: 'A suspension to set, change or lift.',
    required: ['suspended'],
    additionalProperties: false,
    example: ['suspended' => true, 'suspended_until' => '2027-06-30', 'reason' => 'Conduct at Spring War', 'propagates' => true],
    properties: [
        new OA\Property(property: 'suspended', type: 'boolean', description: 'True to suspend (or change a standing suspension), false to lift it. When false, send no other property.'),
        new OA\Property(property: 'suspended_until', type: ['string', 'null'], format: 'date', description: 'Last day of the suspension; absent or null for an indefinite one. Today or later (a past date is 422: the ORK lifts expired suspensions on its own).'),
        new OA\Property(property: 'reason', type: ['string', 'null'], maxLength: 100, description: 'Reason recorded with the suspension; absent or null for none.'),
        new OA\Property(property: 'propagates', type: 'boolean', description: 'True (the default) when the suspension applies in every kingdom; false for the player\'s own kingdom only.'),
    ]
)]
final class PlayerSuspensionInput
{
}

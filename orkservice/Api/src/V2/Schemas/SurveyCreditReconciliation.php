<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * The outcome of a survey credit reconciliation (W-19.2). Attributes only. Every property is `authenticated`: the route
 * needs a signed-in caller who may read the credit panel. Counts cover only the switches the caller's panel shows.
 */
#[OA\Schema(
    schema: 'SurveyCreditReconciliation',
    description: 'The owed credits this reconciliation posted.',
    properties: [
        new OA\Property(property: 'granted', type: 'integer', description: 'Credits given now.', example: 3, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'skipped', type: 'integer', description: 'Respondents left out by their own kingdom\'s rules; retried later.', example: 0, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'pending', type: 'integer', description: 'Credits owed that could not post now (for example, the category is archived); they stay owed.', example: 1, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'remaining', type: 'integer', description: 'Owed credits beyond this request\'s cap (200 or 10 seconds), left for the hourly sweep or another reconciliation.', example: 0, x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class SurveyCreditReconciliation
{
}

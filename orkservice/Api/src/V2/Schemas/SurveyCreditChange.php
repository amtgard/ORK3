<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * The outcome of turning a survey's bonus-credit switch on (W-19.2). Attributes only. Every property is `authenticated`:
 * the route needs a signed-in caller who may act for the org. Counts cover only the switches the caller's credit panel
 * shows, never another kingdom's.
 */
#[OA\Schema(
    schema: 'SurveyCreditChange',
    description: 'The switch that is now on, and the credits its backfill gave.',
    properties: [
        new OA\Property(property: 'credit_id', type: 'integer', format: 'int64', description: 'The switch id (as `GET /surveys/{survey_id}/credit` lists it).', example: 12, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'bonus_credit_category_id', type: ['integer', 'null'], format: 'int64', description: 'The survey\'s bonus-credit category, made the first time any org turns credit on.', example: 77, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'already', type: 'boolean', description: 'True when the switch was already on (nothing changed but the backfill).', example: false, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'granted', type: 'integer', description: 'Credits given now to respondents who were owed one.', example: 4, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'skipped', type: 'integer', description: 'Respondents left out by their own kingdom\'s rules (it declines outside credits, or has not adopted an Amtgard-wide one); retried later.', example: 0, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'pending', type: 'integer', description: 'Credits owed that could not post now; they post later.', example: 0, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'remaining', type: 'integer', description: 'Owed credits beyond this request\'s cap (200 or 10 seconds); the hourly sweep or a reconciliation posts them.', example: 0, x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class SurveyCreditChange
{
}

<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * A covering credit switch (inside SurveyCreditMine). Attributes only. Every property is `authenticated`: the routes
 * that return it need a signed-in caller and are decided by their policy, so the tier only keeps the fields from an
 * anonymous caller.
 */
#[OA\Schema(
    schema: 'SurveyCreditCoveredBy',
    description: 'An earlier credit switch that already covers an organization\'s players.',
    properties: [
        new OA\Property(property: 'credit_id', type: 'integer', format: 'int64', description: 'That switch.', example: 9, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'name', type: 'string', description: 'Name of its organization.', example: 'Crystal Groves', x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class SurveyCreditCoveredBy
{
}

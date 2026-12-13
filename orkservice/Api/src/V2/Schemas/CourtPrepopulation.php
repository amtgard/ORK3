<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** The answer of POST /v2/courts/{court_id}/prepopulations (W-17.2). Attributes only. Every property is `authenticated`: the route's policy (court.manage) is the gate. */
#[OA\Schema(
    schema: 'CourtPrepopulation',
    description: 'The outcome of copying the lines the last completed court left ungiven onto this court, with every line of the court as it now stands.',
    properties: [
        new OA\Property(property: 'added', type: 'integer', description: 'Lines added to this court as planned.', example: 3, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'skipped', type: 'integer', description: 'Lines not copied: their recommendation was granted or dismissed since, or may not be used by the caller.', example: 1, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'lines', type: 'array', description: 'Every line of the court, in running order, each with its `etag`.', items: new OA\Items(ref: '#/components/schemas/CourtLine'), x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class CourtPrepopulation
{
}

<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** The answer of POST /v2/courts/{court_id}/staging/bulk (W-17.2). Attributes only. Every property is `authenticated`: the route's policy (court.manage) is the gate. */
#[OA\Schema(
    schema: 'CourtBulkStaging',
    description: 'The outcome of staging every planned line of a court at once, with every line of the court as it now stands.',
    properties: [
        new OA\Property(property: 'staged', type: 'integer', description: 'Lines staged by this call (planned lines only; announced lines are left alone).', example: 12, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'staged_count', type: 'integer', description: 'Staged lines on the court now, waiting for finalize.', example: 14, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'given_by_id', type: 'integer', format: 'int64', description: 'The court\'s default giver, credited on every staged line that had no giver yet.', example: 7006, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'lines', type: 'array', description: 'Every line of the court, in running order, each with its new `etag`.', items: new OA\Items(ref: '#/components/schemas/CourtLine'), x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class CourtBulkStaging
{
}

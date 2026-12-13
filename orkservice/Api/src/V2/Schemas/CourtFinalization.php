<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** The answer of POST /v2/courts/{court_id}/finalize (W-17.3). Attributes only. Every property is `authenticated`: the route's policy (court.manage) is the gate. */
#[OA\Schema(
    schema: 'CourtFinalization',
    description: 'The outcome of finalizing a court: one entry per line it considered, and whether the court is now complete. Partial success is a normal outcome: `completed` is false while any line is `error`, and finalize can be run again.',
    properties: [
        new OA\Property(property: 'court_id', type: 'integer', format: 'int64', description: 'The court.', example: 812, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'completed', type: 'boolean', description: 'True when no line failed and the court is now complete. False leaves the court published: fix or skip the failed lines and finalize again.', example: true, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'status', type: 'string', enum: ['published', 'complete'], description: 'The court\'s status now.', example: 'complete', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'committed', type: 'integer', description: 'Awards granted by this run.', example: 14, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'cancelled', type: 'integer', description: 'Planned or announced lines cancelled first because `skip_remaining` was true.', example: 0, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'lines', type: 'array', description: 'One entry per staged line, in running order, then any line left given with no award.', items: new OA\Items(ref: '#/components/schemas/CourtFinalizationLine'), x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'cluster_warnings', type: 'array', description: 'Honours granted whose other recommendations could not all be closed. The grants stand; close the rest in the recommendations list.', items: new OA\Items(ref: '#/components/schemas/CourtFinalizationWarning'), x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class CourtFinalization
{
}

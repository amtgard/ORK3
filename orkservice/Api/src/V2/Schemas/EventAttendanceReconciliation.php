<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Outcome of POST .../attendance/reconciliations. Attributes only. */
#[OA\Schema(
    schema: 'EventAttendanceReconciliation',
    description: 'Where the occurrence\'s past-dated sign-ins were moved to.',
    properties: [
        new OA\Property(property: 'occurrence_id', type: 'integer', format: 'int64', description: 'The occurrence the sign-ins were moved from.', example: 412, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'new_occurrence_id', type: 'integer', format: 'int64', description: 'The new, non-current occurrence that now holds them.', example: 455, x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class EventAttendanceReconciliation
{
}

<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'Ping',
    description: 'Liveness answer. It touches no database, so it says only that the API process is up.',
    required: ['status', 'time'],
    properties: [
        new OA\Property(property: 'status', type: 'string', enum: ['ok'], description: 'Always `ok`.', example: 'ok', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'time', type: 'string', format: 'date-time', description: 'Server time of the answer.', example: '2026-11-25T12:00:00Z', x: ['ork-visibility' => 'public']),
    ]
)]
final class Ping
{
}

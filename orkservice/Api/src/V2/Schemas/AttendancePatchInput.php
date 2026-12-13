<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of PATCH /v2/attendance/{attendance_id}. Attributes only. No `required` list: an absent property is left unchanged. The player cannot be reassigned. */
#[OA\Schema(
    schema: 'AttendancePatchInput',
    description: 'Changes to a sign-in. Only the properties you send change; the player and the scope never do.',
    additionalProperties: false,
    example: ['class_id' => 3, 'credits' => 2],
    properties: [
        new OA\Property(property: 'class_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'Class played; one of the active classes in `GET /v2/reference/attendance-classes`.', example: 3),
        new OA\Property(property: 'credits', type: 'number', minimum: 0.01, maximum: 99.99, description: 'Credits earned, up to two decimals.', example: 2),
        new OA\Property(property: 'date', type: 'string', format: 'date', description: 'Day of the sign-in; never after today by the server\'s database clock.', example: '2026-11-21'),
    ]
)]
final class AttendancePatchInput
{
}

<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of PATCH /v2/me/attendance/{attendance_id}. Attributes only. */
#[OA\Schema(
    schema: 'AttendanceClassInput',
    description: 'The class a player now says they played on one of their own sign-ins.',
    required: ['class_id'],
    additionalProperties: false,
    example: ['class_id' => 3],
    properties: [
        new OA\Property(property: 'class_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'Class played; one of the active classes in `GET /v2/reference/attendance-classes`.', example: 3),
    ]
)]
final class AttendanceClassInput
{
}

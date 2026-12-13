<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** The class of the caller's most recent sign-in. Attributes only. */
#[OA\Schema(
    schema: 'AttendanceLastClass',
    description: 'The class of the caller\'s most recent sign-in.',
    required: [],
    properties: [
        new OA\Property(property: 'class_id', type: ['integer', 'null'], format: 'int64', description: 'Class of the latest sign-in; null when the caller has never signed in.', example: 6, x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'class_name', type: ['string', 'null'], description: 'Name of that class.', example: 'Barbarian', x: ['ork-visibility' => 'self']),
    ]
)]
final class AttendanceLastClass
{
}

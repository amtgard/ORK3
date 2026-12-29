<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of POST /v2/attendance-links/by-token/{link_token}/sign-ins. Attributes only: the player is always the caller. */
#[OA\Schema(
    schema: 'SignInInput',
    description: 'The class the signed-in player is playing. The player is always the caller; the link decides the scope, date and credits.',
    required: ['class_id'],
    additionalProperties: false,
    example: ['class_id' => 6],
    properties: [
        new OA\Property(property: 'class_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'Class played; one of the active classes in `GET /v2/reference/attendance-classes`.', example: 6),
    ]
)]
final class SignInInput
{
}

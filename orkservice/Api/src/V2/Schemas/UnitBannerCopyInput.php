<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of POST /v2/units/{unit_id}/banner/copies: the unit whose banner is copied onto the one in the path. Attributes only. */
#[OA\Schema(
    schema: 'UnitBannerCopyInput',
    description: 'The unit whose banner (image and display settings) is copied onto the unit named in the path.',
    required: ['source_unit_id'],
    additionalProperties: false,
    example: ['source_unit_id' => 12],
    properties: [
        new OA\Property(property: 'source_unit_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'The unit to copy from. It must have a banner, differ from the target, and be one the caller may also edit.', example: 12),
    ]
)]
final class UnitBannerCopyInput
{
}

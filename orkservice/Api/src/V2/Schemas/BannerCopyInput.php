<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of POST /v2/banners/{owner_type}/{owner_id}/copies: whose banner is copied onto the one in the path. Attributes only. */
#[OA\Schema(
    schema: 'BannerCopyInput',
    description: 'The owner whose banner (image and display settings) is copied onto the one named in the path. Both are of the type in the path.',
    required: ['source_id'],
    additionalProperties: false,
    example: ['source_id' => 12],
    properties: [
        new OA\Property(property: 'source_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'Id of the player, park, kingdom, unit or event to copy from, of the type in the path. It must have a banner, differ from the target, and be one the caller may also edit.', example: 12),
    ]
)]
final class BannerCopyInput
{
}

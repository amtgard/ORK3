<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of POST /v2/kingdoms/{kingdom_id}/banner/copies: the kingdom or principality whose banner is copied onto the one in the path. Attributes only. */
#[OA\Schema(
    schema: 'KingdomBannerCopyInput',
    description: 'The kingdom or principality whose banner (image and display settings) is copied onto the kingdom or principality named in the path.',
    required: ['source_kingdom_id'],
    additionalProperties: false,
    example: ['source_kingdom_id' => 12],
    properties: [
        new OA\Property(property: 'source_kingdom_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'The kingdom or principality to copy from. It must have a banner, differ from the target, and be one the caller may also edit.', example: 12),
    ]
)]
final class KingdomBannerCopyInput
{
}

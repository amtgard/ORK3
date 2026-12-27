<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Whether a player, park, kingdom, unit or event has heraldry on file, and where to fetch it (GET /v2/heraldry/{owner_type}/{owner_id}). Attributes only. */
#[OA\Schema(
    schema: 'HeraldryInfo',
    description: 'The heraldry image of one player, park, kingdom, unit or event. `url` is a cache-busted address of the image file and is null when none has been uploaded.',
    required: ['has_heraldry', 'url'],
    properties: [
        new OA\Property(property: 'has_heraldry', type: 'boolean', description: 'True when an image file is on file.', example: true, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'url', type: ['string', 'null'], description: 'Address of the image; null when `has_heraldry` is false. It carries a `v` cache-buster that changes on every re-upload.', example: 'https://ork.amtgard.com/assets/heraldry/kingdom/0004.png?v=1764000000', x: ['ork-visibility' => 'public']),
    ]
)]
final class HeraldryInfo
{
}

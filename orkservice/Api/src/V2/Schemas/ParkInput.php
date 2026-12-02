<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Body of POST /v2/parks. Attributes only. A request schema: `additionalProperties: false`, an example and validator
 * keywords only. Everything else about a new park (meeting place, website, heraldry) is set afterwards with PATCH.
 */
#[OA\Schema(
    schema: 'ParkInput',
    description: 'A new park.',
    required: ['kingdom_id', 'name', 'abbreviation', 'park_title_id'],
    additionalProperties: false,
    example: ['kingdom_id' => 3, 'name' => 'Dragonspire', 'abbreviation' => 'DS', 'park_title_id' => 41],
    properties: [
        new OA\Property(property: 'kingdom_id', type: 'integer', format: 'int64', description: 'Kingdom the park belongs to. The kingdom must exist.', minimum: 1, maximum: 4294967295),
        new OA\Property(property: 'name', type: 'string', description: 'Park name, 1 to 96 non-blank characters. A name a park of the kingdom already uses is 409; one used in another kingdom gets a short suffix, as on the website: read the name from the response.', minLength: 1, maxLength: 96, pattern: '[^ \t\r\n]'),
        new OA\Property(property: 'abbreviation', type: 'string', description: 'Park abbreviation: 1 to 3 letters or digits, stored in capitals. It must be unused in the kingdom.', pattern: '^[A-Za-z0-9]{1,3}$', minLength: 1, maxLength: 3),
        new OA\Property(property: 'park_title_id', type: 'integer', format: 'int64', description: 'The park title (Outpost, Shire, Barony, ...), from the kingdom\'s park titles. It must belong to the kingdom given.', minimum: 1, maximum: 4294967295),
    ]
)]
final class ParkInput
{
}

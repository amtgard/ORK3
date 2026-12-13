<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of POST /v2/kingdoms/{kingdom_id}/qual-tests/{type}/sets (W-20). Attributes only. */
#[OA\Schema(
    schema: 'QualSetInput',
    description: 'A new draft version of a test. Both properties are optional.',
    additionalProperties: false,
    example: ['name' => 'Version 4', 'rules_version' => 'Rules of Play 7.1'],
    properties: [
        new OA\Property(property: 'name', type: 'string', maxLength: 100, description: 'The version\'s name. Blank or omitted: the next number ("Version 3").', example: 'Version 4'),
        new OA\Property(property: 'rules_version', type: 'string', maxLength: 100, description: 'Edition of the rules the version is built on. Required before the version can be published; blank by default.', example: 'Rules of Play 7.1'),
    ]
)]
final class QualSetInput
{
}

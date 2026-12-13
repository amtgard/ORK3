<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of PATCH /v2/qual-sets/{qual_set_id} (W-20). Attributes only. No `required` list: an absent property is left alone. The status never changes here. */
#[OA\Schema(
    schema: 'QualSetPatchInput',
    description: 'Changes to a test version. Only the properties you send change; the version\'s status changes only by publishing or discarding it.',
    additionalProperties: false,
    example: ['name' => 'Spring 2027', 'rules_version' => 'Rules of Play 7.1'],
    properties: [
        new OA\Property(property: 'name', type: 'string', minLength: 1, maxLength: 100, pattern: '[^ \t\r\n]', description: 'The version\'s name (not only spaces).', example: 'Spring 2027'),
        new OA\Property(property: 'rules_version', type: 'string', maxLength: 100, description: 'Edition of the rules the version is built on. A draft may be left blank until it is published; the live version may not.', example: 'Rules of Play 7.1'),
    ]
)]
final class QualSetPatchInput
{
}

<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of POST /v2/awards (W-26). Attributes only. */
#[OA\Schema(
    schema: 'AwardCreateInput',
    description: 'A new award or title for the global catalogue. `is_ladder` and `is_title` are fixed at creation: they cannot be changed afterwards.',
    required: ['name'],
    additionalProperties: false,
    example: ['name' => 'Order of the Test', 'is_ladder' => true],
    properties: [
        new OA\Property(property: 'name', type: 'string', minLength: 1, maxLength: 100, description: 'Award or title name; unique in the catalogue, and not one of the reserved system names (see the operation).', example: 'Order of the Test'),
        new OA\Property(property: 'is_ladder', type: 'boolean', default: false, description: 'True for a ladder award, given in ranks. Fixed once created.', example: true),
        new OA\Property(property: 'is_title', type: 'boolean', default: false, description: 'True when the award is a title. Fixed once created.', example: false),
        new OA\Property(property: 'title_class', type: 'integer', minimum: 0, maximum: 1000, default: 0, description: 'Cosmetic ordering class of titles; higher sorts first.', example: 0),
        new OA\Property(property: 'peerage', type: 'string', enum: ['none', 'knight', 'squire', 'man_at_arms', 'page', 'lords_page', 'master', 'paragon', 'apprentice', 'kingdom_level_award'], default: 'none', description: 'The peerage the award belongs to, or none.', example: 'none'),
        new OA\Property(property: 'officer_role', type: 'string', enum: ['none', 'kingdom', 'park', 'principality', 'bod', 'other_officer'], default: 'none', description: 'The kind of office the award marks, or none.', example: 'none'),
    ]
)]
final class AwardCreateInput
{
}

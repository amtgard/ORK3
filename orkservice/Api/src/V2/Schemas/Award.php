<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'Award',
    description: 'An award or title in the global catalogue every kingdom draws from.',
    required: ['award_id', 'name', 'is_ladder', 'is_title', 'title_class', 'peerage', 'officer_role', 'deprecated'],
    properties: [
        new OA\Property(property: 'award_id', type: 'integer', format: 'int64', description: 'Award definition id.', example: 12, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'name', type: 'string', description: 'Award or title name.', example: 'Order of the Rose', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'is_ladder', type: 'boolean', description: 'True for a ladder award (given in ranks, one per level).', example: true, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'is_title', type: 'boolean', description: 'True when the award is a title.', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'title_class', type: 'integer', description: 'Cosmetic ordering class of titles; higher sorts first.', example: 10, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'peerage', type: 'string', enum: ['none', 'knight', 'squire', 'man_at_arms', 'page', 'lords_page', 'master', 'paragon', 'apprentice', 'kingdom_level_award'], description: 'The peerage the award belongs to, or none.', example: 'none', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'officer_role', type: 'string', enum: ['none', 'kingdom', 'park', 'principality', 'bod', 'other_officer'], description: 'The kind of office the award marks, or none.', example: 'none', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'deprecated', type: 'boolean', description: 'True when the award is marked deprecated in the catalogue. Informational: kingdoms that offer it keep offering it and it can still be granted.', example: false, x: ['ork-visibility' => 'public']),
    ]
)]
final class Award
{
}

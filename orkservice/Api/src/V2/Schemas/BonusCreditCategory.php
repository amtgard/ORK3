<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'BonusCreditCategory',
    description: 'A bonus credit category: a named kind of class credit that is not attendance, defined by a kingdom or by Amtgard (ORK admins). '
        . 'Only signed-in callers with authority over the org see it, so every field is `authenticated`.',
    required: [],
    properties: [
        new OA\Property(property: 'bonus_credit_category_id', type: 'integer', format: 'int64', description: 'Category id.', example: 4, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'scope_type', type: 'string', enum: ['ork', 'kingdom'], description: 'Who defines it: `kingdom`, or `ork` for an Amtgard-wide category.', example: 'kingdom', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'scope_id', type: ['integer', 'null'], format: 'int64', description: 'The defining kingdom id; null for an Amtgard-wide category.', example: 12, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'scope_name', type: 'string', description: 'Name of the defining kingdom, or `Amtgard`.', example: 'Emerald Hills', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'name', type: 'string', description: 'Category name.', example: 'Filled in the survey', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'description', type: 'string', description: 'What the credit is for.', example: 'One credit for completing the kingdom survey.', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'default_credits', type: 'number', description: 'Credits one grant is worth by default; also the per-player allowance unless repeatable.', example: 1.0, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'repeatable', type: 'boolean', description: 'True when a player may receive it more than once.', example: false, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'source_type', type: 'string', description: 'What owns the category: `manual` for one an officer defined, or the automated source (for example a survey).', example: 'manual', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'source_id', type: ['integer', 'null'], format: 'int64', description: 'Id of the automated source; null for a manual category.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'granted_count', type: 'integer', description: 'Live (not revoked) credits granted for this category.', example: 37, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'adoption_count', type: 'integer', description: 'Kingdoms that have adopted it (Amtgard-wide categories only).', example: 0, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'created_by', type: ['integer', 'null'], format: 'int64', description: 'Player id of whoever defined it; null when unknown.', example: 4021, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'created_at', type: ['string', 'null'], format: 'local-date-time', description: 'When it was defined.', example: '2026-10-14T09:30:00', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'archived_at', type: ['string', 'null'], format: 'local-date-time', description: 'When it was archived; null while live.', example: null, x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class BonusCreditCategory
{
}

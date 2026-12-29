<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * A survey's bonus-credit category. Attributes only. Every property is `authenticated`: the routes that return it need
 * a signed-in caller and are decided by their policy, so the tier only keeps the fields from an anonymous caller.
 */
#[OA\Schema(
    schema: 'SurveyCreditCategory',
    description: 'The bonus-credit category a survey grants in.',
    properties: [
        new OA\Property(property: 'bonus_credit_category_id', type: 'integer', format: 'int64', description: 'Bonus-credit category id.', example: 61, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'name', type: 'string', description: 'Category name.', example: 'Survey Bonus - Kingdom Feedback 2026', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'scope_type', type: 'string', description: 'Scope of the category.', example: 'kingdom', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'scope_name', type: 'string', description: 'Name of that scope.', example: 'Crystal Groves', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'archived', type: 'boolean', description: 'The category is archived.', example: false, x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class SurveyCreditCategory
{
}

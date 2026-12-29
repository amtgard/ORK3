<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Body of POST /v2/kingdoms. Attributes only. A request schema: `additionalProperties: false`, an example, validator
 * keywords only, no identity field. The defaults are the ones the admin form applies (`controller.Admin.php`
 * `createkingdom`); the validator fills an absent property with its `default`.
 */
#[OA\Schema(
    schema: 'KingdomInput',
    description: 'A new kingdom or principality. `parent_kingdom_id` makes it a principality of that kingdom.',
    required: ['name', 'abbreviation'],
    additionalProperties: false,
    example: ['name' => 'Kingdom of the Test Marches', 'abbreviation' => 'TM', 'parent_kingdom_id' => null, 'attendance_period_type' => 'week', 'attendance_period' => 26, 'dues_period_type' => 'month', 'dues_period' => 6, 'dues_amount' => 6, 'kingdom_dues_take' => 1],
    properties: [
        new OA\Property(property: 'name', type: 'string', description: 'Kingdom name; unique among kingdoms.', minLength: 1, maxLength: 100, example: 'Kingdom of the Test Marches'),
        new OA\Property(property: 'abbreviation', type: 'string', description: 'One to three letters or digits, unique among kingdoms; stored upper-case.', pattern: '^[A-Za-z0-9]{1,3}$', example: 'TM'),
        new OA\Property(property: 'parent_kingdom_id', type: ['integer', 'null'], format: 'int64', description: 'Id of the parent kingdom for a principality; null (or absent) for a kingdom. The parent must exist and must not itself be a principality.', minimum: 1, maximum: 4294967295, example: null),
        new OA\Property(property: 'attendance_period_type', type: 'string', enum: ['week', 'month'], default: 'week', description: 'Unit of the attendance averaging window.', example: 'week'),
        new OA\Property(property: 'attendance_period', type: 'integer', minimum: 1, maximum: 52, default: 26, description: 'Length of the attendance averaging window.', example: 26),
        new OA\Property(property: 'attendance_weekly_minimum', type: ['integer', 'null'], minimum: 0, maximum: 1000000, description: 'Weekly attendance minimum; null for none.', example: null),
        new OA\Property(property: 'attendance_daily_minimum', type: ['integer', 'null'], minimum: 0, maximum: 1000000, description: 'Daily attendance minimum; null for none.', example: null),
        new OA\Property(property: 'attendance_credit_minimum', type: ['integer', 'null'], minimum: 0, maximum: 1000000, description: 'Credit minimum; null for none.', example: null),
        new OA\Property(property: 'monthly_credit_maximum', type: ['integer', 'null'], minimum: 0, maximum: 1000000, description: 'Monthly credit maximum; null for none.', example: null),
        new OA\Property(property: 'dues_period_type', type: 'string', enum: ['week', 'month'], default: 'month', description: 'Unit of the dues period.', example: 'month'),
        new OA\Property(property: 'dues_period', type: 'integer', minimum: 1, maximum: 52, default: 6, description: 'Length of the dues period.', example: 6),
        new OA\Property(property: 'dues_amount', type: 'number', minimum: 0, maximum: 1000000, default: 6, description: 'Dues amount.', example: 6),
        new OA\Property(property: 'kingdom_dues_take', type: 'number', minimum: 0, maximum: 1000000, default: 1, description: 'The kingdom\'s share of the dues.', example: 1),
    ]
)]
final class KingdomInput
{
}

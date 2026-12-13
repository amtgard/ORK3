<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * The outcome of POST /v2/bonus-credit-categories (W-22.1): the category, and whether an archived category of the same
 * name was brought back instead of a new one made (ruling P3-45c). Attributes only. Every property is `authenticated`:
 * only a caller who may define credits in the scope gets here.
 */
#[OA\Schema(
    schema: 'BonusCreditCategoryResult',
    description: 'The category the create made, or the archived one of the same name it brought back.',
    properties: [
        new OA\Property(property: 'bonus_credit_category_id', type: 'integer', format: 'int64', description: 'The category id.', example: 41, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'restored', type: 'boolean', description: 'True when an archived category of this name was brought back (200) rather than a new one made (201).', example: false, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'category', ref: '#/components/schemas/BonusCreditCategory', description: 'The category as `GET /bonus-credit-categories` lists it.', x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class BonusCreditCategoryResult
{
}

<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-20.2 State of Amtgard report schema. Attributes only. */
#[OA\Schema(
    schema: 'StateOfAmtgardAwards',
    description: 'Knighthoods, masterhoods and paragons granted (revoked grants excluded).',
    required: ['knights', 'masters', 'paragons', 'total_knights', 'total_masters', 'total_paragons', 'top_kingdoms', 'ten_year_trend'],
    properties: [
        new OA\Property(property: 'knights', type: 'array', description: 'Grants per knighthood in the window.', items: new OA\Items(ref: '#/components/schemas/StateOfAmtgardAwardCount'), x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'masters', type: 'array', description: 'Grants per masterhood in the window.', items: new OA\Items(ref: '#/components/schemas/StateOfAmtgardAwardCount'), x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'paragons', type: 'array', description: 'Grants per paragon in the window.', items: new OA\Items(ref: '#/components/schemas/StateOfAmtgardAwardCount'), x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'total_knights', type: 'integer', description: 'Knighthoods in the window.', example: 40, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'total_masters', type: 'integer', description: 'Masterhoods in the window.', example: 160, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'total_paragons', type: 'integer', description: 'Paragons in the window.', example: 31, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'top_kingdoms', type: 'array', description: 'Grants per kingdom, most first.', items: new OA\Items(ref: '#/components/schemas/StateOfAmtgardAwardKingdom'), x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'ten_year_trend', type: 'array', description: 'Grants per year for the ten calendar years ending with the window (ignores its start).', items: new OA\Items(ref: '#/components/schemas/StateOfAmtgardAwardYear'), x: ['ork-visibility' => 'public']),
    ]
)]
final class StateOfAmtgardAwards
{
}

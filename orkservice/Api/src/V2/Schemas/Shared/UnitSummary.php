<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas\Shared;

use OpenApi\Attributes as OA;

/** Shared schema (R-00.1, P2-15): read-only for every later task. Attributes only. */
#[OA\Schema(
    schema: 'UnitSummary',
    description: 'A unit (company or household) as another item embeds or lists it.',
    required: ['unit_id', 'name', 'type'],
    properties: [
        new OA\Property(property: 'unit_id', type: 'integer', format: 'int64', description: 'Unit id.', example: 21, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'name', type: 'string', description: 'Unit name.', example: 'The Silver Hand', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'type', type: ['string', 'null'], enum: ['company', 'household', 'event'], description: 'Kind of unit; null when the stored type is empty (the empty string maps to null).', example: 'company', x: ['ork-visibility' => 'public']),
    ]
)]
final class UnitSummary
{
}

<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * A completed court and the honors given at it. Attributes only. Every property is `authenticated`: court reports are login-only on the website (P2-08), so
 * the route requires a signed-in caller and the tier keeps the fields from an anonymous one.
 */
#[OA\Schema(
    schema: 'CourtReportDetail',
    description: 'A completed court and the honors given at it.',
    properties: [
        new OA\Property(property: 'court_id', type: 'integer', format: 'int64', description: 'Court id.', example: 4101, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'name', type: 'string', description: 'Court name.', example: 'Crown Court', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'court_date', type: ['string', 'null'], format: 'date', description: 'Date the court was held; null when undated.', example: '2026-11-08', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'kingdom_id', type: 'integer', format: 'int64', description: 'Owning kingdom.', example: 14, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'kingdom_name', type: ['string', 'null'], description: 'Name of the owning kingdom.', example: 'Crystal Groves', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'park_id', type: ['integer', 'null'], format: 'int64', description: 'Owning park; null for a kingdom court.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'park_name', type: ['string', 'null'], description: 'Name of the owning park; null for a kingdom court.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'event_name', type: ['string', 'null'], description: 'Name of the event the court belonged to; null when none.', example: 'Midwinter Coronation', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'awards', type: 'array', maxItems: 1000, description: 'The honors given, in running order (revoked ones excluded).', example: [], items: new OA\Items(ref: '#/components/schemas/CourtReportAward'), x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class CourtReportDetail
{
}

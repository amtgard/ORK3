<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** The worst badge severity among the parks playing on one date. Attributes only (R-07). All properties are public: the website's weather page shows them to a logged-out visitor. */
#[OA\Schema(
    schema: 'WeatherSeverity',
    description: 'The worst badge severity among the parks playing on one date.',
    required: ['date', 'severity'],
    properties: [

        new OA\Property(property: 'date', type: 'string', format: 'date', description: 'The date.', example: '2026-12-05', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'severity', type: 'string', enum: ['none', 'ok', 'caution', 'warning'], description: 'none: no park plays that day; ok: parks play and none carries a badge; caution or warning: the worst badge.', example: 'ok', x: ['ork-visibility' => 'public']),
    ]
)]
final class WeatherSeverity
{
}

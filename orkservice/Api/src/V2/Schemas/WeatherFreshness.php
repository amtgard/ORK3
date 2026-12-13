<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** How fresh the cached park forecasts are, as one sentence. Attributes only (R-07). All properties are public: the website's weather page shows them to a logged-out visitor. */
#[OA\Schema(
    schema: 'WeatherFreshness',
    description: 'How fresh the cached park forecasts are, as one sentence.',
    required: ['phrase'],
    properties: [

        new OA\Property(property: 'phrase', type: ['string', 'null'], description: 'A sentence such as Forecasts updated within the last hour; null when the cache holds no forecasts.', example: 'Forecasts updated within the last hour.', x: ['ork-visibility' => 'public']),
    ]
)]
final class WeatherFreshness
{
}

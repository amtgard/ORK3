<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** One admission fee of an occurrence (public on the event page). Attributes only. */
#[OA\Schema(
    schema: 'EventOccurrenceFee',
    description: 'One admission type and its cost.',
    required: ['admission_type', 'cost'],
    properties: [
        new OA\Property(property: 'admission_type', type: 'string', description: 'Admission type as entered.', example: 'Weekend, adult', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'cost', type: 'number', description: 'Cost (currency is not recorded).', example: 25, x: ['ork-visibility' => 'public']),
    ]
)]
final class EventOccurrenceFee
{
}

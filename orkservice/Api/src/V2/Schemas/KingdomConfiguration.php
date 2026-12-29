<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * One row of a kingdom's full configuration (the `kingdom(edit)` view, P2-39). The stored value is free-form JSON
 * (a number, a flag, a colour or an object such as a period), which the response format cannot type, so it is
 * carried as its JSON text. Attributes only.
 */
#[OA\Schema(
    schema: 'KingdomConfiguration',
    description: 'One configuration setting of a kingdom: its key, kind, current value and the values it may take. Officer view; dues money is included.',
    required: ['key', 'value_type', 'value', 'user_setting', 'allowed_values'],
    properties: [
        new OA\Property(property: 'key', type: 'string', description: 'Setting name, for example `DuesAmount`.', example: 'AveragePeriod', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'value_type', type: ['string', 'null'], enum: ['string', 'fixed', 'mixed', 'number', 'date', 'color', null], description: 'Kind of value the setting holds; null on a legacy row that never recorded one.', example: 'fixed', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'value', type: 'string', description: 'The stored value as JSON text, for example `{"Type":"month","Period":6}`, `"1"` or `12.5`.', example: '{"Type":"month","Period":6}', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'user_setting', type: 'boolean', description: 'True when kingdom officers may change the setting; false when only ORK admins can.', example: true, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'allowed_values', type: 'string', description: 'The values the setting may take as JSON text; `null` (the text) when unrestricted.', example: '{"Type":["month","week"]}', x: ['ork-visibility' => 'public']),
    ]
)]
final class KingdomConfiguration
{
}

<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-21 admin read schema. Attributes only; every property is admin tier (the routes are admin-only). */
#[OA\Schema(
    schema: 'AdminReleaseKpi',
    description: 'One headline number of a release feature.',
    properties: [
        new OA\Property(property: 'label', type: 'string', description: 'What is counted.', example: 'Surveys created', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'value', type: ['number', 'null'], description: 'The figure. Null when it could not be computed.', example: 12, x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'denom', type: ['integer', 'null'], format: 'int64', description: 'What the figure is a share of. Null when it is not a share.', example: 40, x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'pct', type: ['number', 'null'], description: 'The share as a percentage, one decimal. Null when it is not a share or the denominator is 0.', example: 30.0, x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'hint', type: ['string', 'null'], description: 'How the figure is defined. Null when none.', example: 'every survey in the builder, whatever its status', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'delta', type: ['string', 'null'], description: 'Preformatted signed change, for example +37%. Null when none.', example: '+37%', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'delta_dir', type: 'string', description: 'Direction of the change: up, down or flat.', example: 'flat', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'pct_label', type: ['string', 'null'], description: 'What the percentage is of. Null when none.', example: 'of surveys created', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'suffix', type: ['string', 'null'], description: 'A unit to print after the value, for example %. Null when none.', example: '%', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'decimals', type: ['integer', 'null'], format: 'int64', description: 'Decimal places to show the value with. Null for a whole number.', example: 1, x: ['ork-visibility' => 'admin']),
    ]
)]
final class AdminReleaseKpi
{
}

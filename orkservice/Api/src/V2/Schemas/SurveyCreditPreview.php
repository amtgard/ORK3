<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Dry run of switching a credit on (inside SurveyCreditMine). Attributes only. Every property is `authenticated`: the
 * routes that return it need a signed-in caller and are decided by their policy, so the tier only keeps the fields
 * from an anonymous caller.
 */
#[OA\Schema(
    schema: 'SurveyCreditPreview',
    description: 'What switching an organization\'s survey credit on would do now.',
    properties: [
        new OA\Property(property: 'eligible_now', type: 'integer', description: 'Responses that would be credited at once.', example: 12, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'no_notice', type: 'integer', description: 'Of this org\'s players who chose full ORK data without being told about a credit: how many get none.', example: 2, x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class SurveyCreditPreview
{
}

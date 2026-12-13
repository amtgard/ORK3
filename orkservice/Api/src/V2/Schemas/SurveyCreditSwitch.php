<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * One survey credit switch (ork_survey_credit). Attributes only. Every property is `authenticated`: the routes that
 * return it need a signed-in caller and are decided by their policy, so the tier only keeps the fields from an
 * anonymous caller.
 */
#[OA\Schema(
    schema: 'SurveyCreditSwitch',
    description: 'One organization\'s bonus-credit switch for a survey.',
    properties: [
        new OA\Property(property: 'credit_id', type: 'integer', format: 'int64', description: 'Switch id.', example: 12, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'grantor_type', type: 'string', description: 'Kind of organization that grants.', example: 'kingdom', enum: ['kingdom', 'park'], x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'grantor_id', type: 'integer', format: 'int64', description: 'That kingdom or park.', example: 14, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'grantor_name', type: 'string', description: 'Its name.', example: 'Crystal Groves', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'enabled_at', type: ['string', 'null'], format: 'local-date-time', description: 'When the switch was first turned on, local to the ORK.', example: '2026-11-05T12:00:00', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'disabled_at', type: ['string', 'null'], format: 'local-date-time', description: 'When it was turned off, local to the ORK; null while on.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'enabled', type: 'boolean', description: 'The switch is on.', example: true, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'granted', type: 'integer', description: 'Credits granted under this switch.', example: 37, x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class SurveyCreditSwitch
{
}

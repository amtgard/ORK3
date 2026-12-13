<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * The switch of the org the caller acts for (inside SurveyCredit). Attributes only. Every property is `authenticated`:
 * the routes that return it need a signed-in caller and are decided by their policy, so the tier only keeps the fields
 * from an anonymous caller.
 */
#[OA\Schema(
    schema: 'SurveyCreditMine',
    description: 'The caller\'s own organization\'s credit switch for a survey and what they may do with it.',
    properties: [
        new OA\Property(property: 'grantor_type', type: 'string', description: 'Kind of organization.', example: 'park', enum: ['kingdom', 'park'], x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'grantor_id', type: 'integer', format: 'int64', description: 'That kingdom or park.', example: 210, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'name', type: 'string', description: 'Its name.', example: 'Dragonspire', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'config_id', type: ['integer', 'null'], format: 'int64', description: 'Its switch, if it ever had one; null otherwise.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'enabled', type: 'boolean', description: 'Its switch is on.', example: false, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'can_enable', type: 'boolean', description: 'The caller may switch it on now.', example: true, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'can_disable', type: 'boolean', description: 'The caller may switch it off now.', example: false, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'blocked_reason', type: 'string', description: 'Why it cannot be switched on; empty when it can.', example: '', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'covered_by', description: 'An earlier switch that already covers all of this org\'s players; null when none.', oneOf: [new OA\Schema(ref: '#/components/schemas/SurveyCreditCoveredBy'), new OA\Schema(type: 'null')], x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'preview', description: 'What switching on would do now; null while it is on.', oneOf: [new OA\Schema(ref: '#/components/schemas/SurveyCreditPreview'), new OA\Schema(type: 'null')], x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class SurveyCreditMine
{
}

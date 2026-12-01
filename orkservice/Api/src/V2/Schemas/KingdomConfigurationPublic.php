<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * The public part of a kingdom's configuration: an allow-list of seven keys (P2-39). Every other configuration row,
 * dues money included, is omitted. Attributes only.
 */
#[OA\Schema(
    schema: 'KingdomConfigurationPublic',
    description: 'The configuration settings of a kingdom that any caller may read. Other settings (dues amounts, attendance minimums) are officer only and are not part of this object.',
    required: [
        'average_period_type', 'average_period_length', 'dues_period_type', 'dues_period_length', 'atlas_color',
        'count_online_attendance', 'award_recs_public', 'qual_test_reeve_enabled', 'qual_test_corpora_enabled',
    ],
    properties: [
        new OA\Property(property: 'average_period_type', type: ['string', 'null'], enum: ['month', 'week', null], description: 'Unit of the attendance averaging window (`AveragePeriod`); null when the kingdom has no setting.', example: 'month', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'average_period_length', type: ['integer', 'null'], description: 'Length of the attendance averaging window, in units of average_period_type; null when not set.', example: 6, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'dues_period_type', type: ['string', 'null'], enum: ['month', 'week', null], description: 'Unit of the dues period (`DuesPeriod`); null when the kingdom has no setting.', example: 'month', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'dues_period_length', type: ['integer', 'null'], description: 'Length of the dues period, in units of dues_period_type; null when not set. The dues amount itself is never public.', example: 6, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'atlas_color', type: ['string', 'null'], description: 'Colour of the kingdom on the Atlas map as stored (six hex digits, usually without a leading #); null when not set.', example: 'FE7569', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'count_online_attendance', type: 'boolean', description: 'Whether online sign-ins count toward voting eligibility (`CountOnlineAttendance`); true when the kingdom has no setting.', example: true, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'award_recs_public', type: 'boolean', description: 'Whether award recommendations are visible to everyone (`AwardRecsPublic`); true when the kingdom has no setting.', example: true, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'qual_test_reeve_enabled', type: 'boolean', description: 'Whether the kingdom runs the Reeve qualification test (`QualTestReeveEnabled`); false when the kingdom has no setting.', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'qual_test_corpora_enabled', type: 'boolean', description: 'Whether the kingdom runs the Corpora qualification test (`QualTestCorporaEnabled`); false when the kingdom has no setting.', example: false, x: ['ork-visibility' => 'public']),
    ]
)]
final class KingdomConfigurationPublic
{
}

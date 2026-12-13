<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Body of PATCH /v2/kingdoms/{kingdom_id}/configuration (P3-28a). Attributes only. The properties ARE the stored setting
 * names (`AveragePeriod`, not `average_period`): the response lists settings by `key`, and the key is the identity of a
 * setting. Only the settings named here can be written; any other name, `AccountPointers` (the treasury map) included, is
 * an unknown property (422). `OrgUnitTerm` is not here: nothing reads it. Absent settings are left unchanged.
 */
#[OA\Schema(
    schema: 'KingdomConfigurationPatch',
    description: 'Settings to change, by their stored names; absent settings are left unchanged. The minimums and maximum may be null for none.',
    additionalProperties: false,
    example: ['AveragePeriod' => ['type' => 'month', 'period' => 6], 'DuesAmount' => 10, 'AtlasColor' => 'FE7569', 'AwardRecsPublic' => 1],
    properties: [
        new OA\Property(property: 'AveragePeriod', ref: '#/components/schemas/KingdomPeriodInput', description: 'Window the attendance averages cover.'),
        new OA\Property(property: 'AttendanceWeeklyMinimum', type: ['integer', 'null'], minimum: 0, maximum: 1000000, description: 'Weekly attendance minimum; null for none.', example: 1),
        new OA\Property(property: 'AttendanceDailyMinimum', type: ['integer', 'null'], minimum: 0, maximum: 1000000, description: 'Daily attendance minimum; null for none.', example: 6),
        new OA\Property(property: 'AttendanceCreditMinimum', type: ['integer', 'null'], minimum: 0, maximum: 1000000, description: 'Credit minimum; null for none.', example: 9),
        new OA\Property(property: 'MonthlyCreditMaximum', type: ['integer', 'null'], minimum: 0, maximum: 1000000, description: 'Monthly credit maximum; null for none.', example: 6),
        new OA\Property(property: 'DuesPeriod', ref: '#/components/schemas/KingdomPeriodInput', description: 'Length of one dues period.'),
        new OA\Property(property: 'DuesAmount', type: 'number', minimum: 0, maximum: 1000000, description: 'Dues amount.', example: 10),
        new OA\Property(property: 'KingdomDuesTake', type: 'number', minimum: 0, maximum: 1000000, description: 'The kingdom\'s share of the dues.', example: 7),
        new OA\Property(property: 'AtlasColor', type: 'string', pattern: '^[0-9a-fA-F]{6}$', description: 'Colour of the kingdom on the Atlas: six hex digits, no `#`; stored upper-case.', example: 'FE7569'),
        new OA\Property(property: 'AwardRecsPublic', type: 'integer', enum: [0, 1], description: '1 shows award recommendations to everyone, 0 keeps them private.', example: 1),
        new OA\Property(property: 'IncludePrincipalityInStatistics', type: 'integer', enum: [0, 1], description: '1 counts the kingdom\'s principalities in its statistics.', example: 0),
        new OA\Property(property: 'CountOnlineAttendance', type: 'integer', enum: [0, 1], description: '1 counts online attendance.', example: 1),
        new OA\Property(property: 'QualTestReeveEnabled', type: 'integer', enum: [0, 1], description: '1 turns the Reeve qualification test on.', example: 1),
        new OA\Property(property: 'QualTestCorporaEnabled', type: 'integer', enum: [0, 1], description: '1 turns the Corpora qualification test on.', example: 0),
    ]
)]
final class KingdomConfigurationPatch
{
}

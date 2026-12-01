<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * One player of a kingdom or park evaluated against the kingdom's voting rules (GET /v2/reports/voting-eligible).
 * Attributes only. Only officers with edit authority over the org reach the route, and every listed player lives
 * in it. Each row is evaluated against the org the report is for (J-5): waiver and dues are officer tier over that org.
 */
#[OA\Schema(
    schema: 'VotingEligiblePlayer',
    description: 'An active player of the org and how they stand against each voting requirement of their kingdom.',
    required: ['player_id', 'persona', 'park_id', 'park_name', 'kingdom_id', 'kingdom_name', 'eligible', 'attendance_count', 'member_since', 'membership_ok', 'suspended', 'suspended_until', 'province_eligible', 'active_member', 'active_knight'],
    properties: [
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', description: 'Player id.', example: 12, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'persona', type: 'string', description: 'Persona.', example: 'Bob the Bold', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_id', type: 'integer', format: 'int64', description: 'Home park id.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_name', type: 'string', description: 'Home park name.', example: 'Dragonspire', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_id', type: 'integer', format: 'int64', description: 'Home kingdom id.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_name', type: 'string', description: 'Home kingdom name.', example: 'Rising Winds', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'eligible', type: 'boolean', description: 'True when the player meets every kingdom voting requirement.', example: true, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'attendance_count', type: 'integer', description: 'Attendance counted in the rules\' window, in the rules\' unit (weeks, days or sign-ins).', example: 9, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'member_since', type: ['string', 'null'], format: 'date', description: 'Membership date the rules count from; null when not recorded.', example: '2024-02-10', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'membership_ok', type: 'boolean', description: 'True when the minimum membership time is met.', example: true, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'suspended', type: 'boolean', description: 'True while the player is suspended.', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'suspended_until', type: ['string', 'null'], format: 'date', description: 'Last day of the suspension; null when not suspended or indefinite.', example: null, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'province_eligible', type: ['boolean', 'null'], description: 'Eligibility at the home park alone, for kingdoms with province voting; null otherwise.', example: null, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'active_member', type: ['boolean', 'null'], description: 'Active-member standing, for kingdoms that define it; null otherwise.', example: null, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'active_knight', type: 'boolean', description: 'True for a knight who meets the kingdom\'s active-knight threshold.', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'waivered', type: 'boolean', description: 'True when a signed waiver is on file. Officer or admin only.', example: true, x: ['ork-visibility' => 'officer']),
        new OA\Property(property: 'dues_paid', type: 'boolean', description: 'True when dues count as paid (or an office stands in for them, where the kingdom allows). Officer or admin only.', example: true, x: ['ork-visibility' => 'officer']),
        new OA\Property(property: 'dues_until', type: ['string', 'null'], format: 'date', description: 'Paid-through date; null when unpaid or paid for life. Officer or admin only.', example: '2027-06-01', x: ['ork-visibility' => 'officer']),
    ]
)]
final class VotingEligiblePlayer
{
}

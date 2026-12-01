<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'VotingRuleSet',
    description: 'A kingdom\'s stored voting-eligibility rules, as the voting eligibility report applies them. A rule the kingdom does not use is 0 or false (membership_mode defaults to park_member_since).',
    required: ['kingdom_id', 'attendance_required', 'months_window', 'min_membership_months', 'attendance_mode', 'province_mode', 'week_offset', 'kingdom_event_bonus', 'active_knight_threshold', 'active_member_threshold', 'all_kingdoms', 'days_window', 'min_age', 'max_credits_per_event', 'max_outside_kingdom_credits', 'week_snap', 'membership_mode', 'show_event_count', 'exclude_events', 'waiver_age_months', 'min_distinct_months', 'home_park_only', 'dues_home_park_only', 'office_counts_as_dues', 'require_kingdom_event'],
    properties: [
        new OA\Property(property: 'kingdom_id', type: 'integer', format: 'int64', description: 'Kingdom or principality the rule set belongs to.', example: 14, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'attendance_required', type: 'integer', description: 'Sign-ins, days or weeks of attendance required in the window, by attendance mode.', example: 6, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'months_window', type: 'integer', description: 'Months of history the window covers (0 when a day window is used).', example: 6, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'min_membership_months', type: 'integer', description: 'Months of membership required.', example: 6, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'attendance_mode', type: 'string', enum: ['count', 'days', 'weeks'], description: 'How attendance is counted: sign-ins, distinct days or distinct weeks.', example: 'weeks', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'province_mode', type: 'boolean', description: 'True when attendance is counted within the province rather than the kingdom.', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'week_offset', type: 'integer', description: 'Offset in days of the week start used when counting weeks; 0 when unused.', example: 0, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_event_bonus', type: 'boolean', description: 'True when a kingdom event counts as extra attendance.', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'active_knight_threshold', type: 'integer', description: 'Attendance a knight needs to count as active; 0 when unused.', example: 0, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'active_member_threshold', type: 'integer', description: 'Attendance a member needs to count as active; 0 when unused.', example: 0, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'all_kingdoms', type: 'boolean', description: 'True when attendance anywhere counts, not only in this kingdom.', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'days_window', type: 'integer', description: 'Days of history the window covers; 0 when a month window is used.', example: 0, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'min_age', type: 'integer', description: 'Minimum age in years; 0 when none. The ORK holds no birth dates, so officers confirm it by hand.', example: 0, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'max_credits_per_event', type: 'integer', description: 'Most credits one event may add; 0 when unlimited.', example: 0, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'max_outside_kingdom_credits', type: 'integer', description: 'Most credits earned outside the kingdom that count; 0 when unlimited.', example: 0, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'week_snap', type: 'boolean', description: 'True when the window start snaps to a week boundary.', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'membership_mode', type: 'string', enum: ['park_member_since', 'first_attendance'], description: 'What membership age is measured from: the park member-since date or the first attendance in the kingdom.', example: 'park_member_since', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'show_event_count', type: 'boolean', description: 'True when the report also shows how many counted sign-ins were at events.', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'exclude_events', type: 'boolean', description: 'True when only non-event (park day) sign-ins count.', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'waiver_age_months', type: 'integer', description: 'Months a waiver must have been on file; 0 when unused. It is shown as a caveat, not checked.', example: 0, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'min_distinct_months', type: 'integer', description: 'Counted sign-ins must fall in at least this many calendar months; 0 when unused.', example: 0, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'home_park_only', type: 'boolean', description: 'True when only sign-ins at their own home park count.', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'dues_home_park_only', type: 'boolean', description: 'True when dues must be paid at their own home park.', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'office_counts_as_dues', type: 'boolean', description: 'True when holding a kingdom or park office stands in for dues.', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'require_kingdom_event', type: 'boolean', description: 'True when at least one counted sign-in must be at a kingdom-sponsored event.', example: false, x: ['ork-visibility' => 'public']),
    ]
)]
final class VotingRuleSet
{
}

<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Attendance of one day or week (GET /v2/reports/attendance-summary). Attributes only (R-12). */
#[OA\Schema(
    schema: 'ReportAttendanceSummaryRow',
    description: 'Attendance of one day or week (GET /v2/reports/attendance-summary).',
    required: ['date', 'year', 'week', 'attendees', 'distinct_players', 'distinct_in_person', 'distinct_online', 'distinct_online_only', 'event_id', 'occurrence_id', 'event_name'],
    properties: [
        new OA\Property(property: 'date', type: ['string', 'null'], format: 'date', description: 'Last day of the group.', example: '2026-11-14', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'year', type: 'integer', description: 'Year of the group.', example: 2026, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'week', type: 'integer', description: 'ISO-style week of the group.', example: 46, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'attendees', type: 'integer', description: 'Sign-ins in the group.', example: 54, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'distinct_players', type: 'integer', description: 'Distinct players in the group.', example: 50, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'distinct_in_person', type: 'integer', description: 'Distinct players with an in-person sign-in.', example: 48, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'distinct_online', type: 'integer', description: 'Distinct players with an online sign-in.', example: 4, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'distinct_online_only', type: 'integer', description: 'Distinct players who signed in online and not in person.', example: 2, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'event_id', type: ['integer', 'null'], description: 'Event the sign-ins belong to; null for a park day or a weekly group.', example: 41, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'occurrence_id', type: ['integer', 'null'], description: 'Event occurrence the sign-ins belong to; null for a park day or a weekly group.', example: 88, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'event_name', type: ['string', 'null'], description: 'Name of the event; null when none.', example: 'Spring War', x: ['ork-visibility' => 'public']),
    ]
)]
final class ReportAttendanceSummaryRow
{
}

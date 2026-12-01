<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Attendance and RSVPs of one event occurrence (GET /v2/reports/event-attendance). Attributes only (R-12). */
#[OA\Schema(
    schema: 'ReportEventAttendanceRow',
    description: 'Attendance and RSVPs of one event occurrence (GET /v2/reports/event-attendance).',
    required: ['event_id', 'event_name', 'has_heraldry', 'park_id', 'park_name', 'park_abbreviation', 'occurrence_id', 'start', 'end', 'price', 'city', 'province', 'attendance_count', 'rsvp_count'],
    properties: [
        new OA\Property(property: 'event_id', type: 'integer', description: 'Event id.', example: 41, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'event_name', type: 'string', description: 'Event name.', example: 'Spring War', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'has_heraldry', type: 'boolean', description: 'True when the event has a heraldry image.', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_id', type: ['integer', 'null'], description: 'Park the event belongs to; null for a kingdom event.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_name', type: ['string', 'null'], description: 'Park name; null for a kingdom event.', example: 'Dragonspire', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_abbreviation', type: ['string', 'null'], description: 'Park abbreviation; null for a kingdom event.', example: 'DS', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'occurrence_id', type: 'integer', description: 'Event occurrence id.', example: 88, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'start', type: ['string', 'null'], format: 'local-date-time', description: 'Start, wall-clock at the event; null when none is recorded.', example: '2026-12-12T10:00:00', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'end', type: ['string', 'null'], format: 'local-date-time', description: 'End, wall-clock at the event; null when none is recorded.', example: '2026-12-13T16:00:00', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'price', type: ['number', 'null'], description: 'Base admission price as entered; null when none.', example: 15, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'city', type: ['string', 'null'], description: 'City of the occurrence; null when none.', example: 'Springfield', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'province', type: ['string', 'null'], description: 'State or province of the occurrence; null when none.', example: 'IL', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'attendance_count', type: 'integer', description: 'Sign-ins recorded for the occurrence.', example: 80, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'rsvp_count', type: 'integer', description: 'RSVPs for the occurrence.', example: 95, x: ['ork-visibility' => 'public']),
    ]
)]
final class ReportEventAttendanceRow
{
}

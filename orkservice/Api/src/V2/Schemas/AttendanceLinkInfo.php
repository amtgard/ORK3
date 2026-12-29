<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** What a sign-in link is for, by its token. Never carries the token itself. Attributes only. */
#[OA\Schema(
    schema: 'AttendanceLinkInfo',
    description: 'What a sign-in link is for, by its token. Never carries the token itself.',
    required: ['attendance_link_id', 'scope_type', 'credits', 'online', 'park_id', 'kingdom_id', 'event_id', 'event_name', 'occurrence_id', 'expires_at'],
    properties: [
        new OA\Property(property: 'attendance_link_id', type: 'integer', format: 'int64', description: 'Link id.', example: 88, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'scope_type', type: 'string', enum: ['park', 'kingdom', 'event'], description: 'What the link signs players in to.', example: 'park', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_id', type: ['integer', 'null'], format: 'int64', description: 'Park, for a park link.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_id', type: ['integer', 'null'], format: 'int64', description: 'Kingdom, for a kingdom link.', example: null, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'event_id', type: ['integer', 'null'], format: 'int64', description: 'Event, for an event link.', example: null, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'event_name', type: ['string', 'null'], description: 'Name of that event.', example: null, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'occurrence_id', type: ['integer', 'null'], format: 'int64', description: 'Occurrence, for an event link.', example: null, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'credits', type: 'number', description: 'Credits a sign-in earns.', example: 1, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'expires_at', type: ['string', 'null'], format: 'date-time', description: 'When the link stops working (UTC).', example: '2026-12-02T03:00:00Z', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'online', type: 'boolean', description: 'True for an online sign-in link.', example: false, x: ['ork-visibility' => 'public']),
    ]
)]
final class AttendanceLinkInfo
{
}

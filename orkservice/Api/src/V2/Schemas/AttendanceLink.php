<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** An active attendance sign-in link of a park, kingdom or event. The link_token is a capability secret and is shown to the callers the route admits. Attributes only. */
#[OA\Schema(
    schema: 'AttendanceLink',
    description: 'An active attendance sign-in link of a park, kingdom or event. The link_token is a capability secret and is shown to the callers the route admits.',
    required: ['attendance_link_id', 'credits', 'expires_at', 'online', 'park_id', 'park_name'],
    properties: [
        new OA\Property(property: 'attendance_link_id', type: 'integer', format: 'int64', description: 'Link id.', example: 88, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'link_token', type: ['string', 'null'], description: 'The secret in the link\'s URL: whoever holds it may sign in with it. Only callers the route\'s policy admits (officers of the park or kingdom, event staff with the attendance flag) reach it.', example: '0f1e2d3c4b5a69788796a5b4c3d2e1f00f1e2d3c4b5a6978', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'credits', type: 'number', description: 'Credits a sign-in through the link earns.', example: 1, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'expires_at', type: ['string', 'null'], format: 'date-time', description: 'When the link stops working (UTC).', example: '2026-12-02T03:00:00Z', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_id', type: ['integer', 'null'], format: 'int64', description: 'Park of the link; null for a kingdom or event link.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_name', type: ['string', 'null'], description: 'Name of that park.', example: 'Mists of Avalon', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'online', type: 'boolean', description: 'True for an online sign-in link.', example: false, x: ['ork-visibility' => 'public']),
    ]
)]
final class AttendanceLink
{
}

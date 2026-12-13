<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** One point of a trend series. Only `date` is always present; the other members belong to one series each, as their descriptions say, and a point carries only its own series' members. Attributes only (R-14). Every property is public: the website's public Recap page and its JSON show the same aggregates and award personas to a logged-out visitor. */
#[OA\Schema(
    schema: 'TrendPoint',
    description: 'One point of a trend series. Only `date` is always present; the other members belong to one series each, as their descriptions say, and a point carries only its own series\' members.',
    required: ['date', 'visitors', 'requests', 'blocked', 'cache_hits', 'bytes', 'requests_global', 'blocked_global', 'browsers', 'in_app', 'apps', 'total', 'players'],
    properties: [
        new OA\Property(property: 'date', type: 'string', format: 'date', description: 'The week\'s Monday (traffic, weekly_active_players) or the day (signins).', example: '2026-11-23', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'visitors', type: ['number', 'null'], description: 'traffic series only: Distinct human visitors that week. Null in the other series, and when the source was unavailable that week.', example: 1000, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'requests', type: ['number', 'null'], description: 'traffic series only: Requests to the ORK (US and Canada). Null in the other series, and when the source was unavailable that week.', example: 1000, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'blocked', type: ['number', 'null'], description: 'traffic series only: ORK requests blocked or challenged. Null in the other series, and when the source was unavailable that week.', example: 1000, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'cache_hits', type: ['number', 'null'], description: 'traffic series only: ORK requests answered from the edge cache. Null in the other series, and when the source was unavailable that week.', example: 1000, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'bytes', type: ['number', 'null'], description: 'traffic series only: Bytes served for the ORK. Null in the other series, and when the source was unavailable that week.', example: 1000, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'requests_global', type: ['number', 'null'], description: 'traffic series only: Requests to the whole web zone. Null in the other series, and when the source was unavailable that week.', example: 1000, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'blocked_global', type: ['number', 'null'], description: 'traffic series only: Whole-zone requests blocked or challenged. Null in the other series, and when the source was unavailable that week.', example: 1000, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'browsers', type: ['integer', 'null'], description: 'signins series only: Sign-ins from web browsers. Null in the other series.', example: 100, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'in_app', type: ['integer', 'null'], description: 'signins series only: Sign-ins from in-app browsers. Null in the other series.', example: 100, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'apps', type: ['integer', 'null'], description: 'signins series only: Sign-ins from community apps. Null in the other series.', example: 100, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'total', type: ['integer', 'null'], description: 'signins series only: All sign-ins that day. Null in the other series.', example: 100, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'players', type: ['integer', 'null'], description: 'weekly_active_players series only: distinct players with attendance that week. Null in the other series.', example: 900, x: ['ork-visibility' => 'public']),
    ]
)]
final class TrendPoint
{
}

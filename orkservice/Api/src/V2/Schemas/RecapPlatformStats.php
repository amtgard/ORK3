<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Edge-network traffic figures for the week, as stored by the weekly job. Any figure is null when its source was unavailable. Attributes only (R-14). Every property is public: the website's public Recap page and its JSON show the same aggregates and award personas to a logged-out visitor. */
#[OA\Schema(
    schema: 'RecapPlatformStats',
    description: 'Edge-network traffic figures for the week, as stored by the weekly job. Any figure is null when its source was unavailable.',
    required: ['requests', 'bytes', 'cache_hits', 'cached_bytes', 'origin_bytes', 'requests_us', 'requests_ca', 'blocked_or_challenged', 'requests_global', 'bytes_global', 'blocked_global', 'origin_requests', 'cf_page_requests', 'cache_hits_global', 'cached_bytes_global', 'origin_requests_global', 'cf_page_requests_global', 'stats_version', 'top_other_host'],
    properties: [
        new OA\Property(property: 'requests', type: ['number', 'null'], description: 'Requests to the ORK (US and Canada). Null when the source was unavailable that week.', example: 1234, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'bytes', type: ['number', 'null'], description: 'Bytes served for the ORK. Null when the source was unavailable that week.', example: 1234, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'cache_hits', type: ['number', 'null'], description: 'ORK requests answered from the edge cache. Null when the source was unavailable that week.', example: 1234, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'cached_bytes', type: ['number', 'null'], description: 'Bytes served from the edge cache. Null when the source was unavailable that week.', example: 1234, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'origin_bytes', type: ['number', 'null'], description: 'Bytes fetched from the origin. Null when the source was unavailable that week.', example: 1234, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'requests_us', type: ['number', 'null'], description: 'ORK requests from the US. Null when the source was unavailable that week.', example: 1234, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'requests_ca', type: ['number', 'null'], description: 'ORK requests from Canada. Null when the source was unavailable that week.', example: 1234, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'blocked_or_challenged', type: ['number', 'null'], description: 'ORK requests blocked or challenged at the edge. Null when the source was unavailable that week.', example: 1234, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'requests_global', type: ['number', 'null'], description: 'Requests to the whole web zone, worldwide. Null when the source was unavailable that week.', example: 1234, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'bytes_global', type: ['number', 'null'], description: 'Bytes served for the whole web zone. Null when the source was unavailable that week.', example: 1234, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'blocked_global', type: ['number', 'null'], description: 'Whole-zone requests blocked or challenged. Null when the source was unavailable that week.', example: 1234, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'origin_requests', type: ['number', 'null'], description: 'ORK requests that reached the origin. Null when the source was unavailable that week.', example: 1234, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'cf_page_requests', type: ['number', 'null'], description: 'ORK requests answered by edge challenge pages. Null when the source was unavailable that week.', example: 1234, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'cache_hits_global', type: ['number', 'null'], description: 'Whole-zone requests answered from the edge cache. Null when the source was unavailable that week.', example: 1234, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'cached_bytes_global', type: ['number', 'null'], description: 'Whole-zone bytes served from the edge cache. Null when the source was unavailable that week.', example: 1234, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'origin_requests_global', type: ['number', 'null'], description: 'Whole-zone requests that reached an origin. Null when the source was unavailable that week.', example: 1234, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'cf_page_requests_global', type: ['number', 'null'], description: 'Whole-zone requests answered by edge challenge pages. Null when the source was unavailable that week.', example: 1234, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'stats_version', type: ['number', 'null'], description: 'Version of the stats layout the week was stored with. Null when the source was unavailable that week.', example: 1234, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'top_other_host', description: 'The busiest other host of the zone; null when none or not stored.', oneOf: [new OA\Schema(ref: '#/components/schemas/RecapTopOtherHost'), new OA\Schema(type: 'null')], x: ['ork-visibility' => 'public']),
    ]
)]
final class RecapPlatformStats
{
}

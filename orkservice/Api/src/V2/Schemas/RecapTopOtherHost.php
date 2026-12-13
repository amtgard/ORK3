<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** The busiest other host of the shared web zone, by traffic stopped at the edge. Attributes only (R-14). Every property is public: the website's public Recap page and its JSON show the same aggregates and award personas to a logged-out visitor. */
#[OA\Schema(
    schema: 'RecapTopOtherHost',
    description: 'The busiest other host of the shared web zone, by traffic stopped at the edge.',
    required: ['host', 'requests', 'stopped'],
    properties: [
        new OA\Property(property: 'host', type: 'string', description: 'Host name.', example: 'wiki.example.org', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'requests', type: 'integer', description: 'Requests in the week.', example: 1200, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'stopped', type: 'integer', description: 'Requests stopped at the edge.', example: 300, x: ['ork-visibility' => 'public']),
    ]
)]
final class RecapTopOtherHost
{
}

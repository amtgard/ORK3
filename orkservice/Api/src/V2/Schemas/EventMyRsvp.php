<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** The caller's RSVP to one occurrence with the occurrence's totals (PUT and DELETE .../rsvps/me). Attributes only. */
#[OA\Schema(
    schema: 'EventMyRsvp',
    description: 'The caller\'s answer to an occurrence\'s RSVP after the change, with the occurrence\'s totals.',
    properties: [
        new OA\Property(property: 'occurrence_id', type: 'integer', format: 'int64', description: 'Occurrence id.', example: 412, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'status', type: ['string', 'null'], enum: ['going', 'interested', null], description: 'The caller\'s answer; null once withdrawn.', example: 'going', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'going', type: 'integer', description: 'RSVPs marked going.', example: 14, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'interested', type: 'integer', description: 'RSVPs marked interested.', example: 5, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'total', type: 'integer', description: 'All RSVPs.', example: 19, x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class EventMyRsvp
{
}

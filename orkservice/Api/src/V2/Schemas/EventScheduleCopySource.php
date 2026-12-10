<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** An occurrence whose schedule can be copied into this one (GET …/schedule/copy-sources). Attributes only. */
#[OA\Schema(
    schema: 'EventScheduleCopySource',
    description: 'An occurrence with a schedule that a schedule manager may copy into this occurrence.',
    required: ['event_id', 'occurrence_id', 'name', 'start_date', 'item_count', 'same_event'],
    properties: [
        new OA\Property(property: 'event_id', type: 'integer', format: 'int64', description: 'Event of the source occurrence.', example: 88, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'occurrence_id', type: 'integer', format: 'int64', description: 'Source occurrence id.', example: 405, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'name', type: 'string', description: 'Name of the source event.', example: 'Midwinter Melee', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'start_date', type: ['string', 'null'], format: 'date', description: 'Start date of the source occurrence (local to the event); null when none is recorded.', example: '2025-12-13', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'item_count', type: 'integer', description: 'Schedule items it holds.', example: 12, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'same_event', type: 'boolean', description: 'True for another occurrence of this same event.', example: true, x: ['ork-visibility' => 'public']),
    ]
)]
final class EventScheduleCopySource
{
}

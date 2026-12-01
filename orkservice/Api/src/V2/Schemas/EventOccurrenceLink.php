<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** One external link of an occurrence (public on the event page). Attributes only. */
#[OA\Schema(
    schema: 'EventOccurrenceLink',
    description: 'An external link shown on the occurrence.',
    required: ['title', 'url', 'icon'],
    properties: [
        new OA\Property(property: 'title', type: 'string', description: 'Link label.', example: 'Facebook event', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'url', type: 'string', description: 'Link target as entered.', example: 'https://example.org/e/1', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'icon', type: ['string', 'null'], description: 'Icon name chosen on the website; null when none.', example: 'facebook', x: ['ork-visibility' => 'public']),
    ]
)]
final class EventOccurrenceLink
{
}

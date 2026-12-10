<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** A kingdom or principality with its details and public configuration (GET /v2/kingdoms/{kingdom_id}). Attributes only. */
#[OA\Schema(
    schema: 'Kingdom',
    description: 'A kingdom or principality: identity, parent, description, links and the public part of its configuration. Everything is what the kingdom page shows a logged-out visitor.',
    required: ['kingdom_id', 'name', 'abbreviation', 'parent_kingdom_id', 'active', 'is_principality', 'description', 'url', 'heraldry_url', 'configuration'],
    properties: [
        new OA\Property(property: 'kingdom_id', type: 'integer', format: 'int64', description: 'Kingdom id.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'name', type: 'string', description: 'Kingdom name.', example: 'Rising Winds', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'abbreviation', type: ['string', 'null'], description: 'Kingdom abbreviation; null when none is set.', example: 'RW', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'parent_kingdom_id', type: ['integer', 'null'], format: 'int64', description: 'Parent kingdom id for a principality; null for a kingdom.', example: null, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'active', type: 'boolean', description: 'False when the kingdom is retired.', example: true, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'is_principality', type: 'boolean', description: 'True when the kingdom has a parent kingdom.', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'description', type: ['string', 'null'], description: 'Free-text description of the kingdom; null when empty.', example: 'A kingdom of the Pacific Northwest.', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'url', type: ['string', 'null'], description: 'The kingdom\'s own website; null when none is set.', example: 'https://example.org', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'heraldry_url', type: ['string', 'null'], description: 'Address of the kingdom\'s heraldry image; null when none has been uploaded.', example: '/assets/kingdoms/0003.jpg?v=1700000000', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'configuration', ref: '#/components/schemas/KingdomConfigurationPublic', description: 'The public configuration settings.', x: ['ork-visibility' => 'public']),
    ]
)]
final class Kingdom
{
}

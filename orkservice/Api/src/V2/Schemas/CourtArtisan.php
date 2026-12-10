<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * A person credited on a court line for its scroll or regalia work. Attributes only. Every property is `authenticated`: the routes that return it are
 * decided by the route's policy (court.manage, court.scope or a signed-in caller), so the tier only keeps the fields
 * from an anonymous caller.
 */
#[OA\Schema(
    schema: 'CourtArtisan',
    description: 'A person credited on a court line for its scroll or regalia work.',
    properties: [
        new OA\Property(property: 'artisan_id', type: 'integer', format: 'int64', description: 'Artisan credit id.', example: 5301, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'player_id', type: ['integer', 'null'], format: 'int64', description: 'The artisan\'s player id; null when the record has none.', example: 7001, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'persona', type: ['string', 'null'], description: 'The artisan\'s persona; null when unknown.', example: 'Maker Brightwater', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'is_legend', type: 'boolean', description: 'True when the artisan is a Legend (In Memoriam).', example: false, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'contribution', type: 'string', description: 'What the artisan contributed, as typed by the court manager.', example: 'Calligraphy', x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class CourtArtisan
{
}

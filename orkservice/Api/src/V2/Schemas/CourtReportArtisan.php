<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * An artisan credited on a reported honor. Attributes only. Every property is `authenticated`: court reports are login-only on the website (P2-08), so
 * the route requires a signed-in caller and the tier keeps the fields from an anonymous one.
 */
#[OA\Schema(
    schema: 'CourtReportArtisan',
    description: 'An artisan credited on a reported honor.',
    properties: [
        new OA\Property(property: 'player_id', type: ['integer', 'null'], format: 'int64', description: 'The artisan\'s player id; null when none.', example: 7001, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'persona', type: ['string', 'null'], description: 'The artisan\'s persona; null when unknown.', example: 'Maker Brightwater', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'contribution', type: 'string', description: 'What the artisan contributed.', example: 'Calligraphy', x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class CourtReportArtisan
{
}

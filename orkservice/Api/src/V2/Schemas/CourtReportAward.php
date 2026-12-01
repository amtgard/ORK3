<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * One honor given at a completed court. Attributes only. Every property is `authenticated`: court reports are login-only on the website (P2-08), so
 * the route requires a signed-in caller and the tier keeps the fields from an anonymous one.
 */
#[OA\Schema(
    schema: 'CourtReportAward',
    description: 'One honor given at a completed court.',
    properties: [
        new OA\Property(property: 'line_id', type: 'integer', format: 'int64', description: 'Court line id.', example: 9101, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'recipient_id', type: ['integer', 'null'], format: 'int64', description: 'The recipient\'s player id; null when none.', example: 7002, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'recipient_persona', type: ['string', 'null'], description: 'The recipient\'s persona; null when unknown.', example: 'Sir Alaric', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'recipient_park_abbreviation', type: ['string', 'null'], description: 'Abbreviation of the recipient\'s home park; null when none.', example: 'DS', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'award_name', type: ['string', 'null'], description: 'Name of the award; null when unknown.', example: 'Order of the Griffin', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'is_ladder', type: 'boolean', description: 'True when the award is a ladder (ranked) award.', example: true, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'rank', type: 'integer', description: 'Rank given (0 for a non-ladder award).', example: 3, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'citation', type: ['string', 'null'], description: 'The published citation; null when empty or when it would reveal a hidden recommendation.', example: 'For service to the realm.', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'given_by_id', type: ['integer', 'null'], format: 'int64', description: 'Player id of the giver; null when none.', example: 7003, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'given_by_persona', type: ['string', 'null'], description: 'Persona of the giver; null when none.', example: 'King Aurelian', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'scroll_maker_persona', type: ['string', 'null'], description: 'Persona of the scroll maker; null when none.', example: 'Maker Brightwater', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'regalia_maker_persona', type: ['string', 'null'], description: 'Persona of the regalia maker; null when none.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'artisans', type: 'array', maxItems: 50, description: 'Artisans credited on the honor.', example: [], items: new OA\Items(ref: '#/components/schemas/CourtReportArtisan'), x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class CourtReportAward
{
}

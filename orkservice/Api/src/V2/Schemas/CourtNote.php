<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * A free-text note on a court agenda, ordered with the lines by sort order. Attributes only. Every property is `authenticated`: the routes that return it are
 * decided by the route's policy (court.manage, court.scope or a signed-in caller), so the tier only keeps the fields
 * from an anonymous caller.
 */
#[OA\Schema(
    schema: 'CourtNote',
    description: 'A free-text note on a court agenda, ordered with the lines by sort order.',
    properties: [
        new OA\Property(property: 'court_note_id', type: 'integer', format: 'int64', description: 'Court note id.', example: 8101, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'title', type: 'string', description: 'Note title.', example: 'Opening address', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'details', type: ['string', 'null'], description: 'Note body; null when empty.', example: 'Welcome the visiting monarch.', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'sort_order', type: 'integer', description: 'Position in the running order, shared with the lines.', example: 3, x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class CourtNote
{
}

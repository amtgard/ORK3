<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * One planned or recorded award on a court agenda. Hidden recommendation text is withheld for a manager who may not see it. Attributes only. Every property is `authenticated`: the routes that return it are
 * decided by the route's policy (court.manage, court.scope or a signed-in caller), so the tier only keeps the fields
 * from an anonymous caller.
 */
#[OA\Schema(
    schema: 'CourtLine',
    description: 'One planned or recorded award on a court agenda. Hidden recommendation text is withheld for a manager who may not see it.',
    properties: [
        new OA\Property(property: 'line_id', type: 'integer', format: 'int64', description: 'Court line id.', example: 9101, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'etag', type: 'string', description: 'The line\'s version as an entity tag, exactly the value to send in If-Match on a write.', example: '"rv-4"', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'recipient_id', type: ['integer', 'null'], format: 'int64', description: 'The recipient\'s player id; null when none.', example: 7002, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'recipient_persona', type: ['string', 'null'], description: 'The recipient\'s persona; null when unknown.', example: 'Sir Alaric', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'recipient_is_legend', type: 'boolean', description: 'True when the recipient is a Legend (In Memoriam).', example: false, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'recipient_park_abbreviation', type: ['string', 'null'], description: 'Abbreviation of the recipient\'s home park; null when none.', example: 'DS', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'kingdom_award_id', type: ['integer', 'null'], format: 'int64', description: 'The kingdom award being given; null when none.', example: 412, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'award_id', type: ['integer', 'null'], format: 'int64', description: 'The base award id behind the kingdom award; null when none.', example: 12, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'award_name', type: ['string', 'null'], description: 'Name of the award; null when unknown.', example: 'Order of the Griffin', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'is_ladder', type: 'boolean', description: 'True when the award is a ladder (ranked) award.', example: true, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'is_title', type: 'boolean', description: 'True when the award is a title.', example: false, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'peerage', type: ['string', 'null'], description: 'Peerage the award belongs to; null when none.', example: 'Knight', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'rank', type: 'integer', description: 'Rank being given (0 for a non-ladder award).', example: 3, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'recommendation_id', type: ['integer', 'null'], format: 'int64', description: 'The recommendation backing the line; null for a walk-on or when hidden from this manager.', example: 6001, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'is_walk_on', type: 'boolean', description: 'True when no recommendation backs the line.', example: false, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'sort_order', type: 'integer', description: 'Position in the running order, shared with the notes.', example: 2, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'given_by_id', type: ['integer', 'null'], format: 'int64', description: 'Player id of the giver captured for the line; null when none.', example: 7003, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'given_by_persona', type: ['string', 'null'], description: 'Persona of the giver; null when none.', example: 'King Aurelian', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'pass_to_local', type: 'boolean', description: 'True when the line is marked to be passed to the recipient\'s local park.', example: false, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'notes', type: ['string', 'null'], description: 'Private planning notes; null when empty.', example: 'Bring the green scroll.', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'public_comment', type: ['string', 'null'], description: 'The citation to publish; null when empty. A hidden recommendation reason is never returned here.', example: 'For service to the realm.', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'public_comment_cleared', type: 'boolean', description: 'True when a manager deliberately cleared the citation.', example: false, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'status', type: 'string', description: 'Line status.', example: 'planned', enum: ['planned', 'announced', 'staged', 'given', 'cancelled'], x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'scroll_status', type: 'integer', description: 'Scroll tracking: 0 not started, 1 in progress, 2 done.', example: 1, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'regalia_status', type: 'integer', description: 'Regalia tracking: 0 not started, 1 in progress, 2 done.', example: 0, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'scroll_maker_id', type: ['integer', 'null'], format: 'int64', description: 'Player id of the scroll maker; null when none.', example: 7004, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'scroll_maker_persona', type: ['string', 'null'], description: 'Persona of the scroll maker; null when none.', example: 'Maker Brightwater', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'regalia_maker_id', type: ['integer', 'null'], format: 'int64', description: 'Player id of the regalia maker; null when none.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'regalia_maker_persona', type: ['string', 'null'], description: 'Persona of the regalia maker; null when none.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'rec_reason', type: ['string', 'null'], description: 'The backing recommendation\'s reason; null when none or when the recommendation is hidden from this manager.', example: 'Ran the feast.', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'rec_monarchy_only', type: 'boolean', description: 'True when the backing recommendation is Monarchy Only and hidden from this manager (false for the recipient).', example: false, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'rec_by_persona', type: ['string', 'null'], description: 'Persona of the recommender; null when masked, hidden or none.', example: 'Lady Brigid', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'artisans', type: 'array', maxItems: 50, description: 'Artisans credited on the line.', example: [], items: new OA\Items(ref: '#/components/schemas/CourtArtisan'), x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class CourtLine
{
}

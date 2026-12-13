<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Body of POST /v2/players/{player_id}/awards (W-03). Attributes only. No identity field: who entered the award is the
 * actor; `given_by_id` is the award's own "given by" attribute (P3 item 6). The place is a park OR a kingdom (a park's
 * kingdom is derived from the park), optionally with an event.
 */
#[OA\Schema(
    schema: 'AwardGrantInput',
    description: 'An award or title to grant to the player, optionally from a recommendation.',
    required: ['kingdom_award_id', 'given_by_id', 'date'],
    additionalProperties: false,
    example: ['kingdom_award_id' => 301, 'rank' => 3, 'date' => '2026-11-14', 'given_by_id' => 44, 'note' => 'For tireless service.', 'park_id' => 7, 'recommendation_id' => 812, 'court_action' => 'leave'],
    properties: [
        new OA\Property(property: 'kingdom_award_id', type: 'integer', format: 'int64', description: 'The kingdom\'s award to grant; it must belong to the recipient\'s kingdom or a principality of the same kingdom.', minimum: 1, maximum: 4294967295),
        new OA\Property(property: 'rank', type: 'integer', description: 'Rank for a ladder award; 0 or absent for an unranked award.', minimum: 0, maximum: 99),
        new OA\Property(property: 'date', type: 'string', format: 'date', description: 'Date the award was given. Not after today (the server\'s UTC date): a later date is 422.'),
        new OA\Property(property: 'given_by_id', type: 'integer', format: 'int64', description: 'Player who gave the award (usually the monarch).', minimum: 1, maximum: 4294967295),
        new OA\Property(property: 'note', type: 'string', description: 'Note shown on the public profile (plain text). Blanked when it repeats the reason of a Monarchy Only recommendation.', maxLength: 400),
        new OA\Property(property: 'park_id', type: 'integer', format: 'int64', description: 'Park where it was given. Do not send kingdom_id with it: the park\'s kingdom is used.', minimum: 1, maximum: 4294967295),
        new OA\Property(property: 'kingdom_id', type: 'integer', format: 'int64', description: 'Kingdom where it was given, when not at a park.', example: 3, minimum: 1, maximum: 4294967295),
        new OA\Property(property: 'event_id', type: 'integer', format: 'int64', description: 'Event where it was given: one the caller may see, of any kingdom.', example: 55, minimum: 1, maximum: 4294967295),
        new OA\Property(property: 'recommendation_id', type: 'integer', format: 'int64', description: 'The live recommendation this grant fulfils; kingdom_award_id must be the award it recommends. Its court lines are reconciled and its recommendations closed in the same call.', minimum: 1, maximum: 4294967295),
        new OA\Property(property: 'court_action', type: 'string', enum: ['leave', 'remove'], description: 'With recommendation_id: `leave` marks an open court line for it as given (default), `remove` cancels the line (granted outside court).'),
    ]
)]
final class AwardGrantInput
{
}

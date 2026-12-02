<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Body of POST /v2/courts/{court_id}/lines (W-16.2, P3-39). Attributes only. A request schema: `additionalProperties: false`, an
 * example, validator keywords only. The line's status, giver, version and makers are not here: a new line is `planned`, and those
 * change through their own routes.
 */
#[OA\Schema(
    schema: 'CourtLineInput',
    description: 'A new line on a court agenda: one award for one recipient, with or without a recommendation behind it (a walk-on).',
    required: ['recipient_id', 'kingdom_award_id'],
    additionalProperties: false,
    example: ['recipient_id' => 7002, 'kingdom_award_id' => 412, 'rank' => 3, 'recommendation_id' => 6001, 'public_comment' => 'For service to the realm.'],
    properties: [
        new OA\Property(property: 'recipient_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'The player who receives the award.', example: 7002),
        new OA\Property(property: 'kingdom_award_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'The award to give. It must belong to the court\'s own kingdom (422 otherwise).', example: 412),
        new OA\Property(property: 'rank', type: 'integer', minimum: 0, maximum: 10, default: 0, description: 'Rank to give; 0 for an award that has no ranks.', example: 3),
        new OA\Property(property: 'recommendation_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'The recommendation behind the line; leave it out for a walk-on. It must be about the recipient and one the caller may see (422 otherwise, with one answer for both so a hidden recommendation never shows). A recommendation already on the court (or the same honor already on it) is not added twice: that line is returned unchanged.', example: 6001),
        new OA\Property(property: 'pass_to_local', type: 'boolean', default: false, description: 'Mark the line to be passed to the recipient\'s local park.', example: false),
        new OA\Property(property: 'notes', type: 'string', maxLength: 5000, description: 'Private planning notes.', example: 'Bring the green scroll.'),
        new OA\Property(property: 'public_comment', type: 'string', maxLength: 2000, description: 'The citation to publish. It may not be the text of a Monarchy Only recommendation (422).', example: 'For service to the realm.'),
    ]
)]
final class CourtLineInput
{
}

<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Body of PATCH /v2/courts/{court_id}/lines/{line_id} (W-16.2). Attributes only. Field edits only: a line's status, giver, rank and
 * recipient have their own routes or never change (`additionalProperties: false` makes any of them a 422).
 */
#[OA\Schema(
    schema: 'CourtLinePatchInput',
    description: 'Changes to a court line. Only the properties you send change; `null` clears a maker.',
    additionalProperties: false,
    example: ['public_comment' => 'For tireless service to the realm.', 'scroll_maker_id' => 7004],
    properties: [
        new OA\Property(property: 'notes', type: 'string', maxLength: 5000, description: 'Private planning notes; an empty string clears them.', example: 'Bring the green scroll.'),
        new OA\Property(property: 'public_comment', type: 'string', maxLength: 2000, description: 'The citation to publish; an empty string clears it. It may not be the text of a Monarchy Only recommendation (422).', example: 'For service to the realm.'),
        new OA\Property(property: 'public_comment_cleared', type: 'boolean', description: 'True to record that the citation was deliberately cleared, so the line does not inherit its recommendation\'s reason when it is recorded; false to let it inherit again.', example: false),
        new OA\Property(property: 'pass_to_local', type: 'boolean', description: 'Mark the line to be passed to the recipient\'s local park.', example: false),
        new OA\Property(property: 'scroll_maker_id', type: ['integer', 'null'], format: 'int64', minimum: 1, maximum: 4294967295, description: 'The player making the scroll; null clears it.', example: 7004),
        new OA\Property(property: 'regalia_maker_id', type: ['integer', 'null'], format: 'int64', minimum: 1, maximum: 4294967295, description: 'The player making the regalia; null clears it.', example: 7005),
    ]
)]
final class CourtLinePatchInput
{
}

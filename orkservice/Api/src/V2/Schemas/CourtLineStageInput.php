<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Body of POST /v2/courts/{court_id}/lines/{line_id}/stage (W-17.1, P3-40). Attributes only. A request schema: `additionalProperties:
 * false`, an example, validator keywords only. The status is not here: staging sets it, and only finalizing makes a line `given`.
 */
#[OA\Schema(
    schema: 'CourtLineStageInput',
    description: 'Who gave a line at court, and with what rank and citation. Nothing reaches the player\'s record until the court is finalized.',
    required: ['given_by_id'],
    additionalProperties: false,
    example: ['given_by_id' => 7006, 'rank' => 3, 'public_comment' => 'For service to the realm.'],
    properties: [
        new OA\Property(property: 'given_by_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'The player who conferred the award (usually the Monarch). A Legend may be credited only at a court held before today (422 otherwise).', example: 7006),
        new OA\Property(property: 'rank', type: 'integer', minimum: 0, maximum: 10, description: 'Rank given; leave it out to keep the line\'s rank.', example: 3),
        new OA\Property(property: 'public_comment', type: 'string', maxLength: 2000, description: 'The citation to publish; leave it out to keep the line\'s citation, send an empty string for none. It may not be the text of a Monarchy Only recommendation (422).', example: 'For service to the realm.'),
    ]
)]
final class CourtLineStageInput
{
}

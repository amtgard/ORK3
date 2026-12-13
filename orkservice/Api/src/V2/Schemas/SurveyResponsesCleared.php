<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Outcome of DELETE /v2/surveys/{survey_id}/responses (W-18.2). Attributes only. A count and nothing else: no response, and
 * no respondent, is ever returned by a write (survey anonymity is consent-based).
 */
#[OA\Schema(
    schema: 'SurveyResponsesCleared',
    description: 'How many responses the call deleted, or would delete when it was a dry run.',
    properties: [
        new OA\Property(property: 'count', type: 'integer', description: 'Responses deleted (test responses included), or that a dry run counted.', example: 128, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'dry_run', type: 'boolean', description: 'True when nothing was deleted.', example: false, x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class SurveyResponsesCleared
{
}

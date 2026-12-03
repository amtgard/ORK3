<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * The outcome of PUT /v2/surveys/{survey_id}/draft (W-19.1). Attributes only. Every property is `authenticated`: the
 * route needs a signed-in caller and returns only the caller's own draft.
 */
#[OA\Schema(
    schema: 'SurveyDraftSave',
    description: 'Whether the draft was saved, and the caller\'s draft as now stored.',
    properties: [
        new OA\Property(property: 'saved', type: 'boolean', description: 'False when nothing was stored: the survey does not keep drafts, or the save was a first attempt\'s after the caller already submitted.', example: true, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'draft', description: 'The caller\'s draft as stored; null when there is none.', oneOf: [new OA\Schema(ref: '#/components/schemas/SurveyDraft'), new OA\Schema(type: 'null')], x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class SurveyDraftSave
{
}

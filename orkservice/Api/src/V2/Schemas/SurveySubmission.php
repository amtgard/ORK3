<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * The outcome of sending or changing a survey response (W-19.1). Attributes only. Every property is `authenticated`: the
 * routes need a signed-in caller and describe only the caller's own response. It never carries the response id or
 * anything else that could tie the answers to a person.
 */
#[OA\Schema(
    schema: 'SurveySubmission',
    description: 'What was stored for the caller\'s response.',
    properties: [
        new OA\Property(property: 'survey_id', type: 'integer', format: 'int64', description: 'Survey id.', example: 41, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'consent', type: 'string', enum: ['full', 'partial', 'anonymous'], description: 'The consent stored: what was asked, or `anonymous` when the survey\'s data gate is off. An edit keeps the first one.', example: 'partial', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'credit', type: 'string', enum: ['none', 'granted', 'pending'], description: 'The bonus credit this response earned now: `granted`, `pending` (owed; it posts later), or `none`. Only a first `full` response sent after the credit line was shown earns one.', example: 'none', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'edited', type: 'boolean', description: 'True when this changed an earlier response.', example: false, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'editable', type: 'boolean', description: 'True when the caller may change the response until the survey closes (`PUT /surveys/{survey_id}/responses/mine`).', example: true, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'thanks_html', type: 'string', description: 'The survey\'s thank-you text, rendered from its Markdown.', example: '<p>Thank you!</p>', x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class SurveySubmission
{
}

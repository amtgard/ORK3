<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * The respondent view of a survey (GET /surveys/{survey_id}/definition), composed from pure readers: reading it
 * records no start (POST /surveys/{survey_id}/starts does, P2-25). Attributes only. Every property is `authenticated`:
 * the routes that return it need a signed-in caller and are decided by their policy, so the tier only keeps the fields
 * from an anonymous caller.
 */
#[OA\Schema(
    schema: 'SurveyDefinition',
    description: 'A survey as the respondent runner needs it: whether the caller may answer and why not, and, when they may, the pages, questions and their saved draft.',
    properties: [
        new OA\Property(property: 'survey_id', type: 'integer', format: 'int64', description: 'Survey id.', example: 41, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'title', type: 'string', description: 'Survey title.', example: 'Kingdom Feedback 2026', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'scope_type', type: 'string', description: 'Who runs the survey.', example: 'kingdom', enum: ['ork', 'kingdom', 'park'], x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'scope_label', type: 'string', description: 'Name of the kingdom or park that runs it, or "All of Amtgard".', example: 'Crystal Groves', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'accent_color', type: ['string', 'null'], description: 'Accent colour of the runner (`#rrggbb`); null for the default.', example: '#3a6ea5', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'eligible', type: 'boolean', description: 'True when the caller may answer now (or is a manager previewing).', example: true, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'reason', type: 'string', description: 'Why: `ok`, `preview`, or the reason the caller may not answer (`closed`, `not_open_yet`, `scope`, `inactive`, `event_attendance`, `recent_attendance`, `tenure`, `completed`, `banned`).', example: 'ok', enum: ['ok', 'preview', 'closed', 'not_open_yet', 'scope', 'inactive', 'event_attendance', 'recent_attendance', 'tenure', 'completed', 'banned'], x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'editing', type: 'boolean', description: 'True when the caller already answered and may change that response while the survey is open.', example: false, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'runner', description: 'The content to answer; null when the caller may not answer (only the fields above are shown then).', oneOf: [new OA\Schema(ref: '#/components/schemas/SurveyRunner'), new OA\Schema(type: 'null')], x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class SurveyDefinition
{
}

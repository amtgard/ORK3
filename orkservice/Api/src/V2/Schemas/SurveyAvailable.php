<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * A survey in the caller's Available Surveys (SurveyResponse::availableFor). Attributes only. Every property is
 * `authenticated`: the routes that return it need a signed-in caller and are decided by their policy, so the tier only
 * keeps the fields from an anonymous caller.
 */
#[OA\Schema(
    schema: 'SurveyAvailable',
    description: 'An open survey the caller may answer (or change their answers to).',
    properties: [
        new OA\Property(property: 'survey_id', type: 'integer', format: 'int64', description: 'Survey id.', example: 41, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'slug', type: 'string', description: 'Share-link slug.', example: 'k7d2f0a9c1', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'title', type: 'string', description: 'Survey title.', example: 'Kingdom Feedback 2026', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'scope_type', type: 'string', description: 'Who runs the survey.', example: 'kingdom', enum: ['ork', 'kingdom', 'park'], x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'scope_id', type: ['integer', 'null'], format: 'int64', description: 'The kingdom or park that runs it; null for an Amtgard-wide survey.', example: 14, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'scope_label', type: 'string', description: 'Name of that kingdom or park, or "All of Amtgard".', example: 'Crystal Groves', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'close_at', type: ['string', 'null'], format: 'local-date-time', description: 'Scheduled close, local to the ORK; null when none.', example: '2026-12-31T23:59:00', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'in_progress', type: 'boolean', description: 'The caller has a saved draft.', example: false, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'credit_available', type: 'boolean', description: 'Answering with full ORK data would earn the caller a bonus credit.', example: true, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'editable', type: 'boolean', description: 'The caller already answered and may change that response.', example: false, x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class SurveyAvailable
{
}

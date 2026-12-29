<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * The caller's eligibility for one survey (SurveyResponse::eligibility). Attributes only. Every property is
 * `authenticated`: the routes that return it need a signed-in caller and are decided by their policy, so the tier only
 * keeps the fields from an anonymous caller.
 */
#[OA\Schema(
    schema: 'SurveyEligibility',
    description: 'Whether the caller may answer a survey now, and why not.',
    properties: [
        new OA\Property(property: 'survey_id', type: 'integer', format: 'int64', description: 'Survey id.', example: 41, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'eligible', type: 'boolean', description: 'True when the caller may answer now.', example: false, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'reason', type: 'string', description: '`ok`, or why not.', example: 'completed', enum: ['ok', 'closed', 'not_open_yet', 'scope', 'inactive', 'event_attendance', 'recent_attendance', 'tenure', 'completed', 'banned'], x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'editing', type: 'boolean', description: 'True when the caller already answered and may change that response.', example: false, x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class SurveyEligibility
{
}

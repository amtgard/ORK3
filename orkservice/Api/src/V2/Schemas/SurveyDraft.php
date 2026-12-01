<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * The caller's own survey draft (inside SurveyRunner). Attributes only. Every property is `authenticated`: the routes
 * that return it need a signed-in caller and are decided by their policy, so the tier only keeps the fields from an
 * anonymous caller.
 */
#[OA\Schema(
    schema: 'SurveyDraft',
    description: 'A respondent\'s saved, unsent answers to one survey.',
    properties: [
        new OA\Property(property: 'answers_json', type: 'string', description: 'The saved answers as a JSON object text keyed by question id, in the shape the draft write accepts.', example: '{"301":4,"302":902}', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'page_index', type: 'integer', description: 'Page the respondent was on (0-based).', example: 1, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'started_at', type: ['string', 'null'], format: 'local-date-time', description: 'When the draft was started, local to the ORK.', example: '2026-11-20T09:00:00', x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class SurveyDraft
{
}

<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * A survey in a list (GET /surveys). Attributes only. Every property is `authenticated`: the routes that return it are
 * decided by their policy (survey.manage, survey.create or a signed-in caller), so the tier only keeps the fields from
 * an anonymous caller.
 */
#[OA\Schema(
    schema: 'SurveySummary',
    description: 'A survey in a list: header, schedule, response count and what the caller may do with it.',
    properties: [
        new OA\Property(property: 'survey_id', type: 'integer', format: 'int64', description: 'Survey id.', example: 41, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'title', type: 'string', description: 'Survey title.', example: 'Kingdom Feedback 2026', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'slug', type: 'string', description: 'Share-link slug (`/surveys/by-slug/{slug}/preview`).', example: 'k7d2f0a9c1', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'scope_type', type: 'string', description: 'Who runs the survey: all of Amtgard, a kingdom or a park.', example: 'kingdom', enum: ['ork', 'kingdom', 'park'], x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'scope_id', type: ['integer', 'null'], format: 'int64', description: 'The kingdom or park that runs it; null for an Amtgard-wide survey.', example: 14, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'scope_name', type: 'string', description: 'Name of that kingdom or park, or "All of Amtgard".', example: 'Crystal Groves', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'status', type: 'string', description: 'Lifecycle status.', example: 'open', enum: ['draft', 'open', 'closed', 'archived'], x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'open_at', type: ['string', 'null'], format: 'local-date-time', description: 'Scheduled opening, local to the ORK; null when none.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'close_at', type: ['string', 'null'], format: 'local-date-time', description: 'Scheduled close, local to the ORK; null when none.', example: '2026-12-31T23:59:00', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'opens_scheduled', type: 'boolean', description: 'True while the status is open but the scheduled opening is still ahead: it takes no responses yet.', example: false, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'closed_scheduled', type: 'boolean', description: 'True when the status is open but the scheduled close has passed: it takes no more responses.', example: false, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'locked', type: 'boolean', description: 'True once the survey has been opened: its structure can no longer change.', example: true, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'access', type: 'string', description: '`manage` for a survey the caller manages; `shared` for one a parent org shares with the org named in the request.', example: 'manage', enum: ['manage', 'shared'], x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'response_count', type: ['integer', 'null'], description: 'Responses so far; null on a shared survey whose owner does not share results with everyone.', example: 128, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'can_view_results', type: 'boolean', description: 'True when the caller may read its results now (`/surveys/{survey_id}/results`).', example: true, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'results_opens_at', type: ['string', 'null'], format: 'local-date-time', description: 'For a shared survey held by after-close timing: when its results open to the caller, local to the ORK; null otherwise or when not yet known.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'creator_player_id', type: ['integer', 'null'], format: 'int64', description: 'Player who created the survey; null when unknown.', example: 7006, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'creator_persona', type: ['string', 'null'], description: 'Persona of that player; null when the account is gone.', example: 'Lady Brightwater', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'created_at', type: ['string', 'null'], format: 'local-date-time', description: 'When it was created, local to the ORK.', example: '2026-11-01T10:00:00', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'updated_at', type: ['string', 'null'], format: 'local-date-time', description: 'When it was last changed, local to the ORK.', example: '2026-11-02T11:00:00', x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class SurveySummary
{
}

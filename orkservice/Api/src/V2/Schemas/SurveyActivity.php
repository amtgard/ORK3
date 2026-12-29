<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * One survey activity entry (ork_survey_activity). Attributes only. Every property is `authenticated`: the routes that
 * return it are decided by their policy (survey.manage, survey.create or a signed-in caller), so the tier only keeps
 * the fields from an anonymous caller.
 */
#[OA\Schema(
    schema: 'SurveyActivity',
    description: 'One entry of a survey\'s activity log: who edited, opened, closed, viewed the rows of or exported the survey, and when.',
    properties: [
        new OA\Property(property: 'activity_id', type: 'integer', format: 'int64', description: 'Entry id.', example: 5501, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'action', type: 'string', description: 'What was done.', example: 'export', enum: ['create', 'update', 'structure', 'status', 'clone', 'delete', 'rows_view', 'export', 'credit', 'clear_results'], x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', description: 'The player who did it.', example: 7006, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'persona', type: ['string', 'null'], description: 'That player\'s persona; null when the account is gone.', example: 'Lady Brightwater', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'detail', type: ['string', 'null'], description: 'Context as a JSON text (changed fields, filters of a row view or export); null when none.', example: '{"consent":"any","kingdom_ids":[]}', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'created_at', type: ['string', 'null'], format: 'local-date-time', description: 'When, local to the ORK.', example: '2026-11-20T18:04:00', x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class SurveyActivity
{
}

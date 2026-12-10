<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * One survey response row (SurveyReport::rows). Attributes only. Every property is `authenticated`: the routes that
 * return it are decided by their policy (survey.results or survey.manage), so the tier only keeps the fields from an
 * anonymous caller. Identity (`player_id`, `persona`) and exact times are filled only for a response whose stored
 * consent is `full` while the survey's data gate is on, for every caller, admins included (P2-26, H03-1); a partial response shows its kingdom and years-played
 * band only when at least the minimum cell of partial responses share them (`masked` says when one was withheld). The
 * database id is never shown: `ordinal` is the row's place in a keyed order that does not follow submission order.
 */
#[OA\Schema(
    schema: 'SurveyResponseRow',
    description: 'One response as its survey\'s managers may see it. Identity is present only when the respondent chose full ORK data and the survey\'s data gate is still on; a `full` response stored before the gate was switched off is shown like an anonymous one until it is switched back on.',
    properties: [
        new OA\Property(property: 'ordinal', type: 'integer', description: 'Place of the row in this filtered listing (not the database id).', example: 17, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'consent', type: 'string', description: 'What the respondent chose to share.', example: 'full', enum: ['full', 'partial', 'anonymous'], x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'is_test', type: 'boolean', description: 'A manager\'s test response.', example: false, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'player_id', type: ['integer', 'null'], format: 'int64', description: 'The respondent; null unless consent is `full` and the data gate is on.', example: 7006, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'persona', type: ['string', 'null'], description: 'The respondent\'s persona; null unless consent is `full` and the data gate is on.', example: 'Lady Brightwater', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'kingdom_id', type: ['integer', 'null'], format: 'int64', description: 'The respondent\'s kingdom when they answered; null when withheld or anonymous.', example: 14, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'kingdom_name', type: ['string', 'null'], description: 'Its name; null when withheld or anonymous.', example: 'Crystal Groves', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'tenure_years', type: ['integer', 'null'], description: 'Whole years played; null unless consent is `full` and the data gate is on.', example: 6, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'tenure_label', type: ['string', 'null'], description: 'Years played as shown (exact for full, a band for partial); null when withheld or anonymous.', example: '6 years', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'masked', type: 'boolean', description: 'True when a partial response\'s kingdom or band was withheld (too few share it).', example: false, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'submitted_on', type: ['string', 'null'], format: 'date', description: 'Day it was submitted.', example: '2026-11-10', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'submitted_at', type: ['string', 'null'], format: 'local-date-time', description: 'Exact submission time, local to the ORK; null unless consent is `full` and the data gate is on.', example: '2026-11-10T14:30:00', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'time_withheld', type: 'boolean', description: 'True when only the day is given.', example: false, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'duration_seconds', type: ['integer', 'null'], description: 'Time taken to answer; null unless consent is `full` and the data gate is on.', example: 95, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'answers', type: 'array', description: 'The answers as display text, by question.', example: [], maxItems: 1000, items: new OA\Items(ref: '#/components/schemas/SurveyResponseAnswer'), x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class SurveyResponseRow
{
}

<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * The answerable content of a survey (inside SurveyDefinition). Options of a question set to randomize come in this
 * respondent's stable shuffled order ("Other" last). Attributes only. Every property is `authenticated`: the routes
 * that return it need a signed-in caller and are decided by their policy, so the tier only keeps the fields from an
 * anonymous caller.
 */
#[OA\Schema(
    schema: 'SurveyRunner',
    description: 'The content of a survey a respondent may answer: copy, privacy and runner options, pages with questions and options, and the saved draft.',
    properties: [
        new OA\Property(property: 'slug', type: 'string', description: 'Share-link slug.', example: 'k7d2f0a9c1', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'description', type: ['string', 'null'], description: 'Short description; null when empty.', example: 'Tell the Crown how the year went.', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'welcome_html', type: 'string', description: 'Welcome page, rendered HTML; empty when none.', example: '<h2>Welcome</h2>', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'thanks_html', type: 'string', description: 'Thank-you page, rendered HTML (a default when none was written).', example: '<p>Thank you — your response has been recorded.</p>', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'welcome_image', description: 'Image of the welcome page; null when none.', oneOf: [new OA\Schema(ref: '#/components/schemas/SurveyImage'), new OA\Schema(type: 'null')], x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'thanks_image', description: 'Image of the thank-you page; null when none.', oneOf: [new OA\Schema(ref: '#/components/schemas/SurveyImage'), new OA\Schema(type: 'null')], x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'show_progress', type: 'boolean', description: 'Show a progress bar.', example: true, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'allow_resume', type: 'boolean', description: 'A draft is saved and offered again.', example: true, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'allow_edit', type: 'boolean', description: 'A sent response may be changed while the survey is open.', example: false, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'data_gate_enabled', type: 'boolean', description: 'The respondent chooses how much ORK data rides with the answers (full, partial or anonymous); false makes every response anonymous.', example: true, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'close_at', type: ['string', 'null'], format: 'local-date-time', description: 'Scheduled close, local to the ORK; null when none.', example: '2026-12-31T23:59:00', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'manager_label', type: 'string', description: 'Who can manage the survey, for the consent wording.', example: 'The Crystal Groves officers and ORK administrators', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'audience_recent_months', type: 'integer', description: 'Respondents had to sign in within this many months; 0 for no rule.', example: 0, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'audience_occurrence_id', type: ['integer', 'null'], format: 'int64', description: 'Respondents had to sign in at this event occurrence; null for no rule.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'credit_available', type: 'boolean', description: 'True when answering with full ORK data would earn the caller a bonus credit.', example: false, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'pages', type: 'array', description: 'Pages in order with their questions.', example: [], maxItems: 1000, items: new OA\Items(ref: '#/components/schemas/SurveyPage'), x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'draft', description: 'The caller\'s saved draft; null when none, when resuming is off, or in preview.', oneOf: [new OA\Schema(ref: '#/components/schemas/SurveyDraft'), new OA\Schema(type: 'null')], x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class SurveyRunner
{
}

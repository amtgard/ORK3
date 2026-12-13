<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * One survey for its managers (GET /surveys/{survey_id}). Attributes only. Every property is `authenticated`: the
 * routes that return it are decided by their policy (survey.manage, survey.create or a signed-in caller), so the tier
 * only keeps the fields from an anonymous caller. Markdown fields come with their rendered HTML beside them. No
 * response data and no edit-link secrets.
 */
#[OA\Schema(
    schema: 'Survey',
    description: 'One survey as its managers see it in the builder: every setting, its pages with their questions and options, and its images.',
    properties: [
        new OA\Property(property: 'survey_id', type: 'integer', format: 'int64', description: 'Survey id.', example: 41, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'title', type: 'string', description: 'Survey title.', example: 'Kingdom Feedback 2026', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'slug', type: 'string', description: 'Share-link slug.', example: 'k7d2f0a9c1', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'scope_type', type: 'string', description: 'Who runs the survey.', example: 'kingdom', enum: ['ork', 'kingdom', 'park'], x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'scope_id', type: ['integer', 'null'], format: 'int64', description: 'The kingdom or park that runs it; null for an Amtgard-wide survey.', example: 14, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'scope_name', type: 'string', description: 'Name of that kingdom or park, or "All of Amtgard".', example: 'Crystal Groves', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'status', type: 'string', description: 'Lifecycle status.', example: 'open', enum: ['draft', 'open', 'closed', 'archived'], x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'description', type: ['string', 'null'], description: 'Short description shown on cards and link previews; null when empty.', example: 'Tell the Crown how the year went.', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'welcome_md', type: ['string', 'null'], description: 'Welcome page text (Markdown); null when empty.', example: '## Welcome', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'welcome_html', type: 'string', description: 'The welcome text rendered to HTML; empty when none.', example: '<h2>Welcome</h2>', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'welcome_image_id', type: ['integer', 'null'], format: 'int64', description: 'Image shown on the welcome page; null when none.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'thanks_md', type: ['string', 'null'], description: 'Thank-you page text (Markdown); null when empty (a default is shown).', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'thanks_html', type: 'string', description: 'The thank-you text rendered to HTML; empty when none.', example: '', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'thanks_image_id', type: ['integer', 'null'], format: 'int64', description: 'Image shown on the thank-you page; null when none.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'open_at', type: ['string', 'null'], format: 'local-date-time', description: 'Scheduled opening, local to the ORK; null when none.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'close_at', type: ['string', 'null'], format: 'local-date-time', description: 'Scheduled close, local to the ORK; null when none.', example: '2026-12-31T23:59:00', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'audience_kingdom_ids', type: 'array', description: 'For an Amtgard-wide survey: the kingdoms it is limited to; empty for every kingdom.', example: [], maxItems: 500, items: new OA\Items(type: 'integer', format: 'int64'), x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'audience_active_only', type: 'boolean', description: 'Only active players may answer.', example: true, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'audience_min_tenure_months', type: 'integer', description: 'Months of play a respondent needs; 0 for none.', example: 0, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'audience_recent_months', type: 'integer', description: 'Respondents must have signed in within this many months; 0 for no rule.', example: 0, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'audience_occurrence_id', type: ['integer', 'null'], format: 'int64', description: 'Only players who signed in at this event occurrence may answer; null for no event rule.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'data_gate_enabled', type: 'boolean', description: 'True when respondents choose how much ORK data rides with their answers (full, partial or anonymous); false makes every response anonymous.', example: true, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'results_share', type: 'string', description: 'Whether results are shared one org level down: `none`, `scoped` (each org sees its own players) or `all`.', example: 'none', enum: ['none', 'scoped', 'all'], x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'results_share_timing', type: 'string', description: 'When shared results open: `ongoing` or `after_close` (24 hours after it stops taking responses).', example: 'after_close', enum: ['ongoing', 'after_close'], x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'bonus_credit_category_id', type: ['integer', 'null'], format: 'int64', description: 'The bonus-credit category created for this survey; null when none.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'show_banner', type: 'boolean', description: 'Promoted in the site banner to eligible players.', example: false, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'show_progress', type: 'boolean', description: 'The runner shows a progress bar.', example: true, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'allow_resume', type: 'boolean', description: 'Respondents may save a draft and come back.', example: true, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'allow_edit', type: 'boolean', description: 'Respondents may change their answers while the survey is open.', example: false, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'edit_available', type: 'boolean', description: 'Whether this ORK is configured for answer editing at all.', example: true, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'accent_color', type: ['string', 'null'], description: 'Accent colour of the runner (`#rrggbb`); null for the default.', example: '#3a6ea5', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'response_count', type: 'integer', description: 'Responses so far, test responses included.', example: 128, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'locked', type: 'boolean', description: 'True once the survey has been opened: its structure can no longer change.', example: true, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'creator_player_id', type: ['integer', 'null'], format: 'int64', description: 'Player who created the survey; null when unknown.', example: 7006, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'creator_persona', type: ['string', 'null'], description: 'Persona of that player; null when the account is gone.', example: 'Lady Brightwater', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'created_at', type: ['string', 'null'], format: 'local-date-time', description: 'When it was created, local to the ORK.', example: '2026-11-01T10:00:00', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'updated_at', type: ['string', 'null'], format: 'local-date-time', description: 'When it was last changed, local to the ORK.', example: '2026-11-02T11:00:00', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'opened_at', type: ['string', 'null'], format: 'local-date-time', description: 'When it was first opened, local to the ORK; null while a draft.', example: '2026-11-03T08:00:00', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'closed_at', type: ['string', 'null'], format: 'local-date-time', description: 'When it was last closed by hand, local to the ORK; null when not.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'pages', type: 'array', description: 'Pages in order, each with its questions.', example: [], maxItems: 1000, items: new OA\Items(ref: '#/components/schemas/SurveyPage'), x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'images', type: 'array', description: 'Images uploaded to the survey.', example: [], maxItems: 1000, items: new OA\Items(ref: '#/components/schemas/SurveyImage'), x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class Survey
{
}

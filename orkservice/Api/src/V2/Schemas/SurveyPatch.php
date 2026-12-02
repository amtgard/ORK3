<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Body of PATCH /v2/surveys/{survey_id} (W-18.1). Attributes only. PATCH merge semantics (standard 2.6): an absent
 * property is left unchanged; `null` clears a nullable one. The lifecycle `status` and the credit category are not
 * properties: they have their own routes. `scope_type` and `scope_id` are sent together and move a draft that has never
 * opened.
 */
#[OA\Schema(
    schema: 'SurveyPatch',
    description: 'Changes to a survey\'s copy, schedule, audience, sharing and runner options; absent properties are left unchanged.',
    additionalProperties: false,
    example: ['title' => 'Kingdom Feedback 2027', 'close_at' => '2027-01-31T23:59:00', 'allow_resume' => true],
    properties: [
        new OA\Property(property: 'title', type: 'string', minLength: 1, maxLength: 200, pattern: '[^ \t\r\n]', description: 'Survey title (not only spaces). Renames the survey\'s bonus credit too.', example: 'Kingdom Feedback 2027'),
        new OA\Property(property: 'description', type: ['string', 'null'], maxLength: 20000, description: 'Short description for cards and link previews; null clears it.', example: 'Tell the Crown how the year went.'),
        new OA\Property(property: 'welcome_md', type: ['string', 'null'], maxLength: 20000, description: 'Welcome page text (Markdown); null clears it.', example: '## Welcome'),
        new OA\Property(property: 'welcome_image_id', type: ['integer', 'null'], format: 'int64', minimum: 1, maximum: 4294967295, description: 'The `survey_image_id` shown on the welcome page; it must be one of this survey\'s images (422 otherwise). null clears it.', example: null),
        new OA\Property(property: 'thanks_md', type: ['string', 'null'], maxLength: 20000, description: 'Thank-you page text (Markdown); null clears it (a default is shown).', example: null),
        new OA\Property(property: 'thanks_image_id', type: ['integer', 'null'], format: 'int64', minimum: 1, maximum: 4294967295, description: 'The `survey_image_id` shown on the thank-you page; it must be one of this survey\'s images (422 otherwise). null clears it.', example: null),
        new OA\Property(property: 'open_at', type: ['string', 'null'], format: 'local-date-time', description: 'Scheduled opening, wall-clock in the ORK\'s zone: `2027-01-05T08:00:00` (seconds optional); null clears it. Never at or after `close_at` (422).', example: null),
        new OA\Property(property: 'close_at', type: ['string', 'null'], format: 'local-date-time', description: 'Scheduled close, wall-clock in the ORK\'s zone; null clears it. Never at or before `open_at` (422).', example: '2027-01-31T23:59:00'),
        new OA\Property(property: 'audience_kingdom_ids', type: 'array', maxItems: 500, uniqueItems: true, description: 'For an Amtgard-wide survey: the kingdoms it is limited to; an empty list means every kingdom.', example: [], items: new OA\Items(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295)),
        new OA\Property(property: 'audience_active_only', type: 'boolean', description: 'Only active players may answer.', example: true),
        new OA\Property(property: 'audience_min_tenure_months', type: 'integer', minimum: 0, maximum: 1200, description: 'Months of play a respondent needs; 0 for none.', example: 0),
        new OA\Property(property: 'audience_recent_months', type: 'integer', minimum: 0, maximum: 120, description: 'Respondents must have signed in within this many months; 0 for no rule.', example: 0),
        new OA\Property(property: 'audience_occurrence_id', type: ['integer', 'null'], format: 'int64', minimum: 1, maximum: 4294967295, description: 'Only players who signed in at this event occurrence may answer; it must be one `GET /surveys/{survey_id}/event-options` offers (422 otherwise). null clears the rule.', example: null),
        new OA\Property(property: 'data_gate_enabled', type: 'boolean', description: 'Respondents choose how much ORK data rides with their answers; false makes every response anonymous. Cannot be turned off while the survey gives bonus credit (409).', example: true),
        new OA\Property(property: 'results_share', type: 'string', enum: ['none', 'scoped', 'all'], description: 'Share results one org level down: `none`, `scoped` or `all`. A park survey shares with no one (422).', example: 'none'),
        new OA\Property(property: 'results_share_timing', type: 'string', enum: ['ongoing', 'after_close'], description: 'When shared results open.', example: 'after_close'),
        new OA\Property(property: 'show_banner', type: 'boolean', description: 'Promote the survey in the site banner to eligible players.', example: false),
        new OA\Property(property: 'show_progress', type: 'boolean', description: 'The runner shows a progress bar.', example: true),
        new OA\Property(property: 'allow_resume', type: 'boolean', description: 'Respondents may save a draft and come back. Turning it off deletes saved drafts.', example: true),
        new OA\Property(property: 'allow_edit', type: 'boolean', description: 'Respondents may change their answers while the survey is open. Refused (409) on an ORK without the edit secret configured. Turning it off ends every respondent\'s way back in.', example: false),
        new OA\Property(property: 'accent_color', type: ['string', 'null'], pattern: '^#[0-9a-fA-F]{6}$', description: 'Accent colour of the runner, `#rrggbb`; null for the default.', example: '#3a6ea5'),
        new OA\Property(property: 'scope_type', type: 'string', enum: ['ork', 'kingdom', 'park'], description: 'Move the survey to another org. Send with `scope_id`. Only a draft that has never opened may move (409), the caller needs create authority over the target (403), and a survey with bonus credit set up cannot move (409). A move clears the event rule and, for a park, the sharing.', example: 'kingdom'),
        new OA\Property(property: 'scope_id', type: ['integer', 'null'], format: 'int64', minimum: 1, maximum: 4294967295, description: 'The target kingdom or park, sent with `scope_type`; null for `ork`.', example: 14),
    ]
)]
final class SurveyPatch
{
}

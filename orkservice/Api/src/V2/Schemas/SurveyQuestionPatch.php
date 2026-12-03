<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Body of PATCH /v2/survey-questions/{survey_question_id} (W-18.3). Attributes only. PATCH merge semantics: an absent property
 * is left unchanged and `null` clears a nullable one. The show-if pair is sent together.
 */
#[OA\Schema(
    schema: 'SurveyQuestionPatch',
    description: 'Changes to a survey question; absent properties are left unchanged.',
    additionalProperties: false,
    example: ['prompt' => 'How was your year?', 'required' => true],
    properties: [
        new OA\Property(property: 'type', type: 'string', enum: ['single', 'multi', 'dropdown', 'yesno', 'rating', 'nps', 'matrix', 'ranking', 'pairwise', 'short_text', 'paragraph', 'number', 'date', 'section', 'image'], description: 'Change the question\'s type in place. The prompt, help text and image survive; options survive where the new type owns their role; the settings reset to the new type\'s defaults (then any `settings` sent apply). Never after the survey has opened (409).', example: 'single'),
        new OA\Property(property: 'prompt', type: 'string', minLength: 1, maxLength: 5000, pattern: '[^ \t\r\n]', description: 'The question text (not only spaces).', example: 'How was your year?'),
        new OA\Property(property: 'help_md', type: ['string', 'null'], maxLength: 20000, description: 'Help text (Markdown); null clears it.', example: null),
        new OA\Property(property: 'survey_image_id', type: ['integer', 'null'], format: 'int64', minimum: 1, maximum: 4294967295, description: 'The `survey_image_id` shown with the question; it must be one of this survey\'s images (422 otherwise). null clears it.', example: null),
        new OA\Property(property: 'required', type: 'boolean', description: 'An answer is required. Ignored (stored as false) for `section` and `image` questions. Changing it after the survey has opened is 409.', example: false),
        new OA\Property(property: 'settings', ref: '#/components/schemas/SurveyQuestionSettingsInput', description: 'Settings keys to change; the keys sent are laid over the stored settings. A key the question\'s type does not use is 422 naming `body.settings.<key>`. Changing a setting after the survey has opened is 409.'),
        new OA\Property(property: 'show_if_question_id', type: ['integer', 'null'], format: 'int64', minimum: 1, maximum: 4294967295, description: 'The question shows only when this question has the option below selected. It must be a single, multi, dropdown or yes/no question of this survey that comes earlier and is not itself conditional (422 otherwise). Send with `show_if_option_id`; both null removes the condition. Changing a condition after the survey has opened is 409.', example: 301),
        new OA\Property(property: 'show_if_option_id', type: ['integer', 'null'], format: 'int64', minimum: 1, maximum: 4294967295, description: 'The `option_id` of that question that must be selected. Send with `show_if_question_id`.', example: 902),
    ]
)]
final class SurveyQuestionPatch
{
}

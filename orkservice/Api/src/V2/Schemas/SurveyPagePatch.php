<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Body of PATCH /v2/survey-pages/{survey_page_id} (W-18.2). Attributes only. PATCH merge semantics: an absent property is
 * left unchanged and `null` clears a nullable one. The show-if pair is sent together.
 */
#[OA\Schema(
    schema: 'SurveyPagePatch',
    description: 'Changes to a survey page; absent properties are left unchanged.',
    additionalProperties: false,
    example: ['title' => 'About you', 'show_if_question_id' => 301, 'show_if_option_id' => 902],
    properties: [
        new OA\Property(property: 'title', type: ['string', 'null'], maxLength: 200, description: 'Page heading; null or an empty string clears it.', example: 'About you'),
        new OA\Property(property: 'description_md', type: ['string', 'null'], maxLength: 20000, description: 'Page introduction (Markdown); null or an empty string clears it.', example: 'A few questions about you.'),
        new OA\Property(property: 'show_if_question_id', type: ['integer', 'null'], format: 'int64', minimum: 1, maximum: 4294967295, description: 'The page shows only when this question has the option below selected. It must be a single, multi, dropdown or yes/no question of this survey that comes on an earlier page and is not itself conditional (422 otherwise). Send with `show_if_option_id`; both null removes the condition. Changing a condition after the survey has opened is 409.', example: 301),
        new OA\Property(property: 'show_if_option_id', type: ['integer', 'null'], format: 'int64', minimum: 1, maximum: 4294967295, description: 'The `option_id` of that question that must be selected. Send with `show_if_question_id`.', example: 902),
    ]
)]
final class SurveyPagePatch
{
}

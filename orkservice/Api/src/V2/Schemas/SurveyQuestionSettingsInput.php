<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * The `settings` of PATCH /v2/survey-questions/{survey_question_id} (W-18.3). Attributes only. The same flat keys as
 * `SurveyQuestionSettings`, as a request: only the keys sent change (the rest keep their stored values, or the new type's
 * defaults when the type changes), and a key the question's type does not use is 422.
 */
#[OA\Schema(
    schema: 'SurveyQuestionSettingsInput',
    description: 'Settings of a survey question to change. Only the keys that apply to the question\'s type are accepted.',
    additionalProperties: false,
    example: ['scale_min' => 1, 'scale_max' => 7, 'icon' => 'number'],
    properties: [
        new OA\Property(property: 'randomize', type: 'boolean', description: 'single, multi, ranking: shuffle the options per respondent ("Other" stays last).', example: false),
        new OA\Property(property: 'min_select', type: 'integer', minimum: 0, maximum: 1000, description: 'multi: fewest choices; 0 for no minimum.', example: 0),
        new OA\Property(property: 'max_select', type: 'integer', minimum: 0, maximum: 1000, description: 'multi: most choices; 0 for no maximum. Never below `min_select`.', example: 0),
        new OA\Property(property: 'scale_min', type: 'integer', minimum: -1000, maximum: 1000, description: 'rating: lowest point of the scale.', example: 1),
        new OA\Property(property: 'scale_max', type: 'integer', minimum: -1000, maximum: 1000, description: 'rating: highest point of the scale; above `scale_min`, at most 20 points apart.', example: 5),
        new OA\Property(property: 'min_label', type: 'string', maxLength: 255, description: 'rating, nps: label of the low end.', example: 'Not likely'),
        new OA\Property(property: 'max_label', type: 'string', maxLength: 255, description: 'rating, nps: label of the high end.', example: 'Very likely'),
        new OA\Property(property: 'icon', type: 'string', enum: ['star', 'number'], description: 'rating: `star` or `number`.', example: 'star'),
        new OA\Property(property: 'require_all_rows', type: 'boolean', description: 'matrix: every row needs an answer.', example: false),
        new OA\Property(property: 'rank_all', type: 'boolean', description: 'ranking: every option must be ranked.', example: true),
        new OA\Property(property: 'max_length', type: 'integer', minimum: 1, maximum: 65535, description: 'short_text (at most 255), paragraph (at most 65535): longest answer in characters.', example: 200),
        new OA\Property(property: 'placeholder', type: 'string', maxLength: 255, description: 'short_text, paragraph: placeholder text.', example: ''),
        new OA\Property(property: 'number_min', type: ['number', 'null'], description: 'number: smallest allowed answer; null for none.', example: null),
        new OA\Property(property: 'number_max', type: ['number', 'null'], description: 'number: largest allowed answer; null for none. Never below `number_min`.', example: null),
        new OA\Property(property: 'step', type: 'number', minimum: 0.001, description: 'number: step between allowed answers; above zero (at least 0.001).', example: 1),
        new OA\Property(property: 'unit', type: 'string', maxLength: 255, description: 'number: unit shown after the input.', example: 'years'),
        new OA\Property(property: 'date_min', type: ['string', 'null'], format: 'date', description: 'date: earliest allowed answer; null for none.', example: null),
        new OA\Property(property: 'date_max', type: ['string', 'null'], format: 'date', description: 'date: latest allowed answer; null for none. Never before `date_min`.', example: null),
        new OA\Property(property: 'caption', type: 'string', maxLength: 500, description: 'image: caption under the image.', example: ''),
    ]
)]
final class SurveyQuestionSettingsInput
{
}

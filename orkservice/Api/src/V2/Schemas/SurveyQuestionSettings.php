<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Settings of a survey question, flattened over every type (SurveyTypes::defaultSettings). Attributes only. Every
 * property is `authenticated`: the routes that return it are decided by their policy (survey.manage, survey.create or
 * a signed-in caller), so the tier only keeps the fields from an anonymous caller.
 */
#[OA\Schema(
    schema: 'SurveyQuestionSettings',
    description: 'Settings of a survey question. One flat object: the keys that do not apply to the question type are null.',
    properties: [
        new OA\Property(property: 'randomize', type: ['boolean', 'null'], description: 'single, multi, ranking: options are shuffled per respondent ("Other" stays last).', example: false, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'min_select', type: ['integer', 'null'], description: 'multi: fewest choices; 0 for no minimum.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'max_select', type: ['integer', 'null'], description: 'multi: most choices; 0 for no maximum.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'scale_min', type: ['integer', 'null'], description: 'rating: lowest point of the scale.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'scale_max', type: ['integer', 'null'], description: 'rating: highest point of the scale.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'min_label', type: ['string', 'null'], description: 'rating, nps: label of the low end.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'max_label', type: ['string', 'null'], description: 'rating, nps: label of the high end.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'icon', type: ['string', 'null'], description: 'rating: `star` or `number`.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'require_all_rows', type: ['boolean', 'null'], description: 'matrix: every row needs an answer.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'rank_all', type: ['boolean', 'null'], description: 'ranking: every option must be ranked.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'max_length', type: ['integer', 'null'], description: 'short_text, paragraph: longest answer in characters.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'placeholder', type: ['string', 'null'], description: 'short_text, paragraph: placeholder text.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'number_min', type: ['number', 'null'], description: 'number: smallest allowed answer; null for none.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'number_max', type: ['number', 'null'], description: 'number: largest allowed answer; null for none.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'step', type: ['number', 'null'], description: 'number: step between allowed answers.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'unit', type: ['string', 'null'], description: 'number: unit shown after the input.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'date_min', type: ['string', 'null'], format: 'date', description: 'date: earliest allowed answer; null for none.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'date_max', type: ['string', 'null'], format: 'date', description: 'date: latest allowed answer; null for none.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'caption', type: ['string', 'null'], description: 'image: caption under the image.', example: null, x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class SurveyQuestionSettings
{
}

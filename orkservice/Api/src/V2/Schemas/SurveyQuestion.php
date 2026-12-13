<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * One survey question. Attributes only. Every property is `authenticated`: the routes that return it are decided by
 * their policy (survey.manage, survey.create or a signed-in caller), so the tier only keeps the fields from an
 * anonymous caller. `settings` is one flat object; only the keys of the question type are non-null.
 */
#[OA\Schema(
    schema: 'SurveyQuestion',
    description: 'One survey question with its settings and options.',
    properties: [
        new OA\Property(property: 'survey_question_id', type: 'integer', format: 'int64', description: 'Question id.', example: 301, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'type', type: 'string', description: 'Question type (`/reference/survey-question-types`). `section` and `image` record no answer.', example: 'single', enum: ['single', 'multi', 'dropdown', 'yesno', 'rating', 'nps', 'matrix', 'ranking', 'pairwise', 'short_text', 'paragraph', 'number', 'date', 'section', 'image'], x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'prompt', type: 'string', description: 'The question text.', example: 'How was your year?', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'help_md', type: ['string', 'null'], description: 'Help text (Markdown); null when none.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'help_html', type: 'string', description: 'The help text rendered to HTML; empty when none.', example: '', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'image', description: 'The question\'s image; null when none.', oneOf: [new OA\Schema(ref: '#/components/schemas/SurveyImage'), new OA\Schema(type: 'null')], x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'required', type: 'boolean', description: 'An answer is required.', example: false, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'settings', ref: '#/components/schemas/SurveyQuestionSettings', description: 'Type settings (one flat object; keys of other types are null).', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'show_if_question_id', type: ['integer', 'null'], format: 'int64', description: 'The question shows only when this question has the option below selected; null for always.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'show_if_option_id', type: ['integer', 'null'], format: 'int64', description: 'The option that must be selected; null for always.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'options', type: 'array', description: 'Options in order: choices, or the rows and columns of a matrix.', example: [], maxItems: 1000, items: new OA\Items(ref: '#/components/schemas/SurveyOption'), x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'pairwise', description: 'For a pairwise question: how many matchups there are and the progress tiers; null for other types.', oneOf: [new OA\Schema(ref: '#/components/schemas/SurveyPairwisePlan'), new OA\Schema(type: 'null')], x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class SurveyQuestion
{
}

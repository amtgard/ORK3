<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Results of one question. Attributes only. Every property is `authenticated`: the routes that return it are decided
 * by their policy (survey.results or survey.manage), so the tier only keeps the fields from an anonymous caller.
 * Aggregates carry no respondent identity (P2-26).
 */
#[OA\Schema(
    schema: 'SurveyResultQuestion',
    description: 'The results of one survey question, with an optional cross-tab by another question.',
    properties: [
        new OA\Property(property: 'survey_question_id', type: 'integer', format: 'int64', description: 'Question id.', example: 301, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'type', type: 'string', description: 'Question type.', example: 'single', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'prompt', type: 'string', description: 'The question text.', example: 'How was your year?', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'n', type: ['integer', 'null'], description: 'Respondents who answered; null when the view is suppressed.', example: 120, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'reached', type: ['integer', 'null'], description: 'Respondents the question was shown to; null when suppressed.', example: 128, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'agg', ref: '#/components/schemas/SurveyResultAggregate', description: 'The aggregate for the question type.', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'crosstab', description: 'The question split by the answers to `crosstab_question_id`; null without one.', oneOf: [new OA\Schema(ref: '#/components/schemas/SurveyResultCrosstab'), new OA\Schema(type: 'null')], x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class SurveyResultQuestion
{
}

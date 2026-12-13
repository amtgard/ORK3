<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'SurveyQuestionType',
    description: 'A question type the survey builder offers, and how surveys treat it.',
    required: ['type', 'answerable', 'show_if_source', 'option_roles'],
    properties: [
        new OA\Property(property: 'type', type: 'string', description: 'Question type code, as stored on a survey question.', example: 'single', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'answerable', type: 'boolean', description: 'True when respondents give an answer; false for the presentational section and image blocks.', example: true, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'show_if_source', type: 'boolean', description: 'True when a later question may be shown or hidden depending on the answer to this one.', example: true, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'option_roles', type: 'array', items: new OA\Items(type: 'string'), description: 'The kinds of option the type owns (choice, or row and column for a matrix). Empty when it owns none.', example: ['choice'], x: ['ork-visibility' => 'public']),
    ]
)]
final class SurveyQuestionType
{
}

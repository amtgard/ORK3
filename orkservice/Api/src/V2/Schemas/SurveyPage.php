<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * One survey page. Attributes only. Every property is `authenticated`: the routes that return it are decided by their
 * policy (survey.manage, survey.create or a signed-in caller), so the tier only keeps the fields from an anonymous
 * caller.
 */
#[OA\Schema(
    schema: 'SurveyPage',
    description: 'One page of a survey, with its questions in order.',
    properties: [
        new OA\Property(property: 'survey_page_id', type: 'integer', format: 'int64', description: 'Page id.', example: 88, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'title', type: ['string', 'null'], description: 'Page heading; null when none.', example: 'About you', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'description_md', type: ['string', 'null'], description: 'Page introduction (Markdown); null when none.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'description_html', type: 'string', description: 'The introduction rendered to HTML; empty when none.', example: '', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'show_if_question_id', type: ['integer', 'null'], format: 'int64', description: 'The page shows only when this question has the option below selected; null for always.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'show_if_option_id', type: ['integer', 'null'], format: 'int64', description: 'The option that must be selected; null for always.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'questions', type: 'array', description: 'Questions on the page, in order.', example: [], maxItems: 1000, items: new OA\Items(ref: '#/components/schemas/SurveyQuestion'), x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class SurveyPage
{
}

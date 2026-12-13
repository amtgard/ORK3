<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * The aggregate of one question (SurveyReport::aggregateType), flattened over every type. Attributes only. Every
 * property is `authenticated`: the routes that return it are decided by their policy (survey.results or
 * survey.manage), so the tier only keeps the fields from an anonymous caller. Aggregates carry no respondent identity
 * (P2-26). Verbatim text (`texts`, `other_texts`) reaches managers only; a shared view gets counts.
 */
#[OA\Schema(
    schema: 'SurveyResultAggregate',
    description: 'The aggregate of one question\'s answers. One flat object: only the keys of the question type are filled, the rest are null or empty.',
    properties: [
        new OA\Property(property: 'suppressed', type: 'boolean', description: 'True when the aggregate is withheld (too few responses in a narrowed view).', example: false, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'n', type: ['integer', 'null'], description: 'Respondents (or selections for single-choice) counted; null when suppressed.', example: 120, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'counts', type: 'array', description: 'single, dropdown, yesno, multi: each choice\'s count and percentage.', example: [], maxItems: 1000, items: new OA\Items(ref: '#/components/schemas/SurveyResultCount'), x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'other_texts', type: 'array', description: 'single, dropdown, yesno, multi: the "Other" write-ins (managers only, at most 500).', example: [], maxItems: 500, items: new OA\Items(type: 'string'), x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'other_count', type: ['integer', 'null'], description: 'Number of "Other" write-ins.', example: 3, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'mean_selected', type: ['number', 'null'], description: 'multi: average choices per respondent.', example: 1.8, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'mean', type: ['number', 'null'], description: 'rating, nps, number: mean answer.', example: 4.2, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'median', type: ['number', 'null'], description: 'rating, number: median answer.', example: 4, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'min', type: ['number', 'null'], description: 'rating: lowest point of the scale; number: smallest answer.', example: 1, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'max', type: ['number', 'null'], description: 'rating: highest point of the scale; number: largest answer.', example: 5, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'date_min', type: ['string', 'null'], format: 'date', description: 'date: earliest answer.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'date_max', type: ['string', 'null'], format: 'date', description: 'date: latest answer.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'distribution', type: 'array', description: 'rating, nps: count of each point of the scale.', example: [], maxItems: 1000, items: new OA\Items(ref: '#/components/schemas/SurveyResultValueCount'), x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'detractors', type: ['integer', 'null'], description: 'nps: answers 0 to 6.', example: 10, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'passives', type: ['integer', 'null'], description: 'nps: answers 7 and 8.', example: 20, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'promoters', type: ['integer', 'null'], description: 'nps: answers 9 and 10.', example: 30, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'score', type: ['number', 'null'], description: 'nps: promoters minus detractors, in percentage points.', example: 33.3, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'columns', type: 'array', description: 'matrix: the columns.', example: [], maxItems: 1000, items: new OA\Items(ref: '#/components/schemas/SurveyResultColumn'), x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'rows', type: 'array', description: 'matrix: each row\'s counts per column.', example: [], maxItems: 1000, items: new OA\Items(ref: '#/components/schemas/SurveyResultMatrixRow'), x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'options', type: 'array', description: 'ranking, pairwise: each option\'s standing.', example: [], maxItems: 1000, items: new OA\Items(ref: '#/components/schemas/SurveyResultOptionStat'), x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'possible', type: ['integer', 'null'], description: 'pairwise: distinct pairs.', example: 45, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'judged', type: ['integer', 'null'], description: 'pairwise: matchups judged in all.', example: 900, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'avg_count', type: ['number', 'null'], description: 'pairwise: matchups judged per respondent.', example: 7.5, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'avg_pct', type: ['number', 'null'], description: 'pairwise: average share of the pairs judged, in percent.', example: 16.7, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'mode', type: ['string', 'null'], description: 'number: `values` when each distinct answer is listed, `bins` for a histogram.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'values', type: 'array', description: 'number: count of each distinct answer (mode `values`).', example: [], maxItems: 1000, items: new OA\Items(ref: '#/components/schemas/SurveyResultValueCount'), x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'bins', type: 'array', description: 'number: histogram bins.', example: [], maxItems: 1000, items: new OA\Items(ref: '#/components/schemas/SurveyResultBin'), x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'granularity', type: ['string', 'null'], description: 'date: `month` or `year`.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'periods', type: 'array', description: 'date: answers per month or year.', example: [], maxItems: 1000, items: new OA\Items(ref: '#/components/schemas/SurveyResultPeriod'), x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'texts', type: 'array', description: 'short_text, paragraph: the answers (managers only, at most 500, in a keyed order that does not follow submission order).', example: [], maxItems: 500, items: new OA\Items(type: 'string'), x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class SurveyResultAggregate
{
}

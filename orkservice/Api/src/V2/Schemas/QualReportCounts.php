<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * How many reports a question has, by reason. Attributes only.
 */
#[OA\Schema(
    schema: 'QualReportCounts',
    description: 'How many reports a question has, by reason.',
    properties: [
        new OA\Property(property: 'total', type: 'integer', description: 'All reports.', example: 3, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'wording', type: 'integer', description: 'Reports about the wording.', example: 1, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'correct', type: 'integer', description: 'Reports that the marked answer is wrong.', example: 1, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'outdated', type: 'integer', description: 'Reports that the question is out of date.', example: 1, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'other', type: 'integer', description: 'Other reports.', example: 0, x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class QualReportCounts
{
}

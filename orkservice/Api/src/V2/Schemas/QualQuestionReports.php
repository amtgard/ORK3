<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * The reports players have filed on one question: totals by reason and who reported it. Attributes only.
 */
#[OA\Schema(
    schema: 'QualQuestionReports',
    description: 'The reports players have filed on one question: totals by reason and who reported it.',
    properties: [
        new OA\Property(property: 'counts', ref: '#/components/schemas/QualReportCounts', description: 'Totals by reason.', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'reporters', type: 'array', description: 'The reports, newest first (at most 500; `counts.total` is the full number).', maxItems: 500, items: new OA\Items(ref: '#/components/schemas/QualQuestionReporter'), example: [], x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class QualQuestionReports
{
}

<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * One player's report on a question. Attributes only.
 */
#[OA\Schema(
    schema: 'QualQuestionReporter',
    description: 'One player\'s report on a question.',
    properties: [
        new OA\Property(property: 'qual_report_id', type: 'integer', format: 'int64', description: 'Report id.', example: 61, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'player_id', type: ['integer', 'null'], format: 'int64', description: 'The reporting player; null when unknown.', example: 7002, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'persona', type: ['string', 'null'], description: 'The reporter\'s persona; null when the player is gone.', example: 'Sir Alaric', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'reason', type: 'string', description: 'Why the question was reported.', enum: ['wording', 'correct', 'outdated', 'other'], example: 'wording', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'comment', type: 'string', description: 'The reporter\'s note; empty when none.', example: 'The wording is ambiguous.', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'created_at', type: ['string', 'null'], format: 'local-date-time', description: 'When it was reported; null when unrecorded.', example: '2026-05-01T10:00:00', x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class QualQuestionReporter
{
}

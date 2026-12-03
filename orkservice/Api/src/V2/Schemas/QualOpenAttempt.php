<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * An open qualification test attempt as served to the player who opened it (W-21, P3-44). It never carries the answer key.
 * Attributes only.
 */
#[OA\Schema(
    schema: 'QualOpenAttempt',
    description: 'A test you have started: the questions to answer, bound to this attempt until you submit. It never says which options are correct.',
    properties: [
        new OA\Property(property: 'qual_open_attempt_id', type: 'integer', format: 'int64', description: 'Id of the open attempt: answer it, and check an answer, by this id.', example: 31, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'kingdom_id', type: 'integer', format: 'int64', description: 'The kingdom whose test this is.', example: 14, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'test_type', type: 'string', enum: ['reeve', 'corpora'], description: 'Which test.', example: 'reeve', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'question_count', type: 'integer', description: 'How many questions were served; every one must be answered.', example: 20, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'pass_percent', type: 'integer', description: 'The score, as a percentage, needed to pass.', example: 80, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'instructions', type: ['string', 'null'], description: 'The kingdom\'s instructions for the test; null when it has none.', example: 'Open book: keep the Rules of Play beside you.', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'expires_at', type: 'string', format: 'date-time', description: 'When the attempt stops accepting answers (UTC). Open a new one after that.', example: '2026-12-02T23:00:00Z', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'checks_remaining', type: 'integer', description: 'How many served questions you may still check (a check locks that answer in); 0 when the kingdom does not offer checks.', example: 20, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'questions', type: 'array', description: 'The questions, in the order served.', maxItems: 200, items: new OA\Items(ref: '#/components/schemas/QualOpenAttemptQuestion'), example: [], x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class QualOpenAttempt
{
}

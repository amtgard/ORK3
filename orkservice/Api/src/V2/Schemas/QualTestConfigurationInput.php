<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Body of PUT /v2/kingdoms/{kingdom_id}/qual-tests/{type}/config (W-20). Attributes only. A request schema:
 * `additionalProperties: false`, an example, validator keywords only. Named `...Configuration...`: the repo's
 * `.gitignore` ignores files that end in `config.php`. The rules edition (`rules_version`) is deliberately not an
 * input: it belongs to the version (set) and publishing writes it down; saving the settings keeps it as it is.
 */
#[OA\Schema(
    schema: 'QualTestConfigurationInput',
    description: 'The complete settings of a kingdom\'s Reeve or Corpora test. The call replaces the saved settings: an optional property you leave out takes its default.',
    required: ['question_count', 'pass_percent', 'valid_days'],
    additionalProperties: false,
    example: ['question_count' => 10, 'pass_percent' => 80, 'valid_days' => 365, 'max_retakes' => 3, 'share_questions' => false, 'instructions' => 'Open book. Take your time.', 'show_correct_on_incorrect' => false],
    properties: [
        new OA\Property(property: 'question_count', type: 'integer', minimum: 1, maximum: 200, description: 'How many questions one attempt draws.', example: 10),
        new OA\Property(property: 'pass_percent', type: 'integer', minimum: 1, maximum: 100, description: 'Score needed to pass, as a percentage.', example: 80),
        new OA\Property(property: 'valid_days', type: 'integer', minimum: 1, maximum: 3650, description: 'Days a passing result stays valid. Ignored while `valid_until` is set (the saved value then reads 365).', example: 365),
        new OA\Property(property: 'valid_until', type: ['string', 'null'], format: 'date', description: 'A fixed date every passing result expires on; null (the default) means results expire after `valid_days`.', example: '2027-06-30'),
        new OA\Property(property: 'max_retakes', type: 'integer', minimum: 0, maximum: 1000, default: 0, description: 'Retakes each player may use; 0 (the default) means unlimited.', example: 3),
        new OA\Property(property: 'share_questions', type: 'boolean', default: false, description: 'Share the kingdom\'s live questions with the Global Question Library. Reeve only: true on the `corpora` test is 422.', example: false),
        new OA\Property(property: 'instructions', type: ['string', 'null'], maxLength: 5000, description: 'Text shown to a player before the test; null or blank (the default) means none.', example: 'Open book. Take your time.'),
        new OA\Property(property: 'show_correct_on_incorrect', type: 'boolean', default: false, description: 'Let a player reviewing an attempt, and checking answers during one, see the correct answers to questions they missed.', example: false),
    ]
)]
final class QualTestConfigurationInput
{
}

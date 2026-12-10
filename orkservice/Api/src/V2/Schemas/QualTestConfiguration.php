<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Test settings for a kingdom and test type. Manager routes only; every property is `authenticated` (the route's
 * policy is the gate). Attributes only.
 */
#[OA\Schema(
    schema: 'QualTestConfiguration',
    description: 'The settings of one kingdom\'s Reeve or Corpora qualification test.',
    properties: [
        new OA\Property(property: 'configured', type: 'boolean', description: 'False when the kingdom never saved a configuration: every other value is then the unsaved default.', example: true, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'kingdom_id', type: 'integer', format: 'int64', description: 'The kingdom the settings belong to.', example: 14, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'test_type', type: 'string', description: 'Which test.', enum: ['reeve', 'corpora'], example: 'reeve', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'question_count', type: 'integer', description: 'How many questions one attempt draws.', example: 10, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'pass_percent', type: 'integer', description: 'Score needed to pass, as a percentage.', example: 70, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'valid_days', type: 'integer', description: 'Days a passing result stays valid.', example: 365, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'valid_until', type: ['string', 'null'], format: 'date', description: 'Fixed date every passing result expires on; null when results expire after `valid_days`.', example: '2027-06-30', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'max_retakes', type: 'integer', description: 'Retakes each player may use; 0 means unlimited.', example: 0, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'share_questions', type: 'boolean', description: 'True when the kingdom shares its live questions with the Global Question Library (Reeve only).', example: false, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'instructions', type: ['string', 'null'], description: 'Text shown to a player before the test; null when none.', example: 'Open book. Take your time.', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'rules_version', type: 'string', description: 'Edition of the rules the test is built on; empty when none.', example: 'Rules of Play 7.0', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'show_correct_on_incorrect', type: 'boolean', description: 'True when a player reviewing an attempt may see the correct answers to the questions they missed.', example: false, x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class QualTestConfiguration
{
}

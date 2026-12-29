<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * An attempt option. `is_correct` is null where the kingdom withholds the key from the player who took the
 * attempt (a missed question, unless the kingdom shows correct answers on incorrect); a manager always gets the
 * value. Attributes only.
 */
#[OA\Schema(
    schema: 'QualAttemptOption',
    description: 'One answer option as it was shown in an attempt, and whether the player picked it.',
    properties: [
        new OA\Property(property: 'answer_text', type: 'string', description: 'The option as it was shown.', example: 'A Reeve may not.', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'is_correct', type: ['boolean', 'null'], description: 'True when the option was correct. Null when the answer key is withheld from this caller for this question.', example: true, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'was_selected', type: 'boolean', description: 'True when the player picked this option.', example: false, x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class QualAttemptOption
{
}

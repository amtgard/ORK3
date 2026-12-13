<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of PUT /v2/kingdoms/{kingdom_id}/bonus-credit-outside-setting (W-22.2). Attributes only. */
#[OA\Schema(
    schema: 'BonusOutsideSettingInput',
    description: 'Whether other kingdoms\' bonus credits may reach this kingdom\'s players.',
    required: ['accepts_outside'],
    additionalProperties: false,
    example: ['accepts_outside' => false],
    properties: [
        new OA\Property(property: 'accepts_outside', type: 'boolean', description: 'True to let other kingdoms\' credits reach this kingdom\'s players (and its principalities\', unless they choose for themselves); false to stop new ones. Credits already given stay.', example: false),
    ]
)]
final class BonusOutsideSettingInput
{
}

<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'SessionCreate',
    description: 'Credentials for a new session.',
    required: ['username', 'password'],
    additionalProperties: false,
    properties: [
        new OA\Property(property: 'username', type: 'string', minLength: 1, maxLength: 200, description: 'The ORK username (not the persona). Surrounding spaces are ignored; case does not matter.', example: 'sir_bob'),
        new OA\Property(property: 'password', type: 'string', minLength: 1, maxLength: 256, description: 'The account password. It is checked and discarded; it is never stored, logged or returned.', example: 'correct horse battery staple'),
        new OA\Property(property: 'client', type: 'string', minLength: 1, maxLength: 80, description: 'A stable label for the app or device (`Bob\'s Phone`, `ork-cli 1.2`), shown in the signed-in player\'s session list as `<client> via <key prefix>`. Labels beginning with `ApiKey/` are reserved and refused. Defaults to the `X-ORK-Client` header.', example: 'ork-cli 1.2'),
    ],
    example: ['username' => 'sir_bob', 'password' => 'correct horse battery staple', 'client' => 'ork-cli 1.2']
)]
final class SessionCreate
{
}

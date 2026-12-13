<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas\Shared;

use OpenApi\Attributes as OA;

/** Shared schema (R-00.1, P2-15): read-only for every later task. Attributes only. */
#[OA\Schema(
    schema: 'Officer',
    description: 'A kingdom or park officer. Real names are officer tier; there is no email property and the username is never mapped.',
    required: ['role', 'player_id', 'persona'],
    properties: [
        new OA\Property(property: 'role', type: 'string', enum: ['monarch', 'regent', 'prime_minister', 'champion', 'gmr'], description: 'The office held.', example: 'monarch', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', description: 'Player id of the officer.', example: 12, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'persona', type: 'string', description: 'Officer persona.', example: 'Bob the Bold', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'given_name', type: ['string', 'null'], description: 'Real given name. Officer or admin only.', example: 'Robert', x: ['ork-visibility' => 'officer']),
        new OA\Property(property: 'surname', type: ['string', 'null'], description: 'Real surname. Officer or admin only.', example: 'Smith', x: ['ork-visibility' => 'officer']),
    ]
)]
final class Officer
{
}

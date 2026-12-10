<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Body of POST /v2/courts (W-16.1, P3-39). Attributes only. A request schema: `additionalProperties: false`, an example,
 * validator keywords only. Exactly one of `park_id` and `kingdom_id` names the scope (the validator has no `oneOf`; the handler
 * enforces it). Who created the court is the actor, never a body value; a court starts as a draft, never `complete`.
 */
#[OA\Schema(
    schema: 'CourtInput',
    description: 'A new court. Name exactly one of `park_id` and `kingdom_id`.',
    required: ['name'],
    additionalProperties: false,
    example: ['kingdom_id' => 14, 'name' => 'Midwinter Coronation Court', 'court_date' => '2026-12-20', 'mode' => 'plan'],
    properties: [
        new OA\Property(property: 'park_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'Park that holds the court; its kingdom is filled in from the park. Give exactly one of `park_id` and `kingdom_id`.', example: 210),
        new OA\Property(property: 'kingdom_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'Kingdom that holds the court, with no park. Give exactly one of `park_id` and `kingdom_id`.', example: 14),
        new OA\Property(property: 'name', type: 'string', minLength: 1, maxLength: 100, pattern: '[^ \t\r\n]', description: 'Court name (not only spaces).', example: 'Midwinter Coronation Court'),
        new OA\Property(property: 'court_date', type: 'string', format: 'date', description: 'Date the court is held. Leave it out for an undated court. The date is copied onto every award the court records, so it must be a real calendar date.', example: '2026-12-20'),
        new OA\Property(property: 'occurrence_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'The event occurrence the court belongs to. It must be an occurrence of an event of the court\'s kingdom that the caller may see.', example: 3301),
        new OA\Property(property: 'mode', type: 'string', enum: ['run', 'plan'], default: 'run', description: 'Planning mode: `plan` to prepare the agenda ahead, `run` to record it as it happens.', example: 'plan'),
    ]
)]
final class CourtInput
{
}

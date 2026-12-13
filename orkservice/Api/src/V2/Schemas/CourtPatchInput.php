<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Body of PATCH /v2/courts/{court_id} (W-16.1, P3-39). Attributes only. The court's scope, status, mode, print stamp and creator are
 * not here: status, mode and printed have their own routes, and the scope never changes (`additionalProperties: false` makes any of
 * them a 422).
 */
#[OA\Schema(
    schema: 'CourtPatchInput',
    description: 'Changes to a court. Only the properties you send change; `null` clears `court_date`, `occurrence_id` and `recorder_id`.',
    additionalProperties: false,
    example: ['name' => 'Midwinter Coronation Court (moved)', 'court_date' => '2026-12-21'],
    properties: [
        new OA\Property(property: 'name', type: 'string', minLength: 1, maxLength: 100, pattern: '[^ \t\r\n]', description: 'Court name (not only spaces).', example: 'Midwinter Coronation Court'),
        new OA\Property(property: 'court_date', type: ['string', 'null'], format: 'date', description: 'Date the court is held; null makes it undated. Must be a real calendar date.', example: '2026-12-20'),
        new OA\Property(property: 'occurrence_id', type: ['integer', 'null'], format: 'int64', minimum: 1, maximum: 4294967295, description: 'The event occurrence the court belongs to, of an event of the court\'s kingdom that the caller may see; null detaches it.', example: 3301),
        new OA\Property(property: 'recorder_id', type: ['integer', 'null'], format: 'int64', minimum: 1, maximum: 4294967295, description: 'The player who records the court. They must be able to manage courts of this kingdom or park (an officer such as the Prime Minister, Monarch or Regent) and must not be a Legend; null clears it, and publishing the court fills it in again.', example: 7006),
    ]
)]
final class CourtPatchInput
{
}

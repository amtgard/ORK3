<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * JSON body of PUT /v2/players/{player_id}/waiver: the officer's "waiver on file" checkbox without a file (P3-25c).
 * Attributes only. No `required` list on purpose: the operation also accepts a multipart upload, and the kernel
 * validates this schema against every body, so the handler itself answers 422 when a JSON body lacks `waivered`.
 * There is no URL property: the ORK never fetches a waiver from a URL (overview 6.3).
 */
#[OA\Schema(
    schema: 'PlayerWaiverInput',
    description: 'Whether a waiver is on file, without uploading one. Required in a JSON body.',
    additionalProperties: false,
    example: ['waivered' => true],
    properties: [
        new OA\Property(property: 'waivered', type: 'boolean', description: 'True when a waiver is on file (a paper waiver, say), false to clear the flag. The stored file, if any, is kept.'),
    ]
)]
final class PlayerWaiverInput
{
}

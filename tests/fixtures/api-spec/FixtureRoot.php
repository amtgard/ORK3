<?php

declare(strict_types=1);

namespace Ork\Api\Tests\Fixtures\Spec;

use OpenApi\Attributes as OA;

/** Stand-in for OpenApi.php in the F-16.1 compiler tests. */
#[OA\OpenApi(openapi: '3.0.0')]
#[OA\Info(version: '2.0.0', title: 'Fixture API', description: 'Compiler fixture.')]
#[OA\Parameter(parameter: 'PlayerId', name: 'player_id', in: 'path', required: true, description: 'Player id.', schema: new OA\Schema(type: 'integer', minimum: 1))]
#[OA\Parameter(parameter: 'NoteId', name: 'note_id', in: 'path', required: true, description: 'Note id.', schema: new OA\Schema(type: 'integer', minimum: 1))]
#[OA\Parameter(parameter: 'Slug', name: 'slug', in: 'path', required: true, description: 'Slug.', schema: new OA\Schema(type: 'string', pattern: '^[a-z0-9-]{1,64}$'))]
final class FixtureRoot
{
}

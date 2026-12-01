<?php

declare(strict_types=1);

namespace Ork\Api\Tests\Fixtures\Spec\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;

/** Compiler fixture: one operation per route-table feature. */
final class FixtureResource
{
    #[OA\Get(
        path: '/v2/fixture-players/{player_id}',
        operationId: 'getFixturePlayer',
        summary: 'Get a fixture player',
        description: 'Returns one fixture player, as the compiler fixture for single responses.',
        tags: ['Players'],
        security: [[], ['orkKey' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/PlayerId')],
        responses: [new OA\Response(response: 200, description: 'The player', content: new OA\JsonContent(ref: '#/components/schemas/FixturePlayerEnvelope')), new OA\Response(response: 404, ref: '#/components/responses/Problem404'), new OA\Response(response: 429, ref: '#/components/responses/Problem429')],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 1, 'ork-cache' => 60, 'ork-replaces' => ['Player/GetPlayer']]
    )]
    public function get(Request $request, Context $ctx): Result
    {
        return Result::noContent();
    }

    #[OA\Get(
        path: '/v2/fixture-players',
        operationId: 'listFixturePlayers',
        summary: 'List fixture players',
        description: 'Lists fixture players, as the compiler fixture for collections and query parameters.',
        tags: ['Players'],
        security: [['orkKey' => []]],
        parameters: [
            new OA\Parameter(name: 'limit', in: 'query', description: 'Page size.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 200, default: 50)),
            new OA\Parameter(name: 'q', in: 'query', required: true, description: 'Search.', schema: new OA\Schema(type: 'string', maxLength: 50)),
            new OA\Parameter(name: 'ids', in: 'query', description: 'Ids.', style: 'form', explode: false, schema: new OA\Schema(type: 'array', maxItems: 20, items: new OA\Items(type: 'integer', minimum: 1))),
        ],
        responses: [new OA\Response(response: 200, description: 'The players', content: new OA\JsonContent(ref: '#/components/schemas/FixturePlayerListEnvelope')), new OA\Response(response: 401, ref: '#/components/responses/Problem401'), new OA\Response(response: 403, ref: '#/components/responses/Problem403'), new OA\Response(response: 422, ref: '#/components/responses/Problem422'), new OA\Response(response: 429, ref: '#/components/responses/Problem429')],
        x: ['ork-scope' => 'players:read', 'ork-policy' => ['name' => 'key'], 'ork-cost' => 5, 'ork-person-level' => true, 'ork-replaces' => ['Player/GetPlayer', 'Search/Player'],
            'ork-list-meta' => ['truncated' => ['type' => 'boolean', 'description' => 'True when the list was cut at the cap.', 'example' => false]]]
    )]
    public function list(Request $request, Context $ctx): Result
    {
        return Result::noContent();
    }

    #[OA\Get(
        path: '/v2/fixture-players/me',
        operationId: 'getFixturePlayerMe',
        summary: 'Get the signed-in fixture player',
        description: 'Static path beside a dynamic one, as the compiler fixture for static routes.',
        tags: ['Players'],
        security: [['orkKey' => [], 'bearer' => []]],
        responses: [new OA\Response(response: 200, description: 'The player', content: new OA\JsonContent(ref: '#/components/schemas/FixturePlayerEnvelope')), new OA\Response(response: 401, ref: '#/components/responses/Problem401'), new OA\Response(response: 403, ref: '#/components/responses/Problem403')],
        x: ['ork-scope' => 'account', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 1]
    )]
    public function me(Request $request, Context $ctx): Result
    {
        return Result::noContent();
    }

    #[OA\Post(
        path: '/v2/fixture-players/{player_id}/notes',
        operationId: 'createFixturePlayerNote',
        summary: 'Create a fixture note',
        description: 'Creates a note, as the compiler fixture for bodies, idempotency and policies.',
        tags: ['Players'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/PlayerId'),
            new OA\Parameter(name: 'Idempotency-Key', in: 'header', required: true, description: 'Key.', schema: new OA\Schema(type: 'string', maxLength: 255)),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/FixtureNoteInput')),
        responses: [new OA\Response(response: 201, description: 'Created', content: new OA\JsonContent(ref: '#/components/schemas/FixtureAwardEnvelope')), new OA\Response(response: 401, ref: '#/components/responses/Problem401'), new OA\Response(response: 403, ref: '#/components/responses/Problem403'), new OA\Response(response: 404, ref: '#/components/responses/Problem404'), new OA\Response(response: 409, ref: '#/components/responses/Problem409'), new OA\Response(response: 422, ref: '#/components/responses/Problem422')],
        x: [
            'ork-scope' => 'players:sensitive',
            'ork-policy' => ['any' => [['name' => 'self', 'player' => 'path.player_id'], ['name' => 'admin']]],
            'ork-cost' => 1,
            'ork-idempotent' => 'required',
            'ork-max-body' => 16384,
        ]
    )]
    public function createNote(Request $request, Context $ctx): Result
    {
        return Result::noContent();
    }

    #[OA\Delete(
        path: '/v2/fixture-players/{player_id}/notes/{note_id}',
        operationId: 'deleteFixturePlayerNote',
        summary: 'Delete a fixture note',
        description: 'Deletes a note, as the compiler fixture for bodyless writes and deprecation.',
        tags: ['Players'],
        security: [['orkKey' => [], 'bearer' => []]],
        deprecated: true,
        parameters: [new OA\Parameter(ref: '#/components/parameters/PlayerId'), new OA\Parameter(ref: '#/components/parameters/NoteId')],
        responses: [new OA\Response(response: 204, description: 'Deleted'), new OA\Response(response: 401, ref: '#/components/responses/Problem401'), new OA\Response(response: 403, ref: '#/components/responses/Problem403'), new OA\Response(response: 404, ref: '#/components/responses/Problem404'), new OA\Response(response: 412, ref: '#/components/responses/Problem412'), new OA\Response(response: 428, ref: '#/components/responses/Problem428')],
        x: [
            'ork-scope' => 'players:sensitive',
            'ork-policy' => ['name' => 'self_or_officer', 'player' => ['fact' => 'note', 'id' => 'path.note_id', 'field' => 'player_id', 'parent' => 'path.player_id']],
            'ork-cost' => 1,
            'ork-if-match' => true,
            'ork-sunset' => '2027-06-01',
            'ork-successor' => 'getFixturePlayer',
        ]
    )]
    public function deleteNote(Request $request, Context $ctx): Result
    {
        return Result::noContent();
    }

    #[OA\Get(
        path: '/v2/fixture-pages/{slug}.csv',
        operationId: 'getFixturePageCsv',
        summary: 'Export a fixture page',
        description: 'Streams CSV, as the compiler fixture for streams and string path parameters.',
        tags: ['Players'],
        security: [['orkKey' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/Slug')],
        responses: [new OA\Response(response: 200, description: 'CSV', content: new OA\MediaType(mediaType: 'text/csv', schema: new OA\Schema(type: 'string'))), new OA\Response(response: 401, ref: '#/components/responses/Problem401'), new OA\Response(response: 403, ref: '#/components/responses/Problem403'), new OA\Response(response: 404, ref: '#/components/responses/Problem404')],
        x: ['ork-scope' => 'reports:read', 'ork-policy' => ['name' => 'key'], 'ork-cost' => 25, 'ork-person-level' => false, 'ork-stream' => true]
    )]
    public function exportCsv(Request $request, Context $ctx): Result
    {
        return Result::noContent();
    }
}

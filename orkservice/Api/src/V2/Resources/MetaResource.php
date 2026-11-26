<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;

/** Service meta: the API root, liveness and the OpenAPI document (catalog section 1). */
final class MetaResource
{
    #[OA\Get(
        path: '/v2',
        operationId: 'getApiRoot',
        summary: 'Get the API root',
        description: 'Returns the API name and version and the paths of the documentation, the OpenAPI document and the liveness check. '
            . 'Anyone may call it, with or without a key. The path is `/api/v2` with no trailing slash.',
        tags: ['Meta'],
        security: [[], ['orkKey' => []]],
        responses: [
            new OA\Response(response: 200, description: 'The API root', content: new OA\JsonContent(ref: '#/components/schemas/ApiRootEnvelope')),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 1, 'ork-cache' => 300]
    )]
    public function getRoot(Request $request, Context $ctx): Result
    {
        $routes = require __DIR__ . '/../../../generated/routes.v2.php';
        return Result::ok([
            'name' => 'ORK API',
            'api_version' => (string) ($routes['api_version'] ?? '2.0.0'),
            'documentation_url' => '/api',
            'openapi_url' => '/api/v2/openapi.json',
            'ping_url' => '/api/v2/ping',
        ], 'ApiRoot');
    }

    #[OA\Get(
        path: '/v2/ping',
        operationId: 'ping',
        summary: 'Check that the API is up',
        description: 'Liveness check for monitors and clients. It reads no database and is never cached. Anyone may call it, with or without a key.',
        tags: ['Meta'],
        security: [[], ['orkKey' => []]],
        responses: [
            new OA\Response(response: 200, description: 'The API is up', content: new OA\JsonContent(ref: '#/components/schemas/PingEnvelope')),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 1]
    )]
    public function ping(Request $request, Context $ctx): Result
    {
        return Result::ok(['status' => 'ok', 'time' => gmdate('Y-m-d\TH:i:s\Z')], 'Ping');
    }

    #[OA\Get(
        path: '/v2/openapi.json',
        operationId: 'getOpenApiDocument',
        summary: 'Get the OpenAPI document',
        description: 'Streams the OpenAPI 3.1 document of this API. Any signed-in player may call it with an application key; it is a speed bump '
            . 'against drive-by scanning, not a security control, and the document should be treated as public knowledge. The answer carries an '
            . '`ETag` (send it back as `If-None-Match` for a 304), is never shared-cached, and sends `X-Robots-Tag: noindex`.',
        tags: ['Meta'],
        security: [['orkKey' => [], 'bearer' => []]],
        responses: [
            new OA\Response(response: 200, description: 'The OpenAPI document', content: new OA\MediaType(mediaType: 'application/vnd.oai.openapi+json', schema: new OA\Schema(type: 'string'))),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'account', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 1, 'ork-stream' => true]
    )]
    public function getOpenApi(Request $request, Context $ctx): Result
    {
        // Constant path (gate 3): the committed spec file, never a caller-influenced path.
        $json = is_file(__DIR__ . '/../../../spec/openapi.v2.json') ? file_get_contents(__DIR__ . '/../../../spec/openapi.v2.json') : false;
        if (!is_string($json) || $json === '') {
            throw new Problem(503, ErrorCodes::UNAVAILABLE, 'spec missing', 'The OpenAPI document is not available.', [], ['Retry-After' => '60']);
        }
        return Result::stream('application/vnd.oai.openapi+json', static function () use ($json): void {
            echo $json;
        })->withEtag('"' . hash('sha256', $json) . '"')->withHeader('X-Robots-Tag', 'noindex');
    }
}

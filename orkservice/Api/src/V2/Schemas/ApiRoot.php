<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ApiRoot',
    description: 'The API root: name, version and where to find the documentation and the OpenAPI document.',
    required: ['name', 'api_version', 'documentation_url', 'openapi_url', 'ping_url'],
    properties: [
        new OA\Property(property: 'name', type: 'string', description: 'Name of the service.', example: 'ORK API', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'api_version', type: 'string', description: 'Version of this API (`2.minor.patch`); also sent as `Ork-Api-Version` on every response.', example: '2.0.0', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'documentation_url', type: 'string', description: 'Path of the interactive documentation (an ORK login is needed).', example: '/api', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'openapi_url', type: 'string', description: 'Path of the OpenAPI document (needs an application key and a signed-in player).', example: '/api/v2/openapi.json', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'ping_url', type: 'string', description: 'Path of the liveness check.', example: '/api/v2/ping', x: ['ork-visibility' => 'public']),
    ]
)]
final class ApiRoot
{
}

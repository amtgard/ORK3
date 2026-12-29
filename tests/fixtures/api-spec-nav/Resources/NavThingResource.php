<?php

declare(strict_types=1);

namespace Ork\Api\Tests\Fixtures\Nav\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;

/**
 * Navigation manifest fixture (DOC-IA): two lint-clean operations, so a build over them fails only on the manifest
 * gates (NAV-01 to NAV-04). The tests write the manifest into a temp dir.
 */
final class NavThingResource
{
    #[OA\Get(
        path: '/v2/nav-things',
        operationId: 'listNavThings',
        summary: 'List the navigation fixture things',
        description: 'Returns every thing; one of the two operations of the navigation manifest fixture.',
        security: [[], ['orkKey' => []]],
        responses: [new OA\Response(response: 200, description: 'The things', content: new OA\JsonContent(ref: '#/components/schemas/NavThingListEnvelope'))],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 1]
    )]
    public function list(Request $request, Context $ctx): Result
    {
        return Result::noContent();
    }

    #[OA\Get(
        path: '/v2/nav-things/{player_id}',
        operationId: 'getNavThing',
        summary: 'Get a navigation fixture thing',
        description: 'Returns one thing; one of the two operations of the navigation manifest fixture.',
        security: [[], ['orkKey' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/PlayerId')],
        responses: [new OA\Response(response: 200, description: 'The thing', content: new OA\JsonContent(ref: '#/components/schemas/NavThingEnvelope')), new OA\Response(response: 404, ref: '#/components/responses/Problem404')],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 1]
    )]
    public function get(Request $request, Context $ctx): Result
    {
        return Result::noContent();
    }
}

<?php

declare(strict_types=1);

namespace Ork\Api\Tests\Fixtures\LintBad\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;

/** Lint fixture: compiles, and breaks exactly one rule (OP-08: no x-ork-cost). */
final class LintBadResource
{
    #[OA\Get(
        path: '/v2/lint-bad-things/{player_id}',
        operationId: 'getLintBadThing',
        summary: 'Get a lint fixture thing',
        description: 'Returns one thing; the lint fixture that is complete except for its cost declaration.',
        tags: ['Players'],
        security: [[], ['orkKey' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/PlayerId')],
        responses: [new OA\Response(response: 200, description: 'The thing', content: new OA\JsonContent(ref: '#/components/schemas/LintBadThingEnvelope')), new OA\Response(response: 404, ref: '#/components/responses/Problem404')],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public']]
    )]
    public function get(Request $request, Context $ctx): Result
    {
        return Result::noContent();
    }
}

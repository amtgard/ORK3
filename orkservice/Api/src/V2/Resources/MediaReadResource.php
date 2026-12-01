<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\V2\Support\EventVisibility;
use Ork\Api\V2\Support\Exists;
use Ork\Api\V2\Support\Values;

/**
 * Heraldry reads (catalog section 12, R-22.2). The row `GET /{entity}/{id}/heraldry` is published as five concrete
 * paths, one per entity, each with its own id parameter and operation id; all five attribute blocks sit on the one
 * handler method below, which finds its entity from whichever id parameter the router filled in.
 *
 * Public, cached, keyless. An unknown entity is 404 (never `{has_heraldry:false}`, which would make every integer
 * look like a valid id). A draft event is 404 for a caller who may not see it (the one P2-28 rule).
 */
final class MediaReadResource
{
    /** Entity key (the path parameter's prefix) => the `Type` Heraldry::GetHeraldryUrl expects. */
    private const TYPES = ['player' => 'Player', 'park' => 'Park', 'kingdom' => 'Kingdom', 'unit' => 'Unit', 'event' => 'Event'];

    private const DESCRIPTION = ' has heraldry on file and, if so, the address of the image. Anyone may call it, with or without a key. '
        . 'An id that matches nothing is 404.';

    #[OA\Get(
        path: '/v2/players/{player_id}/heraldry',
        operationId: 'getPlayerHeraldry',
        summary: 'Get a player\'s heraldry',
        description: 'Says whether the player' . self::DESCRIPTION,
        tags: ['Players'],
        security: [[], ['orkKey' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/PlayerId')],
        responses: [
            new OA\Response(response: 200, description: 'The heraldry.', content: new OA\JsonContent(ref: '#/components/schemas/HeraldryInfoEnvelope')),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 1, 'ork-cache' => 300, 'ork-replaces' => ['Heraldry/GetHeraldryUrl']]
    )]
    #[OA\Get(
        path: '/v2/parks/{park_id}/heraldry',
        operationId: 'getParkHeraldry',
        summary: 'Get a park\'s heraldry',
        description: 'Says whether the park' . self::DESCRIPTION,
        tags: ['Parks'],
        security: [[], ['orkKey' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/ParkId')],
        responses: [
            new OA\Response(response: 200, description: 'The heraldry.', content: new OA\JsonContent(ref: '#/components/schemas/HeraldryInfoEnvelope')),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 1, 'ork-cache' => 300, 'ork-replaces' => ['Heraldry/GetHeraldryUrl']]
    )]
    #[OA\Get(
        path: '/v2/kingdoms/{kingdom_id}/heraldry',
        operationId: 'getKingdomHeraldry',
        summary: 'Get a kingdom\'s heraldry',
        description: 'Says whether the kingdom or principality' . self::DESCRIPTION,
        tags: ['Kingdoms'],
        security: [[], ['orkKey' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/KingdomId')],
        responses: [
            new OA\Response(response: 200, description: 'The heraldry.', content: new OA\JsonContent(ref: '#/components/schemas/HeraldryInfoEnvelope')),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 1, 'ork-cache' => 300, 'ork-replaces' => ['Heraldry/GetHeraldryUrl']]
    )]
    #[OA\Get(
        path: '/v2/units/{unit_id}/heraldry',
        operationId: 'getUnitHeraldry',
        summary: 'Get a unit\'s heraldry',
        description: 'Says whether the unit (company, household or event unit)' . self::DESCRIPTION,
        tags: ['Units'],
        security: [[], ['orkKey' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/UnitId')],
        responses: [
            new OA\Response(response: 200, description: 'The heraldry.', content: new OA\JsonContent(ref: '#/components/schemas/HeraldryInfoEnvelope')),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 1, 'ork-cache' => 300, 'ork-replaces' => ['Heraldry/GetHeraldryUrl']]
    )]
    #[OA\Get(
        path: '/v2/events/{event_id}/heraldry',
        operationId: 'getEventHeraldry',
        summary: 'Get an event\'s heraldry',
        description: 'Says whether the event' . self::DESCRIPTION . ' A draft event answers 404 unless the caller may see it.',
        tags: ['Events'],
        security: [[], ['orkKey' => []], ['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/EventId')],
        responses: [
            new OA\Response(response: 200, description: 'The heraldry.', content: new OA\JsonContent(ref: '#/components/schemas/HeraldryInfoEnvelope')),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'public',
            'ork-policy' => ['name' => 'public'],
            'ork-cost' => 1,
            'ork-cache' => 300,
            'ork-actor-adds' => 'the heraldry of a draft event, when the caller may see that draft (its creator, managers, staff and admins)',
            'ork-replaces' => ['Heraldry/GetHeraldryUrl'],
        ]
    )]
    public function getHeraldry(Request $request, Context $ctx): Result
    {
        $entity = null;
        $id = null;
        foreach (self::TYPES as $key => $_type) {
            if (isset($request->params[$key . '_id'])) {
                $entity = $key;
                $id = Values::id($request->params[$key . '_id']);
                break;
            }
        }
        if ($entity === null || $id === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Not found');
        }
        // The public policy has no fact reference, so the handler answers its own 404 (README step 4).
        match ($entity) {
            'player' => Exists::player($ctx, $id),
            'park' => Exists::park($ctx, $id),
            'kingdom' => Exists::kingdom($ctx, $id),
            'unit' => Exists::unit($ctx, $id),
            'event' => EventVisibility::visibleEvent($ctx, $id),
        };

        $url = Values::text($ctx->domain(\Heraldry::class)->GetHeraldryUrl(['Type' => self::TYPES[$entity], 'Id' => $id])['Url'] ?? null);
        // The domain returns the default `.jpg` address when no file exists; only a real file carries the `?v=` cache-buster.
        $has = $url !== null && str_contains($url, '?v=');

        return Result::ok(['has_heraldry' => $has, 'url' => $has ? $url : null], 'HeraldryInfo');
    }
}

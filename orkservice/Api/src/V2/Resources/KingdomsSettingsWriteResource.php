<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\DomainResult;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\V2\Support\KingdomMapping;
use Ork\Api\V2\Support\KingdomWriteSupport as W;

/**
 * Kingdoms write family, part 2 (W-06.2, catalog section 4): the configuration, the park titles and the award
 * recommendation visibility. All three are `kingdom(edit)` routes (scope `org:write`) and none may flush memcached
 * (P3-09): the limiter, the semaphores and the result cache share that store, and an edit officer is not an admin.
 * Configuration goes through `ApiDataKingdoms::set_configuration`, never through `SetKingdomDetails(KingdomConfiguration)`.
 */
final class KingdomsSettingsWriteResource
{
    private const EDIT = ['name' => 'kingdom', 'id' => 'path.kingdom_id', 'role' => 'edit'];

    #[OA\Patch(
        path: '/v2/kingdoms/{kingdom_id}/configuration',
        operationId: 'updateKingdomConfiguration',
        summary: 'Change a kingdom\'s configuration',
        description: 'Changes the settings that are sent, by their stored names (`AveragePeriod`, `DuesAmount`, `AtlasColor` and so on; the '
            . 'request schema lists the writable ones) and returns the kingdom\'s full configuration. Settings that are not sent are left '
            . 'as they are; a name outside the list, the treasury account map included, is a 422 and nothing is written. Values are '
            . 'validated before the first write and are stored the way the website stores them. Each change is recorded in the ORK audit '
            . 'trail. Only this kingdom\'s cached figures (attendance averages and rosters) are cleared; the rest catch up within their '
            . 'cache lifetime, up to half an hour. Only officers with edit authority over the kingdom and ORK admins may call this.',
        tags: ['Kingdoms'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/KingdomId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/KingdomConfigurationPatch')),
        responses: [
            new OA\Response(response: 200, description: 'The full configuration after the change.', content: new OA\JsonContent(ref: '#/components/schemas/KingdomConfigurationListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'org:write',
            'ork-policy' => self::EDIT,
            'ork-cost' => 1,
            'ork-replaces' => ['Kingdom/SetKingdomDetails'],
        ]
    )]
    public function updateConfiguration(Request $request, Context $ctx): Result
    {
        $kingdomId = $request->params['kingdom_id'];
        $in = $request->input['body'];
        if ($in === []) {
            throw W::invalid('body', 'required', 'Send at least one setting.');
        }
        $data = $ctx->domain(\ApiDataKingdoms::class);
        DomainResult::flat($data->set_configuration($kingdomId, $in, $ctx->actorId()))->orThrow();
        $items = KingdomMapping::configurationRows($data->full_configuration($kingdomId));

        return Result::collection($items, 'KingdomConfiguration', null, null, ['count' => count($items)]);
    }

    #[OA\Put(
        path: '/v2/kingdoms/{kingdom_id}/park-titles',
        operationId: 'replaceKingdomParkTitles',
        summary: 'Replace a kingdom\'s park titles',
        description: 'Makes the kingdom\'s park titles exactly the list sent and returns it, highest class first. An item with a `park_title_id` '
            . 'changes that title (it must be one of this kingdom\'s: 422 otherwise), an item without one adds a title, and a current title '
            . 'that is not in the list is removed, unless a park holds it (409). Titles that did not change are not written. Only officers '
            . 'with edit authority over the kingdom and ORK admins may call this.',
        tags: ['Kingdoms'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/KingdomId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/KingdomParkTitlesInput')),
        responses: [
            new OA\Response(response: 200, description: 'The park titles after the change.', content: new OA\JsonContent(ref: '#/components/schemas/KingdomParkTitleListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'org:write',
            'ork-policy' => self::EDIT,
            'ork-cost' => 1,
            'ork-replaces' => ['Kingdom/SetKingdomParkTitles'],
        ]
    )]
    public function replaceParkTitles(Request $request, Context $ctx): Result
    {
        $kingdomId = $request->params['kingdom_id'];
        $titles = $request->input['body']['park_titles'];
        foreach ($titles as $i => $t) {
            $titles[$i]['title'] = W::text("body.park_titles[$i].title", $t['title']);
        }
        DomainResult::flat($ctx->domain(\ApiDataKingdoms::class)->replace_park_titles($kingdomId, $titles, $ctx->token()))->orThrow();
        // The read-back is the domain reader the GET uses; it is not cached, so it shows the change.
        $payload = DomainResult::nested($ctx->domain(\Kingdom::class)->GetKingdomParkTitles(['KingdomId' => $kingdomId]))->orThrow()->payload();
        $items = KingdomMapping::parkTitles((array) ($payload['ParkTitles'] ?? []));

        return Result::collection($items, 'KingdomParkTitle', null, null, ['count' => count($items)]);
    }

    #[OA\Put(
        path: '/v2/kingdoms/{kingdom_id}/recommendation-visibility',
        operationId: 'setKingdomRecommendationVisibility',
        summary: 'Show or hide award recommendations',
        description: 'Sets whether the kingdom shows its award recommendations to everyone (`public: true`) or keeps them private to the '
            . 'monarchy and the people who submitted them (`public: false`). Setting the value it already has succeeds. Only officers with '
            . 'edit authority over the kingdom and ORK admins may call this.',
        tags: ['Kingdoms'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/KingdomId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/KingdomRecommendationVisibilityInput')),
        responses: [
            new OA\Response(response: 204, description: 'The visibility was set.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'org:write',
            'ork-policy' => self::EDIT,
            'ork-cost' => 1,
            'ork-replaces' => ['KingdomProfile/SetAwardRecsPublic'],
        ]
    )]
    public function setRecommendationVisibility(Request $request, Context $ctx): Result
    {
        // SetAwardRecsPublic checks nothing and writes no audit: the policy above is the gate, and the wrapper re-checks edit authority.
        DomainResult::flat($ctx->domain(\ApiDataKingdoms::class)->set_recommendation_visibility(
            $request->params['kingdom_id'],
            $request->input['body']['public'],
            $ctx->actorId()
        ))->orThrow();

        return Result::noContent();
    }
}

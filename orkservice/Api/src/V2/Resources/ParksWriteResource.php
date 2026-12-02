<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\DomainResult;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\Kernel\Subject;
use Ork\Api\V2\Support\ParkMapping;
use Ork\Api\V2\Support\ParkWriteSupport;
use Ork\Api\V2\Support\WriteSupport;

/**
 * Parks family, write side, part 1 (catalog section 5; Phase 3 W-07.1): create a park, change its details, retire or
 * restore it. Every write answers with the park exactly as `GET /v2/parks/{park_id}` presents it (ParkMapping).
 *
 * Domain calls (P3-06 map): Park::CreatePark and SetParkDetails and RetirePark/RestorePark answer a FLAT standard status
 * (0 ok, 4 -> 422, 5 -> 403), so they go through DomainResult::flat()->orThrow() directly. Domain request keys sent
 * (P3-12), built key by key and never forwarded from the body:
 *   CreatePark          Token, Name, Abbreviation, KingdomId, ParkTitleId, Heraldry ('': a heraldry upload is its own route)
 *   SetParkDetails      Token, ParkId, Name, Abbreviation, Active (always ''), KingdomId (always 0: moves use /transfers),
 *                       Heraldry (always ''), plus ParkTitleId, Url, Address, City, Province, PostalCode, MapUrl,
 *                       Directions, Description only when the body sent them. GeoCode is never sent.
 *   RetirePark/RestorePark  Token, ParkId
 */
final class ParksWriteResource
{
    private const PARK_EDIT = ['name' => 'park', 'id' => 'path.park_id', 'role' => 'edit'];
    private const KINGDOM_OF_PARK_EDIT = [
        'name' => 'kingdom',
        'id' => ['fact' => 'park', 'id' => 'path.park_id', 'field' => 'kingdom_id'],
        'role' => 'edit',
    ];

    /** PATCH field => tier. `kingdom` needs edit authority over the park's kingdom; null needs only the route's park authority. */
    private const PATCH_TIERS = [
        'name' => 'kingdom',
        'abbreviation' => 'kingdom',
        'park_title_id' => 'kingdom',
        'website_url' => null,
        'address' => null,
        'city' => null,
        'province' => null,
        'postal_code' => null,
        'map_url' => null,
        'directions' => null,
        'description' => null,
    ];

    /** PATCH field => the domain's request key, for the fields sent only when the body names them. */
    private const PATCH_KEYS = [
        'park_title_id' => 'ParkTitleId',
        'website_url' => 'Url',
        'address' => 'Address',
        'city' => 'City',
        'province' => 'Province',
        'postal_code' => 'PostalCode',
        'map_url' => 'MapUrl',
        'directions' => 'Directions',
        'description' => 'Description',
    ];

    #[OA\Post(
        path: '/v2/parks',
        operationId: 'createPark',
        summary: 'Create a park',
        description: 'Creates a park in a kingdom, with its five officer seats (vacant) and the kingdom\'s standard events, and returns it. '
            . 'Only ORK administrators may create parks (as on the website, where kingdom officers cannot): the key must be a secret key '
            . 'that holds `admin:write` and the caller an ORK admin. The kingdom must exist, the park title must belong to it and the '
            . 'abbreviation must be unused in the kingdom. A name that a park of the same kingdom already uses is 409 `park_name_taken`; a name used in another kingdom gets a short suffix '
            . '(website behaviour), so read the name from the response. An `Idempotency-Key` is required, so a retry never creates a second park. '
            . 'The meeting place, website and heraldry are set afterwards.',
        tags: ['Parks'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/IdempotencyKey')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ParkInput')),
        responses: [
            new OA\Response(
                response: 201,
                description: 'The park was created.',
                headers: [
                    new OA\Header(header: 'Location', description: 'Path of the new park.', schema: new OA\Schema(type: 'string')),
                    new OA\Header(header: 'Idempotent-Replayed', description: 'The string `true`, present only when this response is a replay of an earlier request with the same Idempotency-Key.', schema: new OA\Schema(type: 'string', enum: ['true'])),
                ],
                content: new OA\JsonContent(ref: '#/components/schemas/ParkEnvelope')
            ),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'admin:write', 'ork-policy' => ['name' => 'admin'], 'ork-cost' => 1, 'ork-idempotent' => 'required']
    )]
    public function create(Request $request, Context $ctx): Result
    {
        $in = $request->input['body'];
        $kingdomId = (int) $in['kingdom_id'];
        if ($ctx->domain(\ApiFacts::class)->kingdom_scope($kingdomId) === null) {
            throw ParkWriteSupport::invalid('body.kingdom_id', 'not_found', 'There is no kingdom with this id.');
        }
        if ($ctx->domain(\ApiDataParks::class)->park_title_kingdom((int) $in['park_title_id']) !== $kingdomId) {
            throw ParkWriteSupport::invalid('body.park_title_id', 'invalid', 'This park title does not belong to the kingdom.');
        }
        $name = trim((string) $in['name']);
        // The table is unique on (kingdom, name): a clash is refused here, never handed to the domain, whose suffix for a
        // taken name could otherwise collide again and drop the save (id 0) after it has begun writing seats and events.
        if ($ctx->domain(\ApiDataParks::class)->park_name_taken($kingdomId, $name, 0)) {
            throw new Problem(409, ErrorCodes::CONFLICT, 'Conflict', 'The kingdom already has a park with this name.', [
                ['field' => 'body.name', 'code' => 'park_name_taken', 'message' => 'The kingdom already has a park with this name.'],
            ]);
        }
        $abbreviation = strtoupper((string) $in['abbreviation']);
        if ($ctx->domain(\ParkProfile::class)->CheckParkAbbreviationTaken($kingdomId, $abbreviation, 0)) {
            throw ParkWriteSupport::invalid('body.abbreviation', 'conflict', 'This abbreviation is already used by another park of the kingdom.');
        }

        $created = DomainResult::flat($ctx->domain(\Park::class)->CreatePark([
            'Token' => $ctx->token(),
            'Name' => $name,
            'Abbreviation' => $abbreviation,
            'KingdomId' => $kingdomId,
            'ParkTitleId' => (int) $in['park_title_id'],
            'Heraldry' => '',
        ]))->orThrow();
        $parkId = (int) $created->detail(); // Success($new_park_id): the id is the flat result's Detail
        if ($parkId < 1) {
            // The save was dropped. Stop here: nothing is read back and no response is built from park 0.
            throw new Problem(500, ErrorCodes::INTERNAL_ERROR, 'Internal error');
        }

        return Result::created(ParkMapping::park($ctx, $parkId), 'Park', "/api/v2/parks/$parkId", Subject::park($parkId));
    }

    #[OA\Patch(
        path: '/v2/parks/{park_id}',
        operationId: 'updatePark',
        summary: 'Change a park\'s details',
        description: 'Changes the properties sent and leaves the others as they are (`null` clears a nullable one); returns the park. '
            . 'Park officers with edit authority may change the website, meeting place, directions and description; changing the name, '
            . 'abbreviation or park title needs edit authority over the park\'s kingdom, and a caller without it gets 403 naming the field '
            . '(the website silently ignores such a change). A changed address is looked up on the map, which sets the coordinates. '
            . 'A park is moved to another kingdom with `POST /parks/{park_id}/transfers`, retired with `PUT /parks/{park_id}/active`, '
            . 'and its heraldry is a separate upload.',
        tags: ['Parks'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/ParkId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ParkPatch')),
        responses: [
            new OA\Response(response: 200, description: 'The changed park.', content: new OA\JsonContent(ref: '#/components/schemas/ParkEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'org:write', 'ork-policy' => self::PARK_EDIT, 'ork-cost' => 1, 'ork-replaces' => ['Park/SetParkDetails']]
    )]
    public function update(Request $request, Context $ctx): Result
    {
        $parkId = $request->params['park_id'];
        $in = $request->input['body'];
        $kingdomId = (int) $ctx->domain(\ApiFacts::class)->park_scope($parkId)['kingdom_id'];

        // A field above the caller's tier is refused by name, never dropped (the domain ignores it silently).
        WriteSupport::fieldTiers($in, self::PATCH_TIERS, fn (string $tier): bool => $tier === 'kingdom' && $this->holdsKingdomEdit($ctx));

        if (array_key_exists('park_title_id', $in) && $ctx->domain(\ApiDataParks::class)->park_title_kingdom((int) $in['park_title_id']) !== $kingdomId) {
            throw ParkWriteSupport::invalid('body.park_title_id', 'invalid', 'This park title does not belong to the park\'s kingdom.');
        }
        $abbreviation = isset($in['abbreviation']) ? strtoupper((string) $in['abbreviation']) : '';
        if ($abbreviation !== '' && $ctx->domain(\ParkProfile::class)->CheckParkAbbreviationTaken($kingdomId, $abbreviation, $parkId)) {
            throw ParkWriteSupport::invalid('body.abbreviation', 'conflict', 'This abbreviation is already used by another park of the kingdom.');
        }

        // The domain reads Name, Abbreviation, Active, KingdomId and Heraldry without isset: they are always present and
        // inert ('' and 0 mean "unchanged"). Every other key is sent only when the body names it; null becomes ''.
        $req = [
            'Token' => $ctx->token(),
            'ParkId' => $parkId,
            'Name' => isset($in['name']) ? trim((string) $in['name']) : '',
            'Abbreviation' => $abbreviation,
            'Active' => '',
            'KingdomId' => 0,
            'Heraldry' => '',
        ];
        foreach (self::PATCH_KEYS as $field => $key) {
            if (array_key_exists($field, $in)) {
                $req[$key] = $field === 'park_title_id' ? (int) $in[$field] : (string) ($in[$field] ?? '');
            }
        }
        DomainResult::flat($ctx->domain(\Park::class)->SetParkDetails($req))->orThrow();

        return Result::ok(ParkMapping::park($ctx, $parkId), 'Park', Subject::park($parkId));
    }

    #[OA\Put(
        path: '/v2/parks/{park_id}/active',
        operationId: 'setParkActive',
        summary: 'Retire or restore a park',
        description: 'Sets whether the park is active and returns it: `active: false` retires it, `active: true` restores it. A retired park '
            . 'stays readable and keeps its players, days and history. Needs edit authority over the park\'s kingdom; a caller without it '
            . 'gets 404, because the kingdom is derived from the park. Repeating the call is harmless.',
        tags: ['Parks'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/ParkId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ParkActiveInput')),
        responses: [
            new OA\Response(response: 200, description: 'The park, with its new state.', content: new OA\JsonContent(ref: '#/components/schemas/ParkEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'org:write', 'ork-policy' => self::KINGDOM_OF_PARK_EDIT, 'ork-cost' => 1, 'ork-replaces' => ['Park/RetirePark', 'Park/RestorePark']]
    )]
    public function setActive(Request $request, Context $ctx): Result
    {
        $parkId = $request->params['park_id'];
        $domain = $ctx->domain(\Park::class);
        $req = ['Token' => $ctx->token(), 'ParkId' => $parkId];
        DomainResult::flat($request->input['body']['active'] === true ? $domain->RestorePark($req) : $domain->RetirePark($req))->orThrow();

        return Result::ok(ParkMapping::park($ctx, $parkId), 'Park', Subject::park($parkId));
    }

    // ---- helpers -----------------------------------------------------------------------------------------------

    /** Whether the caller has edit authority over the path park's kingdom (the `kingdom` field tier). */
    private function holdsKingdomEdit(Context $ctx): bool
    {
        try {
            $ctx->authorize(self::KINGDOM_OF_PARK_EDIT);
        } catch (Problem) {
            return false;
        }

        return true;
    }
}

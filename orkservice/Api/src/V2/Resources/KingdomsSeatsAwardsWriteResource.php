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
use Ork\Api\V2\Support\KingdomMapping;
use Ork\Api\V2\Support\KingdomWriteSupport as W;

/**
 * Kingdoms write family, part 3 (W-06.3, catalog section 4): the officer seats and the kingdom award catalogue. Both
 * are `kingdom(create)` routes (scope `org:write`): seating a Monarch, Regent or Prime Minister moves that seat's create
 * grant to the new holder (P3-28b), and the domain's award writes need create authority. Stricter than the website, which
 * lets an edit officer seat the offices.
 */
final class KingdomsSeatsAwardsWriteResource
{
    private const CREATE = ['name' => 'kingdom', 'id' => 'path.kingdom_id', 'role' => 'create'];
    /** The award's kingdom comes from the award row and must be the kingdom in the path (a mismatch is 404, P3-13). */
    private const AWARD_CREATE = [
        'name' => 'kingdom',
        'id' => ['fact' => 'kingdom_award', 'id' => 'path.kingdom_award_id', 'field' => 'kingdom_id', 'parent' => 'path.kingdom_id'],
        'role' => 'create',
    ];

    #[OA\Put(
        path: '/v2/kingdoms/{kingdom_id}/officers/{role}',
        operationId: 'setKingdomOfficer',
        summary: 'Seat a kingdom officer',
        description: 'Puts the player in the office (`monarch`, `regent`, `prime_minister`, `champion` or `gmr`) and returns the officer. The player '
            . 'must exist, belong to this kingdom or one of its principalities, and not be a Legend (422). For the Monarch, Regent and Prime Minister the seat\'s create '
            . 'authority moves to the new holder. Seating the person already in the seat succeeds. Only officers with create authority over the '
            . 'kingdom and ORK admins may call this; this is stricter than the website, which lets an edit officer do it.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/KingdomId'), new OA\Parameter(ref: '#/components/parameters/Role')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/KingdomOfficerInput')),
        responses: [
            new OA\Response(response: 200, description: 'The officer now in the seat.', content: new OA\JsonContent(ref: '#/components/schemas/OfficerEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'org:write',
            'ork-policy' => self::CREATE,
            'ork-cost' => 1,
            'ork-replaces' => ['Kingdom/SetOfficer'],
        ]
    )]
    public function setOfficer(Request $request, Context $ctx): Result
    {
        $kingdomId = $request->params['kingdom_id'];
        $office = $this->office($request);
        $data = $ctx->domain(\ApiDataKingdoms::class);
        // The wrapper checks the player, calls the domain (which answers `[]` for success) and reads the seat back (P3-06).
        DomainResult::flat($data->set_officer($kingdomId, $office, $request->input['body']['player_id'], $ctx->token()))->orThrow();

        return Result::ok($this->officerBody($data, $kingdomId, $office), 'Officer', Subject::kingdom($kingdomId));
    }

    #[OA\Delete(
        path: '/v2/kingdoms/{kingdom_id}/officers/{role}',
        operationId: 'vacateKingdomOfficer',
        summary: 'Vacate a kingdom office',
        description: 'Empties the office; for the Monarch, Regent and Prime Minister the seat\'s create authority goes with it. Vacating an '
            . 'office that is already empty succeeds. Only officers with create authority over the kingdom and ORK admins may call this; '
            . 'this is stricter than the website, which lets an edit officer do it.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/KingdomId'), new OA\Parameter(ref: '#/components/parameters/Role')],
        responses: [
            new OA\Response(response: 204, description: 'The office is empty.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'org:write',
            'ork-policy' => self::CREATE,
            'ork-cost' => 1,
            'ork-replaces' => ['Kingdom/VacateOfficer'],
        ]
    )]
    public function vacateOfficer(Request $request, Context $ctx): Result
    {
        DomainResult::flat($ctx->domain(\ApiDataKingdoms::class)->vacate_officer($request->params['kingdom_id'], $this->office($request), $ctx->token()))->orThrow();

        return Result::noContent();
    }

    #[OA\Post(
        path: '/v2/kingdoms/{kingdom_id}/awards',
        operationId: 'createKingdomAward',
        summary: 'Add an award to a kingdom\'s catalogue',
        description: 'Adds an award the kingdom offers under its own name, based on an award definition, and returns it. The name must not be '
            . 'used by another of the kingdom\'s awards (409) and the award definition must exist (422). While an ORK admin is changing the global award catalogue the request may answer '
            . '503 `busy` with `Retry-After`. Only officers with create authority '
            . 'over the kingdom and ORK admins may call this.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/KingdomId'),
            new OA\Parameter(
                name: 'Idempotency-Key',
                in: 'header',
                required: false,
                description: 'Optional client-chosen unique key (a UUID is ideal). A retry with the same key and body replays the stored response with `Idempotent-Replayed: true` and adds no second award; a different body under the same key is `422 idempotency_key_reuse`.',
                schema: new OA\Schema(type: 'string', minLength: 8, maxLength: 128, example: '6f1c2a5e-4b7d-4c1e-9a3f-2d8e7b6c5a41')
            ),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/KingdomAwardInput')),
        responses: [
            new OA\Response(
                response: 201,
                description: 'The award was added.',
                headers: [
                    new OA\Header(header: 'Location', description: 'Path of the new award.', schema: new OA\Schema(type: 'string')),
                    new OA\Header(header: 'Idempotent-Replayed', description: 'The string `true`, present only when this response replays an earlier request with the same Idempotency-Key.', schema: new OA\Schema(type: 'string', enum: ['true'])),
                ],
                content: new OA\JsonContent(ref: '#/components/schemas/KingdomAwardEnvelope')
            ),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: [
            'ork-scope' => 'org:write',
            'ork-policy' => self::CREATE,
            'ork-cost' => 1,
            'ork-idempotent' => 'optional',
            'ork-replaces' => ['Kingdom/CreateAward'],
        ]
    )]
    public function createAward(Request $request, Context $ctx): Result
    {
        $kingdomId = $request->params['kingdom_id'];
        $in = $request->input['body'];
        $data = $ctx->domain(\ApiDataKingdoms::class);
        $name = W::text('body.name', $in['name']);
        if (!$data->award_exists($in['award_id'])) {
            throw W::invalid('body.award_id', 'invalid', 'That award definition does not exist.');
        }
        if ($data->kingdom_award_name_taken($kingdomId, $name)) {
            throw W::conflict('The kingdom already has an award with that name.');
        }
        $r = $data->create_kingdom_award(
            $kingdomId,
            $in['award_id'],
            $name,
            $in['reign_limit'],
            $in['month_limit'],
            $in['is_title'],
            $in['title_class'],
            $ctx->token()
        );
        if (!empty($r['Busy'])) {
            throw new Problem(503, ErrorCodes::BUSY, 'Busy', 'The award catalogue is being changed; retry shortly.', [], [
                'Retry-After' => (string) \ApiDataAwardCatalog::BUSY_RETRY_AFTER,
            ]);
        }
        if (!empty($r['MissingAward'])) { // removed between the check above and the lock
            throw W::invalid('body.award_id', 'invalid', 'That award definition does not exist.');
        }
        $created = DomainResult::flat($r)->orThrow();
        $id = (int) $created->detail(); // the wrapper reads the new id back: CreateAward answers null

        return Result::created($this->awardBody($data, $kingdomId, $id), 'KingdomAward', "/api/v2/kingdoms/$kingdomId/awards/$id");
    }

    #[OA\Patch(
        path: '/v2/kingdoms/{kingdom_id}/awards/{kingdom_award_id}',
        operationId: 'updateKingdomAward',
        summary: 'Change a kingdom award',
        description: 'Changes the name, limits, title flag or title class that are sent and leaves the rest as they are; returns the award. The '
            . 'award definition cannot be changed. A new name must not be used by another of the kingdom\'s awards (409). An award id that '
            . 'does not belong to this kingdom is 404. Only officers with create authority over the kingdom and ORK admins may call this.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/KingdomId'), new OA\Parameter(ref: '#/components/parameters/KingdomAwardId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/KingdomAwardPatch')),
        responses: [
            new OA\Response(response: 200, description: 'The changed award.', content: new OA\JsonContent(ref: '#/components/schemas/KingdomAwardEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'org:write',
            'ork-policy' => self::AWARD_CREATE,
            'ork-cost' => 1,
            'ork-replaces' => ['Kingdom/EditAward'],
        ]
    )]
    public function updateAward(Request $request, Context $ctx): Result
    {
        $kingdomId = $request->params['kingdom_id'];
        $awardId = $request->params['kingdom_award_id'];
        $in = $request->input['body'];
        $data = $ctx->domain(\ApiDataKingdoms::class);
        if ($in === []) {
            return Result::ok($this->awardBody($data, $kingdomId, $awardId), 'KingdomAward');
        }
        if (array_key_exists('name', $in)) {
            $in['name'] = W::text('body.name', $in['name']);
            if ($data->kingdom_award_name_taken($kingdomId, $in['name'], $awardId)) {
                throw W::conflict('The kingdom already has an award with that name.');
            }
        }
        // EditAward overwrites every field, so the wrapper reads the row and overlays only the sent keys (P3-11).
        DomainResult::flat($data->update_kingdom_award($kingdomId, $awardId, $in, $ctx->token()))->orThrow();

        return Result::ok($this->awardBody($data, $kingdomId, $awardId), 'KingdomAward');
    }

    #[OA\Delete(
        path: '/v2/kingdoms/{kingdom_id}/awards/{kingdom_award_id}',
        operationId: 'deleteKingdomAward',
        summary: 'Remove an award from a kingdom\'s catalogue',
        description: 'Removes the award. It is refused with 409 while any player award, recommendation or court award refers to it, because the '
            . 'domain deletes the row without checking; the website lets this through, this route does not. The deletion is recorded in the ORK '
            . 'audit trail. An award id that does not belong to this kingdom is 404. Only officers with create authority over the kingdom and ORK admins may call this.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/KingdomId'), new OA\Parameter(ref: '#/components/parameters/KingdomAwardId')],
        responses: [
            new OA\Response(response: 204, description: 'The award was removed.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'org:write',
            'ork-policy' => self::AWARD_CREATE,
            'ork-cost' => 1,
            'ork-replaces' => ['Kingdom/RemoveAward'],
        ]
    )]
    public function deleteAward(Request $request, Context $ctx): Result
    {
        $kingdomId = $request->params['kingdom_id'];
        $awardId = $request->params['kingdom_award_id'];
        $data = $ctx->domain(\ApiDataKingdoms::class);
        $refs = $data->kingdom_award_references($awardId);
        if (array_sum($refs) > 0) {
            throw W::conflict(sprintf(
                'The award is still in use (%d player awards, %d recommendations, %d court awards); it cannot be removed.',
                $refs['awards'],
                $refs['recommendations'],
                $refs['court_awards']
            ));
        }
        DomainResult::flat($ctx->domain(\Kingdom::class)->RemoveAward(['Token' => $ctx->token(), 'KingdomId' => $kingdomId, 'KingdomAwardId' => $awardId]))->orThrow();

        return Result::noContent();
    }

    // ---- helpers ---------------------------------------------------------------------------------------------------

    /** The domain office name of the `{role}` path value (the parameter's enum has already limited it to the five). */
    private function office(Request $request): string
    {
        $office = KingdomMapping::officeName((string) $request->params['role']);
        if ($office === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Office not found');
        }
        return $office;
    }

    private function officerBody(\ApiDataKingdoms $data, int $kingdomId, string $office): array
    {
        $row = $data->officer_row($kingdomId, $office);
        $officer = $row === null ? null : KingdomMapping::officer($row);
        if ($officer === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Officer not found');
        }
        return $officer;
    }

    private function awardBody(\ApiDataKingdoms $data, int $kingdomId, int $awardId): array
    {
        $award = $data->kingdom_award_list($kingdomId, null, null, $awardId)[0] ?? null;
        if ($award === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Award not found');
        }
        return $award;
    }
}

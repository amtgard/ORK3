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
use Ork\Api\V2\Support\AwardCatalogMapping;

/**
 * Global award catalogue writes (Phase 3 W-26, catalog section 19): create, change and remove an award definition.
 * Policy `admin` on scope `admin:write`; that scope is forbidden on acting keys (`Scopes::ACTS_AS_OWNER_FORBIDDEN`), so
 * no acting key reaches these routes (CO-5, U-P3-2).
 *
 * `Award::CreateAward` answers null, `Award::EditAward` fatals and `Award::RemoveAward` orphans every kingdom's rows
 * (P3-49), so `ApiDataAwardCatalog` does the three writes. Domain request keys sent (P3-12): none; the wrapper takes the
 * validated API values only, and nothing from the body reaches it unvalidated. No path used here flushes memcached.
 *
 * Writable fields. `is_ladder` and `is_title` are set at creation and never again: they decide which awards are ranked
 * ladders (`Award::effectiveIsLadder`; the global ranked ladders are `is_ladder = 1` except Walker in the Middle, id 31)
 * and which are titles, so a PATCH that flipped one would silently re-rank or re-label every award already given. The
 * PATCH schema does not list them, so sending one is a 422.
 *
 * Cache. `GET /awards` has no server-side result cache (its 3600 is the HTTP `Cache-Control` max-age), so a write has
 * nothing to bust; a client or CDN may show the old list for up to an hour. The website's kingdom award picker keeps its
 * own 20 minute cache (`Award::GetAwardOptionListHtml`), which a catalogue write leaves to expire.
 */
final class AwardCatalogWriteResource
{
    private const ADMIN = ['name' => 'admin'];
    /**
     * The reserved names as the descriptions state them. The checks read `\ApiDataAwardCatalog::RESERVED_NAMES` (the
     * spec build cannot load domain classes, so this text cannot be built from it); `AwardCatalogWriteTest` fails when
     * the two lists differ.
     */
    private const RESERVED_TEXT = '`Custom Title`, `Custom Award`, `Defender`, `Master`, `Weaponmaster`, `Apprentice` and `Esquire`';
    private const RESERVED_RULE = 'The site finds some system awards by name (' . self::RESERVED_TEXT . ', compared ignoring case and '
        . 'extra spaces), so no award may take one of those names (409).';
    private const BUSY_TEXT = ' While another catalogue change is running the request answers 503 `busy` with `Retry-After`.';

    #[OA\Post(
        path: '/v2/awards',
        operationId: 'createAward',
        summary: 'Add an award to the global catalogue',
        description: 'Adds an award or title that kingdoms can then offer, and returns it. The name must not be used by another award (409). '
            . self::RESERVED_RULE . ' '
            . '`is_ladder` and `is_title` are fixed now and cannot be changed later. Only ORK administrators may call this: the key must be a '
            . 'secret key that holds `admin:write` (an acting key never does), and the caller an ORK admin. An `Idempotency-Key` is required, '
            . 'so a retry never adds the award twice.' . self::BUSY_TEXT . ' Website option lists may show the old catalogue for up to 20 minutes, and `GET /awards` responses may be cached for up to an hour.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/IdempotencyKey')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/AwardCreateInput')),
        responses: [
            new OA\Response(
                response: 201,
                description: 'The award was added.',
                headers: [new OA\Header(header: 'Location', description: 'Path of the new award.', schema: new OA\Schema(type: 'string'))],
                content: new OA\JsonContent(ref: '#/components/schemas/AwardEnvelope')
            ),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'admin:write', 'ork-policy' => self::ADMIN, 'ork-cost' => 1, 'ork-idempotent' => 'required']
    )]
    public function createAward(Request $request, Context $ctx): Result
    {
        $in = $request->input['body'];
        $name = self::name($in['name'] ?? null);
        $result = self::unwrap($ctx->domain(\ApiDataAwardCatalog::class)->create_award([
            'name' => $name,
            'is_ladder' => (bool) ($in['is_ladder'] ?? false),
            'is_title' => (bool) ($in['is_title'] ?? false),
            'title_class' => (int) ($in['title_class'] ?? 0),
            'peerage' => (string) ($in['peerage'] ?? 'none'),
            'officer_role' => (string) ($in['officer_role'] ?? 'none'),
        ]));
        $id = (int) $result->detail();

        return Result::created(self::body($ctx, $id), 'Award', "/api/v2/awards/$id", Subject::none());
    }

    #[OA\Patch(
        path: '/v2/awards/{award_id}',
        operationId: 'updateAward',
        summary: 'Change a catalogue award',
        description: 'Changes the name, title class, peerage, office or deprecated flag that are sent and leaves the rest as they are; returns the '
            . 'award. `is_ladder` and `is_title` cannot be changed (422): flipping either would silently re-rank or re-label every award already '
            . 'given. A new name must not be used by another award (409). ' . self::RESERVED_RULE . ' An award that holds one of those names '
            . 'keeps its name, peerage and office (409). Once any kingdom or player holds the award, or a custom title names it, its peerage '
            . 'and office cannot change (409). `deprecated` only marks the award in the catalogue list (`GET /awards`): nothing refuses a '
            . 'deprecated award, so kingdoms that offer it keep offering it and it can still be granted. Only ORK administrators may call '
            . 'this: the key must be a secret key that holds `admin:write`.' . self::BUSY_TEXT . ' Website option lists may show the old catalogue for up to 20 minutes, and `GET /awards` responses may be cached for up to an hour.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/AwardId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/AwardPatch')),
        responses: [
            new OA\Response(response: 200, description: 'The changed award.', content: new OA\JsonContent(ref: '#/components/schemas/AwardEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'admin:write', 'ork-policy' => self::ADMIN, 'ork-cost' => 1]
    )]
    public function updateAward(Request $request, Context $ctx): Result
    {
        $awardId = $request->params['award_id'];
        $changes = $request->input['body'];
        self::exists($ctx, $awardId);
        if (array_key_exists('name', $changes)) {
            $changes['name'] = self::name($changes['name']);
        }
        if ($changes !== []) {
            self::unwrap($ctx->domain(\ApiDataAwardCatalog::class)->update_award($awardId, $changes));
        }

        return Result::ok(self::body($ctx, $awardId), 'Award', Subject::none());
    }

    #[OA\Delete(
        path: '/v2/awards/{award_id}',
        operationId: 'deleteAward',
        summary: 'Remove an award from the global catalogue',
        description: 'Removes the award definition. It is refused with 409, and the counts of what still uses it, while any kingdom award, player '
            . 'award, custom title (a player\'s custom title that names it), court award or recommendation refers to it; nothing is ever '
            . 'removed with it. An award that holds one of the reserved names (' . self::RESERVED_TEXT . ') is never removed (409). To mark an '
            . 'award that is in use as retired, set `deprecated`; that only labels it in the catalogue list. Only ORK administrators may call '
            . 'this: the key must be a secret key that holds `admin:write`.' . self::BUSY_TEXT . ' Website option lists may show the old catalogue for up to 20 minutes, and `GET /awards` responses may be cached for up to an hour.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/AwardId')],
        responses: [
            new OA\Response(response: 204, description: 'The award was removed.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'admin:write', 'ork-policy' => self::ADMIN, 'ork-cost' => 1]
    )]
    public function deleteAward(Request $request, Context $ctx): Result
    {
        $awardId = $request->params['award_id'];
        self::exists($ctx, $awardId);
        self::unwrap($ctx->domain(\ApiDataAwardCatalog::class)->delete_award($awardId));

        return Result::noContent();
    }

    /**
     * A wrapper result as a DomainResult, or the Problem it stands for: `Busy` (the catalogue lock was not granted in
     * time) is 503 `busy` with Retry-After, the API's one answer to lock contention; the rest is the flat vocabulary.
     *
     * @param array<string,mixed> $r
     */
    private static function unwrap(array $r): DomainResult
    {
        if (!empty($r['Busy'])) {
            throw new Problem(503, ErrorCodes::BUSY, 'Busy', 'Another change to the award catalogue is in progress; retry shortly.', [], [
                'Retry-After' => (string) \ApiDataAwardCatalog::BUSY_RETRY_AFTER,
            ]);
        }

        return DomainResult::flat($r)->orThrow();
    }

    /** The trimmed name; a blank one is a 422. */
    private static function name(mixed $v): string
    {
        $name = trim((string) $v);
        if ($name === '') {
            throw new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Validation failed', null, [['field' => 'body.name', 'code' => 'required', 'message' => 'This field must not be blank.']]);
        }

        return $name;
    }

    /** The award's row or 404 (the admin policy resolves no row). @return array<string,mixed> */
    private static function exists(Context $ctx, int $awardId): array
    {
        $row = $ctx->domain(\ApiDataAwardCatalog::class)->award_row($awardId);
        if ($row === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Award not found');
        }

        return $row;
    }

    /** @return array<string,mixed> */
    private static function body(Context $ctx, int $awardId): array
    {
        return AwardCatalogMapping::award(self::exists($ctx, $awardId));
    }
}

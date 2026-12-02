<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\DomainResult;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\Kernel\Subject;
use Ork\Api\V2\Support\KingdomMapping;
use Ork\Api\V2\Support\KingdomWriteSupport as W;

/**
 * Kingdoms write family, part 1 (W-06.1, catalog section 4): create, edit, re-parent and retire or restore a kingdom.
 * Part 2 (configuration, park titles, recommendation visibility) is KingdomsSettingsWriteResource, part 3 (officer
 * seats and the award catalogue) KingdomsSeatsAwardsWriteResource.
 *
 * Create, re-parent and active are admin routes (scope `admin:write`); the domain flushes memcached on each, which is
 * accepted for an admin-only route (P3-09, H-02 RT-20) and stated in their descriptions. Every handler builds the
 * domain request key by key (P3-12): the fetch-by-URL and upload heraldry keys are always empty.
 */
final class KingdomsWriteResource
{
    #[OA\Post(
        path: '/v2/kingdoms',
        operationId: 'createKingdom',
        summary: 'Create a kingdom or principality',
        description: 'Creates a kingdom with its standard setup (configuration, the five officer seats, park titles, the standing events, '
            . 'the award catalogue and treasury accounts) and returns it. `parent_kingdom_id` makes it a principality; the parent must '
            . 'exist and must not itself be a principality. The name and the one-to-three character abbreviation (upper-cased) must be '
            . 'unused. Only ORK admins may call this, with a secret key that has the `admin:write` scope. Creating a kingdom clears the '
            . 'whole application cache (the domain does this for any change to the kingdom tree), which also resets login throttles for a moment.',
        tags: ['Kingdoms'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/IdempotencyKey')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/KingdomInput')),
        responses: [
            new OA\Response(
                response: 201,
                description: 'The kingdom was created.',
                headers: [
                    new OA\Header(header: 'Location', description: 'Path of the new kingdom.', schema: new OA\Schema(type: 'string')),
                    new OA\Header(header: 'Idempotent-Replayed', description: 'The string `true`, present only when this response replays an earlier request with the same Idempotency-Key.', schema: new OA\Schema(type: 'string', enum: ['true'])),
                ],
                content: new OA\JsonContent(ref: '#/components/schemas/KingdomEnvelope')
            ),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'admin:write',
            'ork-policy' => ['name' => 'admin'],
            'ork-cost' => 1,
            'ork-idempotent' => 'required',
            'ork-replaces' => ['Kingdom/CreateKingdom'],
        ]
    )]
    public function create(Request $request, Context $ctx): Result
    {
        $in = $request->input['body'];
        $data = $ctx->domain(\ApiDataKingdoms::class);
        $name = W::text('body.name', $in['name']);
        $abbreviation = strtoupper($in['abbreviation']);
        $parent = $in['parent_kingdom_id'] ?? null;
        if ($parent !== null) {
            $scope = $ctx->domain(\ApiFacts::class)->kingdom_scope($parent);
            if ($scope === null) {
                throw W::invalid('body.parent_kingdom_id', 'invalid', 'The parent kingdom does not exist.');
            }
            if ($scope['parent_kingdom_id'] > 0) {
                throw W::invalid('body.parent_kingdom_id', 'invalid', 'The parent kingdom is itself a principality.');
            }
        }
        if ($data->name_taken($name)) {
            throw W::conflict('A kingdom with that name already exists.');
        }
        if ($data->abbreviation_taken($abbreviation)) {
            throw W::conflict('A kingdom with that abbreviation already exists.');
        }

        $r = DomainResult::flat($ctx->domain(\Kingdom::class)->CreateKingdom([
            'Token' => $ctx->token(),
            'Name' => $name,
            'Abbreviation' => $abbreviation,
            'ParentKingdomId' => $parent ?? 0,
            'AttendancePeriodType' => $in['attendance_period_type'],
            'AttendancePeriod' => $in['attendance_period'],
            'AttendanceWeeklyMinimum' => $in['attendance_weekly_minimum'] ?? null,
            'AttendanceDailyMinimum' => $in['attendance_daily_minimum'] ?? null,
            'AttendanceCreditMinimum' => $in['attendance_credit_minimum'] ?? null,
            'MonthlyCreditMaximum' => $in['monthly_credit_maximum'] ?? null,
            'DuesPeriodType' => $in['dues_period_type'],
            'DuesPeriod' => $in['dues_period'],
            'DuesAmount' => $in['dues_amount'],
            'KingdomDuesTake' => $in['kingdom_dues_take'],
            // Heraldry is its own operation; the domain reads these keys unguarded, and the URL fetch is never allowed (P3-12).
            'Heraldry' => '',
            'HeraldryUrl' => '',
            'HeraldryMimeType' => '',
        ]))->orThrow();
        $kingdomId = (int) $r->detail(); // Success($kingdom_id)

        return Result::created($this->kingdomBody($ctx, $kingdomId), 'Kingdom', "/api/v2/kingdoms/$kingdomId", Subject::kingdom($kingdomId));
    }

    #[OA\Patch(
        path: '/v2/kingdoms/{kingdom_id}',
        operationId: 'updateKingdom',
        summary: 'Change a kingdom\'s details',
        description: 'Changes the name, abbreviation, description or website that are sent and leaves the rest as they are (`null` clears '
            . 'the description or website); returns the kingdom. A new name or abbreviation must be unused by another kingdom (409). '
            . 'Heraldry and configuration are separate operations. Only officers with edit authority over the kingdom and ORK admins may call this.',
        tags: ['Kingdoms'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/KingdomId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/KingdomPatch')),
        responses: [
            new OA\Response(response: 200, description: 'The changed kingdom.', content: new OA\JsonContent(ref: '#/components/schemas/KingdomEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'org:write',
            'ork-policy' => ['name' => 'kingdom', 'id' => 'path.kingdom_id', 'role' => 'edit'],
            'ork-cost' => 1,
            'ork-replaces' => ['Kingdom/SetKingdomDetails'],
        ]
    )]
    public function update(Request $request, Context $ctx): Result
    {
        $kingdomId = $request->params['kingdom_id'];
        $in = $request->input['body'];
        if ($in === []) {
            return Result::ok($this->kingdomBody($ctx, $kingdomId), 'Kingdom', Subject::kingdom($kingdomId));
        }
        $data = $ctx->domain(\ApiDataKingdoms::class);
        $name = array_key_exists('name', $in) ? W::text('body.name', $in['name']) : '';
        $abbreviation = array_key_exists('abbreviation', $in) ? strtoupper($in['abbreviation']) : '';
        if ($name !== '' && $data->name_taken($name, $kingdomId)) {
            throw W::conflict('A kingdom with that name already exists.');
        }
        if ($abbreviation !== '' && $data->abbreviation_taken($abbreviation, $kingdomId)) {
            throw W::conflict('A kingdom with that abbreviation already exists.');
        }

        // The domain keeps the current name and abbreviation when it is sent '' and the description and website when the
        // key is absent, so an unsent property is simply not sent. KingdomConfiguration is never passed (P3-09).
        $domain = [
            'Token' => $ctx->token(),
            'KingdomId' => $kingdomId,
            'Name' => $name,
            'Abbreviation' => $abbreviation,
            'KingdomConfiguration' => null,
            'Heraldry' => '',
            'HeraldryUrl' => '',
            'HeraldryMimeType' => '',
        ];
        if (array_key_exists('description', $in)) {
            $domain['Description'] = $in['description'] ?? '';
        }
        if (array_key_exists('url', $in)) {
            $domain['Url'] = $in['url'] ?? '';
        }
        DomainResult::flat($ctx->domain(\Kingdom::class)->SetKingdomDetails($domain))->orThrow();

        return Result::ok($this->kingdomBody($ctx, $kingdomId), 'Kingdom', Subject::kingdom($kingdomId));
    }

    #[OA\Put(
        path: '/v2/kingdoms/{kingdom_id}/parent',
        operationId: 'setKingdomParent',
        summary: 'Set a kingdom\'s parent',
        description: 'Makes the kingdom a principality of the given kingdom, or an independent kingdom when `parent_kingdom_id` is null; '
            . 'returns the kingdom. The parent must exist, must not itself be a principality, must not be this kingdom or one of its '
            . 'descendants, and the kingdom must not have principalities of its own (422 each). Only ORK admins may call this, with a secret key that has the `admin:write` scope. Re-parenting clears the whole '
            . 'application cache (the domain does this for any change to the kingdom tree), which also resets login throttles for a moment.',
        tags: ['Kingdoms'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/KingdomId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/KingdomParentInput')),
        responses: [
            new OA\Response(response: 200, description: 'The kingdom with its new parent.', content: new OA\JsonContent(ref: '#/components/schemas/KingdomEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'admin:write',
            'ork-policy' => ['name' => 'admin'],
            'ork-cost' => 1,
            'ork-replaces' => ['Kingdom/SetKingdomParent'],
        ]
    )]
    public function setParent(Request $request, Context $ctx): Result
    {
        $kingdomId = $request->params['kingdom_id'];
        W::kingdomRow($ctx, $kingdomId);
        $parent = $request->input['body']['parent_kingdom_id'];
        if ($parent !== null) {
            if ($parent === $kingdomId) {
                throw W::invalid('body.parent_kingdom_id', 'invalid', 'A kingdom cannot be its own parent.');
            }
            $scope = $ctx->domain(\ApiFacts::class)->kingdom_scope($parent);
            if ($scope === null) {
                throw W::invalid('body.parent_kingdom_id', 'invalid', 'The parent kingdom does not exist.');
            }
            if ($scope['parent_kingdom_id'] > 0) {
                throw W::invalid('body.parent_kingdom_id', 'invalid', 'The parent kingdom is itself a principality.');
            }
            // A kingdom that has principalities of its own cannot become one: that would build a two-level chain.
            if ($ctx->domain(\ApiDataKingdoms::class)->has_principalities($kingdomId)) {
                throw W::invalid('body.parent_kingdom_id', 'invalid', 'This kingdom has principalities of its own, so it cannot become a principality.');
            }
        }
        DomainResult::flat($ctx->domain(\Kingdom::class)->SetKingdomParent([
            'Token' => $ctx->token(),
            'KingdomId' => $kingdomId,
            'ParentKingdomId' => $parent ?? 0,
        ]))->orThrow();

        return Result::ok($this->kingdomBody($ctx, $kingdomId), 'Kingdom', Subject::kingdom($kingdomId));
    }

    #[OA\Put(
        path: '/v2/kingdoms/{kingdom_id}/active',
        operationId: 'setKingdomActive',
        summary: 'Retire or restore a kingdom',
        description: 'Sets whether the kingdom is active: `active: false` retires it, `active: true` restores it; returns the kingdom. '
            . 'Setting the state it already has succeeds. Only ORK admins may call this, with a secret key that has the `admin:write` scope. '
            . 'Retiring or restoring clears the whole application cache (the domain does this for any change to the kingdom tree), which also '
            . 'resets login throttles for a moment.',
        tags: ['Kingdoms'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/KingdomId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/KingdomActiveInput')),
        responses: [
            new OA\Response(response: 200, description: 'The kingdom in its new state.', content: new OA\JsonContent(ref: '#/components/schemas/KingdomEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'admin:write',
            'ork-policy' => ['name' => 'admin'],
            'ork-cost' => 1,
            'ork-replaces' => ['Kingdom/RetireKingdom', 'Kingdom/RestoreKingdom'],
        ]
    )]
    public function setActive(Request $request, Context $ctx): Result
    {
        $kingdomId = $request->params['kingdom_id'];
        W::kingdomRow($ctx, $kingdomId);
        $domain = ['Token' => $ctx->token(), 'KingdomId' => $kingdomId];
        $kingdom = $ctx->domain(\Kingdom::class);
        DomainResult::flat($request->input['body']['active'] ? $kingdom->RestoreKingdom($domain) : $kingdom->RetireKingdom($domain))->orThrow();

        return Result::ok($this->kingdomBody($ctx, $kingdomId), 'Kingdom', Subject::kingdom($kingdomId));
    }

    /** The kingdom as GET /kingdoms/{id} returns it (the shared mapper, P3-14), read straight from the database. */
    private function kingdomBody(Context $ctx, int $kingdomId): array
    {
        return KingdomMapping::detail($ctx, $kingdomId, W::kingdomRow($ctx, $kingdomId));
    }
}

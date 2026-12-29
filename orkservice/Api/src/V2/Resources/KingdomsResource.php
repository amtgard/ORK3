<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\Kernel\Subject;
use Ork\Api\V2\Support\Exists;
use Ork\Api\V2\Support\KingdomMapping;
use Ork\Api\V2\Support\KingdomWriteSupport;

/**
 * Kingdoms family, part 1 (catalog section 4): the kingdom list and detail, and configuration.
 * Part 2 (park titles, officers, awards, award options) is KingdomsCatalogueResource.
 *
 * A principality is a kingdom with a parent; there is no separate resource. Every route here is public except the
 * full configuration, which is officer only. A public route with a path id answers its own 404 (a public policy has
 * no fact reference), through kingdomRow().
 */
final class KingdomsResource
{
    #[OA\Get(
        path: '/v2/kingdoms',
        operationId: 'listKingdoms',
        summary: 'List kingdoms and principalities',
        description: 'Returns every kingdom and principality, ordered by name (at most 1000; there are a few dozen). By default only '
            . 'active ones are listed, as on the website; `active=false` lists the retired ones. `q` keeps those whose name or '
            . 'abbreviation contains the text, ignoring case. A principality carries its parent\'s id, and `parent_kingdom_id` keeps the principalities of one kingdom (404 when there is no such kingdom).'
            . ' Anyone may call it, with or without a key.',
        security: [[], ['orkKey' => []]],
        parameters: [
            new OA\Parameter(name: 'q', in: 'query', required: false, description: 'Text to find in the kingdom name or abbreviation.', schema: new OA\Schema(type: 'string', minLength: 2, maxLength: 100, example: 'rising')),
            new OA\Parameter(name: 'parent_kingdom_id', in: 'query', required: false, description: 'Only the principalities of this kingdom.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 3)),
            new OA\Parameter(name: 'active', in: 'query', required: false, description: 'True (the default) lists active kingdoms, false lists retired ones.', schema: new OA\Schema(type: 'boolean', default: true, example: true)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The kingdoms.', content: new OA\JsonContent(ref: '#/components/schemas/KingdomSummaryListEnvelope')),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'public',
            'ork-policy' => ['name' => 'public'],
            'ork-cost' => 1,
            'ork-cache' => 300,
            'ork-replaces' => ['Kingdom/GetKingdoms', 'Search/Kingdom', 'SearchService/Kingdom', 'Kingdom/GetKingdomByAbbreviation', 'Kingdom/GetPrincipalities', 'Kingdom/GetFamilyKingdomIds'],
        ]
    )]
    public function list(Request $request, Context $ctx): Result
    {
        $query = $request->input['query'];
        $q = isset($query['q']) ? trim((string) $query['q']) : null;
        $parentId = isset($query['parent_kingdom_id']) ? (int) $query['parent_kingdom_id'] : null;
        if ($parentId !== null) {
            Exists::kingdom($ctx, $parentId);
        }
        $rows = $ctx->domain(\ApiDataKingdoms::class)->kingdom_list($q === '' ? null : $q, (bool) ($query['active'] ?? true), $parentId);

        return Result::collection(array_map(KingdomMapping::summary(...), $rows), 'KingdomSummary', null, null, ['count' => count($rows)]);
    }

    #[OA\Get(
        path: '/v2/kingdoms/{kingdom_id}',
        operationId: 'getKingdom',
        summary: 'Get a kingdom',
        description: 'Returns one kingdom or principality: name, abbreviation, parent, description, website, heraldry address and the '
            . 'public configuration settings (attendance and dues periods, Atlas colour and four feature flags). Dues amounts and '
            . 'every other setting are officer only (see the configuration operation). Parks, officers, awards and park titles '
            . 'are separate operations. Anyone may call it, with or without a key.',
        security: [[], ['orkKey' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/KingdomId')],
        responses: [
            new OA\Response(response: 200, description: 'The kingdom.', content: new OA\JsonContent(ref: '#/components/schemas/KingdomEnvelope')),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'public',
            'ork-policy' => ['name' => 'public'],
            'ork-cost' => 1,
            'ork-cache' => 300,
            'ork-replaces' => ['Kingdom/GetKingdomShortInfo', 'Kingdom/GetKingdomDetails'],
        ]
    )]
    public function get(Request $request, Context $ctx): Result
    {
        $kingdomId = $request->params['kingdom_id'];
        $row = KingdomWriteSupport::kingdomRow($ctx, $kingdomId);

        return Result::ok(KingdomMapping::detail($ctx, $kingdomId, $row), 'Kingdom', Subject::kingdom($kingdomId));
    }

    #[OA\Get(
        path: '/v2/kingdoms/{kingdom_id}/configuration',
        operationId: 'listKingdomConfiguration',
        summary: 'List a kingdom\'s full configuration',
        description: 'Returns every configuration setting of the kingdom, dues amounts and attendance minimums included, ordered by key. '
            . 'Each value is the stored JSON as text. Only officers with edit authority over the kingdom (and ORK admins) may call '
            . 'this; the public subset is part of the kingdom itself.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/KingdomId')],
        responses: [
            new OA\Response(response: 200, description: 'The settings.', content: new OA\JsonContent(ref: '#/components/schemas/KingdomConfigurationListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'org:write',
            'ork-policy' => ['name' => 'kingdom', 'id' => 'path.kingdom_id', 'role' => 'edit'],
            'ork-cost' => 1,
        ]
    )]
    public function listConfiguration(Request $request, Context $ctx): Result
    {
        $rows = $ctx->domain(\ApiDataKingdoms::class)->full_configuration($request->params['kingdom_id']);
        $items = KingdomMapping::configurationRows($rows);

        return Result::collection($items, 'KingdomConfiguration', null, null, ['count' => count($items)]);
    }
}

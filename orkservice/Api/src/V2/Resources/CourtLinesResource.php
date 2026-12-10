<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\V2\Support\CourtMapping;

/**
 * Courts family, read side, continued (catalog section 11): a court's agenda lines and notes as lists. Both are
 * manager-only (policy court.manage, so a refused caller never learns whether the court exists beyond the policy's own
 * status). Pure reads.
 */
final class CourtLinesResource
{
    /** Hard caps on one response; the domain readers have no LIMIT and a court has tens of lines. */
    private const MAX_LINES = 1000;
    private const MAX_NOTES = 500;

    #[OA\Get(
        path: '/v2/courts/{court_id}/lines',
        operationId: 'listCourtLines',
        summary: 'List the lines of a court',
        description: 'Returns every agenda line of the court in running order (at most 1000), each with its version in the body as `etag` '
            . '(`"rv-<n>"`, the exact value a client sends in `If-Match` when changing the line). The caller is the viewer: a line backed by '
            . 'a Monarchy Only recommendation they may not see comes back without the reason and recommender, and a manager who is the '
            . 'line\'s recipient does not learn a hidden recommendation backs it. A line whose recommendation has since been dismissed or granted '
            . 'also comes back without them. Only a manager of the court\'s kingdom or park and ORK '
            . 'admins may call it.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/CourtId')],
        responses: [
            new OA\Response(response: 200, description: 'The lines.', content: new OA\JsonContent(ref: '#/components/schemas/CourtLineListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'courts:read',
            'ork-policy' => ['name' => 'court.manage', 'court' => 'path.court_id'],
            'ork-cost' => 1,
            'ork-replaces' => ['Court/GetCourtAwards'],
        ]
    )]
    public function listCourtLines(Request $request, Context $ctx): Result
    {
        // The same read as every court write's read-back (CL-P3C): a line whose recommendation was dismissed or granted after it
        // was added shows no reason or recommender.
        $agenda = $ctx->domain(\ApiDataCourts::class)->court_agenda((int) $request->params['court_id'], $ctx->actorId());
        if ($agenda === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Court not found');
        }
        $rows = $agenda['lines'];
        $items = array_map(CourtMapping::mapLine(...), $rows);
        return Result::collection(array_slice($items, 0, self::MAX_LINES), 'CourtLine', null, null, ['count' => count($items)]);
    }

    #[OA\Get(
        path: '/v2/courts/{court_id}/notes',
        operationId: 'listCourtNotes',
        summary: 'List the notes of a court',
        description: 'Returns the court\'s agenda notes in running order (at most 500). Notes share the running order with the lines through '
            . '`sort_order`. Only a manager of the court\'s kingdom or park and ORK admins may call it.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/CourtId')],
        responses: [
            new OA\Response(response: 200, description: 'The notes.', content: new OA\JsonContent(ref: '#/components/schemas/CourtNoteListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'courts:read',
            'ork-policy' => ['name' => 'court.manage', 'court' => 'path.court_id'],
            'ork-cost' => 1,
            'ork-replaces' => ['Court/GetCourtNotes'],
        ]
    )]
    public function listCourtNotes(Request $request, Context $ctx): Result
    {
        $rows = $ctx->domain(\Court::class)->getCourtNotes($request->params['court_id']);
        $items = array_map(CourtMapping::mapNote(...), $rows);
        return Result::collection(array_slice($items, 0, self::MAX_NOTES), 'CourtNote', null, null, ['count' => count($items)]);
    }
}

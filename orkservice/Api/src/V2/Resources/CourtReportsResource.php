<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\Kernel\Subject;
use Ork\Api\V2\Support\CourtMapping;

/**
 * Court reports (catalog section 11): the honors given at completed courts. The website serves these to signed-in
 * members only (upstream decision 2026-10-13: a court report names every recipient at a court), so both routes need a
 * signed-in caller (policy authenticated) and carry no cache hint (P2-08). The readers are Court::getCourtReportList and
 * getCourtReportDetail: read-only, complete courts only, revoked honors excluded, hidden citations suppressed.
 */
final class CourtReportsResource
{
    private const MAX_COURTS = 500;
    private const MAX_DAYS = 366;

    #[OA\Get(
        path: '/v2/court-reports',
        operationId: 'listCourtReports',
        summary: 'List completed courts with given honors',
        description: 'Returns the completed courts of a kingdom or park that gave at least one honor, newest first (at most 500), with the '
            . 'number of honors given. Name `kingdom_id` or `park_id`. The window is `from` to `to` (default: the last six months), at most '
            . '366 days. A park report includes kingdom courts that honored players whose home is that park. Signed-in callers only, as on '
            . 'the website: a report names its recipients. Draft, published and unfinished courts never appear.',
        tags: ['Courts'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(name: 'kingdom_id', in: 'query', required: false, description: 'The kingdom to report on; required unless `park_id` is given.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 4294967295, example: 14)),
            new OA\Parameter(name: 'park_id', in: 'query', required: false, description: 'The park to report on; required unless `kingdom_id` is given.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 4294967295, example: 210)),
            new OA\Parameter(name: 'from', in: 'query', required: false, description: 'First court date to include; defaults to six months before `to`.', schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, example: '2026-06-01')),
            new OA\Parameter(name: 'to', in: 'query', required: false, description: 'Last court date to include; defaults to today.', schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, example: '2026-12-01')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The reported courts.', content: new OA\JsonContent(ref: '#/components/schemas/CourtReportListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'courts:read',
            'ork-policy' => ['name' => 'authenticated'],
            'ork-cost' => 5,
            'ork-replaces' => ['Court/GetCourtReportList'],
        ]
    )]
    public function listCourtReports(Request $request, Context $ctx): Result
    {
        $q = $request->input['query'] ?? [];
        $kingdomId = (int) ($q['kingdom_id'] ?? 0);
        $parkId = (int) ($q['park_id'] ?? 0);
        if ($kingdomId < 1 && $parkId < 1) {
            throw new Problem(422, ErrorCodes::VALIDATION_FAILED, 'a kingdom_id or park_id is required', null, [
                ['field' => 'query.kingdom_id', 'code' => 'required', 'message' => 'Name a kingdom_id or a park_id.'],
            ]);
        }
        $to = (string) ($q['to'] ?? date('Y-m-d'));
        $from = (string) ($q['from'] ?? date('Y-m-d', (int) strtotime('-6 months', (int) strtotime($to))));
        $days = ((int) strtotime($to) - (int) strtotime($from)) / 86400;
        if ($days < 0 || $days > self::MAX_DAYS) {
            throw new Problem(422, ErrorCodes::VALIDATION_FAILED, 'the date window is out of range', null, [
                ['field' => 'query.from', 'code' => 'out_of_range', 'message' => 'from must not be after to, and the window is at most ' . self::MAX_DAYS . ' days.'],
            ]);
        }

        $facts = $ctx->domain(\ApiFacts::class);
        if ($parkId > 0) {
            $park = $facts->park_scope($parkId);
            if ($park === null || ($kingdomId > 0 && $park['kingdom_id'] !== $kingdomId)) {
                throw new Problem(404, ErrorCodes::NOT_FOUND, 'Park not found');
            }
            $kingdomId = $park['kingdom_id'];
        } elseif ($facts->kingdom_scope($kingdomId) === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Kingdom not found');
        }

        $rows = $ctx->domain(\Court::class)->getCourtReportList($kingdomId, $parkId, $from, $to);
        $items = array_map(static fn (array $r): array => [
            'court_id' => (int) $r['CourtId'],
            'name' => (string) $r['Name'],
            'court_date' => CourtMapping::date($r['CourtDate']),
            'kingdom_id' => (int) $r['KingdomId'],
            'park_id' => CourtMapping::id($r['ParkId']),
            'park_name' => CourtMapping::text($r['ParkName']),
            'event_name' => CourtMapping::text($r['EventName']),
            'given_count' => (int) $r['GivenCount'],
        ], $rows);
        return Result::collection(array_slice($items, 0, self::MAX_COURTS), 'CourtReport', null, null, ['count' => count($items)]);
    }

    #[OA\Get(
        path: '/v2/court-reports/{court_id}',
        operationId: 'getCourtReport',
        summary: 'Get the report of a completed court',
        description: 'Returns one completed court and the honors given at it, in running order: recipient, award, rank, the published citation, '
            . 'who gave it and the scroll and regalia makers, with artisans. Honors whose award was revoked are left out and a citation that '
            . 'would reveal a hidden recommendation is withheld. A court that does not exist or is not complete answers 404. Signed-in '
            . 'callers only, as on the website.',
        tags: ['Courts'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/CourtId')],
        responses: [
            new OA\Response(response: 200, description: 'The court report.', content: new OA\JsonContent(ref: '#/components/schemas/CourtReportDetailEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'courts:read',
            'ork-policy' => ['name' => 'authenticated'],
            'ork-cost' => 1,
            'ork-replaces' => ['Court/GetCourtReportDetail'],
        ]
    )]
    public function getCourtReport(Request $request, Context $ctx): Result
    {
        $r = $ctx->domain(\Court::class)->getCourtReportDetail($request->params['court_id']);
        if ($r === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Court report not found');
        }
        $c = $r['Court'];
        $awards = array_map(static fn (array $a): array => [
            'line_id' => (int) $a['CourtAwardId'],
            'recipient_id' => CourtMapping::id($a['MundaneId']),
            'recipient_persona' => CourtMapping::text($a['Persona']),
            'recipient_park_abbreviation' => CourtMapping::text($a['ParkAbbrev']),
            'award_name' => CourtMapping::text($a['AwardName']),
            'is_ladder' => (bool) $a['IsLadder'],
            'rank' => (int) $a['Rank'],
            'citation' => CourtMapping::text($a['PublicComment']),
            'given_by_id' => CourtMapping::id($a['GivenByMundaneId']),
            'given_by_persona' => CourtMapping::text($a['GivenByPersona']),
            'scroll_maker_persona' => CourtMapping::text($a['ScrollMakerPersona']),
            'regalia_maker_persona' => CourtMapping::text($a['RegaliaMakerPersona']),
            'artisans' => array_map(static fn (array $x): array => [
                'player_id' => CourtMapping::id($x['MundaneId']),
                'persona' => CourtMapping::text($x['Persona']),
                'contribution' => (string) $x['Contribution'],
            ], $a['Artisans']),
        ], $r['Awards']);
        return Result::ok([
            'court_id' => (int) $c['CourtId'],
            'name' => (string) $c['Name'],
            'court_date' => CourtMapping::date($c['CourtDate']),
            'kingdom_id' => (int) $c['KingdomId'],
            'kingdom_name' => CourtMapping::text($c['KingdomName']),
            'park_id' => CourtMapping::id($c['ParkId']),
            'park_name' => CourtMapping::text($c['ParkName']),
            'event_name' => CourtMapping::text($c['EventName']),
            'awards' => $awards,
        ], 'CourtReportDetail', Subject::none());
    }
}

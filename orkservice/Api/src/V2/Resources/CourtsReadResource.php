<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\Kernel\Subject;

/**
 * Courts family, read side (catalog section 11): the court lists, one court with its agenda, the live state, the
 * lines and the notes. Every route is for a court manager (policies court.scope and court.manage), so every field is
 * tier `authenticated`: the policy is the gate and the tier only keeps anonymous callers out of a shared schema.
 *
 * These are pure reads. The legacy court list page also sent "court needs recording" notifications while rendering;
 * that side effect is deliberately not reproduced (`notifyUnrecordedCourts` is never called here).
 */
final class CourtsReadResource
{
    /** Hard caps on one response. The domain readers have no LIMIT; the court tables are far below these. */
    private const MAX_COURTS = 500;

    private const LIST_PARAMS_DOC = 'Name a kingdom (`kingdom_id`), a park (`park_id`), or both when they agree; naming neither, an unknown '
        . 'one or a park outside the kingdom answers 404. Only a manager of that kingdom or park (kingdom or park editor, or its '
        . 'Monarch, Regent or Prime Minister) and ORK admins may call it.';

    #[OA\Get(
        path: '/v2/courts',
        operationId: 'listCourts',
        summary: 'List courts of a kingdom or park',
        description: 'Returns the courts of one scope, newest date first (at most 500): header, status, mode and line counts. A park '
            . 'request lists that park\'s courts only; a kingdom request lists the kingdom\'s own courts, and `include_park_courts` '
            . 'adds every subordinate park\'s. ' . self::LIST_PARAMS_DOC . ' A pure read: it sends no reminder notifications.',
        tags: ['Courts'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(name: 'kingdom_id', in: 'query', required: false, description: 'The kingdom whose courts to list.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 4294967295, example: 14)),
            new OA\Parameter(name: 'park_id', in: 'query', required: false, description: 'The park whose courts to list.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 4294967295, example: 210)),
            new OA\Parameter(name: 'include_park_courts', in: 'query', required: false, description: 'With a kingdom: also list its parks\' courts.', schema: new OA\Schema(type: 'boolean', default: false, example: false)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The courts.', content: new OA\JsonContent(ref: '#/components/schemas/CourtSummaryListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'courts:read',
            'ork-policy' => ['name' => 'court.scope', 'kingdom' => 'query.kingdom_id', 'park' => 'query.park_id'],
            'ork-cost' => 1,
            'ork-replaces' => ['Court/GetCourtList'],
        ]
    )]
    public function listCourts(Request $request, Context $ctx): Result
    {
        [$kingdomId, $parkId] = $this->scope($request, $ctx);
        $include = (bool) ($request->input['query']['include_park_courts'] ?? false);
        $rows = $ctx->domain(\Court::class)->getCourtList($kingdomId, $parkId, $include);
        $items = array_map(fn (array $r): array => [
            'court_id' => (int) $r['CourtId'],
            'name' => (string) $r['Name'],
            'court_date' => self::date($r['CourtDate']),
            'status' => (string) $r['Status'],
            'mode' => (string) $r['Mode'],
            'award_count' => (int) $r['AwardCount'],
            'staged_count' => (int) $r['StagedCount'],
            'occurrence_id' => self::id($r['EventCalendarDetailId']),
            'event_name' => self::text($r['EventName']),
            'park_id' => self::id($r['ParkId']),
            'park_name' => self::text($r['ParkName']),
        ], $rows);
        return Result::collection(array_slice($items, 0, self::MAX_COURTS), 'CourtSummary', null, null, ['count' => count($items)]);
    }

    #[OA\Get(
        path: '/v2/courts/unrecorded',
        operationId: 'listUnrecordedCourts',
        summary: 'List published courts with nothing recorded',
        description: 'Returns the scope\'s published courts that are dated in the past (or undated) and have no line marked given or '
            . 'staged: the courts nobody has recorded yet. ' . self::LIST_PARAMS_DOC . ' A pure read: the reminder notifications the '
            . 'website sent from this list are not sent here.',
        tags: ['Courts'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(name: 'kingdom_id', in: 'query', required: false, description: 'The kingdom to check.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 4294967295, example: 14)),
            new OA\Parameter(name: 'park_id', in: 'query', required: false, description: 'The park to check.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 4294967295, example: 210)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The unrecorded courts.', content: new OA\JsonContent(ref: '#/components/schemas/CourtAttentionListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'courts:read',
            'ork-policy' => ['name' => 'court.scope', 'kingdom' => 'query.kingdom_id', 'park' => 'query.park_id'],
            'ork-cost' => 1,
            'ork-replaces' => ['Court/GetUnrecordedCourts'],
        ]
    )]
    public function listUnrecordedCourts(Request $request, Context $ctx): Result
    {
        [$kingdomId, $parkId] = $this->scope($request, $ctx);
        $rows = $ctx->domain(\Court::class)->getUnrecordedCourts($kingdomId, $parkId);
        return $this->attention($rows, 'published');
    }

    #[OA\Get(
        path: '/v2/courts/stalled',
        operationId: 'listStalledCourts',
        summary: 'List courts with grants marked but never finalized',
        description: 'Returns the scope\'s draft or published courts that have lines marked given (staged) but never finalized, '
            . 'once the three-day grace period after the court date has passed: those honors are not on anyone\'s record yet. '
            . self::LIST_PARAMS_DOC . ' A pure read: it sends no notifications.',
        tags: ['Courts'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(name: 'kingdom_id', in: 'query', required: false, description: 'The kingdom to check.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 4294967295, example: 14)),
            new OA\Parameter(name: 'park_id', in: 'query', required: false, description: 'The park to check.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 4294967295, example: 210)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The stalled courts.', content: new OA\JsonContent(ref: '#/components/schemas/CourtAttentionListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'courts:read',
            'ork-policy' => ['name' => 'court.scope', 'kingdom' => 'query.kingdom_id', 'park' => 'query.park_id'],
            'ork-cost' => 1,
            'ork-replaces' => ['Court/GetStalledCourts'],
        ]
    )]
    public function listStalledCourts(Request $request, Context $ctx): Result
    {
        [$kingdomId, $parkId] = $this->scope($request, $ctx);
        $rows = $ctx->domain(\Court::class)->getStalledCourts($kingdomId, $parkId);
        return $this->attention($rows, null);
    }

    #[OA\Get(
        path: '/v2/courts/{court_id}',
        operationId: 'getCourt',
        summary: 'Get a court with its agenda',
        description: 'Returns one court: its header, every line in running order (each with its version as `etag`) and its notes. '
            . 'A line backed by a Monarchy Only recommendation the caller may not see comes back without the reason and recommender, '
            . 'and a manager who is that line\'s recipient does not learn a hidden recommendation backs it. Only a manager of the '
            . 'court\'s kingdom or park and ORK admins may call it.',
        tags: ['Courts'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/CourtId')],
        responses: [
            new OA\Response(response: 200, description: 'The court.', content: new OA\JsonContent(ref: '#/components/schemas/CourtEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'courts:read',
            'ork-policy' => ['name' => 'court.manage', 'court' => 'path.court_id'],
            'ork-cost' => 1,
            'ork-replaces' => ['Court/GetCourtDetail', 'Court/GetCourtAwards', 'Court/GetCourtNotes'],
        ]
    )]
    public function getCourt(Request $request, Context $ctx): Result
    {
        $courtId = $request->params['court_id'];
        $court = $ctx->domain(\Court::class);
        $d = $court->getCourtDetail($courtId);
        if ($d === null) {
            throw new Problem(404, \Ork\Api\Kernel\ErrorCodes::NOT_FOUND, 'Court not found');
        }
        $state = $court->getCourtState($courtId);
        $lines = array_map(self::mapLine(...), $court->getCourtAwards($courtId, $ctx->actorId()));
        $notes = array_map(self::mapNote(...), $court->getCourtNotes($courtId));
        return Result::ok([
            'court_id' => (int) $d['CourtId'],
            'kingdom_id' => (int) $d['KingdomId'],
            'park_id' => self::id($d['ParkId']),
            'name' => (string) $d['Name'],
            'court_date' => self::date($d['CourtDate']),
            'held_before_today' => (bool) $d['HeldBeforeToday'],
            'status' => (string) $d['Status'],
            'mode' => (string) ($state['mode'] ?? 'run'),
            'occurrence_id' => self::id($d['EventCalendarDetailId']),
            'event_name' => self::text($d['EventName']),
            'park_name' => self::text($d['ParkName']),
            'kingdom_name' => self::text($d['KingdomName']),
            'created_by_id' => self::id($d['CreatedBy']),
            'recorder_id' => self::id($d['RecorderMundaneId']),
            'recorder_persona' => self::text($d['RecorderPersona']),
            'last_printed_at' => self::dateTime($d['LastPrintedAt']),
            'last_printed_award_count' => $d['LastPrintedAwardCount'] === null ? null : (int) $d['LastPrintedAwardCount'],
            'lines' => $lines,
            'notes' => $notes,
        ], 'Court', Subject::none());
    }

    #[OA\Get(
        path: '/v2/courts/{court_id}/state',
        operationId: 'getCourtState',
        summary: 'Get the live state of a court',
        description: 'Returns the cheap heartbeat the multi-manager planner polls: the court status and mode and, for every line, its '
            . 'status, order, giver and version. `version` changes on any edit, reorder, add or remove of a line or note, and is sent '
            . 'as the ETag, so a client polls with `If-None-Match` and gets 304 while nothing changed. Writes nothing (the website\'s '
            . 'presence heartbeat is a separate write). Only a manager of the court\'s kingdom or park and ORK admins may call it.',
        tags: ['Courts'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/CourtId')],
        responses: [
            new OA\Response(response: 200, description: 'The court state.', content: new OA\JsonContent(ref: '#/components/schemas/CourtStateEnvelope')),
            new OA\Response(response: 304, description: 'Nothing changed since the ETag in If-None-Match.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'courts:read',
            'ork-policy' => ['name' => 'court.manage', 'court' => 'path.court_id'],
            'ork-cost' => 1,
            'ork-replaces' => ['Court/GetCourtState'],
        ]
    )]
    public function getCourtState(Request $request, Context $ctx): Result
    {
        $s = $ctx->domain(\Court::class)->getCourtState($request->params['court_id']);
        $lines = array_map(static fn (array $a): array => [
            'line_id' => (int) $a['court_award_id'],
            'status' => (string) $a['status'],
            'sort_order' => (int) $a['sort_order'],
            'given_by_id' => self::id($a['given_by_mundane_id']),
            'etag' => self::lineEtag($a['row_version']),
        ], $s['awards']);
        return Result::ok([
            'version' => (string) $s['version'],
            'mode' => (string) $s['mode'],
            'court_status' => (string) $s['court_status'],
            'lines' => $lines,
        ], 'CourtState', Subject::none())->withEtag('"' . $s['version'] . '"');
    }

    /**
     * The kingdom and park of a scope request. The policy already proved them consistent; a park alone names its own
     * kingdom, which the domain readers need.
     *
     * @return array{0:int,1:int}
     */
    private function scope(Request $request, Context $ctx): array
    {
        $q = $request->input['query'] ?? [];
        $kingdomId = (int) ($q['kingdom_id'] ?? 0);
        $parkId = (int) ($q['park_id'] ?? 0);
        if ($parkId > 0) {
            $kingdomId = (int) ($ctx->domain(\ApiFacts::class)->park_scope($parkId)['kingdom_id'] ?? $kingdomId);
        }
        return [$kingdomId, $parkId];
    }

    private function attention(array $rows, ?string $status): Result
    {
        $items = array_map(static fn (array $r): array => [
            'court_id' => (int) $r['CourtId'],
            'name' => (string) $r['Name'],
            'court_date' => self::date($r['CourtDate']),
            'park_id' => self::id($r['ParkId']),
            'status' => $status ?? (string) $r['Status'],
            'staged_count' => (int) ($r['StagedCount'] ?? 0),
            'days_since' => (int) $r['DaysSince'],
            'recorder_id' => self::id($r['RecorderMundaneId']),
        ], $rows);
        return Result::collection(array_slice($items, 0, self::MAX_COURTS), 'CourtAttention', null, null, ['count' => count($items)]);
    }

    /** One getCourtAwards row as a CourtLine. */
    private static function mapLine(array $a): array
    {
        return [
            'line_id' => (int) $a['CourtAwardId'],
            'etag' => self::lineEtag($a['RowVersion']),
            'recipient_id' => self::id($a['MundaneId']),
            'recipient_persona' => self::text($a['Persona']),
            'recipient_is_legend' => (bool) $a['IsLegend'],
            'recipient_park_abbreviation' => self::text($a['ParkAbbrev']),
            'kingdom_award_id' => self::id($a['KingdomAwardId']),
            'award_id' => self::id($a['AwardId']),
            'award_name' => self::text($a['AwardName']),
            'is_ladder' => (bool) $a['IsLadder'],
            'is_title' => (bool) $a['IsTitle'],
            'peerage' => self::text($a['Peerage']),
            'rank' => (int) $a['Rank'],
            'recommendation_id' => self::id($a['RecommendationsId']),
            'is_walk_on' => (bool) $a['IsWalkOn'],
            'sort_order' => (int) $a['SortOrder'],
            'given_by_id' => self::id($a['GivenByMundaneId']),
            'given_by_persona' => self::text($a['GivenByPersona']),
            'pass_to_local' => (bool) $a['PassToLocal'],
            'notes' => self::text($a['Notes']),
            'public_comment' => self::text($a['PublicComment']),
            'public_comment_cleared' => (bool) $a['PublicCommentCleared'],
            'status' => (string) $a['Status'],
            'scroll_status' => (int) $a['ScrollStatus'],
            'regalia_status' => (int) $a['RegaliaStatus'],
            'scroll_maker_id' => self::id($a['ScrollMakerId']),
            'scroll_maker_persona' => self::text($a['ScrollMakerPersona']),
            'regalia_maker_id' => self::id($a['RegaliaMakerId']),
            'regalia_maker_persona' => self::text($a['RegaliaMakerPersona']),
            'rec_reason' => self::text($a['RecReason']),
            'rec_monarchy_only' => (bool) $a['RecMonarchyOnly'],
            'rec_by_persona' => self::text($a['RecByPersona']),
            'artisans' => array_map(static fn (array $r): array => [
                'artisan_id' => (int) $r['CourtAwardArtisanId'],
                'player_id' => self::id($r['MundaneId']),
                'persona' => self::text($r['Persona']),
                'is_legend' => (bool) $r['IsLegend'],
                'contribution' => (string) $r['Contribution'],
            ], $a['Artisans']),
        ];
    }

    /** One getCourtNotes row as a CourtNote. */
    private static function mapNote(array $n): array
    {
        return [
            'court_note_id' => (int) $n['CourtNoteId'],
            'title' => (string) $n['Title'],
            'details' => self::text($n['Details']),
            'sort_order' => (int) $n['SortOrder'],
        ];
    }

    private static function lineEtag(mixed $rowVersion): string
    {
        return '"rv-' . (int) $rowVersion . '"';
    }

    private static function id(mixed $v): ?int
    {
        return is_numeric($v) && (int) $v > 0 ? (int) $v : null;
    }

    private static function text(mixed $v): ?string
    {
        if ($v === null) {
            return null;
        }
        $s = (string) $v;
        return trim($s) === '' ? null : $s;
    }

    private static function date(mixed $v): ?string
    {
        $s = is_string($v) ? substr($v, 0, 10) : '';
        return $s === '' || str_starts_with($s, '0000') ? null : $s;
    }

    private static function dateTime(mixed $v): ?string
    {
        $s = is_string($v) ? trim($v) : '';
        return $s === '' || str_starts_with($s, '0000') ? null : str_replace(' ', 'T', substr($s, 0, 19));
    }
}

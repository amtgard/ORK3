<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\Cursor;
use Ork\Api\Kernel\DomainResult;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\Kernel\Subject;
use Ork\Api\V2\Support\EventMapping as M;
use Ork\Api\V2\Support\EventVisibility;

/**
 * Events family, part 1 (catalog sections 4, 5 and 7; task R-05): events and the event lists.
 *
 * Drafts follow the one rule (P2-28, Ork\Api\V2\Support\EventVisibility): a single event answers 404 to a caller
 * who may not see its draft; every list is published-only through \ApiDataEvents::PUBLISHED, except the kingdom's
 * event templates, which are filtered row by row so a manager's own drafts stay in their picker.
 */
final class EventsResource
{
    private const DEFAULT_LIMIT = 50;
    /** Most batches of `limit + 1` rows one event-templates page reads while skipping hidden drafts. */
    private const MAX_TEMPLATE_BATCHES = 10;

    private const WINDOW_PARAMS = [
        'from' => 'Only events with an occurrence starting on or after this date (inclusive).',
        'to' => 'Only events with an occurrence starting on or before this date (inclusive).',
    ];

    #[OA\Get(
        path: '/v2/events',
        operationId: 'listEvents',
        summary: 'List events',
        description: 'Returns published events, newest first, one page at a time, optionally filtered by name, host kingdom, '
            . 'park or unit, and by a date window (events with at least one occurrence starting in it). Draft events are never '
            . 'listed; a caller who manages one reads it by id. No credentials are needed.',
        tags: ['Events'],
        security: [[], ['orkKey' => []]],
        parameters: [
            new OA\Parameter(name: 'q', in: 'query', required: false, description: 'Part of the event name (2 to 100 characters, case-insensitive).', schema: new OA\Schema(type: 'string', minLength: 2, maxLength: 100, example: 'Melee')),
            new OA\Parameter(name: 'kingdom_id', in: 'query', required: false, description: 'Only events hosted by this kingdom.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 3)),
            new OA\Parameter(name: 'park_id', in: 'query', required: false, description: 'Only events hosted by this park.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 7)),
            new OA\Parameter(name: 'unit_id', in: 'query', required: false, description: 'Only events hosted by this unit.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 21)),
            new OA\Parameter(name: 'from', in: 'query', required: false, description: self::WINDOW_PARAMS['from'], schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, example: '2026-12-01')),
            new OA\Parameter(name: 'to', in: 'query', required: false, description: self::WINDOW_PARAMS['to'], schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, example: '2026-12-31')),
            new OA\Parameter(ref: '#/components/parameters/Limit'),
            new OA\Parameter(ref: '#/components/parameters/Cursor'),
        ],
        responses: [
            new OA\Response(response: 200, description: 'One page of events, newest first.', content: new OA\JsonContent(ref: '#/components/schemas/EventSummaryListEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 1, 'ork-replaces' => ['SearchService/Event', 'Event/GetEvents']]
    )]
    public function list(Request $request, Context $ctx): Result
    {
        $q = $request->input['query'];
        $filters = [
            'q' => isset($q['q']) ? trim((string) $q['q']) : null,
            'kingdom_id' => $q['kingdom_id'] ?? null,
            'park_id' => $q['park_id'] ?? null,
            'unit_id' => $q['unit_id'] ?? null,
        ] + self::window($q);
        return $this->page($ctx, 'listEvents', $filters, $q);
    }

    #[OA\Get(
        path: '/v2/events/{event_id}',
        operationId: 'getEvent',
        summary: 'Get an event',
        description: 'Returns one event: its name, host kingdom, park and unit, and heraldry. Occurrences (the dated '
            . 'instances) are a separate operation. A draft event answers 404 unless the caller may manage it (the creator, '
            . 'event officers and staff, admins). No credentials are needed for a published event.',
        tags: ['Events'],
        security: [[], ['orkKey' => []], ['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/EventId')],
        responses: [
            new OA\Response(response: 200, description: 'The event.', content: new OA\JsonContent(ref: '#/components/schemas/EventEnvelope')),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'public',
            'ork-policy' => ['name' => 'public'],
            'ork-cost' => 1,
            'ork-actor-adds' => 'draft events the caller may manage, and the creator\'s player id for officers of the event',
            'ork-replaces' => ['Event/GetEvent'],
        ]
    )]
    public function get(Request $request, Context $ctx): Result
    {
        $eventId = $request->params['event_id'];
        EventVisibility::visibleEvent($ctx, $eventId);
        // GetEvent: ['Status' => Success(), 'Name', 'HeraldryUrl' => ['Url' => ...], ...]; NESTED status.
        $e = DomainResult::nested($ctx->domain(\Event::class)->GetEvent(['EventId' => $eventId]))->orThrow()->payload();
        $row = $ctx->domain(\ApiDataEvents::class)->event_rows([$eventId])[$eventId] ?? null;
        if (!is_array($row)) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Event not found');
        }
        $heraldry = (int) ($e['HasHeraldry'] ?? 0) === 1 ? M::text($e['HeraldryUrl']['Url'] ?? null) : null;

        return Result::ok([
            'event_id' => $eventId,
            'name' => (string) $row['name'],
            'kingdom_id' => M::id($row['kingdom_id'] ?? null),
            'kingdom_name' => M::text($row['kingdom_name'] ?? null),
            'park_id' => M::id($row['park_id'] ?? null),
            'park_name' => M::text($row['park_name'] ?? null),
            'unit_id' => M::id($row['unit_id'] ?? null),
            'unit_name' => M::text($row['unit_name'] ?? null),
            'heraldry_url' => $heraldry,
            'creator_player_id' => M::id($row['mundane_id'] ?? null),
        ], 'Event', Subject::event($eventId));
    }

    #[OA\Get(
        path: '/v2/kingdoms/{kingdom_id}/events',
        operationId: 'listKingdomEvents',
        summary: 'List a kingdom\'s events',
        description: 'Returns the published events hosted by the kingdom (its parks\' events included), newest first, one page '
            . 'at a time, optionally limited to events with an occurrence starting in a date window. Draft events are never '
            . 'listed. No credentials are needed.',
        tags: ['Kingdoms'],
        security: [[], ['orkKey' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/KingdomId'),
            new OA\Parameter(name: 'from', in: 'query', required: false, description: self::WINDOW_PARAMS['from'], schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, example: '2026-12-01')),
            new OA\Parameter(name: 'to', in: 'query', required: false, description: self::WINDOW_PARAMS['to'], schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, example: '2026-12-31')),
            new OA\Parameter(ref: '#/components/parameters/Limit'),
            new OA\Parameter(ref: '#/components/parameters/Cursor'),
        ],
        responses: [
            new OA\Response(response: 200, description: 'One page of events, newest first.', content: new OA\JsonContent(ref: '#/components/schemas/EventSummaryListEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 1]
    )]
    public function listForKingdom(Request $request, Context $ctx): Result
    {
        $kingdomId = $request->params['kingdom_id'];
        self::kingdomOrFail($ctx, $kingdomId);
        $q = $request->input['query'];
        return $this->page($ctx, 'listKingdomEvents', ['kingdom_id' => $kingdomId] + self::window($q), $q);
    }

    #[OA\Get(
        path: '/v2/parks/{park_id}/events',
        operationId: 'listParkEvents',
        summary: 'List a park\'s events',
        description: 'Returns the published events hosted by the park, newest first, one page at a time, optionally limited '
            . 'to events with an occurrence starting in a date window. Draft events are never listed. No credentials are needed.',
        tags: ['Parks'],
        security: [[], ['orkKey' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/ParkId'),
            new OA\Parameter(name: 'from', in: 'query', required: false, description: self::WINDOW_PARAMS['from'], schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, example: '2026-12-01')),
            new OA\Parameter(name: 'to', in: 'query', required: false, description: self::WINDOW_PARAMS['to'], schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, example: '2026-12-31')),
            new OA\Parameter(ref: '#/components/parameters/Limit'),
            new OA\Parameter(ref: '#/components/parameters/Cursor'),
        ],
        responses: [
            new OA\Response(response: 200, description: 'One page of events, newest first.', content: new OA\JsonContent(ref: '#/components/schemas/EventSummaryListEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 1]
    )]
    public function listForPark(Request $request, Context $ctx): Result
    {
        $parkId = $request->params['park_id'];
        if ($ctx->domain(\ApiFacts::class)->park_scope($parkId) === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Park not found');
        }
        $q = $request->input['query'];
        return $this->page($ctx, 'listParkEvents', ['park_id' => $parkId] + self::window($q), $q);
    }

    #[OA\Get(
        path: '/v2/kingdoms/{kingdom_id}/event-templates',
        operationId: 'listKingdomEventTemplates',
        summary: 'List a kingdom\'s events as templates',
        description: 'Returns the kingdom\'s events ordered by name, one page at a time, for pickers that start a new event or '
            . 'tournament from an existing one. Draft events are included only where the caller may manage them; a page can '
            . 'be short, with `meta.next_cursor` still set, when many drafts the caller may not see are skipped. A cursor whose '
            . 'event was deleted is `400 invalid_cursor`; an event renamed while paging can repeat or skip rows. Any signed-in '
            . 'player may call it.',
        tags: ['Kingdoms'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/KingdomId'),
            new OA\Parameter(ref: '#/components/parameters/Limit'),
            new OA\Parameter(ref: '#/components/parameters/Cursor'),
        ],
        responses: [
            new OA\Response(response: 200, description: 'One page of events, by name.', content: new OA\JsonContent(ref: '#/components/schemas/EventSummaryListEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'events:write', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 1]
    )]
    public function listTemplates(Request $request, Context $ctx): Result
    {
        $kingdomId = $request->params['kingdom_id'];
        self::kingdomOrFail($ctx, $kingdomId);
        $q = $request->input['query'];
        $limit = (int) ($q['limit'] ?? self::DEFAULT_LIMIT);
        $filters = ['kingdom_id' => $kingdomId];
        $after = null;
        if (isset($q['cursor'])) {
            // The cursor holds only the id of the last row RETURNED to this caller (never a hidden one); the query
            // re-reads its sort key. Cursors are signed, not encrypted, so they must carry nothing the caller may not see.
            $pos = Cursor::decode((string) $q['cursor'], 'listKingdomEventTemplates', $filters);
            if (!is_int($pos['id'] ?? null) || array_keys($pos) !== ['id']) {
                throw new Problem(400, ErrorCodes::INVALID_CURSOR, 'Invalid cursor', 'Malformed cursor.');
            }
            $after = $pos['id'];
            // The anchor's sort key is re-read from the database: an anchor that was deleted cannot be continued from
            // (400, start again). A renamed anchor moves in the order, so the next page may repeat or skip rows.
            if ($ctx->domain(\ApiFacts::class)->event_scope($after) === null) {
                throw new Problem(400, ErrorCodes::INVALID_CURSOR, 'Invalid cursor', 'The page this cursor continues from no longer exists; start again.');
            }
        }
        // Replaces Event::GetEventTemplatesForKingdom (one unbounded list; P2-33). Batches of limit + 1 are read and
        // filtered row by row (P2-28c: a draft stays only when this caller may see it) until limit + 1 visible rows are
        // found or the kingdom is exhausted, so a page is full whenever visible rows remain.
        // The scan is capped at MAX_TEMPLATE_BATCHES batches: past it the page is returned short, continued from its last row.
        $data = $ctx->domain(\ApiDataEvents::class);
        $visible = [];
        $scan = $after;
        $batches = 0;
        $exhausted = false;
        do {
            if (++$batches > self::MAX_TEMPLATE_BATCHES) {
                break;
            }
            $rows = $data->template_rows($kingdomId, $limit + 1, $scan);
            $exhausted = count($rows) < $limit + 1;
            foreach ($rows as $r) {
                $scan = (int) $r['event_id'];
                if (EventVisibility::isPublished($r['status'] ?? null) || EventVisibility::canView($ctx, (int) $r['event_id'])) {
                    $visible[] = $r;
                    if (count($visible) > $limit) {
                        break 2;
                    }
                }
            }
        } while (!$exhausted);
        $next = null;
        if (count($visible) > $limit) {
            $visible = array_slice($visible, 0, $limit);
            $next = Cursor::encode(['id' => (int) $visible[$limit - 1]['event_id']], 'listKingdomEventTemplates', $filters);
        } elseif (!$exhausted && $visible !== []) {
            // Scan cap reached: a short page, continued from the last row returned (never from a hidden one).
            $next = Cursor::encode(['id' => (int) $visible[count($visible) - 1]['event_id']], 'listKingdomEventTemplates', $filters);
        }
        $items = array_map(M::summary(...), $visible);
        return Result::collection($items, 'EventSummary', $next);
    }

    #[OA\Get(
        path: '/v2/events/copy-sources',
        operationId: 'listEventsCopySources',
        summary: 'List past events a new event can be copied from',
        description: 'Returns up to 25 past published events of a park, or the kingdom-level events of a kingdom, newest last '
            . 'occurrence first, optionally narrowed by a name fragment, to seed a new event from. Only callers who may create '
            . 'events in that park or kingdom (its officers, admins) may call it.',
        tags: ['Events'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(name: 'scope_type', in: 'query', required: true, description: 'Whether `scope_id` is a park or a kingdom.', schema: new OA\Schema(type: 'string', enum: ['park', 'kingdom'], example: 'park')),
            new OA\Parameter(name: 'scope_id', in: 'query', required: true, description: 'Id of that park or kingdom.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 7)),
            new OA\Parameter(name: 'q', in: 'query', required: false, description: 'Part of the event name (up to 100 characters).', schema: new OA\Schema(type: 'string', minLength: 1, maxLength: 100, example: 'Melee')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The copy sources.', content: new OA\JsonContent(ref: '#/components/schemas/EventCopySourceListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'events:write',
            'ork-policy' => ['name' => 'org', 'type' => 'query.scope_type', 'id' => 'query.scope_id', 'role' => 'create'],
            'ork-cost' => 1,
        ]
    )]
    public function listCopySources(Request $request, Context $ctx): Result
    {
        $q = $request->input['query'];
        $id = (int) $q['scope_id'];
        $isPark = $q['scope_type'] === 'park';
        $facts = $ctx->domain(\ApiFacts::class);
        if (($isPark ? $facts->park_scope($id) : $facts->kingdom_scope($id)) === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, $isPark ? 'Park not found' : 'Kingdom not found');
        }
        // Bound replacement for EventPlanning::ListCopySourceEvents, which hand-escapes `Query` (P2-30, taint rule);
        // published events only (P2-28b, as the domain method).
        $rows = $ctx->domain(\ApiDataEvents::class)->copy_sources($isPark ? 0 : $id, $isPark ? $id : 0, isset($q['q']) ? (string) $q['q'] : null);
        return Result::collection(array_map(static fn (array $r): array => [
            'event_id' => (int) $r['event_id'],
            'name' => (string) $r['name'],
            'last_start' => M::localDateTime($r['last_start'] ?? null),
            'last_end' => M::localDateTime($r['last_end'] ?? null),
            'occurrence_count' => (int) $r['occ_count'],
        ], $rows), 'EventCopySource');
    }

    // ---- helpers ------------------------------------------------------------------------------------------------

    /** A published-events page through \ApiDataEvents::event_page, cursor bound to the operation and the filters. */
    private function page(Context $ctx, string $opId, array $filters, array $q): Result
    {
        if (isset($filters['from'], $filters['to']) && $filters['from'] > $filters['to']) {
            throw new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Invalid window', null, [
                ['field' => 'query.to', 'code' => 'minimum', 'message' => '`to` must not be before `from`.'],
            ]);
        }
        $limit = (int) ($q['limit'] ?? self::DEFAULT_LIMIT);
        $after = null;
        if (isset($q['cursor'])) {
            $pos = Cursor::decode((string) $q['cursor'], $opId, $filters);
            if (!is_int($pos['id'] ?? null)) {
                throw new Problem(400, ErrorCodes::INVALID_CURSOR, 'Invalid cursor', 'Malformed cursor.');
            }
            $after = ['id' => $pos['id']];
        }
        $page = $ctx->domain(\ApiDataEvents::class)->event_page($filters, $limit, $after);
        $next = $page['next'] === null ? null : Cursor::encode($page['next'], $opId, $filters);
        return Result::collection(array_map(M::summary(...), $page['items']), 'EventSummary', $next);
    }

    /** @return array{from:?string,to:?string} */
    private static function window(array $q): array
    {
        return ['from' => isset($q['from']) ? (string) $q['from'] : null, 'to' => isset($q['to']) ? (string) $q['to'] : null];
    }

    private static function kingdomOrFail(Context $ctx, int $kingdomId): void
    {
        if ($ctx->domain(\ApiFacts::class)->kingdom_scope($kingdomId) === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Kingdom not found');
        }
    }
}

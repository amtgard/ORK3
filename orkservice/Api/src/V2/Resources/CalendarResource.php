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
use Ork\Api\Kernel\Tier;

/**
 * Calendar family (catalog sections 5 and 8): the range listing, calendar items, and the kingdom and park
 * calendars. The ICS feed is in CalendarIcsResource.
 *
 * Sources (P2-29): `/calendar` uses ApiDataCalendar::range_entries (published events and public items only,
 * shared by every caller, so cached); the kingdom and park calendars use KingdomProfile::GetKingdomCalendarFeed
 * with the caller as `mundaneId` and `isAdmin` from the admin tier, so item visibility and the feed's own,
 * narrower draft rule (own drafts, admin all) follow the caller. Nothing viewer-related comes from the request.
 */
final class CalendarResource
{
    private const MAX_DAYS = 366;
    private const ZERO = '0000-00-00 00:00:00';

    #[OA\Get(
        path: '/v2/calendar',
        operationId: 'listCalendar',
        summary: 'List calendar entries in a date range',
        description: 'Returns published event occurrences and publicly visible calendar items whose start date falls between `from` and `to` (events match on their start date; calendar items match when they overlap the range) '
            . '(both days included), soonest first, optionally for one kingdom (and its counted principalities) or one park. Draft events, '
            . 'officer-only items and locals-only items are never listed here; use the kingdom or park calendar to see the ones you may. '
            . 'Recurring park days are not listed. The range is at most 366 days, and at most 2000 entries are returned: '
            . '`meta.truncated` is true when more existed. Any application key may call it.',
        tags: ['Calendar'],
        security: [[], ['orkKey' => []]],
        parameters: [
            new OA\Parameter(name: 'from', in: 'query', required: true, description: 'First day, inclusive.', schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, pattern: '^[0-9]{4}-[0-9]{2}-[0-9]{2}$', example: '2026-12-01')),
            new OA\Parameter(name: 'to', in: 'query', required: true, description: 'Last day, inclusive; at most 366 days after `from`.', schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, pattern: '^[0-9]{4}-[0-9]{2}-[0-9]{2}$', example: '2026-12-31')),
            new OA\Parameter(name: 'kingdom_id', in: 'query', required: false, description: 'Only entries of this kingdom (and its counted principalities).', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 12)),
            new OA\Parameter(name: 'park_id', in: 'query', required: false, description: 'Only entries of this park.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 12)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The entries.', content: new OA\JsonContent(ref: '#/components/schemas/CalendarEntryListEnvelope')),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 1, 'ork-cache' => 300, 'ork-person-level' => false, 'ork-replaces' => ['Calendar/Next'],
            'ork-list-meta' => ['truncated' => ['type' => 'boolean', 'description' => 'True when more entries existed than the 2000-entry cap returned.', 'example' => false]]]
    )]
    public function list(Request $request, Context $ctx): Result
    {
        $q = $request->input['query'];
        [$from, $end] = $this->range((string) $q['from'], (string) $q['to']);
        $kingdomId = isset($q['kingdom_id']) ? (int) $q['kingdom_id'] : null;
        $parkId = isset($q['park_id']) ? (int) $q['park_id'] : null;

        $res = $ctx->cached(
            ['from' => $from, 'end' => $end, 'kingdom_id' => $kingdomId, 'park_id' => $parkId],
            300,
            fn (): array => $ctx->domain(\ApiDataCalendar::class)->range_entries($from, $end, $kingdomId, $parkId)
        );
        $items = array_map(fn (array $e): array => $this->mapRange($e), $res['entries']);

        return Result::collection($items, 'CalendarEntry', null, null, ['count' => count($items), 'truncated' => (bool) $res['truncated']]);
    }

    #[OA\Get(
        path: '/v2/calendar-items/{calendar_item_id}',
        operationId: 'getCalendarItem',
        summary: 'Get a calendar item',
        description: 'Returns one calendar item. An officer-only or locals-only item is answered 404 to a caller who may not see it, exactly as '
            . 'for a missing one. Any application key may call it; the flags that make an item restricted are shown to officers only.',
        tags: ['Calendar'],
        security: [[], ['orkKey' => []], ['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/CalendarItemId')],
        responses: [
            new OA\Response(response: 200, description: 'The item.', content: new OA\JsonContent(ref: '#/components/schemas/CalendarItemEnvelope')),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'public',
            'ork-policy' => ['name' => 'calendar_item.view', 'item' => 'path.calendar_item_id'],
            'ork-cost' => 1,
            'ork-person-level' => false,
            'ork-actor-adds' => 'officer-only and locals-only items the caller may see, and their restriction flags when the caller is an officer',
        ]
    )]
    public function getItem(Request $request, Context $ctx): Result
    {
        $id = (int) $request->params['calendar_item_id'];
        $r = DomainResult::nested($ctx->domain(\CalendarItem::class)->GetCalendarItem(['CalendarItemId' => $id]));
        if (!$r->isOk()) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Calendar item not found');
        }
        $p = $r->payload();
        $parkId = $this->id($p['ParkId'] ?? 0);
        $kingdomId = $this->id($p['KingdomId'] ?? 0);
        $item = [
            'calendar_item_id' => $id,
            'kingdom_id' => $kingdomId,
            'park_id' => $parkId,
            'name' => (string) ($p['Name'] ?? ''),
            'description' => $this->text($p['Description'] ?? null),
            'all_day' => (int) ($p['AllDay'] ?? 0) === 1,
            'start' => $this->dt($p['EventStart'] ?? null),
            'end' => $this->dt($p['EventEnd'] ?? null),
            'color' => (string) ($p['Color'] ?? '#64748b'),
            'is_officer_only' => (int) ($p['IsOfficerOnly'] ?? 0) === 1,
            'is_locals_only' => (int) ($p['IsLocalsOnly'] ?? 0) === 1,
        ];
        $subject = $parkId !== null ? Subject::park($parkId) : ($kingdomId !== null ? Subject::kingdom($kingdomId) : Subject::none());

        return Result::ok($item, 'CalendarItem', $subject);
    }

    #[OA\Get(
        path: '/v2/kingdoms/{kingdom_id}/calendar',
        operationId: 'listKingdomCalendar',
        summary: 'List a kingdom\'s calendar',
        description: 'Returns the kingdom\'s calendar between `from` and `to` (both days included): event occurrences of the kingdom and its counted '
            . 'principalities, calendar items, and recurring park days, soonest first, as the website calendar shows them. Titles of park entries '
            . 'carry the park abbreviation. Officer-only and locals-only items are shown only to callers who may see them. A draft event is shown only to its creator (ORK admins see all drafts); managers and staff do not see it here. The range is at most 366 days. '
            . 'Any application key may call it; send a session token as well to see what that player may see.',
        tags: ['Kingdoms'],
        security: [[], ['orkKey' => []], ['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/KingdomId'),
            new OA\Parameter(name: 'from', in: 'query', required: true, description: 'First day, inclusive.', schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, pattern: '^[0-9]{4}-[0-9]{2}-[0-9]{2}$', example: '2026-12-01')),
            new OA\Parameter(name: 'to', in: 'query', required: true, description: 'Last day, inclusive; at most 366 days after `from`.', schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, pattern: '^[0-9]{4}-[0-9]{2}-[0-9]{2}$', example: '2026-12-31')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The entries.', content: new OA\JsonContent(ref: '#/components/schemas/CalendarEntryListEnvelope')),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'public',
            'ork-policy' => ['name' => 'public'],
            'ork-cost' => 1,
            'ork-person-level' => false,
            'ork-actor-adds' => 'draft events the caller created (ORK admins see all drafts), and officer-only and locals-only calendar items the caller may see',
            'ork-replaces' => ['KingdomProfile/GetKingdomCalendarFeed'],
        ]
    )]
    public function listKingdom(Request $request, Context $ctx): Result
    {
        $kingdomId = (int) $request->params['kingdom_id'];
        if ($ctx->domain(\ApiDataCalendar::class)->kingdom_name($kingdomId) === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Kingdom not found');
        }
        $q = $request->input['query'];
        [$from, $end] = $this->range((string) $q['from'], (string) $q['to']);

        return $this->feed($ctx, $kingdomId, $from, $end, null);
    }

    #[OA\Get(
        path: '/v2/parks/{park_id}/calendar',
        operationId: 'listParkCalendar',
        summary: 'List a park\'s calendar',
        description: 'Returns the park\'s calendar between `from` and `to` (both days included): its event occurrences, calendar items and recurring park '
            . 'days, soonest first. There is no separate park feed: this is the park\'s kingdom calendar filtered to the entries of this park. '
            . 'Officer-only and locals-only items are shown only to callers who may see them. A draft event is shown only to its creator (ORK admins see all drafts); managers and staff do not see it here. The range is at most 366 days. '
            . 'Any application key may call it; send a session token as well to see what that player may see.',
        tags: ['Parks'],
        security: [[], ['orkKey' => []], ['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/ParkId'),
            new OA\Parameter(name: 'from', in: 'query', required: true, description: 'First day, inclusive.', schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, pattern: '^[0-9]{4}-[0-9]{2}-[0-9]{2}$', example: '2026-12-01')),
            new OA\Parameter(name: 'to', in: 'query', required: true, description: 'Last day, inclusive; at most 366 days after `from`.', schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, pattern: '^[0-9]{4}-[0-9]{2}-[0-9]{2}$', example: '2026-12-31')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The entries.', content: new OA\JsonContent(ref: '#/components/schemas/CalendarEntryListEnvelope')),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'public',
            'ork-policy' => ['name' => 'public'],
            'ork-cost' => 1,
            'ork-person-level' => false,
            'ork-actor-adds' => 'draft events the caller created (ORK admins see all drafts), and officer-only and locals-only calendar items the caller may see',
        ]
    )]
    public function listPark(Request $request, Context $ctx): Result
    {
        $parkId = (int) $request->params['park_id'];
        $scope = $ctx->domain(\ApiFacts::class)->park_scope($parkId);
        if ($scope === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Park not found');
        }
        $q = $request->input['query'];
        [$from, $end] = $this->range((string) $q['from'], (string) $q['to']);

        return $this->feed($ctx, (int) $scope['kingdom_id'], $from, $end, $parkId);
    }

    /** Runs the kingdom feed as the caller, maps it, and (for a park) keeps that park's entries. */
    private function feed(Context $ctx, int $kingdomId, string $from, string $end, ?int $parkId): Result
    {
        $isAdmin = in_array(Tier::ADMIN, $ctx->tierFor(Subject::none()), true);
        // Dates are schema-validated (Y-m-d), the actor is the caller; nothing else reaches the legacy method.
        $feed = $ctx->domain(\KingdomProfile::class)->GetKingdomCalendarFeed($kingdomId, $from, $end, $ctx->actorId(), $isAdmin);

        $occurrenceIds = [];
        foreach ($feed as $f) {
            if (in_array($f['type'] ?? '', ['park-event', 'kingdom-event'], true)) {
                $occurrenceIds[] = (int) ($f['extendedProps']['detailId'] ?? 0);
            }
        }
        $details = $ctx->domain(\ApiDataCalendar::class)->occurrence_details($occurrenceIds);

        $entries = [];
        foreach ($feed as $f) {
            $e = $this->mapFeed($f, $kingdomId, $details);
            if ($e === null || ($parkId !== null && $e['park_id'] !== $parkId)) {
                continue;
            }
            $entries[] = $e;
        }
        usort($entries, static fn (array $a, array $b): int => [$a['start'], $a['kind'], $a['occurrence_id'], $a['calendar_item_id']]
            <=> [$b['start'], $b['kind'], $b['occurrence_id'], $b['calendar_item_id']]);

        return Result::collection($entries, 'CalendarEntry', null, null, ['count' => count($entries)]);
    }

    /**
     * @param array<string,mixed> $f one FullCalendar entry of the kingdom feed
     * @param array<int,array{event_end:string,kingdom_id:int,park_id:int}> $details
     * @return array<string,mixed>|null
     */
    private function mapFeed(array $f, int $kingdomId, array $details): ?array
    {
        $type = (string) ($f['type'] ?? '');
        $x = (array) ($f['extendedProps'] ?? []);
        $base = ['kind' => '', 'title' => (string) ($f['title'] ?? ''), 'start' => null, 'end' => null, 'all_day' => false, 'event_id' => null,
            'occurrence_id' => null, 'calendar_item_id' => null, 'kingdom_id' => null, 'park_id' => null, 'color' => null, 'is_draft' => false];
        if ($type === 'park-event' || $type === 'kingdom-event') {
            $did = (int) ($x['detailId'] ?? 0);
            $d = $details[$did] ?? null;
            return array_merge($base, [
                'kind' => 'event',
                'start' => $this->dt($f['start'] ?? null),
                'end' => $d !== null ? $this->dt($d['event_end']) : null,
                'event_id' => $this->id($x['eventId'] ?? 0),
                'occurrence_id' => $this->id($did),
                'kingdom_id' => $this->id($d['kingdom_id'] ?? 0),
                'park_id' => $this->id($d['park_id'] ?? 0),
                'is_draft' => (bool) ($x['isDraft'] ?? false),
            ]);
        }
        if ($type === 'calendar-item') {
            return array_merge($base, [
                'kind' => 'calendar_item',
                'start' => $this->dt($x['rawStart'] ?? null),
                'end' => $this->dt($x['rawEnd'] ?? null),
                'all_day' => (bool) ($f['allDay'] ?? false),
                'calendar_item_id' => $this->id($x['calendarItemId'] ?? 0),
                'kingdom_id' => $this->id($x['kingdomId'] ?? 0),
                'park_id' => $this->id($x['parkId'] ?? 0),
                'color' => (string) ($f['color'] ?? '#64748b'),
            ]);
        }
        if ($type === 'park-day') {
            $start = (string) ($f['start'] ?? '');
            $allDay = !str_contains($start, 'T');
            $parkId = preg_match('~Park/profile/(\d+)~', (string) ($f['url'] ?? ''), $m) === 1 ? (int) $m[1] : 0;
            return array_merge($base, [
                'kind' => 'park_day',
                'start' => $this->dt($allDay ? $start . ' 00:00:00' : $start),
                'all_day' => $allDay,
                'kingdom_id' => $this->id($kingdomId),
                'park_id' => $this->id($parkId),
            ]);
        }
        return null;
    }

    /**
     * @param array<string,mixed> $e one row of range_entries
     * @return array<string,mixed>
     */
    private function mapRange(array $e): array
    {
        $isItem = $e['kind'] === 'calendar_item';
        return [
            'kind' => (string) $e['kind'],
            'title' => (string) $e['title'],
            'start' => $this->dt($e['start']),
            'end' => $this->dt($e['end']),
            'all_day' => (bool) $e['all_day'],
            'event_id' => $this->id($e['event_id']),
            'occurrence_id' => $this->id($e['occurrence_id']),
            'calendar_item_id' => $this->id($e['calendar_item_id']),
            'kingdom_id' => $this->id($e['kingdom_id']),
            'park_id' => $this->id($e['park_id']),
            'color' => $isItem ? (string) $e['color'] : null,
            'is_draft' => false,
        ];
    }

    /**
     * Validates the pair (the schema already checked each is a real date) and returns [from, exclusive end] as Y-m-d.
     *
     * @return array{0:string,1:string}
     */
    private function range(string $from, string $to): array
    {
        $a = new \DateTimeImmutable($from . ' 00:00:00', new \DateTimeZone('UTC'));
        $b = new \DateTimeImmutable($to . ' 00:00:00', new \DateTimeZone('UTC'));
        $days = (int) $a->diff($b)->format('%r%a');
        if ($days < 0) {
            throw new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Invalid range', null, [
                ['field' => 'query.to', 'code' => 'range', 'message' => '`to` must not be before `from`.'],
            ]);
        }
        if ($days + 1 > self::MAX_DAYS) {
            throw new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Range too long', null, [
                ['field' => 'query.to', 'code' => 'range', 'message' => 'The range is at most ' . self::MAX_DAYS . ' days.'],
            ]);
        }
        return [$a->format('Y-m-d'), $b->modify('+1 day')->format('Y-m-d')];
    }

    /** 'Y-m-d H:i:s' or 'Y-m-dTH:i:s' to 'Y-m-dTH:i:s'; zero or empty to null (P2-31). */
    private function dt(mixed $v): ?string
    {
        $s = trim((string) $v);
        if ($s === '' || str_starts_with($s, '0000-00-00')) {
            return null;
        }
        return strlen($s) >= 19 ? str_replace(' ', 'T', substr($s, 0, 19)) : null;
    }

    private function id(mixed $v): ?int
    {
        $i = (int) $v;
        return $i > 0 ? $i : null;
    }

    private function text(mixed $v): ?string
    {
        $s = trim((string) $v);
        return $s === '' ? null : $s;
    }
}

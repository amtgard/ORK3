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
use Ork\Api\V2\Support\EventMapping as M;
use Ork\Api\V2\Support\EventPageData;
use Ork\Api\V2\Support\EventVisibility;

/**
 * Events family, part 3 (catalog section 7; task R-05.3): an occurrence's schedule, schedule copy sources and staff,
 * and the embeddable published schedule. The draft rule (P2-28) and the event/occurrence pair check (P2-04) run
 * through EventVisibility on the public routes; the copy-sources route's `event.cap` policy checks the pair itself.
 */
final class EventScheduleResource
{
    /** No LIMIT in the domain readers; production maxima are 47 schedule items and 19 staff per occurrence (P2-33). */
    private const MAX_ITEMS = 500;

    #[OA\Get(
        path: '/v2/events/{event_id}/occurrences/{occurrence_id}/schedule',
        operationId: 'listEventOccurrenceSchedule',
        summary: 'List an occurrence\'s schedule',
        description: 'Returns the schedule items of one occurrence, by start (at most 500; `meta.count` is the full number), '
            . 'each with its `etag` for the schedule writes. An occurrence that is not the event\'s, or of a draft event the '
            . 'caller may not manage, answers 404. No credentials are needed for a published event.',
        security: [[], ['orkKey' => []], ['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/EventId'), new OA\Parameter(ref: '#/components/parameters/OccurrenceId')],
        responses: [
            new OA\Response(response: 200, description: 'The schedule, by start.', content: new OA\JsonContent(ref: '#/components/schemas/EventScheduleItemListEnvelope')),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'public',
            'ork-policy' => ['name' => 'public'],
            'ork-cost' => 1,
            'ork-actor-adds' => 'the schedule of a draft event\'s occurrence for staff and managers who may see it',
        ]
    )]
    public function listSchedule(Request $request, Context $ctx): Result
    {
        $eventId = $request->params['event_id'];
        $occurrenceId = $request->params['occurrence_id'];
        EventVisibility::visibleOccurrence($ctx, $occurrenceId, $eventId);
        // GetSchedule: NESTED status; the occurrence id is (int)-cast into its SQL.
        $r = DomainResult::nested($ctx->domain(\EventPlanning::class)->GetSchedule(['EventCalendarDetailId' => $occurrenceId]))->orThrow();
        $items = array_map(M::scheduleItem(...), (array) ($r->payload()['ScheduleList'] ?? []));
        return Result::collection(array_slice($items, 0, self::MAX_ITEMS), 'EventScheduleItem', null, null, ['count' => count($items)]);
    }

    #[OA\Get(
        path: '/v2/events/{event_id}/occurrences/{occurrence_id}/schedule/copy-sources',
        operationId: 'listEventOccurrenceScheduleCopySources',
        summary: 'List schedules that can be copied into an occurrence',
        description: 'Returns the occurrences whose schedule may be copied into this one (at most 25): first the event\'s other '
            . 'occurrences with a schedule, newest first, then the latest past occurrence of each published event of the same '
            . 'kingdom or park. Only callers who may edit this occurrence\'s schedule (event officers, staff with the schedule '
            . 'flag, admins) may call it. An occurrence that is not this event\'s is 404, even for a caller who would be refused, and so is a draft event the caller may not see.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/EventId'), new OA\Parameter(ref: '#/components/parameters/OccurrenceId')],
        responses: [
            new OA\Response(response: 200, description: 'The copy sources.', content: new OA\JsonContent(ref: '#/components/schemas/EventScheduleCopySourceListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'events:write',
            'ork-policy' => ['name' => 'event.cap', 'event' => 'path.event_id', 'occurrence' => 'path.occurrence_id', 'cap' => 'schedule'],
            'ork-cost' => 1,
        ]
    )]
    public function listScheduleCopySources(Request $request, Context $ctx): Result
    {
        $eventId = $request->params['event_id'];
        // ListScheduleCopySources: NESTED status (['Status' => BadToken()] etc.); re-checks the schedule cap itself.
        $r = DomainResult::nested($ctx->domain(\EventPlanning::class)->ListScheduleCopySources([
            'Token' => $ctx->token(),
            'EventId' => $eventId,
            'EventCalendarDetailId' => $request->params['occurrence_id'],
        ]))->orThrow();
        $items = array_map(static fn (array $s): array => [
            'event_id' => (int) $s['EventId'],
            'occurrence_id' => (int) $s['EventCalendarDetailId'],
            'name' => (string) ($s['Name'] ?? ''),
            'start_date' => is_string($s['StartDate'] ?? null) && preg_match('/^\d{4}-(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])$/', $s['StartDate']) === 1 ? $s['StartDate'] : null,
            'item_count' => (int) ($s['ItemCount'] ?? 0),
            'same_event' => !empty($s['SameEvent']),
        ], (array) ($r->payload()['Sources'] ?? []));
        return Result::collection($items, 'EventScheduleCopySource');
    }

    #[OA\Get(
        path: '/v2/events/{event_id}/occurrences/{occurrence_id}/staff',
        operationId: 'listEventOccurrenceStaff',
        summary: 'List an occurrence\'s staff',
        description: 'Returns the staff of one occurrence, by role then persona (at most 500): role and persona for everyone; '
            . 'the capability flags for the event\'s officers and admins only. An occurrence that is not the event\'s, or of a '
            . 'draft event the caller may not manage, answers 404. No credentials are needed for a published event.',
        security: [[], ['orkKey' => []], ['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/EventId'), new OA\Parameter(ref: '#/components/parameters/OccurrenceId')],
        responses: [
            new OA\Response(response: 200, description: 'The staff.', content: new OA\JsonContent(ref: '#/components/schemas/EventStaffMemberListEnvelope')),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'public',
            'ork-policy' => ['name' => 'public'],
            'ork-cost' => 1,
            'ork-actor-adds' => 'staff of a draft event\'s occurrence for those who may see it, and the capability flags for officers of the event',
        ]
    )]
    public function listStaff(Request $request, Context $ctx): Result
    {
        $eventId = $request->params['event_id'];
        $occurrenceId = $request->params['occurrence_id'];
        EventVisibility::visibleOccurrence($ctx, $occurrenceId, $eventId);
        // The staff list has no public getter (fetchStaffList is private): it comes from the page bundle (P2-30).
        $staff = array_map(M::staff(...), (array) (EventPageData::get($ctx, $eventId, $occurrenceId)['StaffList'] ?? []));
        // Flags are `officer` against the EVENT (catalog section 7), not per person: every item's subject is the event.
        return Result::collection(
            array_slice($staff, 0, self::MAX_ITEMS),
            'EventStaffMember',
            null,
            static fn (): Subject => Subject::event($eventId),
            ['count' => count($staff)]
        );
    }

    #[OA\Get(
        path: '/v2/events/{event_id}/embed',
        operationId: 'getEventEmbed',
        summary: 'Get an event\'s schedule for embedding',
        description: 'Returns the published schedule of the event\'s next occurrence (the first starting no more than 7 days '
            . 'ago), for embedding on another site; any origin may read it without credentials. Draft events, and events with '
            . 'no such occurrence, answer 404 for everyone.',
        security: [[], ['orkKey' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/EventId')],
        responses: [
            new OA\Response(response: 200, description: 'The occurrence and its schedule.', content: new OA\JsonContent(ref: '#/components/schemas/EventEmbedEnvelope')),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 1, 'ork-cache' => 300]
    )]
    public function getEmbed(Request $request, Context $ctx): Result
    {
        $eventId = $request->params['event_id'];
        // GetPublishedScheduleEmbed: NESTED success; InvalidParameter (4) for an unknown event, a draft (it refuses
        // drafts itself, for every caller) or no occurrence: all three are 404 here.
        $r = DomainResult::nested($ctx->domain(\EventEmbed::class)->GetPublishedScheduleEmbed(['EventId' => $eventId]));
        if (!$r->isOk()) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Event not found');
        }
        $e = (array) $r->payload();
        return Result::ok([
            'event_id' => (int) $e['EventId'],
            'occurrence_id' => (int) $e['EventCalendarDetailId'],
            'name' => (string) ($e['Name'] ?? ''),
            'park_name' => M::text($e['ParkName'] ?? null),
            'start' => M::localDateTime($e['EventStart'] ?? null),
            'end' => M::localDateTime($e['EventEnd'] ?? null),
            'schedule' => array_map(M::scheduleItem(...), (array) ($e['ScheduleList'] ?? [])),
        ], 'EventEmbed', Subject::event($eventId));
    }
}

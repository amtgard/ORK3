<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\DomainResult;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\Kernel\Subject;
use Ork\Api\V2\Support\EventMapping as M;
use Ork\Api\V2\Support\EventScheduleInput as In;

/**
 * Events family, write side, part 5 (catalog section 7; Phase 3 W-11.2): the staff of an occurrence, added (or replaced) and removed.
 * Staff grants confer power over the occurrence (the flags below), so both writes leave a DangerAudit row exactly as the website's
 * event page does (P3-18); the audit is written by ApiDataEventSchedule on success only.
 *
 * Authorisation: `event.cap(create)` on the path occurrence, which is what the domain checks: event officers with create authority,
 * admins, and staff holding the `can_manage` flag. A `can_manage` staff member may therefore grant `can_manage` to others (website
 * parity, P3-33). The staff id in the delete path is proved to belong to the path occurrence by a fact reference with a parent
 * (`event_staff`), so an unknown or foreign id is 404 (the domain answers Success for a foreign row without removing it). A hidden draft
 * is 404 to a refused caller.
 *
 * Domain calls (P3-06 map). The family answers FLAT on error and NESTED on success; ApiDataEventSchedule::flat_standard() makes one flat
 * status: 0 ok, 4 -> 422, 5 -> 403 (no authority, or the player is a Legend), 1 -> 500. Domain request keys sent (P3-12), built key by key:
 *   AddEventStaff     Token, EventId, EventCalendarDetailId, StaffId (the player's existing entry on this occurrence, else 0), MundaneId, RoleName,
 *                     CanManage, CanAttendance, CanSchedule, CanFeast, LeadCategories (only when `lead_categories` is given)
 *   RemoveEventStaff  Token, EventId, EventCalendarDetailId, StaffId
 * DangerAudit (website shape, EventAjax::add_staff / remove_staff): `EventStaff::Add` or `EventStaff::Update` (the player already had an
 * entry), parameters {EventId, DetailId, MundaneId, RoleName, CanManage, CanAttendance, CanSchedule, CanFeast}, entity `Event` / the event id,
 * prior state the earlier entry, post state the new one; `EventStaff::Remove`, parameters {EventId, DetailId, StaffId}, prior state the
 * removed entry, only when it existed. The actor is the token's.
 */
final class EventStaffWriteResource
{
    private const OCCURRENCE_CREATE = ['name' => 'event.cap', 'event' => 'path.event_id', 'occurrence' => 'path.occurrence_id', 'cap' => 'create'];
    /** The staff entry's own occurrence, proved to be the path occurrence (an unknown or foreign staff id is 404). */
    private const STAFF_CREATE = [
        'name' => 'event.cap',
        'event' => 'path.event_id',
        'occurrence' => ['fact' => 'event_staff', 'id' => 'path.staff_id', 'field' => 'occurrence_id', 'parent' => 'path.occurrence_id'],
        'cap' => 'create',
    ];

    #[OA\Post(
        path: '/v2/events/{event_id}/occurrences/{occurrence_id}/staff',
        operationId: 'createEventOccurrenceStaff',
        summary: 'Add a staff member to an occurrence',
        description: 'Makes a player a staff member of the occurrence, with a role title (a free-text label shown with their name; it grants nothing) and the capabilities `can_manage`, `can_attendance`, '
            . '`can_schedule` and `can_feast` (all default false) and, optionally, the schedule categories they lead. A player who is already on '
            . 'the staff has their entry replaced by this one and the answer is 200 instead of 201 (an absent `lead_categories` keeps their '
            . 'categories). The capabilities confer real power over the occurrence, and staff with `can_manage` may grant `can_manage` too; each '
            . 'add or change is recorded in the ORK audit trail. The player must exist and cannot be a Legend (403). Needs create authority over '
            . 'the event: officers, admins and staff with `can_manage`. An occurrence that is not this event\'s, or belongs to a draft the caller '
            . 'may not see, is 404.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/EventId'), new OA\Parameter(ref: '#/components/parameters/OccurrenceId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/StaffInput')),
        responses: [
            new OA\Response(
                response: 201,
                description: 'The staff member was added.',
                headers: [new OA\Header(header: 'Location', description: 'Path of the staff entry.', schema: new OA\Schema(type: 'string'))],
                content: new OA\JsonContent(ref: '#/components/schemas/EventStaffMemberEnvelope')
            ),
            new OA\Response(response: 200, description: 'The player was already staff and their entry was replaced.', content: new OA\JsonContent(ref: '#/components/schemas/EventStaffMemberEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'events:write', 'ork-policy' => self::OCCURRENCE_CREATE, 'ork-cost' => 1, 'ork-replaces' => ['EventPlanning/AddEventStaff']]
    )]
    public function create(Request $request, Context $ctx): Result
    {
        $eventId = $request->params['event_id'];
        $occurrenceId = $request->params['occurrence_id'];
        $in = $request->input['body'];
        if ($ctx->playerScope((int) $in['player_id']) === null) {
            throw In::invalid('body.player_id', 'not_found', 'There is no player with this id.');
        }
        $known = \EventPlanning::ScheduleCategories();
        foreach ((array) ($in['lead_categories'] ?? []) as $i => $name) {
            if (!isset($known[(string) $name])) {
                throw In::invalid("body.lead_categories[$i]", 'enum', 'Not a schedule category; see the schedule categories reference list.');
            }
        }
        $r = $ctx->domain(\ApiDataEventSchedule::class)->add_staff($ctx->token(), $eventId, $occurrenceId, $in);
        $payload = DomainResult::flat($r)->orThrow()->payload();
        $staff = M::staff((array) ($payload['Staff'] ?? []));
        $subject = Subject::event($eventId);
        if (!empty($payload['PriorState'])) {
            return Result::ok($staff, 'EventStaffMember', $subject);
        }

        return Result::created($staff, 'EventStaffMember', "/api/v2/events/$eventId/occurrences/$occurrenceId/staff/{$staff['staff_id']}", $subject);
    }

    #[OA\Delete(
        path: '/v2/events/{event_id}/occurrences/{occurrence_id}/staff/{staff_id}',
        operationId: 'deleteEventOccurrenceStaff',
        summary: 'Remove a staff member from an occurrence',
        description: 'Removes the staff entry and, with it, the automatic leads the person held on schedule items through their lead categories '
            . '(those items get the other leads of the category, if any). The removal is recorded in the ORK audit trail. Needs create authority '
            . 'over the event: officers, admins and staff with `can_manage`. A staff id that is not on this occurrence, or an occurrence that is '
            . 'not this event\'s, or a draft the caller may not see, is 404.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/EventId'), new OA\Parameter(ref: '#/components/parameters/OccurrenceId'), new OA\Parameter(ref: '#/components/parameters/StaffId')],
        responses: [
            new OA\Response(response: 204, description: 'The staff member was removed.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'events:write', 'ork-policy' => self::STAFF_CREATE, 'ork-cost' => 1, 'ork-replaces' => ['EventPlanning/RemoveEventStaff']]
    )]
    public function delete(Request $request, Context $ctx): Result
    {
        DomainResult::flat($ctx->domain(\ApiDataEventSchedule::class)->remove_staff(
            $ctx->token(),
            $request->params['event_id'],
            $request->params['occurrence_id'],
            $request->params['staff_id']
        ))->orThrow();

        return Result::noContent();
    }
}

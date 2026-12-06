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
use Ork\Api\V2\Support\AttendanceMapping as M;
use Ork\Api\V2\Support\EventMapping;
use Ork\Api\V2\Support\EventVisibility;
use Ork\Api\V2\Support\WriteSupport;

/**
 * Attendance writes, part 2 (catalog section 9; task W-05.2): create and revoke a sign-in link, and sign in with a link.
 *
 * Link secrets. A link's token is a capability: whoever holds it may sign in. It is returned exactly once, as `link_token` in
 * the 201 of POST /attendance-links (private, no-store: a Bearer response), and it is accepted only in the path of the sign-in
 * route. It never appears in a Location header, an error, an audit row (the kernel audits ids only; a denial audit redacts the
 * path), a domain message or a log line, and these routes are never idempotency-stored (a stored response would keep the secret).
 * An unknown, malformed, expired or revoked link is the same generic 404 on the sign-in route, so a probe learns nothing.
 *
 * Statuses. POST: the policy is `any[org(scope), event.cap(attendance)]` over the validated body. An `any` answers the not-found of a branch
 * that does not apply, so a refused caller of the park or kingdom form gets 404 (as on GET /attendance-links, accepted in the catalog); a
 * refused caller of a published event gets 403, of a draft they may not see 404 (P3-04), and an occurrence that is not the event's is 404.
 * A body naming neither form, or half of one, reaches no branch: 404. DELETE: a link row is a
 * PARENTLESS fact (nothing in the path names its scope), so a refused caller gets 404 (CO-4).
 */
final class AttendanceLinksWriteResource
{
    /** The park or kingdom form, or the event form with its occurrence (the pair is proved by the policy: a mismatch is 404). */
    private const CREATE_POLICY = ['any' => [
        ['name' => 'org', 'type' => 'body.scope_type', 'id' => 'body.scope_id', 'role' => 'edit'],
        ['name' => 'event.cap', 'event' => 'body.event_id', 'occurrence' => 'body.occurrence_id', 'cap' => 'attendance'],
    ]];

    /**
     * As create, with the scope taken from the link row (child_scope('attendance_link')), never from the request. The read of the
     * parentless row makes every refusal a 404 (G-05, CO-4). An event link carries its occurrence (CL-P3A), so event.cap admits the
     * attendance staff of that occurrence, as Attendance::DeleteAttendanceLink does; staff of another occurrence are refused. A park or
     * kingdom link reads event 0 and occurrence 0, so the event branch never applies to it.
     */
    private const DELETE_POLICY = ['any' => [
        [
            'name' => 'org',
            'type' => ['fact' => 'attendance_link', 'id' => 'path.attendance_link_id', 'field' => 'scope_type'],
            'id' => ['fact' => 'attendance_link', 'id' => 'path.attendance_link_id', 'field' => 'scope_id'],
            'role' => 'edit',
        ],
        [
            'name' => 'event.cap',
            'event' => ['fact' => 'attendance_link', 'id' => 'path.attendance_link_id', 'field' => 'event_id'],
            'occurrence' => ['fact' => 'attendance_link', 'id' => 'path.attendance_link_id', 'field' => 'occurrence_id'],
            'cap' => 'attendance',
        ],
    ]];

    #[OA\Post(
        path: '/v2/attendance-links',
        operationId: 'createAttendanceLink',
        summary: 'Create a sign-in link for a park, kingdom or event',
        description: 'Creates a link players sign in with and returns it, including its secret as `link_token` (shown only here and in the '
            . 'list of active links; keep it private, it is never logged). An event owned by a player or a unit (an old record, with no kingdom or park) takes no attendance through the API: 409, manage it on the website. '
            . 'Give either `scope_type` with `scope_id` (a park or kingdom link that '
            . 'stays valid for `hours`, 3 by default) or `event_id` with `occurrence_id` (an event link that expires a day after the occurrence '
            . 'ends; it cannot be created more than a day before the event starts, nor after it ended). Credits above 10 are refused (422), not '
            . 'capped. Allowed for officers with edit authority over the park or kingdom, and for event officers with create authority and '
            . 'staff of that occurrence who hold the attendance flag; this is stricter than the website for event officers who only hold edit '
            . 'authority. A refused caller of the park or kingdom form gets 404, of a published event 403, and of a draft event they may not see 404 '
            . '(as does an occurrence that is not the event\'s); naming neither form, or half of one, is 404 from the policy. Not idempotency-stored: a retry after a lost response creates a second link, which you can revoke. The QR code carries your app\'s link with the token in it, or the website\'s own sign-in page for it, `index.php?Route=SignIn/index/{link_token}` on the ORK website.',
        security: [['orkKey' => [], 'bearer' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/AttendanceLinkInput')),
        responses: [
            new OA\Response(
                response: 201,
                description: 'The link was created.',
                headers: [new OA\Header(header: 'Location', description: 'Path of the active-links list of the link\'s scope (the secret is never in a header).', schema: new OA\Schema(type: 'string'))],
                content: new OA\JsonContent(ref: '#/components/schemas/AttendanceLinkEnvelope')
            ),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'attendance:write', 'ork-policy' => self::CREATE_POLICY, 'ork-cost' => 1, 'ork-replaces' => ['Attendance/CreateAttendanceLink']]
    )]
    public function create(Request $request, Context $ctx): Result
    {
        $in = $request->input['body'];
        // A pair travels together; the event form needs its occurrence (P3-13: the domain never checks the pair, the policy does).
        $scopeForm = WriteSupport::bothOrNeither($in, ['scope_type', 'scope_id']);
        $eventForm = WriteSupport::bothOrNeither($in, ['event_id', 'occurrence_id']);
        if ($scopeForm === $eventForm) {
            throw $scopeForm
                ? M::invalid('body.event_id', 'conflict', 'Give either scope_type with scope_id, or event_id with occurrence_id, not both.')
                : M::invalid('body.scope_type', 'required', 'Give scope_type with scope_id, or event_id with occurrence_id.');
        }
        if ($eventForm) {
            EventMapping::requireOrgOwned($ctx, (int) $in['event_id']); // a legacy player- or unit-owned event takes no link
        }
        $credits = (float) $in['credits'];
        M::requireCreditScale($credits);
        if ($eventForm && isset($in['hours'])) {
            throw M::invalid('body.hours', 'conflict', 'An event link expires a day after the occurrence ends; leave `hours` out.');
        }

        $req = [
            'Token' => $ctx->token(),
            'ParkId' => 0,
            'KingdomId' => 0,
            'EventId' => 0,
            'EventCalendarDetailId' => 0,
            'Credits' => $credits,
            'Hours' => (int) ($in['hours'] ?? 3),
            'Online' => ($in['online'] ?? false) === true ? 1 : 0,
        ];
        if ($eventForm) {
            $req['EventId'] = (int) $in['event_id'];
            $req['EventCalendarDetailId'] = (int) $in['occurrence_id'];
            $subject = Subject::event($req['EventId']);
            $where = '?event_id=' . $req['EventId'] . '&occurrence_id=' . $req['EventCalendarDetailId'];
        } elseif ($in['scope_type'] === 'park') {
            $req['ParkId'] = (int) $in['scope_id'];
            $subject = Subject::park($req['ParkId']);
            $where = '?scope_type=park&scope_id=' . $req['ParkId'];
        } else {
            $req['KingdomId'] = (int) $in['scope_id'];
            $subject = Subject::kingdom($req['KingdomId']);
            $where = '?scope_type=kingdom&scope_id=' . $req['KingdomId'];
        }

        // Attendance::CreateAttendanceLink: FLAT status, `Detail` = [Token, ExpiresAt, LinkId]. It re-checks the caller's authority
        // with the token; its own refusals (check-in window not open, event already ended) are 422 with their fixed text. Credits above
        // 10 never reach it: the schema refuses them (the domain would cap silently).
        $created = DomainResult::flat($ctx->domain(\Attendance::class)->CreateAttendanceLink($req))->orThrow();
        $linkId = (int) ((array) $created->detail())['LinkId'];
        // Read back through a bound query, never from the domain's own array: the same shape the list presents.
        $row = $ctx->domain(\ApiDataAttendance::class)->link_row($linkId);
        if ($row === null) {
            throw new Problem(500, ErrorCodes::INTERNAL_ERROR, 'Internal error');
        }

        return Result::created(M::link($row), 'AttendanceLink', '/api/v2/attendance-links' . $where, $subject);
    }

    #[OA\Delete(
        path: '/v2/attendance-links/{attendance_link_id}',
        operationId: 'deleteAttendanceLink',
        summary: 'Revoke a sign-in link',
        description: 'Revokes the link: from now on it signs nobody in and disappears from the list of active links. Revoking is idempotent: a '
            . 'link that is already revoked answers 204 again, and the first revocation (when and by whom) is kept. Allowed for officers with '
            . 'edit authority over the link\'s park, kingdom or event, for event officers with create authority, and for staff of the link\'s '
            . 'event occurrence who hold the attendance flag. Anyone else (staff of another occurrence included), and an unknown link, gets 404.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/AttendanceLinkId')],
        responses: [
            new OA\Response(response: 204, description: 'The link is revoked.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'attendance:write', 'ork-policy' => self::DELETE_POLICY, 'ork-cost' => 1, 'ork-replaces' => ['Attendance/DeleteAttendanceLink']]
    )]
    public function delete(Request $request, Context $ctx): Result
    {
        $id = $request->params['attendance_link_id'];
        $row = $ctx->domain(\ApiDataAttendance::class)->link_row($id);
        if ($row === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Link not found');
        }
        // DeleteAttendanceLink overwrites revoked_at and revoked_by on every call: a repeat must not replace the first revocation.
        if ($row['RevokedAt'] === null) {
            // FLAT status; it re-checks the caller's authority with the token.
            DomainResult::flat($ctx->domain(\Attendance::class)->DeleteAttendanceLink(['Token' => $ctx->token(), 'LinkId' => $id]))->orThrow();
        }

        return Result::noContent();
    }

    #[OA\Post(
        path: '/v2/attendance-links/by-token/{link_token}/sign-ins',
        operationId: 'createAttendanceLinkSignIn',
        summary: 'Sign me in through an attendance link',
        description: 'Records the signed-in player\'s own attendance through the link and returns the sign-in. A link to an event owned by a player or a unit (an old record) is refused with 409, even if it was made earlier: manage that event on the website. The link decides the scope, '
            . 'date and credits. The date of an event link\'s sign-in is the day its occurrence starts, which can be tomorrow: an event link '
            . 'opens a day before the event, and a sign-in then is dated the event day, as on the website. A park or kingdom link\'s sign-in is '
            . 'dated today in the ORK\'s local time zone (America/Chicago), the date the website records. The caller chooses only the class, which must be '
            . 'an active one. Possession of the token is what authorises this, the player is always the caller, and a Legend cannot sign in '
            . '(403). A link that is unknown, expired or revoked answers 404; signing in twice for the same link scope (the same event '
            . 'occurrence, or the same park and day) is 409, and the first sign-in\'s class is changed with PATCH /me/attendance/{attendance_id}. '
            . 'One player\'s sign-ins run one at a time: while another is in progress this answers 503 `busy`; retry. '
            . 'The token is never returned.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/LinkToken')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/SignInInput')),
        responses: [
            new OA\Response(
                response: 201,
                description: 'The sign-in was recorded.',
                headers: [new OA\Header(header: 'Location', description: 'Path of the caller\'s attendance list.', schema: new OA\Schema(type: 'string'))],
                content: new OA\JsonContent(ref: '#/components/schemas/AttendanceEntryEnvelope')
            ),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'attendance:write', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 1, 'ork-replaces' => ['Attendance/UseAttendanceLink']]
    )]
    public function signIn(Request $request, Context $ctx): Result
    {
        $actor = $ctx->actorId();
        $token = (string) $request->params['link_token'];
        $classId = (int) $request->input['body']['class_id'];

        // Clocks (CL-P3A): unlike the rest of W-05, which compares dates with the database clock (UTC), a link sign-in is dated by the
        // domain on the PHP clock (America/Chicago): UseAttendanceLink takes no date, and GetExistingSignin, the duplicate pre-check below,
        // uses the same clock, so the two always agree with each other and with the website. Checking the duplicate on the database clock
        // instead would disagree with the insert for the hours each evening when the UTC date is already tomorrow.
        // The generic 404 for every link that is unknown, malformed, expired or revoked (before anything else about the caller is said).
        $info = M::linkInfo($ctx, $token);
        // A link to a legacy player- or unit-owned event is refused even when it was made before that rule existed.
        EventMapping::requireOrgOwned($ctx, (int) ($info['EventId'] ?? 0));
        M::requireActiveClass($ctx, $classId);

        // H-13 F-5: the duplicate check and the domain's own check-then-insert run under the player's sign-in lock, so two
        // simultaneous sign-ins (with different classes, which the unique key allows) cannot both pass.
        $locked = $ctx->domain(\ApiDataAttendance::class)->under_signin_lock($actor, static function () use ($ctx, $actor, $info, $token, $classId): DomainResult {
            // Already signed in for this link's scope (the domain's own duplicate check says the same, in text that is dropped): 409.
            if (is_array($ctx->domain(\Attendance::class)->GetExistingSignin($actor, $info))) {
                throw new Problem(409, ErrorCodes::CONFLICT, 'Conflict', 'You have already signed in for this link.');
            }
            try {
                // Attendance::UseAttendanceLink: FLAT status, the new id in `Detail`. The player is the token's actor, never a request value.
                return DomainResult::flat($ctx->domain(\Attendance::class)->UseAttendanceLink([
                    'Token' => $ctx->token(),
                    'LinkToken' => $token,
                    'ClassId' => $classId,
                ]))->orThrow();
            } catch (Problem $e) {
                // The link and the class were just checked, so a 422 now is the link expiring or the duplicate check racing: a state conflict.
                if ($e->status === 422) {
                    throw new Problem(409, ErrorCodes::CONFLICT, 'Conflict', 'The sign-in could not be recorded: you may already be signed in, or the link just expired.');
                }
                throw $e;
            }
        });
        if ($locked['busy']) {
            throw new Problem(503, ErrorCodes::BUSY, 'Busy', 'Another sign-in of yours is in progress; retry shortly.', [], ['Retry-After' => '2']);
        }
        $created = $locked['result'];

        $row = $ctx->domain(\ApiDataAttendance::class)->attendance_row((int) $created->detail());
        if ($row === null) {
            throw new Problem(500, ErrorCodes::INTERNAL_ERROR, 'Internal error');
        }
        $eventId = (int) ($row['EventId'] ?? 0);
        $entry = M::entry($row, $eventId > 0 && EventVisibility::canView($ctx, $eventId));

        return Result::created($entry, 'AttendanceEntry', "/api/v2/players/$actor/attendance", Subject::player($actor));
    }
}

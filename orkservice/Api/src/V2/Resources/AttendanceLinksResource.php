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

/**
 * Attendance reads, part 3 (catalog section 9; task R-10.3): the active sign-in links of a park, kingdom or event, what
 * a link is for by its token, and the caller's own existing sign-in for a link.
 *
 * Link secrets (P2-38): the list route is the only place a secret is emitted, as `link_token` (authenticated tier: the route's policy admits only managers, and the route is
 * never cached). The by-token routes take the secret in the path and never put it, or any domain text, in a body or a
 * problem: every link that is unknown, expired or revoked answers the same generic 404, so a probe learns nothing.
 */
final class AttendanceLinksResource
{
    #[OA\Get(
        path: '/v2/attendance-links',
        operationId: 'listAttendanceLinks',
        summary: 'List the active attendance links of a park, kingdom or event',
        description: 'Returns the unexpired, unrevoked sign-in links (at most 20, latest expiry first) of one park, kingdom or event: '
            . 'pass `scope_type` with `scope_id` for a park or kingdom, or `event_id` for an event (never both). Event staff who hold the '
            . 'attendance flag must also pass the `occurrence_id` they hold it on. Each link\'s secret is `link_token`, shown to '
            . 'callers the route admits (managers and attendance staff); the response is never cached.',
        tags: ['Attendance'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(name: 'scope_type', in: 'query', required: false, description: 'Whether `scope_id` is a park or a kingdom. Give both or neither.', schema: new OA\Schema(type: 'string', enum: ['park', 'kingdom'], example: 'park')),
            new OA\Parameter(name: 'scope_id', in: 'query', required: false, description: 'Id of that park or kingdom.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 7)),
            new OA\Parameter(name: 'event_id', in: 'query', required: false, description: 'List the links of this event instead.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 12)),
            new OA\Parameter(name: 'occurrence_id', in: 'query', required: false, description: 'With `event_id`: the occurrence the caller is staff of. It must belong to the event.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 31)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The active links.', content: new OA\JsonContent(ref: '#/components/schemas/AttendanceLinkListEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'attendance:write',
            'ork-policy' => ['any' => [
                ['name' => 'org', 'type' => 'query.scope_type', 'id' => 'query.scope_id', 'role' => 'edit'],
                ['name' => 'event.cap', 'event' => 'query.event_id', 'occurrence' => 'query.occurrence_id', 'cap' => 'attendance'],
            ]],
            'ork-cost' => 1,
            'ork-replaces' => ['Attendance/GetAttendanceLinks'],
        ]
    )]
    public function list(Request $request, Context $ctx): Result
    {
        $q = $request->input['query'];
        $hasEvent = isset($q['event_id']);
        $hasScope = isset($q['scope_type']) || isset($q['scope_id']);
        if ($hasEvent === $hasScope || (isset($q['scope_type']) !== isset($q['scope_id'])) || (!$hasEvent && isset($q['occurrence_id']))) {
            $field = $hasEvent && $hasScope ? 'query.event_id' : ($hasScope ? 'query.scope_id' : 'query.event_id');
            throw new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Validation failed', null, [['field' => $field, 'message' => 'Give either event_id (with an optional occurrence_id) or scope_type with scope_id.']]);
        }

        $req = ['Token' => $ctx->token(), 'ParkId' => 0, 'KingdomId' => 0, 'EventId' => 0, 'EventCalendarDetailId' => 0];
        if ($hasEvent) {
            $eventId = (int) $q['event_id'];
            $occ = (int) ($q['occurrence_id'] ?? 0);
            if ($occ > 0) {
                // The policy already refused a mismatched pair for its allowing branch; the handler pair-checks too (P2-04).
                $scope = $ctx->domain(\ApiFacts::class)->occurrence_scope($occ);
                if ($scope === null || $scope['event_id'] !== $eventId) {
                    throw new Problem(404, ErrorCodes::NOT_FOUND, 'Occurrence not found');
                }
            }
            $req['EventId'] = $eventId;
            $req['EventCalendarDetailId'] = $occ;
            $subject = Subject::event($eventId);
        } elseif ($q['scope_type'] === 'park') {
            $req['ParkId'] = (int) $q['scope_id'];
            $subject = Subject::park($req['ParkId']);
        } else {
            $req['KingdomId'] = (int) $q['scope_id'];
            $subject = Subject::kingdom($req['KingdomId']);
        }

        // Attendance::GetAttendanceLinks: FLAT status, the links in `Detail`; it re-checks the caller's authority with the token.
        $r = DomainResult::flat($ctx->domain(\Attendance::class)->GetAttendanceLinks($req))->orThrow();
        $items = [];
        foreach ((array) $r->detail() as $l) {
            $items[] = [
                'attendance_link_id' => (int) $l['LinkId'],
                'link_token' => M::text($l['Token'] ?? null),
                'credits' => (float) ($l['Credits'] ?? 0),
                'expires_at' => self::utc($l['ExpiresAt'] ?? null),
                'park_id' => M::id($l['ParkId'] ?? null),
                'park_name' => M::text($l['ParkName'] ?? null),
                'online' => (int) ($l['Online'] ?? 0) === 1,
            ];
        }

        return Result::collection($items, 'AttendanceLink', null, static fn (): Subject => $subject, ['count' => count($items)]);
    }

    #[OA\Get(
        path: '/v2/attendance-links/by-token/{link_token}',
        operationId: 'getAttendanceLinkByToken',
        summary: 'Get what an attendance link is for',
        description: 'Returns where a sign-in link signs players in (park, kingdom or event), its credits and expiry, so a sign-in page '
            . 'can show them before the player signs in. Possession of the token is the authorization; the token is never returned. '
            . 'A link that is unknown, expired or revoked answers 404.',
        tags: ['Attendance'],
        security: [['orkKey' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/LinkToken')],
        responses: [
            new OA\Response(response: 200, description: 'The link\'s purpose.', content: new OA\JsonContent(ref: '#/components/schemas/AttendanceLinkInfoEnvelope')),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'link_token', 'token' => 'path.link_token'], 'ork-cost' => 1, 'ork-replaces' => ['Attendance/GetAttendanceLinkInfo']]
    )]
    public function byToken(Request $request, Context $ctx): Result
    {
        $info = $this->info($ctx, (string) $request->params['link_token']);
        $scopeType = (string) $info['ScopeType'];
        $subject = match ($scopeType) {
            'event' => Subject::event((int) $info['EventId']),
            'park' => Subject::park((int) $info['ParkId']),
            default => Subject::kingdom((int) $info['KingdomId']),
        };

        return Result::ok([
            'attendance_link_id' => (int) $info['LinkId'],
            'scope_type' => in_array($scopeType, ['park', 'kingdom', 'event'], true) ? $scopeType : 'park',
            'park_id' => M::id($info['ParkId'] ?? null),
            'kingdom_id' => M::id($info['KingdomId'] ?? null),
            'event_id' => M::id($info['EventId'] ?? null),
            'event_name' => M::text($info['EventName'] ?? null),
            'occurrence_id' => M::id($info['EventCalendarDetailId'] ?? null),
            'credits' => (float) ($info['Credits'] ?? 0),
            'expires_at' => self::utc($info['ExpiresAt'] ?? null),
            'online' => (int) ($info['Online'] ?? 0) === 1,
        ], 'AttendanceLinkInfo', $subject);
    }

    #[OA\Get(
        path: '/v2/attendance-links/by-token/{link_token}/sign-ins/me',
        operationId: 'getMyAttendanceLinkSignIn',
        summary: 'Get my existing sign-in for an attendance link',
        description: 'Tells the caller whether they already signed in for the scope of the link (the same event occurrence, or the same '
            . 'park today), and with which class, so a sign-in page can offer to change the class. It looks up the caller only, never '
            . 'another player. The token is never returned; a link that is unknown, expired or revoked answers 404.',
        tags: ['Attendance'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/LinkToken')],
        responses: [
            new OA\Response(response: 200, description: 'The caller\'s sign-in, or `signed_in` false.', content: new OA\JsonContent(ref: '#/components/schemas/AttendanceExistingSigninEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'attendance:read', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 1, 'ork-replaces' => ['Attendance/GetExistingSignin']]
    )]
    public function mySignIn(Request $request, Context $ctx): Result
    {
        $actor = $ctx->actorId();
        $info = $this->info($ctx, (string) $request->params['link_token']);
        // Attendance::GetExistingSignin($mundane_id, $link_info) trusts its id: it is always the actor, never a request value (P2-38).
        $found = $ctx->domain(\Attendance::class)->GetExistingSignin($actor, $info);

        return Result::ok([
            'signed_in' => is_array($found),
            'attendance_id' => is_array($found) ? M::id($found['AttendanceId'] ?? null) : null,
            'class_id' => is_array($found) ? M::id($found['ClassId'] ?? null) : null,
            'class_name' => is_array($found) ? M::text($found['ClassName'] ?? null) : null,
        ], 'AttendanceExistingSignin', Subject::player($actor));
    }

    /**
     * The domain's link info for a token. Attendance::GetAttendanceLinkInfo answers FLAT status 4 for an unknown, malformed,
     * expired or revoked link, with text that names which; every one of them is the same generic 404 here, and no domain
     * text is read.
     *
     * @return array<string,mixed>
     */
    private function info(Context $ctx, string $token): array
    {
        $raw = $ctx->domain(\Attendance::class)->GetAttendanceLinkInfo(['LinkToken' => $token]);
        $status = is_array($raw) ? (int) ($raw['Status'] ?? 1) : 1;
        if ($status === 4) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Link not found');
        }
        if ($status !== 0 || !is_array($raw['Detail'] ?? null)) {
            throw new Problem(500, ErrorCodes::INTERNAL_ERROR, 'Internal error');
        }

        return $raw['Detail'];
    }

    /** A stored UTC `Y-m-d H:i:s` as RFC 3339 UTC; a zero or unparseable value is null (P2-31). */
    private static function utc(mixed $v): ?string
    {
        if (!is_string($v) || preg_match('/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2}:\d{2})/', $v, $m) !== 1 || $m[1] < '1000-01-01') {
            return null;
        }

        return $m[1] . 'T' . $m[2] . 'Z';
    }
}

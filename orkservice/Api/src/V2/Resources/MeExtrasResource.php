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
use Ork\Api\V2\Support\EventVisibility;
use Ork\Api\V2\Support\Values;

/**
 * The signed-in player's notifications, upcoming RSVPs and dues notice (catalog section 2, R-22.1). Every row is the
 * caller's own: the actor is always the Principal's, never an input. Nothing here writes; reading a notification
 * never marks it read (that is POST /me/notifications/read).
 */
final class MeExtrasResource
{
    private const DEFAULT_LIMIT = 50;
    /** Hard cap on /me/rsvps. Event::GetUpcomingRsvps has no LIMIT; the production maximum is 8 upcoming RSVPs for one player. */
    private const MAX_RSVPS = 200;

    #[OA\Get(
        path: '/v2/me/notifications',
        operationId: 'listMyNotifications',
        summary: 'List my notifications',
        description: 'Returns the signed-in player\'s notifications that have not been dismissed, newest first, one page at a time. '
            . '`meta.unread` is the number of unread notifications in total, not only on this page. Reading never marks a notification '
            . 'read: use `POST /v2/me/notifications/read` for that. Pages are stable: notifications arriving while a client pages '
            . 'through never repeat or shift a row. Dismissed notifications are never counted. There is no route to mark a single notification read: mark them all read, or dismiss one.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/Limit'), new OA\Parameter(ref: '#/components/parameters/Cursor')],
        responses: [
            new OA\Response(response: 200, description: 'One page of notifications.', content: new OA\JsonContent(ref: '#/components/schemas/NotificationListEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'account',
            'ork-policy' => ['name' => 'authenticated'],
            'ork-cost' => 1,
            'ork-list-meta' => ['unread' => ['type' => 'integer', 'description' => 'Unread, non-dismissed notifications in total, across all pages.', 'example' => 3]],
        ]
    )]
    public function listNotifications(Request $request, Context $ctx): Result
    {
        $actor = $ctx->actorId();
        $query = $request->input['query'];
        $limit = (int) ($query['limit'] ?? self::DEFAULT_LIMIT);
        $filters = ['player_id' => $actor];
        $after = null;
        if (isset($query['cursor'])) {
            $pos = Cursor::decode((string) $query['cursor'], 'listMyNotifications', $filters);
            if (!is_int($pos['id'] ?? null) || $pos['id'] < 1) {
                throw new Problem(400, ErrorCodes::INVALID_CURSOR, 'Invalid cursor', 'Malformed cursor.');
            }
            $after = $pos['id'];
        }

        // Pure reads only: neither the page query nor Notification::CountUnread writes (never MarkAllRead).
        $page = $ctx->domain(\ApiDataNotifications::class)->notifications_page($actor, $limit, $after);
        $unread = (int) $ctx->domain(\Notification::class)->CountUnread($actor);
        $next = $page['next'] === null ? null : Cursor::encode(['id' => $page['next']], 'listMyNotifications', $filters);

        $subject = Subject::player($actor);
        return Result::collection(
            array_map(self::mapNotification(...), $page['rows']),
            'Notification',
            $next,
            static fn (): Subject => $subject,
            ['unread' => $unread]
        );
    }

    #[OA\Get(
        path: '/v2/me/rsvps',
        operationId: 'listMyRsvps',
        summary: 'List my upcoming RSVPs',
        description: 'Returns the occurrences the signed-in player has RSVPed to that have not ended yet, soonest first (at most 200; '
            . '`meta.truncated` says when the list was cut). An RSVP to a draft event is listed only while the player may still see '
            . 'that draft (its creator, its managers and staff, admins); otherwise it is left out, as the event itself answers 404.',
        security: [['orkKey' => [], 'bearer' => []]],
        responses: [
            new OA\Response(response: 200, description: 'The upcoming RSVPs.', content: new OA\JsonContent(ref: '#/components/schemas/UpcomingRsvpListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'account',
            'ork-policy' => ['name' => 'authenticated'],
            'ork-cost' => 1,
            'ork-list-meta' => ['truncated' => ['type' => 'boolean', 'description' => 'True when more RSVPs existed than the 200-row cap returned.', 'example' => false]],
            'ork-replaces' => ['Event/GetUpcomingRsvps'],
        ]
    )]
    public function listRsvps(Request $request, Context $ctx): Result
    {
        $actor = $ctx->actorId();
        $res = DomainResult::nested($ctx->domain(\Event::class)->GetUpcomingRsvps(['MundaneId' => $actor]))->orThrow();
        $rows = $res->payload()['UpcomingRsvps'] ?? [];

        // The domain lists drafts too (it has no draft filter). Keep only events the caller may see (P2-28).
        $items = [];
        foreach ($rows as $r) {
            $eventId = Values::id($r['EventId'] ?? null);
            $occurrenceId = Values::id($r['EventCalendarDetailId'] ?? null);
            if ($eventId === null || $occurrenceId === null || !EventVisibility::canView($ctx, $eventId)) {
                continue;
            }
            $items[] = [
                'occurrence_id' => $occurrenceId,
                'event_id' => $eventId,
                'event_name' => (string) ($r['EventName'] ?? ''),
                'start' => Values::dateTime($r['EventStart'] ?? null),
                'end' => Values::dateTime($r['EventEnd'] ?? null),
            ];
        }
        $truncated = count($items) > self::MAX_RSVPS;
        $subject = Subject::player($actor);
        return Result::collection(
            array_slice($items, 0, self::MAX_RSVPS),
            'UpcomingRsvp',
            null,
            static fn (): Subject => $subject,
            ['count' => min(count($items), self::MAX_RSVPS), 'truncated' => $truncated]
        );
    }

    #[OA\Get(
        path: '/v2/me/dues-notice',
        operationId: 'getMyDuesNotice',
        summary: 'Get my dues notice',
        description: 'Returns the dues notice the website shows the signed-in player in its banner: `expiring` in the 30 days before the '
            . 'furthest non-revoked dues-until date, `lapsed` in the 30 days after it, and `none` for lifetime members, players with no '
            . 'dues on file and dates outside that window. It reads the player\'s own dues only and never writes.',
        security: [['orkKey' => [], 'bearer' => []]],
        responses: [
            new OA\Response(response: 200, description: 'The dues notice.', content: new OA\JsonContent(ref: '#/components/schemas/DuesNoticeEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'account', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 1]
    )]
    public function getDuesNotice(Request $request, Context $ctx): Result
    {
        $actor = $ctx->actorId();
        $standing = $ctx->domain(\Player::class)->GetDuesStanding($actor);
        $forLife = (int) ($standing['DuesForLife'] ?? 0) === 1;
        $until = Values::date($standing['DuesUntil'] ?? null);
        $notice = \DuesNotice::classify($until ?? '', $forLife);

        return Result::ok([
            'state' => $notice['State'] ?? 'none',
            'days' => $notice === null ? null : (int) $notice['Days'],
            'dues_until' => $until,
            'for_life' => $forLife,
            'message' => $notice === null ? null : \DuesNotice::message($notice),
        ], 'DuesNotice', Subject::player($actor));
    }

    /** @param array<string,mixed> $r */
    private static function mapNotification(array $r): array
    {
        $readAt = Values::dateTime($r['read_at'] ?? null);
        return [
            'notification_id' => (int) $r['notification_id'],
            'type' => (string) $r['type'],
            'message' => (string) $r['message'],
            'link' => Values::text($r['link'] ?? null),
            'read' => $readAt !== null,
            'read_at' => $readAt,
            'created_at' => Values::dateTime($r['created_at'] ?? null),
        ];
    }
}

<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\DomainResult;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;

/**
 * The signed-in player's notification writes (W-25.1, catalog section 2). Each route acts on the caller's own
 * notifications only: the actor is the Principal's, never an input, and `Notification::*` takes that actor (P3-10), so the
 * route's static policy is the whole authorization. The two collection routes use policy `authenticated`; the one-row
 * route uses `self` over the parentless `notification` fact, so another player's notification id (or an unknown one) is 404
 * (CO-4) and nothing changes.
 *
 * Domain calls (P3-06): `Notification::MarkAllRead`, `Dismiss`, `DismissAll` return void, so they go through
 * `ApiDataNotifications::mark_all_read`, `dismiss_one`, `dismiss_all` (flat: 0 ok, -1 not found -> 404). Every route is 204:
 * the writes are naturally idempotent (no Idempotency-Key, catalog), and there is nothing to return, so no mapper moved (P3-14).
 *
 * Dismiss-all only sets `dismissed_at` on the caller's own rows, exactly what the website's bell menu does without asking, so
 * it does not need `?confirm=true` (P3-17 lists the mass-destructive routes and this is not one).
 */
final class MeNotificationsWriteResource
{
    private const ROW_POLICY = [
        'name' => 'self',
        'player' => ['fact' => 'notification', 'id' => 'path.notification_id', 'field' => 'player_id'],
    ];

    #[OA\Post(
        path: '/v2/me/notifications/read',
        operationId: 'markMyNotificationsRead',
        summary: 'Mark all my notifications read',
        description: 'Marks every unread notification of the signed-in player read. Notifications that are already read keep their original read time, and dismissed ones are left alone. '
            . 'Reading a notification through `GET /v2/me/notifications` never does this. Calling it again changes nothing. Nobody else\'s notifications are touched.',
        security: [['orkKey' => [], 'bearer' => []]],
        responses: [
            new OA\Response(response: 204, description: 'All of the player\'s notifications are read.'),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'account', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 1]
    )]
    public function markRead(Request $request, Context $ctx): Result
    {
        DomainResult::flat($ctx->domain(\ApiDataNotifications::class)->mark_all_read($ctx->actorId()))->orThrow();
        return Result::noContent();
    }

    #[OA\Delete(
        path: '/v2/me/notifications/{notification_id}',
        operationId: 'deleteMyNotification',
        summary: 'Dismiss one of my notifications',
        description: 'Dismisses one notification of the signed-in player: it no longer appears in the list. Dismissing one that is already dismissed succeeds. '
            . 'A notification id that belongs to another player, or does not exist, is 404 and nothing changes.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/NotificationId')],
        responses: [
            new OA\Response(response: 204, description: 'The notification is dismissed.'),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'account', 'ork-policy' => self::ROW_POLICY, 'ork-cost' => 1]
    )]
    public function dismissOne(Request $request, Context $ctx): Result
    {
        DomainResult::flat($ctx->domain(\ApiDataNotifications::class)->dismiss_one($ctx->actorId(), $request->params['notification_id']))->orThrow();
        return Result::noContent();
    }

    #[OA\Delete(
        path: '/v2/me/notifications',
        operationId: 'deleteMyNotifications',
        summary: 'Dismiss all my notifications',
        description: 'Dismisses every notification of the signed-in player that is not dismissed yet, read or unread, as the website\'s "clear all" does. '
            . 'Only the caller\'s own notifications change, and nothing is erased from anyone else\'s list. Calling it with nothing to dismiss succeeds. Unlike other bulk deletes it needs no `?confirm=true`: it dismisses only the caller\'s own notifications, and they can be read again on the website.',
        security: [['orkKey' => [], 'bearer' => []]],
        responses: [
            new OA\Response(response: 204, description: 'Every notification of the player is dismissed.'),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'account', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 1]
    )]
    public function dismissAll(Request $request, Context $ctx): Result
    {
        DomainResult::flat($ctx->domain(\ApiDataNotifications::class)->dismiss_all($ctx->actorId()))->orThrow();
        return Result::noContent();
    }
}

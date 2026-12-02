<?php

declare(strict_types=1);

namespace Ork\Api\V2\Support;

use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;

/**
 * What the media write resources share (W-14, catalog section 12): the five entities, the edit authority of each, and
 * the helpers that read the entity out of the path and say what is on file after a write.
 *
 * Authority (catalog section 12, P3-37): heraldry and the player image use the entity's edit authority; banners use
 * the same except for events, where the domain's `canEditBanner` also admits event staff with `can_manage`, so the
 * policy is `any[event(edit), event.cap(manage)]`. A hidden draft event answers 404 to a refused caller through the
 * `event(...)` and `event.cap` policies (P3-04). The domain checks each of these again; the stricter wins (item 17).
 */
final class MediaWriteSupport
{
    /** Entity keys in the order the routes are published: the path parameter of each is `<key>_id`. */
    public const ENTITIES = ['player', 'park', 'kingdom', 'unit', 'event'];

    /** The player's edit authority: the player, or an officer over the player's home park or kingdom. */
    private const PLAYER_EDIT = ['any' => [
        ['name' => 'self', 'player' => 'path.player_id'],
        ['name' => 'player.officer', 'player' => 'path.player_id', 'role' => 'edit'],
    ]];

    /** Edit authority per entity for heraldry and the player image. Units use `create`, as every unit write (catalog 12). */
    public const EDIT = [
        'player' => self::PLAYER_EDIT,
        'park' => ['name' => 'park', 'id' => 'path.park_id', 'role' => 'edit'],
        'kingdom' => ['name' => 'kingdom', 'id' => 'path.kingdom_id', 'role' => 'edit'],
        'unit' => ['name' => 'unit', 'id' => 'path.unit_id', 'role' => 'create'],
        'event' => ['name' => 'event', 'id' => 'path.event_id', 'role' => 'edit'],
    ];

    /** Edit authority per entity for banners: as EDIT, and an event's staff with the `manage` capability (P3-37d). */
    public const BANNER_EDIT = [
        'player' => self::PLAYER_EDIT,
        'park' => ['name' => 'park', 'id' => 'path.park_id', 'role' => 'edit'],
        'kingdom' => ['name' => 'kingdom', 'id' => 'path.kingdom_id', 'role' => 'edit'],
        'unit' => ['name' => 'unit', 'id' => 'path.unit_id', 'role' => 'create'],
        'event' => ['any' => [
            ['name' => 'event', 'id' => 'path.event_id', 'role' => 'edit'],
            ['name' => 'event.cap', 'event' => 'path.event_id', 'cap' => 'manage'],
        ]],
    ];

    /** The `Type` the Banner domain expects. */
    private const TYPES = ['player' => 'Player', 'park' => 'Park', 'kingdom' => 'Kingdom', 'unit' => 'Unit', 'event' => 'Event'];

    /** @return array{0: string, 1: int} the entity key and id the router filled in; 404 when none (a route without one cannot reach a handler) */
    public static function target(Request $request, string $prefix = ''): array
    {
        foreach (self::ENTITIES as $entity) {
            $name = $prefix . $entity . '_id';
            if (isset($request->params[$name])) {
                $id = Values::id($request->params[$name]);
                if ($id !== null) {
                    return [$entity, $id];
                }
            }
        }
        throw new Problem(404, ErrorCodes::NOT_FOUND, 'Not found');
    }

    public static function type(string $entity): string
    {
        return self::TYPES[$entity];
    }

    /** The media columns of the row, fresh; 404 when the row is gone. */
    public static function state(Context $ctx, string $entity, int $id): array
    {
        $state = $ctx->domain(\ApiDataMedia::class)->media_state($entity, $id);
        if ($state === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Not found');
        }

        return $state;
    }

    /** The `Banner` response of a state row (`ApiDataMedia::media_state`). @return array<string,bool|int> */
    public static function banner(array $state): array
    {
        return [
            'has_banner' => $state['has_banner'],
            'show_logo' => $state['banner_show_logo'],
            'vignette' => $state['banner_vignette'],
            'offset_x' => $state['banner_offset_x'],
            'offset_y' => $state['banner_offset_y'],
        ];
    }

    /**
     * The optional banner settings of a multipart upload, as the domain wants them: `show_logo` and `vignette` are `true` or
     * `false` text, `offset_x` and `offset_y` whole numbers 0 to 100. A setting not sent takes the default a freshly removed
     * banner has (logo on, vignette on, centred), so a PUT is the same whatever banner it replaces. Any other value is 422.
     *
     * @param array<string,string> $fields `UploadReader::read(...)['fields']`
     * @return array{show_logo: bool, vignette: bool, offset_x: int, offset_y: int}
     */
    public static function bannerFields(array $fields): array
    {
        $out = ['show_logo' => true, 'vignette' => true, 'offset_x' => 50, 'offset_y' => 50];
        $errors = [];
        foreach (['show_logo', 'vignette'] as $name) {
            if (!isset($fields[$name])) {
                continue;
            }
            if ($fields[$name] === 'true' || $fields[$name] === 'false') {
                $out[$name] = $fields[$name] === 'true';
            } else {
                $errors[] = ['field' => 'body.' . $name, 'code' => 'invalid', 'message' => 'Send `true` or `false`.'];
            }
        }
        foreach (['offset_x', 'offset_y'] as $name) {
            if (!isset($fields[$name])) {
                continue;
            }
            if (preg_match('/^(100|[1-9]?[0-9])$/D', $fields[$name]) === 1) {
                $out[$name] = (int) $fields[$name];
            } else {
                $errors[] = ['field' => 'body.' . $name, 'code' => 'invalid', 'message' => 'Send a whole number from 0 to 100.'];
            }
        }
        if ($errors !== []) {
            throw new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Validation failed', count($errors) . ' field' . (count($errors) === 1 ? '' : 's') . ' failed validation.', $errors);
        }

        return $out;
    }

    /** 409 for a retired park: the domain refuses a banner change on one (`SetBanner`, `UpdateBannerConfig`). */
    public static function refuseRetiredPark(string $entity, array $state): void
    {
        if ($entity === 'park' && !$state['active']) {
            throw new Problem(409, ErrorCodes::CONFLICT, 'Conflict', 'This park is retired. Restore the park before changing its banner.');
        }
    }

    /**
     * The checks every media write makes before it reads or changes anything (wave 3B review I-1, minor 3).
     *
     * A player's media of ANOTHER player follows the same rule as W-01's profile PATCH: an ORK admin's record is changed only by an
     * ORK admin (`PlayerWriteGuard::refuseAdminTarget`), and a player who holds authority the actor does not hold or cover (a
     * kingdom grant, a Monarch seat) is refused by the lenient `ApiDataPlayerModeration::authority_covered`. Both are 403, with nothing
     * changed. Writing your own media is never refused here. A retired unit is 409 (restore it first), as every unit write (W-09).
     *
     * @throws Problem 403|409
     */
    public static function guard(Context $ctx, string $entity, int $id): void
    {
        if ($entity === 'player') {
            $actor = $ctx->actorId();
            if ($actor !== $id) {
                PlayerWriteGuard::refuseAdminTarget($ctx, $id);
                if (!$ctx->domain(\ApiDataPlayerModeration::class)->authority_covered($actor, $id)) {
                    throw new Problem(403, ErrorCodes::FORBIDDEN, 'Forbidden', 'This player holds authority you do not hold or cover, so only someone who does (or an ORK admin) may change their media.');
                }
            }
        } elseif ($entity === 'unit' && !self::state($ctx, 'unit', $id)['active']) {
            throw new Problem(409, ErrorCodes::CONFLICT, 'Conflict', 'This unit is retired. Restore the unit before changing its media.');
        }
    }
}

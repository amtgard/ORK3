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
}

<?php

declare(strict_types=1);

namespace Ork\Api\V2\Support;

use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;

/**
 * What the media write resources share (catalog section 12): the five entities, the edit authority of each, and
 * the helpers that read the entity out of the path and say what is on file after a write.
 *
 * Authority (catalog section 12): heraldry and the player image use the entity's edit authority; banners use
 * the same except for events, where the domain's `canEditBanner` also admits event staff with `can_manage`, so the
 * policy is `any[event(edit), event.cap(manage)]`. A hidden draft event answers 404 to a refused caller through the
 * `event(...)` and `event.cap` policies. The domain checks each of these again; the stricter wins (item 17).
 */
final class MediaWriteSupport
{
    /** The player's edit authority: the player, or an officer over the player's home park or kingdom. */
    private const PLAYER = ['any' => [
        ['name' => 'self', 'player' => 'path.owner_id'],
        ['name' => 'player.officer', 'player' => 'path.owner_id', 'role' => 'edit'],
    ]];

    private const PARK = ['name' => 'park', 'id' => 'path.owner_id', 'role' => 'edit'];
    private const KINGDOM = ['name' => 'kingdom', 'id' => 'path.owner_id', 'role' => 'edit'];
    /** Units use `create`, as every unit write (catalog 12). */
    private const UNIT = ['name' => 'unit', 'id' => 'path.owner_id', 'role' => 'create'];
    private const EVENT = ['name' => 'event', 'id' => 'path.owner_id', 'role' => 'edit'];

    /** Edit authority for heraldry, by the type in the path. */
    public const EDIT = ['by' => 'path.owner_type', 'when' => [
        'player' => self::PLAYER, 'park' => self::PARK, 'kingdom' => self::KINGDOM, 'unit' => self::UNIT, 'event' => self::EVENT,
    ]];

    /** Edit authority for banners: as EDIT, and an event's staff with the `manage` capability. */
    public const BANNER_EDIT = ['by' => 'path.owner_type', 'when' => [
        'player' => self::PLAYER, 'park' => self::PARK, 'kingdom' => self::KINGDOM, 'unit' => self::UNIT,
        'event' => ['any' => [self::EVENT, ['name' => 'event.cap', 'event' => 'path.owner_id', 'cap' => 'manage']]],
    ]];

    /** The same authority in words, for the route descriptions (they end a sentence that starts "Allowed for"). */
    public const WHO = self::WHO_OWNERS . 'an event: officers with edit authority over it.' . self::DRAFT;
    public const BANNER_WHO = self::WHO_OWNERS . 'an event: officers with edit authority over it and staff who can manage it.' . self::DRAFT . ' A retired park is refused (409).';

    private const WHO_OWNERS = ' a player: the player, an officer with edit authority over their home park or kingdom, or an ORK admin acting through a secret key with `admin:write` '
        . '(a Legend\'s record is refused, 403); a park, kingdom or principality: officers with edit authority over it; a unit: officers with create authority over it '
        . '(a retired unit is refused, 409); ';
    private const DRAFT = ' A draft event the caller may not see answers 404.';

    /** The `Type` the Banner domain expects. */
    private const TYPES = ['player' => 'Player', 'park' => 'Park', 'kingdom' => 'Kingdom', 'unit' => 'Unit', 'event' => 'Event'];

    /** @return array{0: string, 1: int} the entity type and id named in the path (the Router admits only the types of `owner_type`) */
    public static function target(Request $request): array
    {
        return [(string) $request->params['owner_type'], (int) $request->params['owner_id']];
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
     * The checks every media write makes before it reads or changes anything.
     *
     * A player's media of ANOTHER player follows the same rule as W-01's profile PATCH: an ORK admin's record is changed only by an
     * ORK admin (`PlayerWriteGuard::refuseAdminTarget`), and a player who holds authority the actor does not hold or cover (a
     * kingdom grant, a Monarch seat) is refused by the lenient `ApiDataPlayerModeration::authority_covered`. Both are 403, with nothing
     * changed. Writing your own media is never refused here. A retired unit is 409 (restore it first), as every unit write.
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

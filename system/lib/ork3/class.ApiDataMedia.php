<?php

/**
 * Heraldry, banner and player-image writes for API v2 (W-14; orkservice/Api/src/V2/Resources/Media*WriteResource.php).
 *
 * Bound readers and the two file removers P3-37(c) names:
 *   - `media_state` is the read-back after every media write: it reads the row fresh, never a GhettoCache'd getter (P3-14),
 *     and answers whether the heraldry flag AND its file are present (the domain answers Success when nothing was stored);
 *   - `remove_player_heraldry_files` and `remove_player_image_files` delete what the legacy removers leave behind
 *     (both delete only `.jpg`, so an uploaded PNG would stay on disk and keep answering GET .../heraldry);
 *   - `merge_banner_settings` is PATCH's read-merge-write (P3-11): `Banner::UpdateBannerConfig` turns a missing key into
 *     0 or 50, so the wrapper sends the whole merged set.
 *
 * Wrapper methods answer the standard flat shape `['Status' => int, 'Error' => string, 'Detail' => mixed]` (0 ok,
 * -1 not found, 3 conflict, 4 invalid, 5 not authorized), so the handler unwraps them with `DomainResult::flat`.
 * Every domain request is built key by key (P3-12). No fetch-by-URL key ever carries a value: the legacy `*Url`
 * request keys are sent as '' by the handlers. New SQL: literals, DB_PREFIX and bound parameters only (gate 5).
 */
class ApiDataMedia extends Ork3
{
    /** Entity key => [heraldry dir constant, banner dir constant, zero-padded id width]. Widths match the legacy writers. */
    private const FILES = [
        'player' => ['DIR_PLAYER_HERALDRY', 'DIR_PLAYER_BANNER', 6],
        'park' => ['DIR_PARK_HERALDRY', 'DIR_PARK_BANNER', 5],
        'kingdom' => ['DIR_KINGDOM_HERALDRY', 'DIR_KINGDOM_BANNER', 4],
        'unit' => ['DIR_UNIT_HERALDRY', 'DIR_UNIT_BANNER', 5],
        'event' => ['DIR_EVENT_HERALDRY', 'DIR_EVENT_BANNER', 5],
    ];

    public function __construct()
    {
        parent::__construct();
    }

    /**
     * The media columns of one entity, read fresh, or null when there is no such row.
     *
     * `heraldry_stored` is true only when the flag is set and a file is on disk; `has_banner` is the column;
     * `has_image` is the player's photo flag (false for other entities); `active` is the park's active state
     * (true for every other entity, which has no such gate).
     *
     * @return array{has_heraldry: bool, heraldry_stored: bool, has_banner: bool, banner_show_logo: bool,
     *               banner_vignette: bool, banner_offset_x: int, banner_offset_y: int, has_image: bool, active: bool}|null
     */
    public function media_state(string $entity, int $id): ?array
    {
        $sql = $this->state_sql($entity);
        if ($sql === '' || $id < 1) {
            return null;
        }
        $this->db->Clear();
        $this->db->eid = $id;
        $rs = $this->db->DataSet($sql);
        $this->check($rs, 'state');
        if (!$rs || !$rs->Next()) {
            return null;
        }
        $r = $rs->CurrentFieldSet();
        $flag = (int)$r['has_heraldry'] === 1;

        return [
            'has_heraldry' => $flag,
            'heraldry_stored' => $flag && $this->file_for($entity, $id, 0) !== null,
            'has_banner' => (int)$r['has_banner'] === 1,
            'banner_show_logo' => (int)$r['banner_show_logo'] === 1,
            'banner_vignette' => (int)$r['banner_vignette'] === 1,
            'banner_offset_x' => (int)$r['banner_offset_x'],
            'banner_offset_y' => (int)$r['banner_offset_y'],
            'has_image' => $entity === 'player' && (int)$r['has_image'] === 1,
            'active' => ($entity !== 'park' && $entity !== 'unit') || trim((string)$r['active']) === 'Active',
        ];
    }

    /**
     * Removes an entity's heraldry through the domain and then cleans up what the legacy remover leaves: the player remover deletes only
     * the `.jpg`, so a player's `.png` is deleted here after the domain succeeds (P3-37c). One call per remove, the handler orchestrates nothing.
     * Domain keys: `Token` and `MundaneId` | `ParkId` | `KingdomId` | `UnitId` | `EventId`. Flat result.
     */
    public function remove_heraldry(string $entity, int $id, string $token): array
    {
        $keys = ['Token' => $token];
        $r = match ($entity) {
            'player' => (new \Player())->RemoveHeraldry($keys + ['MundaneId' => $id]),
            'park' => (new \Heraldry())->RemoveParkHeraldry($keys + ['ParkId' => $id]),
            'kingdom' => (new \Heraldry())->RemoveKingdomHeraldry($keys + ['KingdomId' => $id]),
            'unit' => (new \Heraldry())->RemoveUnitHeraldry($keys + ['UnitId' => $id]),
            'event' => (new \Heraldry())->RemoveEventHeraldry($keys + ['EventId' => $id]),
            default => ['Status' => -1, 'Error' => 'Not found', 'Detail' => ''],
        };
        if ($entity === 'player' && (int)($r['Status'] ?? 1) === 0) {
            $this->remove_player_heraldry_files($id);
        }

        return $r;
    }

    /** Removes a player's photo through `Player::RemoveImage` (keys `Token`, `MundaneId`), then deletes the files it leaves (`.png`). Flat result. */
    public function remove_player_image(int $player_id, string $token): array
    {
        $r = $this->server_fault((new \Player())->RemoveImage(['Token' => $token, 'MundaneId' => $player_id]));
        if ((int)($r['Status'] ?? 1) === 0) {
            $this->remove_player_image_files($player_id);
        }

        return $r;
    }

    /** Deletes a player's heraldry files of both formats. `Heraldry::RemovePlayerHeraldry` deletes only `.jpg`. */
    public function remove_player_heraldry_files(int $player_id): void
    {
        if ($player_id < 1) {
            return;
        }
        $base = DIR_PLAYER_HERALDRY . sprintf('%06d', $player_id);
        foreach (['.jpg', '.png'] as $ext) {
            if (is_file($base . $ext)) {
                @unlink($base . $ext);
            }
        }
    }

    /** Deletes a player's photo files of both formats. `Player::RemoveImage` deletes only `.jpg`. */
    public function remove_player_image_files(int $player_id): void
    {
        if ($player_id < 1) {
            return;
        }
        $base = DIR_PLAYER_IMAGE . sprintf('%06d', $player_id);
        foreach (['.jpg', '.png'] as $ext) {
            if (is_file($base . $ext)) {
                @unlink($base . $ext);
            }
        }
    }

    /**
     * PATCH of banner settings: reads the current settings, overlays the keys that were sent and writes the whole set
     * through `Banner::UpdateBannerConfig` (which would otherwise turn a missing key into 0 or 50).
     * A banner must exist and a park must be active (409 otherwise, after the domain's own authority check). `$changes` holds any of show_logo (bool), vignette (bool), offset_x and
     * offset_y (int 0..100).
     *
     * @param array<string,bool|int> $changes
     */
    public function merge_banner_settings(string $entity, int $id, array $changes, string $token): array
    {
        $type = $this->banner_type($entity);
        $s = $this->media_state($entity, $id);
        if ($type === '' || $s === null) {
            return ['Status' => -1, 'Error' => 'Not found', 'Detail' => ''];
        }
        $merged = [
            'show_logo' => (bool)($changes['show_logo'] ?? $s['banner_show_logo']),
            'vignette' => (bool)($changes['vignette'] ?? $s['banner_vignette']),
            'offset_x' => (int)($changes['offset_x'] ?? $s['banner_offset_x']),
            'offset_y' => (int)($changes['offset_y'] ?? $s['banner_offset_y']),
        ];

        // The domain checks authority first and only then refuses a missing banner or a retired park (both as 4), so a caller it
        // refuses is 403 whatever the row's state; once it has answered, those two refusals are state conflicts (3 -> 409).
        $r = (new \Banner())->UpdateBannerConfig([
            'Token' => $token,
            'Type' => $type,
            'Id' => $id,
            'ShowLogo' => $merged['show_logo'] ? 1 : 0,
            'Vignette' => $merged['vignette'] ? 1 : 0,
            'OffsetX' => $merged['offset_x'],
            'OffsetY' => $merged['offset_y'],
        ]);
        $r = $this->server_fault($r);
        if ((int)($r['Status'] ?? 1) === 4 && (!$s['has_banner'] || ($entity === 'park' && !$s['active']))) {
            return ['Status' => 3, 'Error' => 'Conflict', 'Detail' => ($entity === 'park' && !$s['active'])
                ? 'This park is retired. Restore the park before changing its banner.'
                : 'There is no banner to change. Upload one first.'];
        }

        return $r;
    }

    /**
     * `Banner::CopyBanner`, with the refusals it answers Success to: the source must have a banner (409), the target
     * park must not be retired (409, as `SetBanner`), and a copy onto itself is 422. Authority on both ends is the
     * domain's own check (the route's policy covers the target).
     */
    public function copy_banner(string $entity, int $source_id, int $target_id, string $token): array
    {
        $type = $this->banner_type($entity);
        $source = $this->media_state($entity, $source_id);
        $target = $this->media_state($entity, $target_id);
        if ($type === '' || $source === null || $target === null) {
            return ['Status' => -1, 'Error' => 'Not found', 'Detail' => ''];
        }
        if ($source_id === $target_id) {
            return ['Status' => 4, 'Error' => 'Invalid', 'Detail' => 'The source and the target are the same.'];
        }
        if (!$source['has_banner']) {
            return ['Status' => 3, 'Error' => 'Conflict', 'Detail' => 'The source has no banner to copy.'];
        }
        if ($entity === 'park' && !$target['active']) {
            return ['Status' => 3, 'Error' => 'Conflict', 'Detail' => 'This park is retired. Restore the park before changing its banner.'];
        }
        $r = (new \Banner())->CopyBanner(['Token' => $token, 'Type' => $type, 'SourceId' => $source_id, 'TargetId' => $target_id]);
        if ((int)($r['Status'] ?? 1) !== 0) {
            return $this->server_fault($r);
        }
        // CopyBanner answers Success even when no file could be copied, and deletes the target's file first: the flag
        // and the target's file are the proof. A miss is a server fault, not a state conflict.
        $after = $this->media_state($entity, $target_id);
        if ($after === null || !$after['has_banner'] || $this->file_for($entity, $target_id, 1) === null) {
            return ['Status' => 1, 'Error' => 'Internal', 'Detail' => 'The banner could not be copied.'];
        }

        return $r;
    }

    /**
     * The domain's ProcessingError (3) means it could not write: a server fault, not a state conflict. The kernel maps 3 to 409,
     * so the wrapper answers 1 (-> 500). Wrapper-made conflicts (no banner, retired park) are built after this and stay 3.
     */
    public function server_fault(array $r): array
    {
        if ((int)($r['Status'] ?? 1) === 3) {
            $r['Status'] = 1;
        }

        return $r;
    }

    private function banner_type(string $entity): string
    {
        return ['player' => 'Player', 'park' => 'Park', 'kingdom' => 'Kingdom', 'unit' => 'Unit', 'event' => 'Event'][$entity] ?? '';
    }

    /** The heraldry file (`.png` first, as the URL resolver does) or the banner file; null when none is on disk. */
    private function file_for(string $entity, int $id, int $banner): ?string
    {
        if (!isset(self::FILES[$entity])) {
            return null;
        }
        [$heraldryDir, $bannerDir, $pad] = self::FILES[$entity];
        $base = constant($banner === 1 ? $bannerDir : $heraldryDir) . sprintf('%0' . $pad . 'd', $id);
        foreach (['.png', '.jpg'] as $ext) {
            if (is_file($base . $ext)) {
                return $base . $ext;
            }
        }

        return null;
    }

    private function state_sql(string $entity): string
    {
        if ($entity === 'player') {
            return 'SELECT has_heraldry, has_banner, banner_show_logo, banner_vignette, banner_offset_x, banner_offset_y, has_image, \'Active\' AS active'
                . ' FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = :eid';
        }
        if ($entity === 'park') {
            return 'SELECT has_heraldry, has_banner, banner_show_logo, banner_vignette, banner_offset_x, banner_offset_y, 0 AS has_image, active'
                . ' FROM ' . DB_PREFIX . 'park WHERE park_id = :eid';
        }
        if ($entity === 'kingdom') {
            return 'SELECT has_heraldry, has_banner, banner_show_logo, banner_vignette, banner_offset_x, banner_offset_y, 0 AS has_image, \'Active\' AS active'
                . ' FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = :eid';
        }
        if ($entity === 'unit') {
            return 'SELECT has_heraldry, has_banner, banner_show_logo, banner_vignette, banner_offset_x, banner_offset_y, 0 AS has_image, active'
                . ' FROM ' . DB_PREFIX . 'unit WHERE unit_id = :eid';
        }
        if ($entity === 'event') {
            return 'SELECT has_heraldry, has_banner, banner_show_logo, banner_vignette, banner_offset_x, banner_offset_y, 0 AS has_image, \'Active\' AS active'
                . ' FROM ' . DB_PREFIX . 'event WHERE event_id = :eid';
        }

        return '';
    }

    private function check(mixed $rs, string $what): void
    {
        $err = is_object($rs) && isset($rs->__ERROR[0]) ? $rs->__ERROR[0] : null;
        if (is_array($err) && ($err[1] ?? '00000') !== '00000') {
            throw new \RuntimeException('ApiDataMedia::' . $what . ' failed: SQLSTATE ' . $err[1]);
        }
    }
}

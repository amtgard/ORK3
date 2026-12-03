<?php

declare(strict_types=1);

/**
 * W-14 (media writes) fixture: two kingdoms, parks, units, events and players, and the actors the media policies
 * distinguish. Everything is created through ApiFactsFixture and removed by cleanup(), together with the media files
 * and the danger_audit rows the domain writes for these ids (every count is scoped to fixture ids: parallel
 * worktrees share the sandbox database, and the asset directories belong to this worktree only).
 *
 * Each entity has a primary row (`player`, `park`, `kingdom`, `unit`, `event`) and a second one (`player2`, ...) for
 * the banner-copy routes, plus rows of the other tenant (`kingdomB`, `parkB`, ...):
 *
 *   parkEdit      park A and A2 edit            kingdomEdit   kingdom A and A2 edit (kingdom A2 is a second kingdom)
 *   unitOwner     both units, create            eventEdit     both events, edit
 *   eventStaff    staff of the event's occurrence with can_manage, no grant
 *   foreign       kingdom B create              stranger      homed at park A, no grant
 *   admin         the global-admin grant only   legend        a Legend homed at park A
 */
final class W14WriteFixture
{
    public ApiFactsFixture $fx;
    public int $kA;
    public int $kA2;
    public int $kB;
    public int $parkA;
    public int $parkA2;
    public int $parkB;
    public int $player;
    public int $player2;
    public int $playerB;
    public int $parkEdit;
    public int $kingdomEdit;
    public int $unitOwner;
    public int $eventEdit;
    public int $eventStaff;
    public int $foreign;
    public int $stranger;
    public int $admin;
    public int $legend;
    public int $unit;
    public int $unit2;
    public int $unitB;
    public int $event;
    public int $event2;
    public int $eventB;
    public int $draft;
    public int $draftOwner;
    /** @var list<int> */
    private array $players = [];
    /** @var list<string> directories this fixture created, removed again when empty */
    private array $madeDirs = [];

    public function __construct(private readonly PDO $pdo)
    {
        $this->fx = new ApiFactsFixture($pdo);
        $tag = bin2hex(random_bytes(3));
        $this->kA = $this->fx->insert('kingdom', ['name' => "W14-A$tag", 'abbreviation' => 'WA', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->kA2 = $this->fx->insert('kingdom', ['name' => "W14-A2$tag", 'abbreviation' => 'W2', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->kB = $this->fx->insert('kingdom', ['name' => "W14-B$tag", 'abbreviation' => 'WB', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->parkA = $this->fx->insert('park', ['kingdom_id' => $this->kA, 'name' => "W14parkA$tag", 'abbreviation' => 'PA', 'active' => 'Active']);
        $this->parkA2 = $this->fx->insert('park', ['kingdom_id' => $this->kA, 'name' => "W14parkA2$tag", 'abbreviation' => 'P2', 'active' => 'Active']);
        $this->parkB = $this->fx->insert('park', ['kingdom_id' => $this->kB, 'name' => "W14parkB$tag", 'abbreviation' => 'PB', 'active' => 'Active']);

        $this->player = $this->person($this->kA, $this->parkA);
        $this->player2 = $this->person($this->kA, $this->parkA);
        $this->playerB = $this->person($this->kB, $this->parkB);
        $this->parkEdit = $this->person($this->kA, $this->parkA);
        $this->kingdomEdit = $this->person($this->kA, $this->parkA);
        $this->unitOwner = $this->person($this->kA, $this->parkA);
        $this->eventEdit = $this->person($this->kA, $this->parkA);
        $this->eventStaff = $this->person($this->kA, $this->parkA);
        $this->foreign = $this->person($this->kB, $this->parkB);
        $this->stranger = $this->person($this->kA, $this->parkA);
        $this->admin = $this->person($this->kB, $this->parkB);
        $this->legend = $this->person($this->kA, $this->parkA, ['is_legend' => 1]);
        $this->draftOwner = $this->person($this->kA, $this->parkA);

        $this->unit = $this->fx->insert('unit', ['type' => 'Company', 'name' => "W14u1$tag", 'description' => '', 'history' => '', 'url' => '']);
        $this->unit2 = $this->fx->insert('unit', ['type' => 'Company', 'name' => "W14u2$tag", 'description' => '', 'history' => '', 'url' => '']);
        $this->unitB = $this->fx->insert('unit', ['type' => 'Company', 'name' => "W14uB$tag", 'description' => '', 'history' => '', 'url' => '']);
        $this->event = $this->makeEvent("W14e1$tag", $this->kA, $this->parkA, 'published');
        $this->event2 = $this->makeEvent("W14e2$tag", $this->kA, $this->parkA, 'published');
        $this->eventB = $this->makeEvent("W14eB$tag", $this->kB, $this->parkB, 'published');
        $this->draft = $this->makeEvent("W14draft$tag", $this->kA, $this->parkA, 'draft', $this->draftOwner);

        $detail = $this->fx->insert('event_calendardetail', [
            'event_id' => $this->event, 'current' => 1, 'price' => 0, 'event_start' => '2030-06-01 10:00:00', 'event_end' => '2030-06-01 18:00:00',
            'description' => '', 'url' => '', 'url_name' => '', 'address' => '', 'province' => '', 'postal_code' => '', 'city' => '', 'country' => '',
            'map_url' => '', 'map_url_name' => '', 'google_geocode' => '', 'location' => '', 'latitude' => 0, 'longitude' => 0, 'at_park_id' => null,
        ]);
        $this->fx->insert('event_staff', [
            'event_calendardetail_id' => $detail, 'mundane_id' => $this->eventStaff, 'role_name' => 'Marshal',
            'can_manage' => 1, 'can_attendance' => 0, 'can_schedule' => 0, 'can_feast' => 0,
        ]);

        foreach ([$this->parkA, $this->parkA2] as $p) {
            $this->grant($this->parkEdit, ['park_id' => $p], 'edit');
        }
        foreach ([$this->kA, $this->kA2] as $k) {
            $this->grant($this->kingdomEdit, ['kingdom_id' => $k], 'edit');
        }
        foreach ([$this->unit, $this->unit2] as $u) {
            $this->grant($this->unitOwner, ['unit_id' => $u], 'create');
        }
        foreach ([$this->event, $this->event2] as $e) {
            $this->grant($this->eventEdit, ['event_id' => $e], 'edit');
        }
        $this->grant($this->foreign, ['kingdom_id' => $this->kB], 'create');
        $this->grant($this->admin, [], 'admin');

        foreach ($this->mediaDirs() as $dir) {
            if (!is_dir($dir) && @mkdir($dir, 0775, true)) {
                $this->madeDirs[] = $dir;
            }
        }
    }

    /** A fixture player (active, not a Legend unless overridden). */
    public function person(int $kingdomId, int $parkId, array $overrides = []): int
    {
        $id = $this->fx->player($overrides + ['kingdom_id' => $kingdomId, 'park_id' => $parkId, 'is_legend' => 0, 'waivered' => 0,
            'has_heraldry' => 0, 'has_image' => 0, 'has_banner' => 0, 'banner_show_logo' => 1, 'banner_vignette' => 1, 'banner_offset_x' => 50, 'banner_offset_y' => 50]);
        $this->players[] = $id;
        return $id;
    }

    public function grant(int $who, array $scope, string $role): int
    {
        return $this->fx->insert('authorization', array_merge(
            ['mundane_id' => $who, 'park_id' => 0, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => $role],
            $scope
        ));
    }

    private function makeEvent(string $name, int $kingdom, int $park, string $status, ?int $creator = null): int
    {
        return $this->fx->insert('event', [
            'kingdom_id' => $kingdom, 'park_id' => $park, 'mundane_id' => $creator ?? $this->player, 'unit_id' => 0, 'name' => $name, 'status' => $status,
        ]);
    }

    /** The primary id of an entity, or the second one (`$which` = 2) of the same tenant. */
    public function id(string $entity, int $which = 1): int
    {
        return match ($entity) {
            'player' => $which === 1 ? $this->player : $this->player2,
            'park' => $which === 1 ? $this->parkA : $this->parkA2,
            'kingdom' => $which === 1 ? $this->kA : $this->kA2,
            'unit' => $which === 1 ? $this->unit : $this->unit2,
            'event' => $which === 1 ? $this->event : $this->event2,
        };
    }

    /** The id of the other tenant's row of an entity. */
    public function other(string $entity): int
    {
        return match ($entity) {
            'player' => $this->playerB,
            'park' => $this->parkB,
            'kingdom' => $this->kB,
            'unit' => $this->unitB,
            'event' => $this->eventB,
        };
    }

    /** An actor who holds the entity's edit authority (the actor the happy path uses). */
    public function editor(string $entity): int
    {
        return match ($entity) {
            'player' => $this->parkEdit,
            'park' => $this->parkEdit,
            'kingdom' => $this->kingdomEdit,
            'unit' => $this->unitOwner,
            'event' => $this->eventEdit,
        };
    }

    /** The `ork_*` table and key of an entity. @return array{0: string, 1: string} */
    public static function table(string $entity): array
    {
        return match ($entity) {
            'player' => ['mundane', 'mundane_id'],
            'park' => ['park', 'park_id'],
            'kingdom' => ['kingdom', 'kingdom_id'],
            'unit' => ['unit', 'unit_id'],
            'event' => ['event', 'event_id'],
        };
    }

    /** One column of an entity row, read fresh. */
    public function column(string $entity, int $id, string $column): mixed
    {
        [$table, $key] = self::table($entity);
        if (preg_match('/^[a-z_]+$/', $column) !== 1) {
            throw new InvalidArgumentException($column);
        }
        $st = $this->pdo->prepare('SELECT `' . $column . '` FROM ' . DB_PREFIX . $table . ' WHERE `' . $key . '` = ?');
        $st->execute([$id]);
        return $st->fetchColumn();
    }

    /** Every media column of an entity row, for "nothing changed" comparisons. @return array<string,mixed> */
    public function mediaRow(string $entity, int $id): array
    {
        [$table, $key] = self::table($entity);
        $cols = $entity === 'player'
            ? 'has_heraldry, has_image, has_banner, banner_show_logo, banner_vignette, banner_offset_x, banner_offset_y'
            : 'has_heraldry, has_banner, banner_show_logo, banner_vignette, banner_offset_x, banner_offset_y';
        $st = $this->pdo->prepare('SELECT ' . $cols . ' FROM ' . DB_PREFIX . $table . ' WHERE `' . $key . '` = ?');
        $st->execute([$id]);
        return (array) $st->fetch(PDO::FETCH_ASSOC);
    }

    public function setColumns(string $entity, int $id, array $set): void
    {
        [$table, $key] = self::table($entity);
        $sets = [];
        foreach (array_keys($set) as $c) {
            if (preg_match('/^[a-z_]+$/', (string) $c) !== 1) {
                throw new InvalidArgumentException((string) $c);
            }
            $sets[] = "`$c` = ?";
        }
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . $table . ' SET ' . implode(', ', $sets) . ' WHERE `' . $key . '` = ?')->execute([...array_values($set), $id]);
    }

    /** The heraldry directory of an entity, the banner directory, and the player image directory. */
    public static function dir(string $kind, string $entity): string
    {
        return match ($kind . ':' . $entity) {
            'heraldry:player' => DIR_PLAYER_HERALDRY,
            'heraldry:park' => DIR_PARK_HERALDRY,
            'heraldry:kingdom' => DIR_KINGDOM_HERALDRY,
            'heraldry:unit' => DIR_UNIT_HERALDRY,
            'heraldry:event' => DIR_EVENT_HERALDRY,
            'banner:player' => DIR_PLAYER_BANNER,
            'banner:park' => DIR_PARK_BANNER,
            'banner:kingdom' => DIR_KINGDOM_BANNER,
            'banner:unit' => DIR_UNIT_BANNER,
            'banner:event' => DIR_EVENT_BANNER,
            'image:player' => DIR_PLAYER_IMAGE,
        };
    }

    public static function pad(string $entity): int
    {
        return ['player' => 6, 'park' => 5, 'kingdom' => 4, 'unit' => 5, 'event' => 5][$entity];
    }

    /** The files of one kind present for an entity id, as extensions (`jpg`, `png`), sorted. @return list<string> */
    public function files(string $kind, string $entity, int $id): array
    {
        $base = self::dir($kind, $entity) . sprintf('%0' . self::pad($entity) . 'd', $id);
        return array_values(array_filter(['jpg', 'png'], static fn (string $ext): bool => is_file($base . '.' . $ext)));
    }

    public function path(string $kind, string $entity, int $id, string $ext): string
    {
        return self::dir($kind, $entity) . sprintf('%0' . self::pad($entity) . 'd', $id) . '.' . $ext;
    }

    /** @return list<string> */
    private function mediaDirs(): array
    {
        $dirs = [];
        foreach (['player', 'park', 'kingdom', 'unit', 'event'] as $e) {
            $dirs[] = self::dir('heraldry', $e);
            $dirs[] = self::dir('banner', $e);
        }
        $dirs[] = DIR_PLAYER_IMAGE;
        return $dirs;
    }

    /** danger_audit rows for one entity id (any call when $call is empty), newest first. @return list<array> */
    public function dangerAudit(string $entity, int $entityId, string $call = ''): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'danger_audit WHERE entity = ? AND entity_id = ?' . ($call !== '' ? ' AND method_call = ?' : '') . ' ORDER BY danger_audit_id DESC');
        $st->execute($call !== '' ? [ucfirst($entity), $entityId, $call] : [ucfirst($entity), $entityId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    public function cleanup(): void
    {
        $ids = [
            'player' => $this->players,
            'park' => [$this->parkA, $this->parkA2, $this->parkB],
            'kingdom' => [$this->kA, $this->kA2, $this->kB],
            'unit' => [$this->unit, $this->unit2, $this->unitB],
            'event' => [$this->event, $this->event2, $this->eventB, $this->draft],
        ];
        foreach ($ids as $entity => $list) {
            foreach ($list as $id) {
                foreach (['heraldry', 'banner'] as $kind) {
                    foreach (['jpg', 'png'] as $ext) {
                        $f = $this->path($kind, $entity, $id, $ext);
                        if (is_file($f)) {
                            unlink($f);
                        }
                    }
                }
                if ($entity === 'player') {
                    foreach (['jpg', 'png'] as $ext) {
                        $f = $this->path('image', 'player', $id, $ext);
                        if (is_file($f)) {
                            unlink($f);
                        }
                    }
                }
                $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'danger_audit WHERE entity = ? AND entity_id = ?')->execute([ucfirst($entity), $id]);
            }
        }
        foreach (array_reverse($this->madeDirs) as $dir) {
            if (is_dir($dir) && count(scandir($dir)) === 2) {
                @rmdir($dir);
            }
        }
        $this->fx->cleanup();
    }
}

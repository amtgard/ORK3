<?php

declare(strict_types=1);

/**
 * The calendar-item write world (W-13), seeded through ApiFactsFixture and removed by cleanup():
 *
 *   kingdom $kingdom with parks $park and $park2; a second kingdom $farKingdom with park $farPark
 *   players: $parkOfficer (park create on $park), $kingdomOfficer (kingdom create on $kingdom), $stranger (no authority),
 *            $farOfficer (park create on $farPark), $admin (global admin grant)
 *   items: $parkItem (on $park), $kingdomItem (on $kingdom, no park), $farItem (on $farKingdom)
 *
 * Rows the routes create are removed by cleanup() by fixture scope ids, never by a whole-table count.
 */
final class CalendarWriteFixture
{
    public string $tag;
    public int $kingdom;
    public int $park;
    public int $park2;
    public int $farKingdom;
    public int $farPark;
    public int $parkOfficer;
    public int $kingdomOfficer;
    public int $stranger;
    public int $farOfficer;
    public int $admin;
    public int $parkItem;
    public int $kingdomItem;
    public int $farItem;

    public function __construct(public readonly ApiFactsFixture $fx, private readonly PDO $pdo)
    {
        $this->tag = 'W13' . bin2hex(random_bytes(3));
        $t = $this->tag;
        $this->kingdom = $fx->insert('kingdom', ['name' => "{$t}K", 'abbreviation' => 'WK', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->park = $fx->insert('park', ['kingdom_id' => $this->kingdom, 'name' => "{$t}Park", 'abbreviation' => 'WP', 'active' => 'Active']);
        $this->park2 = $fx->insert('park', ['kingdom_id' => $this->kingdom, 'name' => "{$t}Park2", 'abbreviation' => 'W2', 'active' => 'Active']);
        $this->farKingdom = $fx->insert('kingdom', ['name' => "{$t}Far", 'abbreviation' => 'WF', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->farPark = $fx->insert('park', ['kingdom_id' => $this->farKingdom, 'name' => "{$t}FarPark", 'abbreviation' => 'FP', 'active' => 'Active']);

        $home = ['kingdom_id' => $this->kingdom, 'park_id' => $this->park];
        $far = ['kingdom_id' => $this->farKingdom, 'park_id' => $this->farPark];
        $this->parkOfficer = $fx->player(['persona' => "{$t} ParkOfficer"] + $home);
        $this->kingdomOfficer = $fx->player(['persona' => "{$t} KingdomOfficer"] + $home);
        $this->stranger = $fx->player(['persona' => "{$t} Stranger"] + $far);
        $this->farOfficer = $fx->player(['persona' => "{$t} FarOfficer"] + $far);
        $this->admin = $fx->player(['persona' => "{$t} Admin"] + $far);

        $grant = fn (int $p, array $scope, string $role) => $fx->insert('authorization', $scope + ['mundane_id' => $p, 'park_id' => 0, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => $role]);
        $grant($this->parkOfficer, ['park_id' => $this->park], 'create');
        $grant($this->kingdomOfficer, ['kingdom_id' => $this->kingdom], 'create');
        $grant($this->farOfficer, ['park_id' => $this->farPark], 'create');
        $grant($this->admin, [], 'admin');

        $this->parkItem = $this->item($this->kingdom, $this->park, "{$t} Park Item");
        $this->kingdomItem = $this->item($this->kingdom, 0, "{$t} Kingdom Item");
        $this->farItem = $this->item($this->farKingdom, 0, "{$t} Far Item");
    }

    /** One item seeded straight into the table (no domain call). */
    public function item(int $kingdom, int $park, string $name, array $extra = []): int
    {
        return $this->fx->insert('calendar_item', $extra + [
            'kingdom_id' => $kingdom, 'park_id' => $park, 'name' => $name, 'description' => 'About it', 'all_day' => 0,
            'is_officer_only' => 0, 'is_locals_only' => 0, 'color' => '#336699',
            'event_start' => '2030-03-04 10:00:00', 'event_end' => '2030-03-04 12:00:00', 'created_by' => 0,
        ]);
    }

    /** @return list<int> every player of the world */
    public function players(): array
    {
        return [$this->parkOfficer, $this->kingdomOfficer, $this->stranger, $this->farOfficer, $this->admin];
    }

    /** @return list<array<string,mixed>> the calendar items under the fixture's scopes, by id */
    public function items(): array
    {
        $parks = implode(',', [$this->park, $this->park2, $this->farPark]);
        $kingdoms = implode(',', [$this->kingdom, $this->farKingdom]);
        return $this->pdo->query('SELECT * FROM ' . DB_PREFIX . "calendar_item WHERE park_id IN ($parks) OR kingdom_id IN ($kingdoms) ORDER BY calendar_item_id")->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Removes what the routes created, by fixture scope ids, then every seeded row. */
    public function cleanup(): void
    {
        $parks = implode(',', [$this->park, $this->park2, $this->farPark]);
        $kingdoms = implode(',', [$this->kingdom, $this->farKingdom]);
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "calendar_item WHERE park_id IN ($parks) OR kingdom_id IN ($kingdoms)");
        $this->fx->cleanup();
    }
}

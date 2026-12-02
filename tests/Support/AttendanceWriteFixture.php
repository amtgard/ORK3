<?php

declare(strict_types=1);

/**
 * The attendance write world (W-05), seeded through ApiFactsFixture and removed by cleanup():
 *
 *   kingdom $kingdom with park $park; a second kingdom $farKingdom with park $farPark
 *   players: $parkOfficer (park edit grant on $park), $kingdomOfficer (kingdom edit on $kingdom), $stranger (no authority),
 *            $attendee (home park $park), $inactive (active = 0), $legend (is_legend = 1), $farOfficer (park edit on $farPark),
 *            $admin (global admin grant), $eventOfficer (event edit on $event and $draft), $eventStaff (staff of $occ and
 *            $draftOcc with only the attendance flag), $noFlagStaff (staff of $occ with no attendance flag)
 *   $event (published park event) with occurrence $occ starting today (database clock); $draft (draft event) with $draftOcc
 *   classes: $classA, $classB (active), $classRetired (inactive)
 *
 * Rows the routes create are removed by cleanup() by fixture ids (players, park, kingdom, event), never by a whole-table count.
 */
final class AttendanceWriteFixture
{
    public string $tag;
    public int $kingdom;
    public int $park;
    public int $farKingdom;
    public int $farPark;
    public int $parkOfficer;
    public int $kingdomOfficer;
    public int $stranger;
    public int $attendee;
    public int $inactive;
    public int $legend;
    public int $farOfficer;
    public int $admin;
    public int $eventOfficer;
    public int $eventStaff;
    public int $noFlagStaff;
    public int $event;
    public int $occ;
    public int $draft;
    public int $draftOcc;
    public int $classA;
    public int $classB;
    public int $classRetired;
    public string $today;

    public function __construct(public readonly ApiFactsFixture $fx, private readonly PDO $pdo, string $today)
    {
        $this->today = $today;
        $this->tag = 'W05' . bin2hex(random_bytes(3));
        $t = $this->tag;
        $this->kingdom = $fx->insert('kingdom', ['name' => "{$t}K", 'abbreviation' => 'WK', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->park = $fx->insert('park', ['kingdom_id' => $this->kingdom, 'name' => "{$t}Park", 'abbreviation' => 'WP', 'active' => 'Active']);
        $this->farKingdom = $fx->insert('kingdom', ['name' => "{$t}Far", 'abbreviation' => 'WF', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->farPark = $fx->insert('park', ['kingdom_id' => $this->farKingdom, 'name' => "{$t}FarPark", 'abbreviation' => 'FP', 'active' => 'Active']);

        $home = ['kingdom_id' => $this->kingdom, 'park_id' => $this->park];
        $far = ['kingdom_id' => $this->farKingdom, 'park_id' => $this->farPark];
        $this->parkOfficer = $fx->player(['persona' => "{$t} ParkOfficer"] + $home);
        $this->kingdomOfficer = $fx->player(['persona' => "{$t} KingdomOfficer"] + $home);
        $this->stranger = $fx->player(['persona' => "{$t} Stranger"] + $far);
        $this->attendee = $fx->player(['persona' => "{$t} Attendee"] + $home);
        $this->inactive = $fx->player(['persona' => "{$t} Inactive", 'active' => 0] + $home);
        $this->legend = $fx->player(['persona' => "{$t} Legend", 'is_legend' => 1] + $home);
        $this->farOfficer = $fx->player(['persona' => "{$t} FarOfficer"] + $far);
        $this->admin = $fx->player(['persona' => "{$t} Admin"] + $far);
        $this->eventOfficer = $fx->player(['persona' => "{$t} EventOfficer"] + $home);
        $this->eventStaff = $fx->player(['persona' => "{$t} EventStaff"] + $far);
        $this->noFlagStaff = $fx->player(['persona' => "{$t} NoFlag"] + $far);

        $this->event = $fx->insert('event', ['kingdom_id' => $this->kingdom, 'park_id' => $this->park, 'mundane_id' => $this->parkOfficer, 'unit_id' => 0, 'name' => "{$t} Melee", 'status' => 'published']);
        $this->occ = $this->occurrence($this->event, $today . ' 10:00:00', $today . ' 18:00:00');
        $this->draft = $fx->insert('event', ['kingdom_id' => $this->kingdom, 'park_id' => $this->park, 'mundane_id' => $this->parkOfficer, 'unit_id' => 0, 'name' => "{$t} Secret Draft", 'status' => 'draft']);
        $this->draftOcc = $this->occurrence($this->draft, $today . ' 10:00:00', $today . ' 18:00:00');

        $grant = fn (int $p, array $scope, string $role) => $fx->insert('authorization', $scope + ['mundane_id' => $p, 'park_id' => 0, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => $role]);
        $grant($this->parkOfficer, ['park_id' => $this->park], 'edit');
        $grant($this->kingdomOfficer, ['kingdom_id' => $this->kingdom], 'edit');
        $grant($this->farOfficer, ['park_id' => $this->farPark], 'edit');
        $grant($this->admin, [], 'admin');
        $grant($this->eventOfficer, ['event_id' => $this->event], 'edit');
        $grant($this->eventOfficer, ['event_id' => $this->draft], 'edit');
        foreach ([$this->occ, $this->draftOcc] as $o) {
            $this->staff($o, $this->eventStaff, ['can_attendance' => 1]);
        }
        $this->staff($this->occ, $this->noFlagStaff, ['can_schedule' => 1]);

        $classes = array_map('intval', $pdo->query('SELECT class_id FROM ' . DB_PREFIX . 'class WHERE active = 1 AND class_id <> 6 ORDER BY class_id LIMIT 2')->fetchAll(PDO::FETCH_COLUMN));
        [$this->classA, $this->classB] = $classes;
        $this->classRetired = $fx->insert('class', ['name' => "{$t}Old", 'active' => 0]);
    }

    public function occurrence(int $event, string $start, string $end): int
    {
        return $this->fx->insert('event_calendardetail', [
            'event_id' => $event, 'current' => 1, 'price' => 0, 'event_start' => $start, 'event_end' => $end,
            'description' => 'Bring armor.', 'url' => '', 'url_name' => '', 'address' => '', 'province' => '', 'postal_code' => '',
            'city' => '', 'country' => '', 'map_url' => '', 'map_url_name' => '', 'google_geocode' => '', 'location' => '',
            'latitude' => 0, 'longitude' => 0, 'at_park_id' => null,
        ]);
    }

    private function staff(int $occurrence, int $player, array $flags): void
    {
        $this->fx->insert('event_staff', $flags + [
            'event_calendardetail_id' => $occurrence, 'mundane_id' => $player, 'role_name' => 'Staff',
            'can_manage' => 0, 'can_attendance' => 0, 'can_schedule' => 0, 'can_feast' => 0,
        ]);
    }

    /** @return list<int> every player of the world */
    public function players(): array
    {
        return [$this->parkOfficer, $this->kingdomOfficer, $this->stranger, $this->attendee, $this->inactive, $this->legend,
            $this->farOfficer, $this->admin, $this->eventOfficer, $this->eventStaff, $this->noFlagStaff];
    }

    /** One attendance row seeded straight into the table (no domain call). */
    public function attend(int $player, string $date, array $extra = []): int
    {
        return $this->fx->insert('attendance', $extra + [
            'mundane_id' => $player, 'class_id' => $this->classA, 'date' => $date, 'date_year' => (int) substr($date, 0, 4), 'date_month' => (int) substr($date, 5, 2),
            'date_week3' => 1, 'date_week6' => 1, 'park_id' => $this->park, 'kingdom_id' => $this->kingdom, 'event_id' => 0, 'event_calendardetail_id' => 0,
            'credits' => 1, 'persona' => '', 'flavor' => '', 'note' => '', 'by_whom_id' => $this->parkOfficer, 'entry_method' => 'manual', 'online' => 0,
            'entered_at' => $date . ' 12:00:00',
        ]);
    }

    /** Removes what the routes created, by fixture ids (attendance, links, audit rows), then every seeded row. */
    public function cleanup(): void
    {
        $in = implode(',', array_map('intval', $this->players()));
        $scopes = implode(',', [(int) $this->park, (int) $this->farPark]);
        $kingdoms = implode(',', [(int) $this->kingdom, (int) $this->farKingdom]);
        $events = implode(',', [(int) $this->event, (int) $this->draft]);
        $p = DB_PREFIX;
        $this->pdo->exec("DELETE FROM {$p}attendance WHERE mundane_id IN ($in) OR park_id IN ($scopes) OR kingdom_id IN ($kingdoms) OR event_id IN ($events)");
        $this->pdo->exec("DELETE FROM {$p}attendance_link WHERE by_whom_id IN ($in) OR park_id IN ($scopes) OR kingdom_id IN ($kingdoms) OR event_id IN ($events)");
        $this->pdo->exec("DELETE FROM {$p}danger_audit WHERE by_whom_id IN ($in) OR (entity = 'Player' AND entity_id IN ($in))");
        $this->fx->cleanup();
    }
}

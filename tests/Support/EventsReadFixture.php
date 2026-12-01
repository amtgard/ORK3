<?php

declare(strict_types=1);

/**
 * The Events read world (R-05), seeded through ApiFactsFixture and removed by its cleanup():
 *
 *   kingdom $kingdom with park $park; a second kingdom $farKingdom with park $farPark
 *   players: $creator (created the draft), $stranger (signed in, no authority), $eventOfficer (event edit grant on
 *            the draft), $scheduleStaff (staff on the draft's occurrence with only the schedule flag), $admin (ORK
 *            admin grant), $farOfficer (edit grant on $farPark)
 *   $published (park event) with occurrence $publishedOcc, schedule item $publishedItem, staff row $publishedStaff
 *   $kingdomEvent (kingdom-level, no park) with occurrence $kingdomOcc
 *   $draft (P2-28d: one draft event with one occurrence $draftOcc, schedule item $draftItem, staff row $draftStaff)
 *   $farEvent (published, in $farKingdom) with occurrence $farOcc
 *
 * Every name carries a per-run tag ($tag) so name searches and leak canaries match only this run's rows.
 */
final class EventsReadFixture
{
    public string $tag;
    public int $kingdom;
    public int $park;
    public int $farKingdom;
    public int $farPark;
    public int $creator;
    public int $stranger;
    public int $eventOfficer;
    public int $scheduleStaff;
    public int $admin;
    public int $farOfficer;
    public int $published;
    public int $publishedOcc;
    public int $publishedItem;
    public int $publishedStaff;
    public int $kingdomEvent;
    public int $kingdomOcc;
    public int $draft;
    public int $draftOcc;
    public int $draftItem;
    public int $draftStaff;
    public int $farEvent;
    public int $farOcc;
    /** usernames of the seeded players (leak canary) */
    public array $usernames = [];

    public function __construct(public readonly ApiFactsFixture $fx, private readonly PDO $pdo)
    {
        $this->tag = 'EVR' . bin2hex(random_bytes(3));
        $t = $this->tag;
        $this->kingdom = $fx->insert('kingdom', ['name' => "{$t}K", 'abbreviation' => 'EK', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->park = $fx->insert('park', ['kingdom_id' => $this->kingdom, 'name' => "{$t}Park", 'abbreviation' => 'EP', 'active' => 'Active']);
        $this->farKingdom = $fx->insert('kingdom', ['name' => "{$t}Far", 'abbreviation' => 'EF', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->farPark = $fx->insert('park', ['kingdom_id' => $this->farKingdom, 'name' => "{$t}FarPark", 'abbreviation' => 'FP', 'active' => 'Active']);

        $home = ['kingdom_id' => $this->kingdom, 'park_id' => $this->park, 'given_name' => 'Realgiven', 'surname' => 'Realsurname', 'email' => 'evr@example.org'];
        $this->creator = $fx->player(['persona' => "{$t} Creator"] + $home);
        $this->stranger = $fx->player(['persona' => "{$t} Stranger", 'kingdom_id' => 0, 'park_id' => 0]);
        $this->eventOfficer = $fx->player(['persona' => "{$t} Officer"] + $home);
        $this->scheduleStaff = $fx->player(['persona' => "{$t} Scheduler"] + $home);
        $this->admin = $fx->player(['persona' => "{$t} Admin", 'kingdom_id' => $this->farKingdom, 'park_id' => $this->farPark]);
        $this->farOfficer = $fx->player(['persona' => "{$t} FarOfficer", 'kingdom_id' => $this->farKingdom, 'park_id' => $this->farPark]);
        foreach ([$this->creator, $this->stranger, $this->eventOfficer, $this->scheduleStaff, $this->admin, $this->farOfficer] as $p) {
            $this->usernames[$p] = (string) $pdo->query('SELECT username FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ' . (int) $p)->fetchColumn();
        }

        $this->published = $this->event("{$t} Published Melee", $this->kingdom, $this->park, $this->creator, 'published');
        $this->publishedOcc = $this->occurrence($this->published, '2026-12-12 10:00:00', '2026-12-12 18:00:00');
        $this->publishedItem = $this->scheduleItem($this->publishedOcc, 'Opening court');
        $this->publishedStaff = $this->staff($this->publishedOcc, $this->eventOfficer, 'Autocrat', ['can_manage' => 1]);
        $this->kingdomEvent = $this->event("{$t} Kingdom Coronation", $this->kingdom, 0, $this->creator, 'published');
        $this->kingdomOcc = $this->occurrence($this->kingdomEvent, '2027-01-05 09:00:00', '2027-01-07 12:00:00');
        $this->draft = $this->event("{$t} Secret Draft", $this->kingdom, $this->park, $this->creator, 'draft');
        $this->draftOcc = $this->occurrence($this->draft, '2026-12-20 10:00:00', '2026-12-20 16:00:00');
        $this->draftItem = $this->scheduleItem($this->draftOcc, 'Secret feast');
        $this->draftStaff = $this->staff($this->draftOcc, $this->scheduleStaff, 'Scheduler', ['can_schedule' => 1]);
        $this->farEvent = $this->event("{$t} Far Event", $this->farKingdom, $this->farPark, $this->farOfficer, 'published');
        $this->farOcc = $this->occurrence($this->farEvent, '2026-12-14 10:00:00', '2026-12-14 18:00:00');

        $grant = fn (int $p, array $scope, string $role) => $fx->insert('authorization', $scope + ['mundane_id' => $p, 'park_id' => 0, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => $role]);
        $grant($this->eventOfficer, ['event_id' => $this->draft], 'edit');
        $grant($this->eventOfficer, ['event_id' => $this->published], 'edit');
        $grant($this->admin, [], 'admin');
        $grant($this->farOfficer, ['park_id' => $this->farPark], 'edit');
    }

    public function event(string $name, int $kingdom, int $park, int $creator, string $status): int
    {
        return $this->fx->insert('event', [
            'kingdom_id' => $kingdom, 'park_id' => $park, 'mundane_id' => $creator, 'unit_id' => 0, 'name' => $name, 'status' => $status,
        ]);
    }

    public function occurrence(int $event, string $start, string $end, array $extra = []): int
    {
        return $this->fx->insert('event_calendardetail', $extra + [
            'event_id' => $event, 'current' => 1, 'price' => 5, 'event_start' => $start, 'event_end' => $end,
            'description' => 'Bring armor.', 'url' => 'https://example.org/event', 'url_name' => 'Site', 'address' => '1 Main St',
            'province' => 'TX', 'postal_code' => '78701', 'city' => 'Austin', 'country' => 'US', 'map_url' => '', 'map_url_name' => '',
            'google_geocode' => '', 'location' => '', 'latitude' => 30.27, 'longitude' => -97.74, 'at_park_id' => null,
        ]);
    }

    public function scheduleItem(int $occurrence, string $title, string $category = 'Other'): int
    {
        return $this->fx->insert('event_schedule', [
            'event_calendardetail_id' => $occurrence, 'title' => $title, 'start_time' => '2026-12-12 10:00:00', 'end_time' => '2026-12-12 11:00:00',
            'location' => 'Field', 'description' => 'Everyone welcome.', 'category' => $category, 'secondary_category' => '',
        ]);
    }

    public function staff(int $occurrence, int $player, string $role, array $flags): int
    {
        return $this->fx->insert('event_staff', $flags + [
            'event_calendardetail_id' => $occurrence, 'mundane_id' => $player, 'role_name' => $role,
            'can_manage' => 0, 'can_attendance' => 0, 'can_schedule' => 0, 'can_feast' => 0,
        ]);
    }
}

<?php

declare(strict_types=1);

/**
 * H-03 fixture: two kingdoms, a park in each, six viewer tiers and four "canary" personas whose every sensitive
 * column holds a unique, greppable string (username, email, given name, surname, other name, password salt,
 * token, xtoken, note text, attendance note, suspension reason, a dues date, dietary flags, a waiver extension).
 * The suite searches response bodies for those strings and judges each hit against the tier table.
 *
 * Personas (all homed at park P1 of kingdom K1):
 *   closed      no opt-ins                       the default stranger-facing case
 *   open        opted in to given name + email   (not surname)
 *   restricted  restricted=1, opted in to all    names must vanish for strangers, the player is never hidden (P2-03)
 *   suspended   suspended=1 with a reason        suspended_until is public, the reason and start are not
 *
 * Viewers: anon (a key, no actor), stranger (signed in, home K2/P2, no authority), self (the persona itself),
 * home (park officer of P1), foreign (kingdom officer of K2), admin (global admin, scope admin:read granted).
 *
 * Every row is removed by cleanup(); ids and unique strings only, so parallel agents never collide.
 */
final class VisibilityCanaryFixture
{
    public readonly SurveysReadFixture $sf;
    public readonly ApiFactsFixture $fx;
    public readonly string $tag;

    public int $k1;
    public int $p1;
    public int $k2;
    public int $p2;
    public int $stranger;
    public int $home;
    public int $foreign;
    public int $admin;
    /** @var array<string,array<string,mixed>> persona name => facts and canaries */
    public array $personas = [];
    /** @var array<string,int> params the route sweep can fill: name => id */
    public array $ids = [];

    /** @var list<int> */
    private array $designs = [];
    /** @var list<int> */
    private array $dietary = [];

    public function __construct(private readonly PDO $pdo)
    {
        $this->sf = new SurveysReadFixture($pdo);
        $this->fx = $this->sf->fx;
        $this->tag = 'VZ' . strtoupper(bin2hex(random_bytes(3)));
    }

    public function build(): void
    {
        $t = $this->tag;
        $this->k1 = $this->sf->kingdom('K1');
        $this->p1 = $this->sf->park($this->k1, 'P1');
        $this->k2 = $this->sf->kingdom('K2');
        $this->p2 = $this->sf->park($this->k2, 'P2');

        $plain = ['has_heraldry' => 0, 'has_image' => 0, 'is_legend' => 0, 'legend_year' => 0];
        $this->stranger = $this->fx->player(['kingdom_id' => $this->k2, 'park_id' => $this->p2] + $plain);
        $this->home = $this->fx->player(['kingdom_id' => $this->k1, 'park_id' => $this->p1] + $plain);
        $this->foreign = $this->fx->player(['kingdom_id' => $this->k2, 'park_id' => $this->p2] + $plain);
        $this->admin = $this->fx->player(['kingdom_id' => $this->k2, 'park_id' => $this->p2] + $plain);
        $this->sf->grant($this->home, 'park', $this->p1);
        $this->sf->grant($this->foreign, 'kingdom', $this->k2);
        $this->sf->grant($this->admin, 'admin');

        $specs = [
            'closed' => ['opt' => [], 'extra' => []],
            'open' => ['opt' => ['given', 'email'], 'extra' => []],
            'restricted' => ['opt' => ['given', 'surname', 'email'], 'extra' => ['restricted' => 1]],
            'suspended' => ['opt' => [], 'extra' => ['suspended' => 1, 'suspended_at' => '2026-06-01 00:00:00', 'suspended_until' => '2037-01-01']],
        ];
        $class = (int) $this->pdo->query('SELECT class_id FROM ' . DB_PREFIX . 'class ORDER BY class_id LIMIT 1')->fetchColumn();
        foreach ($specs as $name => $spec) {
            $c = [
                'username' => "cnuser{$name}{$t}",
                'email' => strtolower("cnmail{$name}{$t}") . '@example.test',
                'given' => "CnGiven{$name}{$t}",
                'surname' => "CnSurname{$name}{$t}",
                'other' => "CnOther{$name}{$t}",
                'salt' => "CnSalt{$name}{$t}",
                'token' => "CnToken{$name}{$t}",
                'xtoken' => "CnXtoken{$name}{$t}",
                'note' => "CnNote{$name}{$t}",
                'attnote' => "CnAttNote{$name}{$t}",
                'suspension' => "CnSuspension{$name}{$t}",
                'dues' => '2037-0' . (array_search($name, array_keys($specs), true) + 1) . '-17',
            ];
            $id = $this->fx->player([
                'persona' => "Persona {$name} {$t}", 'username' => $c['username'], 'email' => $c['email'], 'given_name' => $c['given'],
                'surname' => $c['surname'], 'other_name' => $c['other'], 'password_salt' => $c['salt'], 'token' => $c['token'],
                'xtoken' => $c['xtoken'], 'waivered' => 1, 'waiver_ext' => 'jpg', 'suspension' => $name === 'suspended' ? $c['suspension'] : '',
                'kingdom_id' => $this->k1, 'park_id' => $this->p1,
            ] + $spec['extra'] + $plain + ['suspended_at' => null]);
            $this->design($id, [
                'show_mundane_first' => in_array('given', $spec['opt'], true) ? 1 : 0,
                'show_mundane_last' => in_array('surname', $spec['opt'], true) ? 1 : 0,
                'show_email' => in_array('email', $spec['opt'], true) ? 1 : 0,
            ]);
            $this->fx->insert('mundane_note', ['mundane_id' => $id, 'note' => $c['note'], 'description' => $c['note'], 'given_by' => (string) $this->home, 'date' => '2026-09-01', 'date_complete' => '2026-09-01']);
            $this->fx->insert('dues', [
                'mundane_id' => $id, 'kingdom_id' => $this->k1, 'park_id' => $this->p1, 'created_on' => '2026-01-01', 'created_by' => $this->home,
                'dues_from' => '2026-01-01', 'terms' => 6, 'dues_until' => $c['dues'], 'dues_for_life' => 0, 'revoked' => 0,
            ]);
            $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'mundane_dietary (mundane_id, allergen_peanuts, diet_vegan, restrict_pork, is_anonymous) VALUES (?, 2, 1, 1, ?)')->execute([$id, $name === 'restricted' ? 1 : 0]);
            $this->dietary[] = $id;
            $this->fx->insert('attendance', [
                'mundane_id' => $id, 'class_id' => $class, 'date' => '2026-10-10', 'park_id' => $this->p1, 'kingdom_id' => $this->k1,
                'event_id' => 0, 'event_calendardetail_id' => 0, 'credits' => 1, 'persona' => '', 'flavor' => '', 'note' => $c['attnote'],
                'by_whom_id' => $this->home, 'entry_method' => 'manual', 'online' => 0, 'entered_at' => '2026-10-11 10:00:00',
            ]);
            $this->personas[$name] = ['id' => $id, 'name' => $name, 'opt' => $spec['opt'], 'restricted' => $name === 'restricted', 'canary' => $c];
        }
        $event = $this->fx->insert('event', ['kingdom_id' => $this->k1, 'park_id' => $this->p1, 'mundane_id' => $this->home, 'unit_id' => 0, 'name' => "{$t} event", 'status' => 'published']);
        $occurrence = $this->fx->insert('event_calendardetail', [
            'event_id' => $event, 'current' => 1, 'price' => 5, 'event_start' => '2037-05-01 10:00:00', 'event_end' => '2037-05-01 18:00:00',
            'description' => 'Bring armor.', 'url' => '', 'url_name' => '', 'address' => '1 Main St', 'province' => 'TX', 'postal_code' => '78701',
            'city' => 'Austin', 'country' => 'US', 'map_url' => '', 'map_url_name' => '', 'google_geocode' => '', 'location' => '',
            'latitude' => 30.27, 'longitude' => -97.74, 'at_park_id' => null,
        ]);
        $unit = $this->fx->insert('unit', ['type' => 'Company', 'name' => "{$t} unit"]);
        $rec = 0;
        foreach ($this->personas as $name => $persona) {
            $this->fx->insert('event_rsvp', ['event_calendardetail_id' => $occurrence, 'mundane_id' => $persona['id'], 'status' => 'going', 'modified' => '2026-12-01 10:00:00']);
            $this->fx->insert('unit_mundane', ['unit_id' => $unit, 'mundane_id' => $persona['id'], 'active' => 'Active']);
            $this->personas[$name]['canary']['reason'] = "CnReason{$name}{$t}";
            $r = $this->fx->insert('recommendations', [
                'mundane_id' => $persona['id'], 'kingdomaward_id' => 0, 'award_id' => 1, 'rank' => 0, 'recommended_by_id' => $this->home,
                'date_recommended' => '2026-11-01', 'mask_giver' => 0, 'reason' => "CnReason{$name}{$t}",
            ]);
            $rec = $rec ?: $r;
        }
        $this->fx->insert('event_staff', [
            'event_calendardetail_id' => $occurrence, 'mundane_id' => $this->personas['closed']['id'], 'role_name' => 'Gate',
            'can_manage' => 0, 'can_attendance' => 0, 'can_schedule' => 0, 'can_feast' => 0,
        ]);
        $item = $this->fx->insert('calendar_item', ['kingdom_id' => $this->k1, 'park_id' => $this->p1, 'is_officer_only' => 0, 'is_locals_only' => 0]);
        // K1 keeps its recommendations private (AwardRecsPublic off): only the author, kingdom officers and admins may read them.
        $this->fx->insert('configuration', ['type' => 'Kingdom', 'id' => $this->k1, 'key' => 'AwardRecsPublic', 'value' => '"0"', 'user_setting' => 1, 'allowed_values' => 'null', 'var_type' => 'fixed']);
        $link = $this->fx->insert('attendance_link', [
            'token' => 'cnlink' . strtolower($t), 'park_id' => $this->p1, 'kingdom_id' => $this->k1, 'event_id' => null, 'event_calendardetail_id' => null,
            'by_whom_id' => $this->home, 'credits' => 1, 'online' => 0, 'expires_at' => '2037-01-01 00:00:00', 'created_at' => '2026-12-01 00:00:00',
        ]);
        $this->ids = [
            'link_token' => 'cnlink' . strtolower($t), 'player_id' => $this->personas['closed']['id'], 'kingdom_id' => $this->k1, 'park_id' => $this->p1,
            'event_id' => $event, 'occurrence_id' => $occurrence, 'unit_id' => $unit, 'recommendation_id' => $rec, 'calendar_item_id' => $item,
        ];
    }

    /** The persona with a given player id, or null. */
    public function personaById(int $id): ?array
    {
        foreach ($this->personas as $p) {
            if ($p['id'] === $id) {
                return $p;
            }
        }
        return null;
    }

    private function design(int $playerId, array $values): void
    {
        $cols = ['mundane_id' => $playerId] + $values;
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'mundane_design (`' . implode('`,`', array_keys($cols)) . '`) VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')')
            ->execute(array_values($cols));
        $this->designs[] = $playerId;
    }

    public function cleanup(): void
    {
        foreach ($this->designs as $id) {
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'mundane_design WHERE mundane_id = ?')->execute([$id]);
        }
        foreach ($this->dietary as $id) {
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'mundane_dietary WHERE mundane_id = ?')->execute([$id]);
        }
        $this->designs = $this->dietary = [];
        $this->sf->cleanup();
    }
}

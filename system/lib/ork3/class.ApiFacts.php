<?php

/**
 * Authorization facts for the API v2 policy layer (overview 5.2, spec 3.5).
 *
 * Read-only lookups: account state, session metadata, and the scope of a row
 * (which park, kingdom, player or parent it belongs to). Every method runs one
 * bound-parameter query, memoises its row for the life of the request, and
 * returns null for an unknown id. Integers are cast, flags are booleans.
 *
 * Home-park resolution belongs to Context::tierFor (F-20); this class returns
 * ids only. A query that fails throws (a fact lookup must not read as "no row").
 */
class ApiFacts extends Ork3
{
    /** @var array<string,?array> */
    private array $memo = [];

    public function __construct()
    {
        parent::__construct();
    }

    /**
     * restricted_now is the spec's effective-suspension rule for token checks,
     * the same clock (PHP date()) as Authorization::IsAuthorized: penalty_box,
     * a Legend (v1 IsAuthorized refuses Legends), or suspended with suspended_until empty, zero, or today or later.
     * Website login is stricter and refuses any suspended = 1. active is
     * reported but never makes restricted_now true.
     */
    public function account_state(int $player_id): ?array
    {
        $r = $this->fetch(
            'SELECT active, suspended, suspended_until, penalty_box, is_legend, park_id, kingdom_id FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = :id',
            ['id' => $player_id]
        );
        if ($r === null) {
            return null;
        }
        $until = $r['suspended_until'] === null ? '' : substr(trim((string)$r['suspended_until']), 0, 10);
        $suspended = (int)$r['suspended'] === 1;
        $effective = $suspended && ($until === '' || $until === '0000-00-00' || strcmp($until, date('Y-m-d')) >= 0);
        $penalty = (int)$r['penalty_box'] === 1;
        $legend = (int)$r['is_legend'] === 1;
        return [
            'active' => (int)$r['active'] === 1,
            'suspended' => $suspended,
            'suspended_until' => $until === '' ? null : $until,
            'penalty_box' => $penalty,
            'is_legend' => $legend,
            'restricted_now' => $penalty || $effective || $legend,
            'park_id' => (int)$r['park_id'],
            'kingdom_id' => (int)$r['kingdom_id'],
        ];
    }

    /** Bound by the digest only (no raw-form fallback, no slide); IsAuthorized has already run. */
    public function session_meta(string $token): ?array
    {
        if ($token === '') {
            return null;
        }
        $r = $this->fetch(
            'SELECT created, user_agent FROM ' . DB_PREFIX . 'session WHERE token = :token',
            ['token' => SessionTokenDigest::digest_token($token)]
        );
        return $r === null ? null : ['created' => (string)$r['created'], 'user_agent' => (string)$r['user_agent']];
    }

    private const PLAYER_SCOPE_SELECT = 'SELECT m.mundane_id, m.park_id, m.kingdom_id, m.restricted, m.is_legend, d.show_mundane_first, d.show_mundane_last, d.show_email FROM '
        . DB_PREFIX . 'mundane m LEFT JOIN ' . DB_PREFIX . 'mundane_design d ON d.mundane_id = m.mundane_id WHERE ';
    private const PLAYER_SCOPE_SQL = self::PLAYER_SCOPE_SELECT . 'm.mundane_id = :id';
    /** Ids per batch query in player_scopes. */
    private const PLAYER_SCOPE_BATCH = 500;

    public function player_scope(int $player_id): ?array
    {
        return $this->playerScopeOf($this->fetch(self::PLAYER_SCOPE_SQL, ['id' => $player_id]));
    }

    /**
     * player_scope for many players in one query per 500 ids (H-08: the Presenter reads every item's rule facts,
     * and one query per attendee cost ~60 ms on a 361-row park day). Answers exactly what player_scope answers
     * for each id (null for an unknown one), keyed by id in first-seen order; ids below 1 are dropped. Each row
     * also primes player_scope's memo, so the rest of the request reads the same values.
     *
     * @param int[] $player_ids
     * @return array<int, ?array>
     */
    public function player_scopes(array $player_ids): array
    {
        $out = [];
        $missing = [];
        foreach ($player_ids as $id) {
            $id = (int)$id;
            if ($id < 1 || array_key_exists($id, $out)) {
                continue;
            }
            $key = self::PLAYER_SCOPE_SQL . "\0" . json_encode(['id' => $id]);
            // An id already read in this request keeps its memoised row, as player_scope would.
            $out[$id] = array_key_exists($key, $this->memo) ? $this->playerScopeOf($this->memo[$key]) : null;
            if (!array_key_exists($key, $this->memo)) {
                $missing[] = $id;
            }
        }
        foreach (array_chunk($missing, self::PLAYER_SCOPE_BATCH) as $chunk) {
            $list = [];
            foreach ($chunk as $id) {
                $list[] = (int)$id;
            }
            $this->db->Clear();
            $rs = $this->db->DataSet(self::PLAYER_SCOPE_SELECT . 'm.mundane_id IN (' . implode(',', $list) . ')');
            $err = is_object($rs) && isset($rs->__ERROR[0]) ? $rs->__ERROR[0] : null;
            if (is_array($err) && ($err[1] ?? '00000') !== '00000') {
                throw new \RuntimeException('ApiFacts query failed: SQLSTATE ' . $err[1]);
            }
            $rows = [];
            while ($rs && $rs->Next()) {
                $row = $rs->CurrentFieldSet();
                $rows[(int)$row['mundane_id']] = $row;
            }
            foreach ($chunk as $id) {
                $row = $rows[$id] ?? null;
                $this->memo[self::PLAYER_SCOPE_SQL . "\0" . json_encode(['id' => $id])] = $row;
                $out[$id] = $this->playerScopeOf($row);
            }
        }
        return $out;
    }

    private function playerScopeOf(?array $r): ?array
    {
        if ($r === null) {
            return null;
        }
        return [
            'park_id' => (int)$r['park_id'],
            'kingdom_id' => (int)$r['kingdom_id'],
            'restricted' => (int)$r['restricted'] === 1,
            'is_legend' => (int)$r['is_legend'] === 1,
            'show_given' => (int)$r['show_mundane_first'] === 1,
            'show_surname' => (int)$r['show_mundane_last'] === 1,
            'show_email' => (int)$r['show_email'] === 1,
        ];
    }

    public function park_scope(int $park_id): ?array
    {
        $r = $this->fetch('SELECT kingdom_id, active FROM ' . DB_PREFIX . 'park WHERE park_id = :id', ['id' => $park_id]);
        return $r === null ? null : ['kingdom_id' => (int)$r['kingdom_id'], 'active' => $r['active'] === 'Active'];
    }

    public function kingdom_scope(int $kingdom_id): ?array
    {
        $r = $this->fetch('SELECT parent_kingdom_id, active FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = :id', ['id' => $kingdom_id]);
        return $r === null ? null : ['parent_kingdom_id' => (int)$r['parent_kingdom_id'], 'active' => $r['active'] === 'Active'];
    }

    public function unit_scope(int $unit_id): ?array
    {
        $r = $this->fetch('SELECT type, active FROM ' . DB_PREFIX . 'unit WHERE unit_id = :id', ['id' => $unit_id]);
        return $r === null ? null : ['type' => (string)$r['type'], 'active' => $r['active'] === 'Active'];
    }

    public function event_scope(int $event_id): ?array
    {
        $r = $this->fetch(
            'SELECT kingdom_id, park_id, unit_id, mundane_id, status FROM ' . DB_PREFIX . 'event WHERE event_id = :id',
            ['id' => $event_id]
        );
        return $r === null ? null : $this->eventFields($r);
    }

    public function occurrence_scope(int $occurrence_id): ?array
    {
        $r = $this->fetch(
            'SELECT c.event_id, e.kingdom_id, e.park_id, e.unit_id, e.mundane_id, e.status FROM ' . DB_PREFIX . 'event_calendardetail c JOIN '
            . DB_PREFIX . 'event e ON e.event_id = c.event_id WHERE c.event_calendardetail_id = :id',
            ['id' => $occurrence_id]
        );
        return $r === null ? null : ['event_id' => (int)$r['event_id']] + $this->eventFields($r);
    }

    public function attendance_scope(int $attendance_id): ?array
    {
        $r = $this->fetch(
            'SELECT mundane_id, park_id, kingdom_id, event_id, event_calendardetail_id FROM ' . DB_PREFIX . 'attendance WHERE attendance_id = :id',
            ['id' => $attendance_id]
        );
        return $r === null ? null : [
            'player_id' => (int)$r['mundane_id'],
            'park_id' => (int)$r['park_id'],
            'kingdom_id' => (int)$r['kingdom_id'],
            'event_id' => (int)$r['event_id'],
            'occurrence_id' => (int)$r['event_calendardetail_id'],
        ];
    }

    /**
     * player_id is the holder (0 once the award is revoked: RevokeAward moves it to stripped_from). owner_id falls back to
     * stripped_from when nobody holds the row (CL-P3A, W-03 C-1), so a revoked award still resolves to the player it was taken
     * from (reactivation); a route that must only touch held awards keeps using player_id.
     */
    public function award_row_scope(int $awards_id): ?array
    {
        $r = $this->fetch('SELECT mundane_id, stripped_from FROM ' . DB_PREFIX . 'awards WHERE awards_id = :id', ['id' => $awards_id]);
        if ($r === null) {
            return null;
        }
        $holder = (int)$r['mundane_id'];
        return ['player_id' => $holder, 'owner_id' => $holder > 0 ? $holder : (int)$r['stripped_from']];
    }

    public function note_scope(int $note_id): ?array
    {
        return $this->playerOf('SELECT mundane_id FROM ' . DB_PREFIX . 'mundane_note WHERE mundane_note_id = :id', $note_id);
    }

    public function dues_scope(int $dues_id): ?array
    {
        return $this->playerOf('SELECT mundane_id FROM ' . DB_PREFIX . 'dues WHERE dues_id = :id', $dues_id);
    }

    public function court_scope(int $court_id): ?array
    {
        $r = $this->fetch('SELECT kingdom_id, park_id, status FROM ' . DB_PREFIX . 'court WHERE court_id = :id', ['id' => $court_id]);
        return $r === null ? null : ['kingdom_id' => (int)$r['kingdom_id'], 'park_id' => (int)$r['park_id'], 'status' => (string)$r['status']];
    }

    /** kind: line|note|artisan -> court_id; an artisan also carries line_id, its court line (W-00.2, P3-05). */
    public function court_child_scope(string $kind, int $id): ?array
    {
        $sql = match ($kind) {
            'line' => 'SELECT court_id FROM ' . DB_PREFIX . 'court_award WHERE court_award_id = :id',
            'note' => 'SELECT court_id FROM ' . DB_PREFIX . 'court_note WHERE court_note_id = :id',
            'artisan' => 'SELECT a.court_id, x.court_award_id FROM ' . DB_PREFIX . 'court_award_artisan x JOIN ' . DB_PREFIX
                . 'court_award a ON a.court_award_id = x.court_award_id WHERE x.court_award_artisan_id = :id',
            default => throw new \InvalidArgumentException('Unknown court child kind: ' . $kind),
        };
        $r = $this->fetch($sql, ['id' => $id]);
        if ($r === null) {
            return null;
        }
        return $kind === 'artisan'
            ? ['court_id' => (int)$r['court_id'], 'line_id' => (int)$r['court_award_id']]
            : ['court_id' => (int)$r['court_id']];
    }

    /** kingdom_id and park_id are the recipient's home scope. */
    public function recommendation_scope(int $rec_id): ?array
    {
        $r = $this->fetch(
            'SELECT r.mundane_id, r.recommended_by_id, m.kingdom_id, m.park_id FROM ' . DB_PREFIX . 'recommendations r JOIN '
            . DB_PREFIX . 'mundane m ON m.mundane_id = r.mundane_id WHERE r.recommendations_id = :id',
            ['id' => $rec_id]
        );
        return $r === null ? null : [
            'recipient_id' => (int)$r['mundane_id'],
            'author_id' => (int)$r['recommended_by_id'],
            'kingdom_id' => (int)$r['kingdom_id'],
            'park_id' => (int)$r['park_id'],
        ];
    }

    public function calendar_item_scope(int $item_id): ?array
    {
        $r = $this->fetch(
            'SELECT kingdom_id, park_id, is_officer_only, is_locals_only FROM ' . DB_PREFIX . 'calendar_item WHERE calendar_item_id = :id',
            ['id' => $item_id]
        );
        return $r === null ? null : [
            'kingdom_id' => (int)$r['kingdom_id'],
            'park_id' => (int)$r['park_id'],
            'officer_only' => (int)$r['is_officer_only'] === 1,
            'locals_only' => (int)$r['is_locals_only'] === 1,
        ];
    }

    /**
     * kind: question|set|attempt|open_attempt -> kingdom_id (attempt and open_attempt also player_id, the owner). An open attempt
     * is a row of ork_qual_open_attempt (W-21, P3-44: its own id space, never a qual_attempt_id).
     */
    public function qual_scope(string $kind, int $id): ?array
    {
        $sql = match ($kind) {
            'question' => 'SELECT kingdom_id FROM ' . DB_PREFIX . 'qual_question WHERE qual_question_id = :id',
            'set' => 'SELECT kingdom_id FROM ' . DB_PREFIX . 'qual_question_set WHERE qual_question_set_id = :id',
            'attempt' => 'SELECT kingdom_id, player_id FROM ' . DB_PREFIX . 'qual_attempt WHERE qual_attempt_id = :id',
            'open_attempt' => 'SELECT kingdom_id, player_id FROM ' . DB_PREFIX . 'qual_open_attempt WHERE qual_open_attempt_id = :id',
            default => throw new \InvalidArgumentException('Unknown qual kind: ' . $kind),
        };
        $r = $this->fetch($sql, ['id' => $id]);
        if ($r === null) {
            return null;
        }
        $out = ['kingdom_id' => (int)$r['kingdom_id']];
        if ($kind === 'attempt' || $kind === 'open_attempt') {
            $out['player_id'] = (int)$r['player_id'];
        }
        return $out;
    }

    /** player_id (the credited player), category_id and the category's scope type and id. */
    public function bonus_credit_scope(int $id): ?array
    {
        $r = $this->fetch(
            'SELECT b.mundane_id, b.category_id, c.scope_type, c.scope_id FROM ' . DB_PREFIX . 'bonus_credit b JOIN '
            . DB_PREFIX . 'bonus_credit_category c ON c.category_id = b.category_id WHERE b.bonus_credit_id = :id',
            ['id' => $id]
        );
        return $r === null ? null : [
            'player_id' => (int)$r['mundane_id'],
            'category_id' => (int)$r['category_id'],
            'scope_type' => (string)$r['scope_type'],
            'scope_id' => (int)$r['scope_id'],
        ];
    }

    /**
     * Parent ids of a nested row, null when unknown. kind: milestone (player_id) | park_day (park_id) |
     * unit_member (unit_id) | grant (scope type + id) | schedule_item (event_id, occurrence_id) |
     * event_staff (event_id, occurrence_id) | rec_second (rec_id, author_id) | attendance_link (scope type + id, typed ids, occurrence_id) |
     * survey_page | survey_question | survey_image (survey_id) | kingdom_award (kingdom_id) |
     * bonus_category (scope type + id) | notification (player_id) | bonus_granter (kingdom_id, player_id; W-00.2,
     * P3-05). Unknown kind throws InvalidArgumentException.
     */
    public function child_scope(string $kind, int $id): ?array
    {
        $p = DB_PREFIX;
        $sql = match ($kind) {
            'milestone' => "SELECT mundane_id FROM {$p}player_milestones WHERE milestone_id = :id",
            'park_day' => "SELECT park_id FROM {$p}parkday WHERE parkday_id = :id",
            'unit_member' => "SELECT unit_id FROM {$p}unit_mundane WHERE unit_mundane_id = :id",
            'grant' => "SELECT kingdom_id, park_id, event_id, unit_id FROM {$p}authorization WHERE authorization_id = :id",
            'schedule_item' => "SELECT s.event_calendardetail_id, c.event_id FROM {$p}event_schedule s JOIN {$p}event_calendardetail c "
                . 'ON c.event_calendardetail_id = s.event_calendardetail_id WHERE s.event_schedule_id = :id',
            'event_staff' => "SELECT s.event_calendardetail_id, c.event_id FROM {$p}event_staff s JOIN {$p}event_calendardetail c "
                . 'ON c.event_calendardetail_id = s.event_calendardetail_id WHERE s.event_staff_id = :id',
            'rec_second' => "SELECT recommendations_id, supporter_mundane_id FROM {$p}recommendation_seconds WHERE recommendation_seconds_id = :id",
            'attendance_link' => "SELECT kingdom_id, park_id, event_id, event_calendardetail_id FROM {$p}attendance_link WHERE link_id = :id",
            'survey_page' => "SELECT survey_id FROM {$p}survey_page WHERE page_id = :id",
            'survey_question' => "SELECT survey_id FROM {$p}survey_question WHERE question_id = :id",
            'survey_image' => "SELECT survey_id FROM {$p}survey_image WHERE image_id = :id",
            'kingdom_award' => "SELECT kingdom_id FROM {$p}kingdomaward WHERE kingdomaward_id = :id",
            'bonus_category' => "SELECT scope_type, scope_id FROM {$p}bonus_credit_category WHERE category_id = :id",
            'notification' => "SELECT mundane_id FROM {$p}notification WHERE notification_id = :id",
            'bonus_granter' => "SELECT kingdom_id, mundane_id FROM {$p}bonus_credit_granter WHERE granter_id = :id",
            default => throw new \InvalidArgumentException('Unknown child kind: ' . $kind),
        };
        $r = $this->fetch($sql, ['id' => $id]);
        if ($r === null) {
            return null;
        }
        switch ($kind) {
            case 'milestone':
            case 'notification':
                return ['player_id' => (int)$r['mundane_id']];
            case 'park_day':
                return ['park_id' => (int)$r['park_id']];
            case 'unit_member':
                return ['unit_id' => (int)$r['unit_id']];
            case 'grant':
                return $this->typedScope($r, ['event_id' => 'event', 'unit_id' => 'unit', 'park_id' => 'park', 'kingdom_id' => 'kingdom']);
            case 'schedule_item':
            case 'event_staff':
                return ['event_id' => (int)$r['event_id'], 'occurrence_id' => (int)$r['event_calendardetail_id']];
            case 'rec_second':
                return ['rec_id' => (int)$r['recommendations_id'], 'author_id' => (int)$r['supporter_mundane_id']];
            case 'attendance_link':
                // CL-P3A: an event link also carries its occurrence (0 for a park or kingdom link, like the other typed ids), so
                // event.cap can prove attendance staff of that occurrence.
                $scope = $this->typedScope($r, ['event_id' => 'event', 'park_id' => 'park', 'kingdom_id' => 'kingdom']);
                return $scope + ['occurrence_id' => $scope['scope_type'] === 'event' ? (int)$r['event_calendardetail_id'] : 0];
            case 'kingdom_award':
                return ['kingdom_id' => (int)$r['kingdom_id']];
            case 'bonus_granter':
                return ['kingdom_id' => (int)$r['kingdom_id'], 'player_id' => (int)$r['mundane_id']];
            case 'bonus_category':
                return ['scope_type' => (string)$r['scope_type'], 'scope_id' => (int)$r['scope_id'],
                    'kingdom_id' => $r['scope_type'] === 'kingdom' ? (int)$r['scope_id'] : 0];
            default:
                return ['survey_id' => (int)$r['survey_id']];
        }
    }

    /**
     * Authorization::HasAuthority WITHOUT its global-admin short-circuit (Phase 3 W-00.2, ruling P3-22, user decision
     * U-P3-2): whether $player_id holds $role over the scope through a grant of their own, so a write whose only
     * authority is the global-admin grant can be told apart. It mirrors HasAuthority step by step and is tested
     * against it for every caller who is not a global admin (ApiFactsScopedAuthorityTest):
     *
     *   - type is exactly Park, Kingdom, Event or Unit (case-sensitive, like HasAuthority); anything else, an id or
     *     actor below 1, an unknown or penalty-boxed player is false;
     *   - a row of the player on that scope column with role create or admin answers every role, a row with edit
     *     answers edit only (a SCOPED admin row is a real grant; only the all-zero-scope admin row is excluded);
     *   - otherwise the cascade: a park climbs to its kingdom; a kingdom to its parent kingdom (a principality),
     *     guarded by a visited set and a depth of 10; an event to its kingdom, its park, or its owner
     *     (ork_event.mundane_id); a unit has no parent.
     *
     * Never memoised: a grant this request wrote is seen by its read-back. Every query is bound.
     */
    public function scoped_authority(int $player_id, string $type, int $id, string $role): bool
    {
        if ($player_id <= 0) {
            return false;
        }
        $m = $this->freshRow('SELECT penalty_box FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = :mid', ['mid' => $player_id]);
        if ($m === null || (int)$m['penalty_box'] === 1) {
            return false;
        }
        return $this->grantAuthority($player_id, $type, $id, $role, []);
    }

    /** @param list<int> $visited kingdom ids already walked (HasAuthority's guard against a parent cycle) */
    private function grantAuthority(int $actor, string $type, int $id, string $role, array $visited): bool
    {
        if ($id <= 0 || !in_array($type, ['Park', 'Kingdom', 'Event', 'Unit'], true)) {
            return false;
        }
        $sql = match ($type) {
            'Park' => 'SELECT role FROM ' . DB_PREFIX . 'authorization WHERE mundane_id = :mid AND park_id = :sid',
            'Kingdom' => 'SELECT role FROM ' . DB_PREFIX . 'authorization WHERE mundane_id = :mid AND kingdom_id = :sid',
            'Event' => 'SELECT role FROM ' . DB_PREFIX . 'authorization WHERE mundane_id = :mid AND event_id = :sid',
            default => 'SELECT role FROM ' . DB_PREFIX . 'authorization WHERE mundane_id = :mid AND unit_id = :sid',
        };
        $sufficient = false;
        foreach ($this->freshRows($sql, ['mid' => $actor, 'sid' => $id]) as $grant) {
            $held = (string)$grant['role'];
            if ($held === 'create' || $held === 'admin') {
                return true;
            }
            if ($held === 'edit' && $role === 'edit') {
                $sufficient = true;
            }
        }
        if ($sufficient) {
            return true;
        }
        switch ($type) {
            case 'Park':
                $park = $this->freshRow('SELECT kingdom_id FROM ' . DB_PREFIX . 'park WHERE park_id = :id', ['id' => $id]);
                return $park !== null && $this->grantAuthority($actor, 'Kingdom', (int)$park['kingdom_id'], $role, []);
            case 'Event':
                $event = $this->freshRow('SELECT kingdom_id, park_id, mundane_id FROM ' . DB_PREFIX . 'event WHERE event_id = :id', ['id' => $id]);
                return $event !== null && (
                    $this->grantAuthority($actor, 'Kingdom', (int)$event['kingdom_id'], $role, [])
                    || $this->grantAuthority($actor, 'Park', (int)$event['park_id'], $role, [])
                    || (int)$event['mundane_id'] === $actor
                );
            case 'Kingdom':
                $visited[] = $id;
                $kingdom = $this->freshRow('SELECT parent_kingdom_id FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = :id', ['id' => $id]);
                $parent = $kingdom === null ? 0 : (int)$kingdom['parent_kingdom_id'];
                return $parent > 0 && !in_array($parent, $visited, true) && count($visited) < 10
                    && $this->grantAuthority($actor, 'Kingdom', $parent, $role, $visited);
            default:
                return false;
        }
    }

    /** One bound query, first row or null; NOT memoised (authority must see this request's own writes). */
    private function freshRow(string $sql, array $params): ?array
    {
        $rows = $this->freshRows($sql, $params);
        return $rows[0] ?? null;
    }

    /** @return list<array<string,mixed>> every row of one bound query, not memoised; a failed query throws */
    private function freshRows(string $sql, array $params): array
    {
        $this->db->Clear();
        foreach ($params as $name => $value) {
            $this->db->$name = $value;
        }
        $rs = $this->db->DataSet($sql);
        $err = is_object($rs) && isset($rs->__ERROR[0]) ? $rs->__ERROR[0] : null;
        if (is_array($err) && ($err[1] ?? '00000') !== '00000') {
            throw new \RuntimeException('ApiFacts query failed: SQLSTATE ' . $err[1]);
        }
        $rows = [];
        while ($rs && $rs->Next()) {
            $rows[] = $rs->CurrentFieldSet();
        }
        return $rows;
    }

    /** Most specific non-zero column wins. */
    private function scopeOf(array $r, array $order): array
    {
        foreach ($order as $col => $type) {
            if ((int)($r[$col] ?? 0) > 0) {
                return ['scope_type' => $type, 'scope_id' => (int)$r[$col]];
            }
        }
        return ['scope_type' => 'ork', 'scope_id' => 0];
    }

    /**
     * scope_type + scope_id plus one typed id per entity type, 0 unless it is the
     * winning scope, so a parent check on a single field can never match an id of
     * another type (a park grant whose park_id equals a kingdom_id).
     */
    private function typedScope(array $r, array $order): array
    {
        $scope = $this->scopeOf($r, $order);
        $out = $scope;
        foreach (['park', 'kingdom', 'event', 'unit'] as $t) {
            $out[$t . '_id'] = $scope['scope_type'] === $t ? $scope['scope_id'] : 0;
        }
        return $out;
    }

    private function eventFields(array $r): array
    {
        return [
            'kingdom_id' => (int)$r['kingdom_id'],
            'park_id' => (int)$r['park_id'],
            'unit_id' => (int)$r['unit_id'],
            'owner_player_id' => (int)$r['mundane_id'],
            'status' => (string)$r['status'],
        ];
    }

    private function playerOf(string $sql, int $id): ?array
    {
        $r = $this->fetch($sql, ['id' => $id]);
        return $r === null ? null : ['player_id' => (int)$r['mundane_id']];
    }

    /** One bound query, first row or null; memoised per request. */
    private function fetch(string $sql, array $params): ?array
    {
        $key = $sql . "\0" . json_encode($params);
        if (array_key_exists($key, $this->memo)) {
            return $this->memo[$key];
        }
        $this->db->Clear();
        foreach ($params as $name => $value) {
            $this->db->$name = $value;
        }
        $rs = $this->db->DataSet($sql);
        $err = is_object($rs) && isset($rs->__ERROR[0]) ? $rs->__ERROR[0] : null;
        if (is_array($err) && ($err[1] ?? '00000') !== '00000') {
            throw new \RuntimeException('ApiFacts query failed: SQLSTATE ' . $err[1]);
        }
        $row = null;
        if ($rs && $rs->Next()) {
            $row = $rs->CurrentFieldSet();
        }
        return $this->memo[$key] = $row;
    }
}

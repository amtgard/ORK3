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
     * or suspended with suspended_until empty, zero, or today or later.
     * Website login is stricter and refuses any suspended = 1. active is
     * reported but never makes restricted_now true.
     */
    public function account_state(int $player_id): ?array
    {
        $r = $this->fetch(
            'SELECT active, suspended, suspended_until, penalty_box, park_id, kingdom_id FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = :id',
            ['id' => $player_id]
        );
        if ($r === null) {
            return null;
        }
        $until = $r['suspended_until'] === null ? '' : substr(trim((string)$r['suspended_until']), 0, 10);
        $suspended = (int)$r['suspended'] === 1;
        $effective = $suspended && ($until === '' || $until === '0000-00-00' || strcmp($until, date('Y-m-d')) >= 0);
        $penalty = (int)$r['penalty_box'] === 1;
        return [
            'active' => (int)$r['active'] === 1,
            'suspended' => $suspended,
            'suspended_until' => $until === '' ? null : $until,
            'penalty_box' => $penalty,
            'restricted_now' => $penalty || $effective,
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

    public function player_scope(int $player_id): ?array
    {
        $r = $this->fetch(
            'SELECT m.park_id, m.kingdom_id, m.restricted, d.show_mundane_first, d.show_mundane_last, d.show_email FROM '
            . DB_PREFIX . 'mundane m LEFT JOIN ' . DB_PREFIX . 'mundane_design d ON d.mundane_id = m.mundane_id WHERE m.mundane_id = :id',
            ['id' => $player_id]
        );
        if ($r === null) {
            return null;
        }
        return [
            'park_id' => (int)$r['park_id'],
            'kingdom_id' => (int)$r['kingdom_id'],
            'restricted' => (int)$r['restricted'] === 1,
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

    public function award_row_scope(int $awards_id): ?array
    {
        return $this->playerOf('SELECT mundane_id FROM ' . DB_PREFIX . 'awards WHERE awards_id = :id', $awards_id);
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

    /** kind: line|note|artisan -> court_id */
    public function court_child_scope(string $kind, int $id): ?array
    {
        $sql = match ($kind) {
            'line' => 'SELECT court_id FROM ' . DB_PREFIX . 'court_award WHERE court_award_id = :id',
            'note' => 'SELECT court_id FROM ' . DB_PREFIX . 'court_note WHERE court_note_id = :id',
            'artisan' => 'SELECT a.court_id FROM ' . DB_PREFIX . 'court_award_artisan x JOIN ' . DB_PREFIX
                . 'court_award a ON a.court_award_id = x.court_award_id WHERE x.court_award_artisan_id = :id',
            default => throw new \InvalidArgumentException('Unknown court child kind: ' . $kind),
        };
        $r = $this->fetch($sql, ['id' => $id]);
        return $r === null ? null : ['court_id' => (int)$r['court_id']];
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

    /** kind: question|set|attempt -> kingdom_id (attempt also player_id, the owner). */
    public function qual_scope(string $kind, int $id): ?array
    {
        $sql = match ($kind) {
            'question' => 'SELECT kingdom_id FROM ' . DB_PREFIX . 'qual_question WHERE qual_question_id = :id',
            'set' => 'SELECT kingdom_id FROM ' . DB_PREFIX . 'qual_question_set WHERE qual_question_set_id = :id',
            'attempt' => 'SELECT kingdom_id, player_id FROM ' . DB_PREFIX . 'qual_attempt WHERE qual_attempt_id = :id',
            default => throw new \InvalidArgumentException('Unknown qual kind: ' . $kind),
        };
        $r = $this->fetch($sql, ['id' => $id]);
        if ($r === null) {
            return null;
        }
        $out = ['kingdom_id' => (int)$r['kingdom_id']];
        if ($kind === 'attempt') {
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

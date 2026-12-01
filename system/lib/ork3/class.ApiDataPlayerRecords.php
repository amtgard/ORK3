<?php

/**
 * Player record queries for API v2 (orkservice/Api/src/V2/Resources/PlayerRecordsResource.php and
 * PlayerPrivateResource.php): awards, dues and grants. New SQL for these reads lives here, never in the API layer:
 * bound parameters or (int) casts only (gate 5), public methods have an underscore in their name.
 */
class ApiDataPlayerRecords extends Ork3
{
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * One page of the awards and titles a player holds now (revoked ones are stripped from the player and are not
     * listed), newest first, keyset-paginated on (date DESC, awards_id DESC). Served by the `mundane_id` index; the
     * per-player row count is small (the largest player holds a few hundred), so the sort is a short filesort.
     *
     * @param array{date:string,id:int}|null $after position of the last row of the previous page (from the cursor)
     * @return array{rows: list<array<string,mixed>>, next: array{date:string,id:int}|null}
     */
    public function awards_page(int $player_id, int $limit, ?array $after): array
    {
        $limit = max(1, min(200, $limit));
        if ($after !== null && (!isset($after['date'], $after['id']) || preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$after['date']) !== 1)) {
            throw new \InvalidArgumentException('awards_page: malformed position');
        }
        $this->db->Clear();
        $this->db->pid = $player_id;
        if ($after !== null) {
            $this->db->d1 = (string)$after['date'];
            $this->db->d2 = (string)$after['date'];
            $this->db->aid = (int)$after['id'];
        }
        $rs = $this->db->DataSet(
            'SELECT aw.awards_id, aw.kingdomaward_id, aw.rank, aw.date, aw.given_by_id, aw.by_whom_id, aw.note, aw.custom_name,'
            . ' aw.at_park_id, aw.at_kingdom_id,'
            . ' CASE WHEN ' . \ApiDataEvents::PUBLISHED . ' THEN aw.at_event_id ELSE 0 END AS at_event_id,'
            . ' COALESCE(ka.award_id, NULLIF(aw.award_id, 0)) AS award_id,'
            . ' COALESCE(NULLIF(aw.custom_name, \'\'), ka.name, a.name) AS display_name,'
            . ' GREATEST(IFNULL(a.is_title, 0), IFNULL(ka.is_title, 0), IFNULL(alias.is_title, 0)) AS is_title,'
            . ' COALESCE(alias.title_class, a.title_class, ka.title_class) AS title_class,'
            . ' COALESCE(alias.peerage, a.peerage) AS peerage, COALESCE(alias.officer_role, a.officer_role) AS officer_role,'
            . ' COALESCE(alias.is_ladder, a.is_ladder, 0) AS is_ladder,'
            . ' p.name AS park_name, k.name AS kingdom_name, CASE WHEN ' . \ApiDataEvents::PUBLISHED . ' THEN e.name ELSE NULL END AS event_name, gm.persona AS given_by, bm.persona AS entered_by'
            . ' FROM ' . DB_PREFIX . 'awards aw'
            . ' LEFT JOIN ' . DB_PREFIX . 'kingdomaward ka ON ka.kingdomaward_id = aw.kingdomaward_id'
            . ' LEFT JOIN ' . DB_PREFIX . 'award a ON a.award_id = ka.award_id'
            . ' LEFT JOIN ' . DB_PREFIX . 'award alias ON alias.award_id = aw.alias_award_id'
            . ' LEFT JOIN ' . DB_PREFIX . 'park p ON p.park_id = aw.at_park_id AND aw.at_park_id > 0'
            . ' LEFT JOIN ' . DB_PREFIX . 'kingdom k ON k.kingdom_id = aw.at_kingdom_id AND aw.at_kingdom_id > 0'
            . ' LEFT JOIN ' . DB_PREFIX . 'event e ON e.event_id = aw.at_event_id AND aw.at_event_id > 0'
            . ' LEFT JOIN ' . DB_PREFIX . 'mundane gm ON gm.mundane_id = aw.given_by_id AND aw.given_by_id > 0'
            . ' LEFT JOIN ' . DB_PREFIX . 'mundane bm ON bm.mundane_id = aw.by_whom_id AND aw.by_whom_id > 0'
            . ' WHERE aw.mundane_id = :pid'
            . ($after !== null ? ' AND (aw.date < :d1 OR (aw.date = :d2 AND aw.awards_id < :aid))' : '')
            . ' ORDER BY aw.date DESC, aw.awards_id DESC'
            . ' LIMIT ' . (int)($limit + 1)
        );
        $this->assertOk($rs, 'awards_page');
        $pseudo = array_map('intval', \Award::pseudoLadderKingdomAwardIds());
        $rows = [];
        while ($rs && $rs->Next()) {
            $row = $rs->CurrentFieldSet();
            if (in_array((int)$row['kingdomaward_id'], $pseudo, true)) {
                $row['is_ladder'] = 1; // a kingdom-original ladder has no catalogue row to say so
            }
            $rows[] = $row;
        }
        $next = null;
        if (count($rows) > $limit) {
            $rows = array_slice($rows, 0, $limit);
            $last = $rows[$limit - 1];
            $next = ['date' => (string)$last['date'], 'id' => (int)$last['awards_id']];
        }
        return ['rows' => $rows, 'next' => $next];
    }

    /**
     * A player's dues records, newest first (at most 200: a player pays once per period). Revoked records only
     * when asked. Served by the `mundane_id` index.
     *
     * @return list<array<string,mixed>>
     */
    public function dues_list(int $player_id, bool $include_revoked): array
    {
        $this->db->Clear();
        $this->db->pid = $player_id;
        $rs = $this->db->DataSet(
            'SELECT d.dues_id, d.kingdom_id, d.park_id, d.created_on, d.dues_from, d.terms, d.dues_until, d.dues_for_life,'
            . ' d.revoked, d.revoked_on, k.name AS kingdom_name, p.name AS park_name'
            . ' FROM ' . DB_PREFIX . 'dues d'
            . ' LEFT JOIN ' . DB_PREFIX . 'kingdom k ON k.kingdom_id = d.kingdom_id AND d.kingdom_id > 0'
            . ' LEFT JOIN ' . DB_PREFIX . 'park p ON p.park_id = d.park_id AND d.park_id > 0'
            . ' WHERE d.mundane_id = :pid' . ($include_revoked ? '' : ' AND d.revoked = 0')
            . ' ORDER BY d.dues_id DESC LIMIT 200'
        );
        $this->assertOk($rs, 'dues_list');
        $rows = [];
        while ($rs && $rs->Next()) {
            $rows[] = $rs->CurrentFieldSet();
        }
        return $rows;
    }

    /**
     * The grants a player holds, with the name of the scope each applies to (at most 500). Same precedence as the
     * website's grant listing: unit, event, kingdom, park.
     *
     * @return list<array{authorization_id:int,role:string,scope_type:string,scope_id:int,scope_name:?string,modified:string}>
     */
    public function authorization_list(int $player_id): array
    {
        if ($player_id <= 0) {
            return [];
        }
        $this->db->Clear();
        $this->db->pid = $player_id;
        $rs = $this->db->DataSet(
            'SELECT a.authorization_id, a.role, a.park_id, a.kingdom_id, a.event_id, a.unit_id, a.modified,'
            . ' p.name AS park_name, k.name AS kingdom_name, e.name AS event_name, u.name AS unit_name'
            . ' FROM ' . DB_PREFIX . 'authorization a'
            . ' LEFT JOIN ' . DB_PREFIX . 'park p ON p.park_id = a.park_id AND a.park_id > 0'
            . ' LEFT JOIN ' . DB_PREFIX . 'kingdom k ON k.kingdom_id = a.kingdom_id AND a.kingdom_id > 0'
            . ' LEFT JOIN ' . DB_PREFIX . 'event e ON e.event_id = a.event_id AND a.event_id > 0'
            . ' LEFT JOIN ' . DB_PREFIX . 'unit u ON u.unit_id = a.unit_id AND a.unit_id > 0'
            . ' WHERE a.mundane_id = :pid ORDER BY a.authorization_id LIMIT 500'
        );
        $this->assertOk($rs, 'authorization_list');
        $out = [];
        while ($rs && $rs->Next()) {
            if ((int)$rs->unit_id > 0) {
                [$type, $id, $name] = ['unit', (int)$rs->unit_id, (string)$rs->unit_name];
            } elseif ((int)$rs->event_id > 0) {
                [$type, $id, $name] = ['event', (int)$rs->event_id, (string)$rs->event_name];
            } elseif ((int)$rs->kingdom_id > 0) {
                [$type, $id, $name] = ['kingdom', (int)$rs->kingdom_id, (string)$rs->kingdom_name];
            } elseif ((int)$rs->park_id > 0) {
                [$type, $id, $name] = ['park', (int)$rs->park_id, (string)$rs->park_name];
            } else {
                [$type, $id, $name] = ['ork', 0, null];
            }
            $out[] = [
                'authorization_id' => (int)$rs->authorization_id,
                'role' => (string)$rs->role,
                'scope_type' => $type,
                'scope_id' => $id,
                'scope_name' => $name,
                'modified' => (string)$rs->modified,
            ];
        }
        return $out;
    }

    /**
     * The milestone types the player switched off on their profile (mundane_design.milestone_config, a JSON map of
     * type => bool). The website hides those types from every viewer. A missing or unreadable config hides nothing.
     *
     * @return list<string> milestone types to hide
     */
    public function milestone_hidden_types(int $player_id): array
    {
        $this->db->Clear();
        $this->db->pid = $player_id;
        $rs = $this->db->DataSet('SELECT milestone_config FROM ' . DB_PREFIX . 'mundane_design WHERE mundane_id = :pid LIMIT 1');
        $this->assertOk($rs, 'milestone_hidden_types');
        $cfg = null;
        if ($rs && $rs->Next()) {
            $cfg = json_decode((string)$rs->milestone_config, true);
        }
        $hidden = [];
        foreach (is_array($cfg) ? $cfg : [] as $type => $on) {
            if (is_string($type) && !$on) {
                $hidden[] = $type;
            }
        }
        return $hidden;
    }

    /**
     * Awards still held by the player (mundane_id = player) that carry revoked = 1. Production has a few dozen such
     * rows; the website lists them with the player's awards AND the officer view of revoked awards includes them, so
     * the revoked list adds them to what Player::GetRevokedAwardsForPlayer (which reads stripped_from) returns.
     * Classified like the domain: an office or title is "title", everything else "award".
     *
     * @return list<array<string,mixed>>
     */
    public function revoked_held_awards(int $player_id): array
    {
        $this->db->Clear();
        $this->db->pid = $player_id;
        $rs = $this->db->DataSet(
            'SELECT a.awards_id, a.rank, a.date, a.revoked_at, a.revocation,'
            . ' COALESCE(NULLIF(a.custom_name, \'\'), ka.name, alias.name, aw.name) AS award_name, m.persona AS revoked_by,'
            . ' (COALESCE(alias.officer_role, aw.officer_role) NOT IN (\'none\') AND COALESCE(alias.officer_role, aw.officer_role) IS NOT NULL'
            . '  OR GREATEST(IFNULL(ka.is_title, 0), IFNULL(alias.is_title, 0), IFNULL(aw.is_title, 0)) = 1) AS is_title'
            . ' FROM ' . DB_PREFIX . 'awards a'
            . ' LEFT JOIN ' . DB_PREFIX . 'kingdomaward ka ON a.kingdomaward_id = ka.kingdomaward_id'
            . ' LEFT JOIN ' . DB_PREFIX . 'award aw ON a.award_id = aw.award_id'
            . ' LEFT JOIN ' . DB_PREFIX . 'award alias ON alias.award_id = a.alias_award_id'
            . ' LEFT JOIN ' . DB_PREFIX . 'mundane m ON a.revoked_by_id = m.mundane_id AND a.revoked_by_id > 0'
            . ' WHERE a.mundane_id = :pid AND a.revoked = 1 ORDER BY a.awards_id DESC LIMIT 200'
        );
        $this->assertOk($rs, 'revoked_held_awards');
        $rows = [];
        while ($rs && $rs->Next()) {
            $rows[] = $rs->CurrentFieldSet();
        }
        return $rows;
    }

    private function assertOk($rs, string $method): void
    {
        $err = is_object($rs) && isset($rs->__ERROR[0]) ? $rs->__ERROR[0] : null;
        if (is_array($err) && ($err[1] ?? '00000') !== '00000') {
            throw new \RuntimeException('ApiDataPlayerRecords::' . $method . ' failed: SQLSTATE ' . $err[1]);
        }
    }
}

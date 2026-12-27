<?php

/**
 * Search queries for API v2 (orkservice/Api/src/V2/Resources/SearchResource.php and PlayerSearchResource.php),
 * ruling P2-12. They replace the legacy SearchService::* methods, which v2 never calls: those leak usernames and
 * restricted players' real names, concatenate the search term into SQL, and cache by a truncated prefix.
 *
 * Rules every method here follows:
 *  - the term is always a BOUND parameter (wildcards in it are escaped); no caller text reaches the SQL string;
 *  - a player always matches by persona. given_name, surname and username match ONLY inside the scope the caller
 *    was granted by the layer above (names_all for an admin, or one kingdom or one park for an officer), and a
 *    restricted player is not special-cased because an officer or admin may see those names on the profile;
 *  - suspended and inactive players, Legends, retired parks, kingdoms and units are left out unless asked for
 *    (a Legend is never included);
 *  - results are capped by an int limit and ordered by a unique key tail so a result never reshuffles.
 * No auth logic lives here: the resource decides which of names_all / names_kingdom_id / names_park_id to pass.
 * Public methods have an underscore in their name (the JSON service exposes every other public method).
 */
class ApiDataSearch extends Ork3
{
    /** A kingdom and its active principalities (Kingdom::GetFamilyKingdomIds): the named kingdom is :nk / :nk2. */
    private const FAMILY_NK = 'm.kingdom_id IN (SELECT fk.kingdom_id FROM ' . DB_PREFIX . "kingdom fk WHERE fk.kingdom_id = :nk OR (fk.parent_kingdom_id = :nk2 AND fk.active = 'Active'))";
    /** The same for the scope filter: the kingdom is :sk / :sk2. */
    private const FAMILY_SK = 'm.kingdom_id IN (SELECT fs.kingdom_id FROM ' . DB_PREFIX . "kingdom fs WHERE fs.kingdom_id = :sk OR (fs.parent_kingdom_id = :sk2 AND fs.active = 'Active'))";

    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Players matching $q, at most $limit rows.
     *
     * @param bool $include_inactive also retired players (active = 0); suspended players are a separate flag
     * @param bool $include_legends also Legends (In Memoriam profiles), which are hidden by default for every caller
     * @param string $scope global | kingdom_own | kingdom_exclude | kingdom_all | park_own | park_exclude | park_all
     *        (own: only that kingdom or park; exclude: everyone else; all: everyone, that kingdom or park first)
     * @param int $names_kingdom_id when > 0 (and names_all is false) given_name, surname and username also match, for players
     *        whose home kingdom is this one
     * @param int $names_park_id the same for one home park
     * @return list<array<string,mixed>> mundane_id, persona, park_id, park_name, kingdom_id, kingdom_name, active,
     *         suspended, is_legend, banned
     */
    public function player_matches(
        string $q,
        int $limit,
        bool $include_inactive,
        bool $include_suspended,
        bool $include_legends,
        string $scope,
        int $kingdom_id,
        int $park_id,
        bool $names_all,
        int $names_kingdom_id,
        int $names_park_id
    ): array {
        $limit = max(0, min(50, $limit));
        if ($limit === 0 || $q === '') {
            return [];
        }
        $p = [];
        $p['t1'] = $this->like($q);

        $sql = 'SELECT m.mundane_id, m.persona, m.park_id, p.name AS park_name, m.kingdom_id, k.name AS kingdom_name,'
            . ' m.active, m.suspended, m.is_legend, m.penalty_box AS banned'
            . ' FROM ' . DB_PREFIX . 'mundane m'
            . ' LEFT JOIN ' . DB_PREFIX . 'park p ON p.park_id = m.park_id'
            . ' LEFT JOIN ' . DB_PREFIX . 'kingdom k ON k.kingdom_id = m.kingdom_id'
            . ' WHERE LENGTH(m.persona) > 0';
        if (!$include_legends) {
            $sql .= ' AND m.is_legend = 0';
        }
        if (!$include_inactive) {
            $sql .= $include_legends ? ' AND (m.active = 1 OR m.is_legend = 1)' : ' AND m.active = 1';
        }
        if (!$include_suspended) {
            $sql .= ' AND m.suspended = 0';
        }

        // The match. Persona for everyone; the real-name and username branch only where the caller was granted it.
        $match = $this->fold('m.persona') . ' LIKE :t1';
        if ($names_all) {
            $p['t2'] = $this->like($q);
            $p['t3'] = $this->like($q);
            $p['t4'] = $this->like($q);
            $match .= ' OR ' . $this->fold('m.given_name') . ' LIKE :t2 OR ' . $this->fold('m.surname') . ' LIKE :t3 OR ' . $this->fold('m.username') . ' LIKE :t4';
        } elseif ($names_kingdom_id > 0) {
            $p['t2'] = $this->like($q);
            $p['t3'] = $this->like($q);
            $p['t4'] = $this->like($q);
            $p['nk'] = $names_kingdom_id;
            $p['nk2'] = $names_kingdom_id;
            $match .= ' OR (' . self::FAMILY_NK . ' AND (' . $this->fold('m.given_name') . ' LIKE :t2 OR ' . $this->fold('m.surname') . ' LIKE :t3 OR ' . $this->fold('m.username') . ' LIKE :t4))';
        } elseif ($names_park_id > 0) {
            $p['t2'] = $this->like($q);
            $p['t3'] = $this->like($q);
            $p['t4'] = $this->like($q);
            $p['np'] = $names_park_id;
            $match .= ' OR (m.park_id = :np AND (' . $this->fold('m.given_name') . ' LIKE :t2 OR ' . $this->fold('m.surname') . ' LIKE :t3 OR ' . $this->fold('m.username') . ' LIKE :t4))';
        }
        $sql .= ' AND (' . $match . ')';

        // The scope filter.
        if ($scope === 'kingdom_own' || $scope === 'kingdom_exclude') {
            $p['sk'] = $kingdom_id;
            $p['sk2'] = $kingdom_id;
            $sql .= $scope === 'kingdom_own' ? ' AND ' . self::FAMILY_SK : ' AND NOT ' . self::FAMILY_SK;
        } elseif ($scope === 'park_own' || $scope === 'park_exclude') {
            $p['sp'] = $park_id;
            $sql .= $scope === 'park_own' ? ' AND m.park_id = :sp' : ' AND m.park_id <> :sp';
        }

        // Order: active first, the preferred park then kingdom first, then persona; the id makes it total.
        $order = ' ORDER BY m.active DESC, m.suspended ASC';
        if ($park_id > 0) {
            $p['op'] = $park_id;
            $order .= ', (m.park_id = :op) DESC';
        }
        if ($kingdom_id > 0) {
            $p['ok'] = $kingdom_id;
            $order .= ', (m.kingdom_id = :ok) DESC';
        }
        $order .= ', m.persona, m.mundane_id';

        return $this->rows($sql . $order . ' LIMIT ' . (int)$limit, 'player_matches', $p);
    }

    /**
     * Parks whose name or abbreviation matches, at most $limit.
     *
     * @return list<array<string,mixed>> park_id, name, abbreviation, kingdom_id, kingdom_name, active
     */
    public function park_matches(string $q, int $limit, bool $include_inactive, int $prefer_kingdom_id, int $prefer_park_id): array
    {
        $limit = max(0, min(50, $limit));
        if ($limit === 0 || $q === '') {
            return [];
        }
        $p = [];
        $p['t1'] = $this->like($q);
        $p['t2'] = $this->like($q);
        $sql = 'SELECT p.park_id, p.name, p.abbreviation, p.kingdom_id, k.name AS kingdom_name, p.active'
            . ' FROM ' . DB_PREFIX . 'park p'
            . ' LEFT JOIN ' . DB_PREFIX . 'kingdom k ON k.kingdom_id = p.kingdom_id'
            . ' WHERE (' . $this->fold('p.name') . ' LIKE :t1 OR p.abbreviation LIKE :t2)';
        if (!$include_inactive) {
            $sql .= " AND p.active = 'Active'";
        }
        $order = ' ORDER BY ';
        if ($prefer_park_id > 0) {
            $p['op'] = $prefer_park_id;
            $order .= '(p.park_id = :op) DESC, ';
        }
        if ($prefer_kingdom_id > 0) {
            $p['ok'] = $prefer_kingdom_id;
            $order .= '(p.kingdom_id = :ok) DESC, ';
        }
        $order .= 'p.name, p.park_id';
        return $this->rows($sql . $order . ' LIMIT ' . (int)$limit, 'park_matches', $p);
    }

    /**
     * Kingdoms whose name or abbreviation matches, at most $limit.
     *
     * @return list<array<string,mixed>> kingdom_id, name, abbreviation, active
     */
    public function kingdom_matches(string $q, int $limit, bool $include_inactive): array
    {
        $limit = max(0, min(50, $limit));
        if ($limit === 0 || $q === '') {
            return [];
        }
        $p = [];
        $p['t1'] = $this->like($q);
        $p['t2'] = $this->like($q);
        $sql = 'SELECT k.kingdom_id, k.name, k.abbreviation, k.active FROM ' . DB_PREFIX . 'kingdom k'
            . ' WHERE (' . $this->fold('k.name') . ' LIKE :t1 OR k.abbreviation LIKE :t2)';
        if (!$include_inactive) {
            $sql .= " AND k.active = 'Active'";
        }
        return $this->rows($sql . ' ORDER BY k.name, k.kingdom_id LIMIT ' . (int)$limit, 'kingdom_matches', $p);
    }

    /**
     * Units whose name matches, at most $limit.
     *
     * @return list<array<string,mixed>> unit_id, name, type, active
     */
    public function unit_matches(string $q, int $limit, bool $include_inactive): array
    {
        $limit = max(0, min(50, $limit));
        if ($limit === 0 || $q === '') {
            return [];
        }
        $p = [];
        $p['t1'] = $this->like($q);
        $sql = 'SELECT u.unit_id, u.name, u.type, u.active FROM ' . DB_PREFIX . 'unit u'
            . ' WHERE ' . $this->fold('u.name') . ' LIKE :t1';
        if (!$include_inactive) {
            $sql .= " AND u.active = 'Active'";
        }
        return $this->rows($sql . ' ORDER BY u.name, u.unit_id LIMIT ' . (int)$limit, 'unit_matches', $p);
    }

    /**
     * Places for the location picker: kingdoms and parks by name (retired ones too, with their `active` flag: they matter for past dates), and published events that have an
     * occurrence covering $date (the P2-28 list rule: a draft is never listed here).
     *
     * @param string $date Y-m-d, validated by the caller
     * @return array{kingdoms: list<array<string,mixed>>, parks: list<array<string,mixed>>, events: list<array<string,mixed>>}
     */
    public function location_matches(string $q, string $date, int $limit): array
    {
        $limit = max(0, min(20, $limit));
        $out = ['kingdoms' => [], 'parks' => [], 'events' => []];
        if ($limit === 0 || $q === '' || preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            return $out;
        }

        $p = [];
        $p['t1'] = $this->like($q);
        $out['kingdoms'] = $this->rows(
            'SELECT k.kingdom_id, k.name AS kingdom_name, k.active FROM ' . DB_PREFIX . 'kingdom k'
            . ' WHERE ' . $this->fold('k.name', $p) . ' LIKE :t1'
            . ' ORDER BY k.name, k.kingdom_id LIMIT ' . (int)$limit,
            'location_matches.kingdoms',
            $p
        );

        $p = [];
        $p['t1'] = $this->like($q);
        $out['parks'] = $this->rows(
            'SELECT p.park_id, p.name AS park_name, p.kingdom_id, k.name AS kingdom_name, p.active FROM ' . DB_PREFIX . 'park p'
            . ' LEFT JOIN ' . DB_PREFIX . 'kingdom k ON k.kingdom_id = p.kingdom_id'
            . ' WHERE ' . $this->fold('p.name', $p) . ' LIKE :t1'
            . ' ORDER BY p.name, p.park_id LIMIT ' . (int)$limit,
            'location_matches.parks',
            $p
        );

        $p = [];
        $p['t1'] = $this->like($q);
        $p['d1'] = $date;
        $p['d2'] = $date;
        $out['events'] = $this->rows(
            'SELECT e.event_id, e.name AS event_name, e.kingdom_id, k.name AS kingdom_name, e.park_id, p.name AS park_name,'
            . ' cd.event_calendardetail_id'
            . ' FROM ' . DB_PREFIX . 'event e'
            . ' JOIN ' . DB_PREFIX . 'event_calendardetail cd ON cd.event_id = e.event_id'
            . ' LEFT JOIN ' . DB_PREFIX . 'kingdom k ON k.kingdom_id = e.kingdom_id'
            . ' LEFT JOIN ' . DB_PREFIX . 'park p ON p.park_id = e.park_id'
            . ' WHERE ' . \ApiDataEvents::PUBLISHED . ' AND ' . $this->fold('e.name', $p) . ' LIKE :t1'
            . ' AND cd.event_start < DATE_ADD(:d1, INTERVAL 1 DAY) AND cd.event_end >= :d2'
            . ' ORDER BY cd.event_start, e.event_id, cd.event_calendardetail_id LIMIT ' . (int)$limit,
            'location_matches.events',
            $p
        );
        return $out;
    }

    /** '%term%' for a bound LIKE: punctuation folded like the columns, and the LIKE wildcards escaped. */
    private function like(string $q): string
    {
        $folded = strtr($q, [
            "\u{2019}" => "'", "\u{2018}" => "'", "\u{201C}" => '"', "\u{201D}" => '"',
            "\u{2014}" => '-', "\u{2013}" => '-', "\u{00A0}" => ' ', "\u{02DC}" => '~',
        ]);
        return '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $folded) . '%';
    }

    /** The column with the same typographic punctuation folded to ASCII that like() applies to the term. */
    private function fold(string $col): string
    {
        return 'REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(' . $col
            . ", '\u{2019}', ''''), '\u{2018}', ''''), '\u{201C}', '\"'), '\u{201D}', '\"'),"
            . " '\u{2014}', '-'), '\u{2013}', '-'), '\u{00A0}', ' '), '\u{02DC}', '~')";
    }

    /**
     * @param array<string,mixed> $params named binds
     * @return list<array<string,mixed>>
     */
    private function rows(string $sql, string $what, array $params): array
    {
        $this->db->Clear();
        foreach ($params as $name => $value) {
            $this->db->{(string)$name} = $value;
        }
        $rs = $this->db->DataSet($sql);
        $err = is_object($rs) && isset($rs->__ERROR[0]) ? $rs->__ERROR[0] : null;
        if (is_array($err) && ($err[1] ?? '00000') !== '00000') {
            throw new \RuntimeException('ApiDataSearch::' . $what . ' failed: SQLSTATE ' . $err[1]);
        }
        $rows = [];
        while ($rs && $rs->Next()) {
            $rows[] = $rs->CurrentFieldSet();
        }
        return $rows;
    }
}

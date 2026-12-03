<?php

/**
 * Global award catalogue writes for API v2 (orkservice/Api/src/V2/Resources/AwardCatalogWriteResource.php, W-26).
 *
 * `Award::EditAward` fatals (it finds through `kingdomaward`, which is never constructed) and `Award::RemoveAward`
 * deletes the definition without looking at the rows that point at it, so this wrapper does the three writes itself
 * with bound SQL. It never calls a path that flushes memcached, and it never touches `is_ladder` or `is_title` after a
 * row exists: those two flags decide which awards are ranked ladders (`Award::effectiveIsLadder`, the global ranked
 * ladders being `is_ladder = 1` except Walker in the Middle, id 31) and which are titles, so flipping one would silently
 * re-rank or re-label every award already given.
 *
 * Public methods have an underscore (the v1 JSON bridge exposes any public method without one).
 */
class ApiDataAwardCatalog extends Ork3
{
    /** DB enum value for each API peerage value. */
    public const PEERAGE = [
        'none' => 'None', 'knight' => 'Knight', 'squire' => 'Squire', 'man_at_arms' => 'Man-At-Arms', 'page' => 'Page',
        'lords_page' => 'Lords-Page', 'master' => 'Master', 'paragon' => 'Paragon', 'apprentice' => 'Apprentice',
        'kingdom_level_award' => 'Kingdom-Level-Award',
    ];
    /** DB enum value for each API officer role. */
    public const OFFICER_ROLE = [
        'none' => 'none', 'kingdom' => 'kingdom', 'park' => 'park', 'principality' => 'principality', 'bod' => 'bod',
        'other_officer' => 'other-officer',
    ];

    public function __construct()
    {
        parent::__construct();
    }

    /** One award definition, or null. @return array<string,mixed>|null */
    public function award_row(int $award_id): ?array
    {
        $this->db->Clear();
        $this->db->aid = $award_id;
        $rs = $this->db->DataSet(
            'SELECT award_id, name, is_ladder, is_title, title_class, peerage, officer_role, deprecate FROM ' . DB_PREFIX
            . 'award WHERE award_id = :aid'
        );
        $rows = $this->rows($rs, 'award_row');

        return $rows[0] ?? null;
    }

    /** Whether another award already has the name (case-insensitive by the column collation). */
    public function award_name_taken(string $name, int $except_id = 0): bool
    {
        $this->db->Clear();
        $this->db->nm = $name;
        $this->db->xid = $except_id;
        $rs = $this->db->DataSet('SELECT award_id FROM ' . DB_PREFIX . 'award WHERE name = :nm AND award_id <> :xid LIMIT 1');

        return $this->rows($rs, 'award_name_taken') !== [];
    }

    /**
     * Every row that points at the definition.
     *
     * `custom_titles` counts player rows that name the award through `awards.alias_award_id` (Custom Titles, migration
     * 2026-04-14-custom-titles.sql); such a row's own `award_id` is a sentinel, so it is invisible to `player_awards`.
     *
     * @return array{kingdom_awards:int,player_awards:int,custom_titles:int,court_awards:int,recommendations:int}
     */
    public function award_references(int $award_id): array
    {
        $out = [];
        $tables = [
            'kingdom_awards' => ['kingdomaward', 'award_id'], 'player_awards' => ['awards', 'award_id'],
            'custom_titles' => ['awards', 'alias_award_id'], 'court_awards' => ['court_award', 'award_id'],
            'recommendations' => ['recommendations', 'award_id'],
        ];
        foreach ($tables as $name => [$table, $column]) {
            $this->db->Clear();
            $this->db->aid = $award_id;
            $rs = $this->db->DataSet('SELECT COUNT(*) AS n FROM ' . DB_PREFIX . $table . ' WHERE ' . $column . ' = :aid'); // sql-gate: ok - $table and $column come from the literal map above
            $rows = $this->rows($rs, 'award_references');
            $out[$name] = (int)($rows[0]['n'] ?? 0);
        }

        return $out;
    }

    /**
     * POST /awards. The name is unique in the catalogue (checked under a named lock so two creates cannot both pass);
     * a taken name answers status 3 (409). The new id is read back by name (it is unique) and answered in `Detail`.
     *
     * @param array{name:string,is_ladder:bool,is_title:bool,title_class:int,peerage:string,officer_role:string} $in API values
     * @return array{Status:int,Error:string,Detail:mixed}
     */
    public function create_award(array $in): array
    {
        $locks = new ApiNamedLock();
        $lock = ApiNamedLock::lock_name('awardcatalog');
        if (!$locks->acquire_lock($lock, 5)) {
            return $this->fail(3, 'The award catalogue is being changed; try again.');
        }
        try {
            if ($this->award_name_taken((string)$in['name'])) {
                return $this->fail(3, 'An award with that name already exists.');
            }
            $this->db->Clear();
            $this->db->nm = (string)$in['name'];
            $this->db->lad = !empty($in['is_ladder']) ? 1 : 0;
            $this->db->ttl = !empty($in['is_title']) ? 1 : 0;
            $this->db->tc = (int)$in['title_class'];
            $this->db->pe = self::PEERAGE[$in['peerage']];
            $this->db->orole = self::OFFICER_ROLE[$in['officer_role']];
            $ok = $this->db->ExecuteChecked(
                'INSERT INTO ' . DB_PREFIX . 'award (name, proposed_name, deprecate, is_ladder, is_title, title_class, peerage, officer_role)'
                . " VALUES (:nm, '', 0, :lad, :ttl, :tc, :pe, :orole)"
            );
            if (!$ok) {
                return $this->fail(1, 'The award could not be saved.');
            }
            $this->db->Clear();
            $this->db->nm = (string)$in['name'];
            $rs = $this->db->DataSet('SELECT award_id FROM ' . DB_PREFIX . 'award WHERE name = :nm ORDER BY award_id DESC LIMIT 1');
            $rows = $this->rows($rs, 'create_award');
            if ($rows === []) {
                return $this->fail(1, 'The award could not be saved.');
            }

            return ['Status' => 0, 'Error' => '', 'Detail' => (int)$rows[0]['award_id']];
        } finally {
            $locks->release_all([$lock]);
        }
    }

    /**
     * PATCH /awards/{id}: only `name`, `title_class`, `peerage`, `officer_role` and `deprecated`, the keys present in
     * $changes. A new name must be free (status 3). Changing `peerage` or `officer_role` of an award that player awards
     * already use is refused (status 3): those two decide what a holder is (a knight, an officer), so the change would
     * silently alter existing standing. That check and the UPDATE are check-then-update under the catalogue lock only:
     * a grant of the award (or a Custom Title alias) made by another route between the two is not blocked (M1).
     * Status 4 when the award does not exist.
     *
     * @param array<string,mixed> $changes
     * @return array{Status:int,Error:string,Detail:mixed}
     */
    public function update_award(int $award_id, array $changes): array
    {
        $locks = new ApiNamedLock();
        $lock = ApiNamedLock::lock_name('awardcatalog');
        if (!$locks->acquire_lock($lock, 5)) {
            return $this->fail(3, 'The award catalogue is being changed; try again.');
        }
        try {
            $row = $this->award_row($award_id);
            if ($row === null) {
                return $this->fail(4, 'There is no such award.');
            }
            if (array_key_exists('name', $changes) && $changes['name'] !== $row['name'] && $this->award_name_taken((string)$changes['name'], $award_id)) {
                return $this->fail(3, 'An award with that name already exists.');
            }
            $newPeerage = array_key_exists('peerage', $changes) ? self::PEERAGE[$changes['peerage']] : null;
            $newRole = array_key_exists('officer_role', $changes) ? self::OFFICER_ROLE[$changes['officer_role']] : null;
            $changesStanding = ($newPeerage !== null && strcasecmp($newPeerage, (string)$row['peerage']) !== 0)
                || ($newRole !== null && strcasecmp($newRole, (string)$row['officer_role']) !== 0);
            if ($changesStanding) {
                $refs = $this->award_references($award_id);
                $given = $refs['player_awards'] + $refs['kingdom_awards'] + $refs['custom_titles'];
                if ($given > 0) {
                    return $this->fail(3, sprintf(
                        'The award is in use (%d kingdom awards, %d player awards, %d custom titles), so its peerage and office cannot change.',
                        $refs['kingdom_awards'],
                        $refs['player_awards'],
                        $refs['custom_titles']
                    ));
                }
            }
            $sets = [];
            $this->db->Clear();
            $this->db->aid = $award_id;
            if (array_key_exists('name', $changes)) {
                $sets[] = 'name = :nm';
                $this->db->nm = (string)$changes['name'];
            }
            if (array_key_exists('title_class', $changes)) {
                $sets[] = 'title_class = :tc';
                $this->db->tc = (int)$changes['title_class'];
            }
            if ($newPeerage !== null) {
                $sets[] = 'peerage = :pe';
                $this->db->pe = $newPeerage;
            }
            if ($newRole !== null) {
                $sets[] = 'officer_role = :orole';
                $this->db->orole = $newRole;
            }
            if (array_key_exists('deprecated', $changes)) {
                $sets[] = 'deprecate = :dep';
                $this->db->dep = !empty($changes['deprecated']) ? 1 : 0;
            }
            if ($sets === []) {
                return ['Status' => 0, 'Error' => '', 'Detail' => ''];
            }
            if (!$this->db->ExecuteChecked('UPDATE ' . DB_PREFIX . 'award SET ' . implode(', ', $sets) . ' WHERE award_id = :aid')) {
                return $this->fail(1, 'The award could not be saved.');
            }

            return ['Status' => 0, 'Error' => '', 'Detail' => ''];
        } finally {
            $locks->release_all([$lock]);
        }
    }

    /**
     * DELETE /awards/{id}. Refused (status 3, the counts in `Detail`) while any kingdom award, player award, court award
     * or recommendation points at it, or a Custom Title names it as its alias; nothing is ever cascaded. The reference test and the delete are ONE statement, so
     * a grant that lands between a count and the delete cannot be orphaned. Status 4 when the award does not exist.
     *
     * @return array{Status:int,Error:string,Detail:mixed}
     */
    public function delete_award(int $award_id): array
    {
        if ($this->award_row($award_id) === null) {
            return $this->fail(4, 'There is no such award.');
        }
        $p = DB_PREFIX;
        $this->db->Clear();
        $this->db->aid = $award_id;
        $this->db->a1 = $award_id;
        $this->db->a2 = $award_id;
        $this->db->a3 = $award_id;
        $this->db->a4 = $award_id;
        $this->db->a5 = $award_id;
        $ok = $this->db->ExecuteChecked(
            "DELETE FROM {$p}award WHERE award_id = :aid"
            . " AND NOT EXISTS (SELECT 1 FROM {$p}kingdomaward WHERE award_id = :a1)"
            . " AND NOT EXISTS (SELECT 1 FROM {$p}awards WHERE award_id = :a2)"
            . " AND NOT EXISTS (SELECT 1 FROM {$p}court_award WHERE award_id = :a3)"
            . " AND NOT EXISTS (SELECT 1 FROM {$p}recommendations WHERE award_id = :a4)"
            . " AND NOT EXISTS (SELECT 1 FROM {$p}awards WHERE alias_award_id = :a5)"
        );
        if (!$ok) {
            return $this->fail(1, 'The award could not be removed.');
        }
        if ($this->award_row($award_id) === null) {
            return ['Status' => 0, 'Error' => '', 'Detail' => ''];
        }
        $refs = $this->award_references($award_id);

        return $this->fail(3, sprintf(
            'The award is still in use (%d kingdom awards, %d player awards, %d custom titles, %d court awards, %d recommendations); it cannot be removed.',
            $refs['kingdom_awards'],
            $refs['player_awards'],
            $refs['custom_titles'],
            $refs['court_awards'],
            $refs['recommendations']
        ));
    }

    /** @return array{Status:int,Error:string,Detail:mixed} */
    private function fail(int $status, string $detail): array
    {
        return ['Status' => $status, 'Error' => '', 'Detail' => $detail];
    }

    /** @return list<array<string,mixed>> */
    private function rows($rs, string $method): array
    {
        $err = is_object($rs) && isset($rs->__ERROR[0]) ? $rs->__ERROR[0] : null;
        if (is_array($err) && ($err[1] ?? '00000') !== '00000') {
            throw new \RuntimeException('ApiDataAwardCatalog::' . $method . ' failed: SQLSTATE ' . $err[1]);
        }
        $rows = [];
        while ($rs && $rs->Next()) {
            $rows[] = $rs->CurrentFieldSet();
        }

        return $rows;
    }
}

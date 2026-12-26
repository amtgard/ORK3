<?php

/**
 * Data access for artisan tags (ork_award_photo_artisan: who made the thing in a
 * photo) and the Artisan Portfolio queries, and nothing else. No authorization:
 * AwardPhoto owns the rules, ArtisanPortfolio shapes the page. startup.php
 * instantiates every class here, so it is reachable as
 * Ork3::$Lib->artisantagstore. NOT in the orkservice/Json whitelist.
 *
 * A row with declined_at set is a tag its artisan removed. It stays, so nobody
 * else can tag them on that photo again. A row with pending set waits for its
 * artisan's approval. Every public read of "who made this" takes approvedSql(),
 * which skips both. note says what the artisan did. A row with hidden set is
 * left out of that artisan's own portfolio and nothing else: the credit stays.
 *
 * Transactions and locks are AwardPhotoStore's; both stores share one handle.
 */
class ArtisanTagStore extends Ork3
{
    // -----------------------------------------------------------------------
    // Reads
    // -----------------------------------------------------------------------

    /** THE "this tag counts" rule over a tag row aliased $t: not declined, not pending. */
    private function approvedSql(string $t = 't'): string
    {
        return $t . '.declined_at IS NULL AND ' . $t . '.pending = 0';
    }

    /** A tag still waiting for its artisan's approval. */
    private function pendingSql(string $t = 't'): string
    {
        return $t . '.declined_at IS NULL AND ' . $t . '.pending = 1';
    }

    /**
     * Approved tags of many photos, in one query.
     *
     * @param int[] $photoIds
     * @return array<int, list<array{MundaneId:int,Persona:string,Note:string}>> photo id => artisans, in tagging order
     */
    public function tagsFor(array $photoIds): array
    {
        return $this->artisansWhere($photoIds, $this->approvedSql('t'));
    }

    /**
     * The tags of many photos still waiting for approval, in one query. Only for
     * the photo's managers: the caller decides who sees it.
     *
     * @param int[] $photoIds
     * @return array<int, list<array{MundaneId:int,Persona:string,Note:string}>>
     */
    public function pendingFor(array $photoIds): array
    {
        return $this->artisansWhere($photoIds, $this->pendingSql('t'));
    }

    private function artisansWhere(array $photoIds, string $rule): array
    {
        $ids = $this->idList($photoIds);
        if ($ids === '') {
            return [];
        }
        $out = [];
        foreach ($this->fetchAll(
            'SELECT t.award_photo_id, t.mundane_id, t.note, m.persona
               FROM ' . DB_PREFIX . 'award_photo_artisan t
               JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = t.mundane_id
              WHERE t.award_photo_id IN (' . $ids . ') AND ' . $rule . '
              ORDER BY t.award_photo_id, t.tagged_at, t.mundane_id'
        ) as $row) {
            $out[(int) $row['award_photo_id']][] = [
                'MundaneId' => (int) $row['mundane_id'],
                'Persona'   => (string) ($row['persona'] ?? ''),
                'Note'      => (string) ($row['note'] ?? ''),
            ];
        }

        return $out;
    }

    /**
     * Every tag row of one photo, declined and pending ones included.
     *
     * @return array<int, array{Declined:bool,Pending:bool,Note:string}> by mundane id
     */
    public function rowsFor(int $photoId): array
    {
        $out = [];
        foreach ($this->fetchAll(
            'SELECT mundane_id, declined_at, pending, note FROM ' . DB_PREFIX . 'award_photo_artisan
              WHERE award_photo_id = ' . $photoId
        ) as $row) {
            $out[(int) $row['mundane_id']] = ['Declined' => !empty($row['declined_at']), 'Pending' => (int) $row['pending'] === 1,
                'Note' => (string) ($row['note'] ?? '')];
        }

        return $out;
    }

    /**
     * Personas of the players that exist among $mundaneIds. Persona only: this
     * never reads given names or surnames.
     *
     * @param int[] $mundaneIds
     * @return array<int, string> mundane id => persona; unknown ids are absent
     */
    public function personas(array $mundaneIds): array
    {
        $ids = $this->idList($mundaneIds);
        if ($ids === '') {
            return [];
        }
        $out = [];
        foreach ($this->fetchAll(
            'SELECT mundane_id, persona FROM ' . DB_PREFIX . 'mundane WHERE mundane_id IN (' . $ids . ')'
        ) as $row) {
            $out[(int) $row['mundane_id']] = (string) ($row['persona'] ?? '');
        }

        return $out;
    }

    /**
     * Recipients of the recommendations whose photos tag $mundaneId (their
     * cached rec lists name this artisan).
     *
     * @return int[]
     */
    public function recRecipientsTagging(int $mundaneId): array
    {
        return array_map('intval', array_column($this->fetchAll(
            'SELECT DISTINCT r.mundane_id
               FROM ' . DB_PREFIX . 'award_photo_artisan t
               JOIN ' . DB_PREFIX . 'award_photo p ON p.award_photo_id = t.award_photo_id
               JOIN ' . DB_PREFIX . 'recommendations r ON r.recommendations_id = p.recommendations_id
              WHERE p.recommendations_id > 0 AND t.mundane_id = ' . $mundaneId
        ), 'mundane_id'));
    }

    // -----------------------------------------------------------------------
    // Portfolio
    // -----------------------------------------------------------------------

    /**
     * THE portfolio visibility predicate over a photo row aliased $p: a direct
     * upload, a live award, or a recommendation whose grant still stands
     * (granted, closed, and the award it was granted as is still live; no award
     * link means not visible). The list, the count and the single check all use
     * it; approvedSql() is the other half, applied where the tag is joined.
     */
    private function visibleSql(string $p = 'p'): string
    {
        $live = function (string $a, string $id): string {
            return 'EXISTS (SELECT 1 FROM ' . DB_PREFIX . 'awards ' . $a . '
                             WHERE ' . $id . ' > 0 AND ' . $a . '.awards_id = ' . $id . '
                               AND ' . $a . '.revoked = 0 AND ' . $a . '.mundane_id > 0)';
        };

        return '(' . $p . '.portfolio_mundane_id > 0
             OR ' . $live('va', $p . '.awards_id') . '
             OR EXISTS (SELECT 1 FROM ' . DB_PREFIX . 'recommendations vr
                         WHERE ' . $p . '.recommendations_id > 0 AND vr.recommendations_id = ' . $p . '.recommendations_id
                           AND vr.resolution = \'' . Player::REC_RESOLUTION_GRANTED . '\' AND vr.deleted_by > 0
                           AND ' . $live('vg', 'vr.granted_awards_id') . '))';
    }

    /** FROM of a portfolio query. */
    private function portfolioFrom(): string
    {
        return ' FROM ' . DB_PREFIX . 'award_photo_artisan t
                 JOIN ' . DB_PREFIX . 'award_photo p ON p.award_photo_id = t.award_photo_id';
    }

    /** WHERE of one artisan's portfolio; $hidden for the items they keep out of it. */
    private function portfolioWhere(int $mundaneId, bool $hidden = false): string
    {
        return ' WHERE t.mundane_id = ' . $mundaneId . ' AND t.hidden = ' . (int) $hidden
            . ' AND ' . $this->approvedSql('t') . ' AND ' . $this->visibleSql('p');
    }

    /** WHERE of the tags waiting for one artisan's approval (only direct uploads carry any). */
    private function pendingWhere(int $mundaneId): string
    {
        return ' WHERE t.mundane_id = ' . $mundaneId . ' AND ' . $this->pendingSql('t') . ' AND p.portfolio_mundane_id > 0';
    }

    /** May $photoId appear in a portfolio at all? */
    public function isPortfolioVisible(int $photoId): bool
    {
        return (bool) $this->fetchAll(
            'SELECT p.award_photo_id FROM ' . DB_PREFIX . 'award_photo p
              WHERE p.award_photo_id = ' . $photoId . ' AND ' . $this->visibleSql('p')
        );
    }

    public function portfolioCount(int $mundaneId): int
    {
        if ($mundaneId <= 0) {
            return 0;
        }
        $rows = $this->fetchAll(
            'SELECT COUNT(*) AS n' . $this->portfolioFrom() . $this->portfolioWhere($mundaneId)
        );

        return (int) ($rows[0]['n'] ?? 0);
    }

    public function hiddenCount(int $mundaneId): int
    {
        if ($mundaneId <= 0) {
            return 0;
        }
        $rows = $this->fetchAll(
            'SELECT COUNT(*) AS n' . $this->portfolioFrom() . $this->portfolioWhere($mundaneId, true)
        );

        return (int) ($rows[0]['n'] ?? 0);
    }

    public function pendingCount(int $mundaneId): int
    {
        if ($mundaneId <= 0) {
            return 0;
        }
        $rows = $this->fetchAll(
            'SELECT COUNT(*) AS n' . $this->portfolioFrom() . $this->pendingWhere($mundaneId)
        );

        return (int) ($rows[0]['n'] ?? 0);
    }

    /**
     * One page of an artisan's portfolio, newest first: the photo's own columns
     * plus what the page needs about its target. award_* describe a photo on an
     * award, rec_* one on a recommendation (for permission checks only: never
     * publish them), owner_* a direct upload.
     *
     * @return list<array>
     */
    public function portfolioRows(int $mundaneId, int $limit, int $offset): array
    {
        if ($mundaneId <= 0 || $limit <= 0) {
            return [];
        }

        return $this->itemRows($this->portfolioWhere($mundaneId), $limit, $offset);
    }

    /** The same rows for the photos waiting for $mundaneId's approval, newest first. @return list<array> */
    public function pendingRows(int $mundaneId, int $limit): array
    {
        if ($mundaneId <= 0 || $limit <= 0) {
            return [];
        }

        return $this->itemRows($this->pendingWhere($mundaneId), $limit, 0);
    }

    /** The same rows for what $mundaneId hid, newest first. @return list<array> */
    public function hiddenRows(int $mundaneId, int $limit): array
    {
        if ($mundaneId <= 0 || $limit <= 0) {
            return [];
        }

        return $this->itemRows($this->portfolioWhere($mundaneId, true), $limit, 0);
    }

    private function itemRows(string $where, int $limit, int $offset): array
    {
        return $this->fetchAll(
            'SELECT p.*, t.note AS own_note,
                    aw.mundane_id AS award_recipient_id, aw.date AS award_date,
                    IF(aw.custom_name <> \'\', aw.custom_name, IFNULL(ka.name, a.name)) AS award_name,
                    am.persona AS award_recipient_persona, am.park_id AS award_park_id,
                    r.mundane_id AS rec_recipient_id, r.recommended_by_id AS rec_author_id,
                    r.monarchy_only AS rec_monarchy_only, r.passed_to_local AS rec_passed_to_local,
                    rm.kingdom_id AS rec_kingdom_id, rm.park_id AS rec_park_id,
                    om.park_id AS owner_park_id, om.persona AS owner_persona, mf.persona AS made_for_persona'
            . $this->portfolioFrom() . '
               LEFT JOIN ' . DB_PREFIX . 'awards aw ON p.awards_id > 0 AND aw.awards_id = p.awards_id
               LEFT JOIN ' . DB_PREFIX . 'kingdomaward ka ON ka.kingdomaward_id = aw.kingdomaward_id
               LEFT JOIN ' . DB_PREFIX . 'award a ON a.award_id = IF(aw.award_id > 0, aw.award_id, ka.award_id)
               LEFT JOIN ' . DB_PREFIX . 'mundane am ON am.mundane_id = aw.mundane_id
               LEFT JOIN ' . DB_PREFIX . 'recommendations r ON p.recommendations_id > 0 AND r.recommendations_id = p.recommendations_id
               LEFT JOIN ' . DB_PREFIX . 'mundane rm ON rm.mundane_id = r.mundane_id
               LEFT JOIN ' . DB_PREFIX . 'mundane om ON p.portfolio_mundane_id > 0 AND om.mundane_id = p.portfolio_mundane_id
               LEFT JOIN ' . DB_PREFIX . 'mundane mf ON p.made_for_id > 0 AND mf.mundane_id = p.made_for_id'
            . $where . '
              ORDER BY p.created_at DESC, p.award_photo_id DESC
              LIMIT ' . (int) $limit . ' OFFSET ' . max(0, $offset)
        );
    }

    // -----------------------------------------------------------------------
    // Writes
    // -----------------------------------------------------------------------

    public function add(int $photoId, int $mundaneId, int $taggedBy, bool $pending = false): bool
    {
        return $this->run(
            'INSERT INTO ' . DB_PREFIX . 'award_photo_artisan (award_photo_id, mundane_id, tagged_by, tagged_at, pending)
             VALUES (' . $photoId . ', ' . $mundaneId . ', ' . $taggedBy . ', NOW(), ' . (int) $pending . ')'
        );
    }

    /** $note is stored as given: the caller cleans it. */
    public function setNote(int $photoId, int $mundaneId, string $note): bool
    {
        return $this->run(
            'UPDATE ' . DB_PREFIX . 'award_photo_artisan SET note = \'' . mysql_real_escape_string($note) . '\'
              WHERE award_photo_id = ' . $photoId . ' AND mundane_id = ' . $mundaneId
        );
    }

    /** Keep a tag's item out of its artisan's portfolio, or put it back. */
    public function setHidden(int $photoId, int $mundaneId, bool $hidden): bool
    {
        return $this->run(
            'UPDATE ' . DB_PREFIX . 'award_photo_artisan SET hidden = ' . (int) $hidden . '
              WHERE award_photo_id = ' . $photoId . ' AND mundane_id = ' . $mundaneId . ' AND declined_at IS NULL'
        );
    }

    /** The artisan (or whoever acts for them) accepting a tag, and so showing the item. */
    public function approve(int $photoId, int $mundaneId): bool
    {
        return $this->run(
            'UPDATE ' . DB_PREFIX . 'award_photo_artisan SET pending = 0, hidden = 0
              WHERE award_photo_id = ' . $photoId . ' AND mundane_id = ' . $mundaneId . ' AND declined_at IS NULL'
        );
    }

    /**
     * Send approved tags back to pending. Declined rows are left declined.
     *
     * @param int[] $mundaneIds
     */
    public function unapprove(int $photoId, array $mundaneIds): bool
    {
        $ids = $this->idList($mundaneIds);

        return $ids === '' || $this->run(
            'UPDATE ' . DB_PREFIX . 'award_photo_artisan SET pending = 1
              WHERE award_photo_id = ' . $photoId . ' AND mundane_id IN (' . $ids . ') AND declined_at IS NULL'
        );
    }

    /** A manager taking a tag off someone else: the row goes. */
    public function remove(int $photoId, int $mundaneId): bool
    {
        return $this->run(
            'DELETE FROM ' . DB_PREFIX . 'award_photo_artisan
              WHERE award_photo_id = ' . $photoId . ' AND mundane_id = ' . $mundaneId
        );
    }

    /** The artisan taking their own tag off: the row stays, marked. */
    public function decline(int $photoId, int $mundaneId): bool
    {
        return $this->run(
            'UPDATE ' . DB_PREFIX . 'award_photo_artisan SET declined_at = NOW()
              WHERE award_photo_id = ' . $photoId . ' AND mundane_id = ' . $mundaneId . ' AND declined_at IS NULL'
        );
    }

    /** Undo a decline (only ever on the artisan's own request). */
    public function revive(int $photoId, int $mundaneId, int $taggedBy): bool
    {
        return $this->run(
            'UPDATE ' . DB_PREFIX . 'award_photo_artisan
                SET declined_at = NULL, pending = 0, note = \'\', hidden = 0, tagged_by = ' . $taggedBy . ', tagged_at = NOW()
              WHERE award_photo_id = ' . $photoId . ' AND mundane_id = ' . $mundaneId
        );
    }

    /** All tags of a photo that is being deleted. */
    public function deleteForPhoto(int $photoId): bool
    {
        return $this->run('DELETE FROM ' . DB_PREFIX . 'award_photo_artisan WHERE award_photo_id = ' . $photoId);
    }

    /**
     * Player merge. Run AFTER the photo columns were re-homed. Where both players
     * are tagged on one photo, one row survives: a decline by either wins, else
     * an approval by either survives; hidden by either wins; the survivor's note
     * is kept, else the other's. An owner is never pending or declined on
     * their own portfolio photo.
     */
    public function mergePlayer(int $from, int $to): bool
    {
        if ($from <= 0 || $to <= 0 || $from === $to) {
            return false;
        }
        $table = DB_PREFIX . 'award_photo_artisan';
        $ok = $this->run(
            "UPDATE $table k JOIN $table f ON f.award_photo_id = k.award_photo_id AND f.mundane_id = $from
                SET k.declined_at = f.declined_at
              WHERE k.mundane_id = $to AND k.declined_at IS NULL AND f.declined_at IS NOT NULL"
        );
        $ok = $this->run(
            "UPDATE $table k JOIN $table f ON f.award_photo_id = k.award_photo_id AND f.mundane_id = $from
                SET k.pending = 0
              WHERE k.mundane_id = $to AND f.pending = 0"
        ) && $ok;
        $ok = $this->run(
            "UPDATE $table k JOIN $table f ON f.award_photo_id = k.award_photo_id AND f.mundane_id = $from
                SET k.hidden = GREATEST(k.hidden, f.hidden), k.note = IF(k.note = '', f.note, k.note)
              WHERE k.mundane_id = $to"
        ) && $ok;
        $ok = $this->run(
            "DELETE f FROM $table f JOIN $table k ON k.award_photo_id = f.award_photo_id AND k.mundane_id = $to
              WHERE f.mundane_id = $from"
        ) && $ok;
        $ok = $this->run("UPDATE $table SET mundane_id = $to WHERE mundane_id = $from") && $ok;
        $ok = $this->run("UPDATE $table SET tagged_by = $to WHERE tagged_by = $from") && $ok;

        return $this->run(
            "UPDATE $table t JOIN " . DB_PREFIX . "award_photo p ON p.award_photo_id = t.award_photo_id
                SET t.declined_at = NULL, t.pending = 0
              WHERE p.portfolio_mundane_id = $to AND t.mundane_id = $to"
        ) && $ok;
    }

    // -----------------------------------------------------------------------
    // Plumbing
    // -----------------------------------------------------------------------

    /** Positive, unique ids as a SQL IN-list body; '' when there are none. */
    private function idList(array $ids): string
    {
        return implode(',', array_unique(array_filter(array_map('intval', $ids), function ($i) {
            return $i > 0;
        })));
    }

    /** @return list<array> */
    private function fetchAll(string $sql): array
    {
        $this->db->Clear();
        $rs  = $this->db->DataSet($sql);
        $out = [];
        if ($rs) {
            while ($rs->Next()) {
                $out[] = $rs->CurrentFieldSet();
            }
        }

        return $out;
    }

    private function run(string $sql): bool
    {
        $this->db->Clear();
        if (method_exists($this->db, 'ExecuteChecked')) {
            return (bool) $this->db->ExecuteChecked($sql);
        }
        $this->db->Execute($sql);

        return true;
    }
}

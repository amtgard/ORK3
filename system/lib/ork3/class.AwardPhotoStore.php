<?php

/**
 * Data access for award photos, and nothing else: ork_award_photo, plus the reads
 * of the awards / mundane rows that AwardPhoto needs to judge a target
 * (awardTarget, portfolioTarget). The artisan tag table and the portfolio
 * queries are ArtisanTagStore's. No authorization, no files, no GD. AwardPhoto
 * (the service) owns the rules and the upload pipeline and calls this for every
 * row it reads or writes. startup.php instantiates every class here, so it is
 * reachable as Ork3::$Lib->awardphotostore. NOT in the orkservice/Json whitelist.
 *
 * Plain CRUD goes through yapo; raw SQL is kept only where yapo has no good
 * shape: IN-lists, COUNT(*), the bulk uploader re-home, the named GET_LOCK, and
 * the depth-counted transaction calls (same handling as Survey::exec).
 *
 * Rows are the table's own columns (award_photo_id, recommendations_id,
 * awards_id, portfolio_mundane_id, made_for_id, ext, token, width, height,
 * caption, created_by, created_at). A "target" is a ($kind, $id) pair: 'rec'
 * (recommendations_id), 'award' (awards_id) or 'portfolio'
 * (portfolio_mundane_id).
 */
class AwardPhotoStore extends Ork3
{
    public const KIND_REC   = 'rec';
    public const KIND_AWARD = 'award';
    public const KIND_PORTFOLIO = 'portfolio';

    /** The target column for a $kind; an unknown one throws. */
    public static function column(string $kind): string
    {
        return match ($kind) {
            self::KIND_REC => 'recommendations_id',
            self::KIND_AWARD => 'awards_id',
            self::KIND_PORTFOLIO => 'portfolio_mundane_id',
        };
    }

    // -----------------------------------------------------------------------
    // Reads
    // -----------------------------------------------------------------------

    /** One photo row, or null. */
    public function find(int $photoId): ?array
    {
        if ($photoId <= 0) {
            return null;
        }
        $photo = $this->photo();
        $photo->award_photo_id = $photoId;

        return $photo->find() ? $this->rowOf($photo) : null;
    }

    /**
     * Rows for a set of recommendations, oldest first.
     *
     * @param int[] $recIds
     * @return list<array>
     */
    public function forRecs(array $recIds): array
    {
        $ids = $this->idList($recIds);
        if ($ids === '') {
            return [];
        }

        return $this->fetchAll(
            'SELECT * FROM ' . DB_PREFIX . 'award_photo WHERE recommendations_id IN (' . $ids . ')
              ORDER BY award_photo_id'
        );
    }

    /** Rows on one target, oldest first. @return list<array> */
    public function forTarget(string $kind, int $id): array
    {
        $col = self::column($kind);
        if ($id <= 0) {
            return [];
        }
        $photo = $this->photo();
        $photo->{$col} = $id;
        $photo->order('award_photo_id', Yapo::ASC);
        $rows = [];
        if ($photo->find()) {
            do {
                $rows[] = $this->rowOf($photo);
            } while ($photo->next());
        }

        return $rows;
    }

    public function countFor(string $kind, int $id): int
    {
        $col = self::column($kind);
        $r = $this->fetchRow('SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'award_photo WHERE ' . $col . ' = ' . $id);

        return $r === null ? 0 : (int) $r['n'];
    }

    /**
     * Which of $photoIds did $uploader upload?
     *
     * @param int[] $photoIds
     * @return int[]
     */
    public function idsUploadedBy(int $uploader, array $photoIds): array
    {
        $ids = $this->idList($photoIds);
        if ($ids === '') {
            return [];
        }
        $out = [];
        foreach ($this->fetchAll(
            'SELECT award_photo_id FROM ' . DB_PREFIX . 'award_photo
              WHERE created_by = ' . $uploader . ' AND award_photo_id IN (' . $ids . ')'
        ) as $row) {
            $out[] = (int) $row['award_photo_id'];
        }

        return $out;
    }

    /**
     * Photo counts for a set of awards, in one query.
     *
     * @param int[] $awardsIds
     * @return array<int, int> awards_id => count; awards with none are absent
     */
    public function countsForAwards(array $awardsIds): array
    {
        $ids = $this->idList($awardsIds);
        if ($ids === '') {
            return [];
        }
        $out = [];
        foreach ($this->fetchAll(
            'SELECT awards_id, COUNT(*) AS n FROM ' . DB_PREFIX . 'award_photo
              WHERE awards_id IN (' . $ids . ') GROUP BY awards_id'
        ) as $row) {
            $out[(int) $row['awards_id']] = (int) $row['n'];
        }

        return $out;
    }

    /**
     * The facts AwardPhoto judges an award target by: the award, its recipient
     * and the recipient's park.
     *
     * @return array{AwardsId:int,MundaneId:int,ParkId:int}|null
     *         null when missing, or revoked (unless $allowRevoked, for cleanup deletes).
     */
    public function awardTarget(int $awardsId, bool $allowRevoked = false): ?array
    {
        if ($awardsId <= 0) {
            return null;
        }
        $awards = new yapo($this->db, DB_PREFIX . 'awards');
        $awards->clear();
        $awards->awards_id = $awardsId;
        if (!$awards->find()) {
            return null;
        }
        $mundaneId = (int) $awards->mundane_id;
        if ($mundaneId <= 0 || (!$allowRevoked && (int) $awards->revoked !== 0)) {
            return null;
        }

        return [
            'AwardsId'  => (int) $awards->awards_id,
            'MundaneId' => $mundaneId,
            'ParkId'    => $this->portfolioTarget($mundaneId)['ParkId'] ?? 0,
        ];
    }

    /**
     * The facts AwardPhoto judges a portfolio by: its owner and their park.
     *
     * @return array{MundaneId:int,ParkId:int}|null null when there is no such player
     */
    public function portfolioTarget(int $mundaneId): ?array
    {
        if ($mundaneId <= 0) {
            return null;
        }
        $mundane = new yapo($this->db, DB_PREFIX . 'mundane');
        $mundane->clear();
        $mundane->mundane_id = $mundaneId;

        return $mundane->find()
            ? ['MundaneId' => $mundaneId, 'ParkId' => (int) $mundane->park_id]
            : null;
    }

    // -----------------------------------------------------------------------
    // Writes
    // -----------------------------------------------------------------------

    /** Re-home every column that names $from to $to (player merge). */
    public function reassignPlayer(int $from, int $to): bool
    {
        if ($from <= 0 || $to <= 0) {
            return false;
        }
        $ok = true;
        foreach (['created_by', 'portfolio_mundane_id', 'made_for_id'] as $col) {
            $ok = $this->run('UPDATE ' . DB_PREFIX . 'award_photo SET ' . $col . ' = ' . $to . ' WHERE ' . $col . ' = ' . $from) && $ok;
        }

        return $ok;
    }

    /**
     * Insert one row against a target. Returns the new id, or 0 when the insert
     * failed (yapo reports nothing, so a missing id is the failure signal).
     * $caption is stored as given: the caller cleans it.
     */
    public function insert(string $kind, int $targetId, string $ext, string $token, int $width, int $height, string $caption, int $createdBy, int $madeForId = 0): int
    {
        $col = self::column($kind);
        if ($targetId <= 0) {
            return 0;
        }
        $photo = $this->photo();
        $photo->{$col}     = $targetId;
        $photo->made_for_id = $madeForId;
        $photo->ext        = $ext;
        $photo->token      = $token;
        $photo->width      = $width;
        $photo->height     = $height;
        $photo->caption    = $caption;
        $photo->created_by = $createdBy;
        $photo->created_at = date('Y-m-d H:i:s');
        $photo->save();

        return (int) $photo->award_photo_id;
    }

    /**
     * Change a photo's caption and/or "made for" (null = leave it). The caller
     * cleans the caption. Checked, so a surrounding transaction can roll back.
     */
    public function updateDetails(int $photoId, ?string $caption, ?int $madeForId): bool
    {
        $set = [];
        if ($caption !== null) {
            $set[] = 'caption = \'' . mysql_real_escape_string($caption) . '\'';
        }
        if ($madeForId !== null) {
            $set[] = 'made_for_id = ' . max(0, $madeForId);
        }

        return !$set || $this->run('UPDATE ' . DB_PREFIX . 'award_photo SET ' . implode(', ', $set) . ' WHERE award_photo_id = ' . $photoId);
    }

    /** Delete one row. True when the statement ran and the row is gone. */
    public function delete(int $photoId): bool
    {
        if ($photoId <= 0) {
            return false;
        }
        $photo = $this->photo();
        $photo->award_photo_id = $photoId;
        $photo->delete();

        return $this->find($photoId) === null;
    }

    // -----------------------------------------------------------------------
    // Per-target lock (serializes count + insert)
    // -----------------------------------------------------------------------

    public function lock(string $kind, int $targetId): bool
    {
        $r = $this->fetchRow('SELECT GET_LOCK(\'' . mysql_real_escape_string($this->lockName($kind, $targetId)) . '\', 5) AS got');

        return $r !== null && (int) $r['got'] === 1;
    }

    public function unlock(string $kind, int $targetId): void
    {
        $this->fetchRow('SELECT RELEASE_LOCK(\'' . mysql_real_escape_string($this->lockName($kind, $targetId)) . '\') AS rel');
    }

    private function lockName(string $kind, int $targetId): string
    {
        return 'award_photo:' . self::column($kind) . ':' . $targetId;
    }

    // -----------------------------------------------------------------------
    // Transactions: YapoMysql's depth-counted calls (see Survey::exec). A raw
    // second START TRANSACTION would silently commit the open one.
    // -----------------------------------------------------------------------

    public function begin(): bool
    {
        $this->db->Clear();
        if ($this->db->BeginTrans() && $this->db->InTrans()) {
            return true;
        }
        $this->db->RollbackTrans();

        return false;
    }

    public function commit(): bool
    {
        $this->db->Clear();

        return (bool) $this->db->CommitTrans();
    }

    public function rollback(): bool
    {
        $this->db->Clear();

        // Depth 0 (after a failed COMMIT): end whatever the server still holds.
        return $this->db->RollbackTrans() || !$this->db->InTrans() || (bool) $this->db->ExecuteChecked('ROLLBACK');
    }

    // -----------------------------------------------------------------------
    // Plumbing
    // -----------------------------------------------------------------------

    /** A fresh, cleared yapo handle on the table. */
    private function photo(): yapo
    {
        $photo = new yapo($this->db, DB_PREFIX . 'award_photo');
        $photo->clear();

        return $photo;
    }

    /** The loaded yapo record as a plain column => value array. */
    private function rowOf(yapo $photo): array
    {
        $row = [];
        foreach (array_keys($photo->fields()) as $field) {
            $row[$field] = $photo->{$field};
        }

        return $row;
    }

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

    private function fetchRow(string $sql): ?array
    {
        $this->db->Clear();
        $rs = $this->db->DataSet($sql);
        if ($rs && $rs->Next()) {
            return $rs->CurrentFieldSet();
        }

        return null;
    }

    private function run(string $sql): bool
    {
        $this->db->Clear();

        return (bool) $this->db->ExecuteChecked($sql);
    }
}

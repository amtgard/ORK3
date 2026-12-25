<?php

require_once __DIR__ . '/imp_db.php';

/**
 * Players tagged in IMP photos: who is in the picture.
 *
 * A tag names a player to the group's Marketing team and to the player; it is
 * never shown in public. The tagged player has the last word: they are told,
 * they can take their name off one photo (untag()), and they can turn tagging
 * off altogether (setOptOut()). A name taken off stays off: the row is kept as
 * 'untagged' and set() never brings it back.
 *
 * ImpPhoto checks who may edit a photo before calling set().
 */
class ImpPhotoPlayer
{
    use ImpDb;

    public const MAX_PER_PHOTO = 30;
    public const E_MAX = 'Tag ' . self::MAX_PER_PHOTO . ' people or fewer.';

    /** ork_imp_user_mark: this player turned tagging off. */
    private const OPT_OUT = 'no_photo_tags';

    public const NOTICE = 'imp_photo';

    public function __construct()
    {
        global $DB;
        $this->db = $DB;
    }

    /** Raw input as distinct positive ids, in order. @return list<int> */
    public static function ids($raw): array
    {
        $out = [];
        foreach ((array) $raw as $id) {
            if (is_scalar($id) && (int) $id > 0) {
                $out[(int) $id] = true;
            }
        }
        return array_keys($out);
    }

    /**
     * Players to pick from while typing: by persona only (never a legal name),
     * active and not suspended, not In Memoriam, and not ones who turned tagging
     * off. The players of [k,p] come first, then of its kingdom, then everyone.
     *
     * @return list<array{Id:int, Name:string, Where:string}>
     */
    public function suggest(string $q, int $k, int $p, int $limit = 12): array
    {
        $q = trim($q);
        if ($this->actor <= 0 || mb_strlen($q) < 2) {
            return [];
        }
        $px = DB_PREFIX;
        $like = addcslashes($q, '\\%_');
        $limit = max(1, min(25, $limit));
        $rows = $this->rows(
            "SELECT m.mundane_id, m.persona, COALESCE(k.abbreviation, '') AS ka, COALESCE(p.abbreviation, '') AS pa
               FROM {$px}mundane m
               LEFT JOIN {$px}kingdom k ON k.kingdom_id = m.kingdom_id
               LEFT JOIN {$px}park p ON p.park_id = m.park_id
              WHERE m.persona LIKE :q AND m.active = 1 AND m.suspended = 0 AND m.is_legend = 0
                AND NOT EXISTS (SELECT 1 FROM {$px}imp_user_mark um WHERE um.mundane_id = m.mundane_id AND um.mark = :mark)
              ORDER BY (:p > 0 AND m.park_id = :p2) DESC, (:k > 0 AND m.kingdom_id = :k2) DESC, (m.persona LIKE :start) DESC, m.persona, m.mundane_id
              LIMIT {$limit}",
            ['q' => "%{$like}%", 'start' => "{$like}%", 'mark' => self::OPT_OUT, 'p' => $p, 'p2' => $p, 'k' => $k, 'k2' => $k]
        );
        return array_map(static fn (array $r): array => [
            'Id' => (int) $r['mundane_id'],
            'Name' => (string) $r['persona'],
            'Where' => implode(':', array_filter([(string) $r['ka'], (string) $r['pa']], 'strlen')),
        ], $rows);
    }

    /**
     * Make the photo's tagged players exactly $ids, minus those who can't be
     * tagged: unknown or suspended players, ones who turned tagging off, and
     * ones who took their name off this photo. The ids newly tagged, or null
     * when it couldn't be saved.
     *
     * @param list<int> $ids
     * @return list<int>|null
     */
    public function set(int $photoId, array $ids): ?array
    {
        $px = DB_PREFIX;
        $ids = array_slice(self::ids($ids), 0, self::MAX_PER_PHOTO);
        $have = [];
        foreach ($this->rows("SELECT mundane_id, status FROM {$px}imp_photo_player WHERE imp_photo_id = {$photoId}") as $r) {
            $have[(int) $r['mundane_id']] = (string) $r['status'];
        }
        $gone = array_diff(array_keys($have, 'tagged', true), $ids);
        if ($gone !== [] && !$this->exec(
            "DELETE FROM {$px}imp_photo_player WHERE imp_photo_id = {$photoId} AND status = 'tagged' AND mundane_id IN (" . implode(',', $gone) . ')'
        )) {
            return null;
        }
        $new = array_values(array_filter($ids, static fn (int $id): bool => !isset($have[$id])));
        if ($new === []) {
            return [];
        }
        $added = array_map(static fn (array $r): int => (int) $r['mundane_id'], $this->rows(
            "SELECT m.mundane_id FROM {$px}mundane m
              WHERE m.mundane_id IN (" . implode(',', $new) . ") AND m.suspended = 0
                AND NOT EXISTS (SELECT 1 FROM {$px}imp_user_mark um WHERE um.mundane_id = m.mundane_id AND um.mark = :mark)",
            ['mark' => self::OPT_OUT]
        ));
        if ($added === []) {
            return [];
        }
        $values = implode(', ', array_map(fn (int $id): string => "({$photoId}, {$id}, 'tagged', {$this->actor}, NOW())", $added));
        return $this->exec("INSERT IGNORE INTO {$px}imp_photo_player (imp_photo_id, mundane_id, status, tagged_by, tagged_at) VALUES {$values}")
            ? $added : null;
    }

    /**
     * @param list<int> $photoIds
     * @return array<int, list<array{Id:int, Name:string}>> photo id => its tagged players, by name
     */
    public function playersFor(array $photoIds): array
    {
        $photoIds = self::ids($photoIds);
        if ($photoIds === []) {
            return [];
        }
        $px = DB_PREFIX;
        $out = [];
        foreach ($this->rows(
            "SELECT pl.imp_photo_id, pl.mundane_id, m.persona FROM {$px}imp_photo_player pl
               JOIN {$px}mundane m ON m.mundane_id = pl.mundane_id
              WHERE pl.status = 'tagged' AND pl.imp_photo_id IN (" . implode(',', $photoIds) . ')
              ORDER BY m.persona, m.mundane_id'
        ) as $r) {
            $out[(int) $r['imp_photo_id']][] = ['Id' => (int) $r['mundane_id'], 'Name' => self::name($r)];
        }
        return $out;
    }

    /** The players with these ids, for a filter restored from an address. @return list<array{Id:int, Name:string}> */
    public function named(array $ids): array
    {
        $ids = array_slice(self::ids($ids), 0, self::MAX_PER_PHOTO);
        return $ids === [] ? [] : array_map(
            static fn (array $r): array => ['Id' => (int) $r['mundane_id'], 'Name' => self::name($r)],
            $this->rows('SELECT mundane_id, persona FROM ' . DB_PREFIX . 'mundane WHERE mundane_id IN (' . implode(',', $ids) . ') ORDER BY persona')
        );
    }

    // -----------------------------------------------------------------------
    // The tagged player's side
    // -----------------------------------------------------------------------

    /** Photos in a library the actor is tagged in, newest first. */
    public function mine(int $limit = 200): array
    {
        if ($this->actor <= 0) {
            return [];
        }
        $px = DB_PREFIX;
        $rows = $this->rows(
            "SELECT ph.imp_photo_id, ph.title, ph.photographer_credit, ph.owner_kingdom_id, ph.owner_park_id, pl.tagged_at
               FROM {$px}imp_photo_player pl
               JOIN {$px}imp_photo ph ON ph.imp_photo_id = pl.imp_photo_id AND ph.status = 'active'
              WHERE pl.mundane_id = :uid AND pl.status = 'tagged'
              ORDER BY pl.tagged_at DESC, ph.imp_photo_id DESC LIMIT " . max(1, $limit),
            ['uid' => $this->actor]
        );
        return array_map(static fn (array $r): array => [
            'PhotoId' => (int) $r['imp_photo_id'],
            'Title' => (string) $r['title'],
            'Credit' => (string) $r['photographer_credit'],
            'Group' => self::group((int) $r['owner_kingdom_id'], (int) $r['owner_park_id']),
            'TaggedAt' => (string) $r['tagged_at'],
        ], $rows);
    }

    /** Take the actor's own name off a photo, for good. */
    public function untag(int $photoId): array
    {
        $px = DB_PREFIX;
        if ($this->actor <= 0 || $this->row(
            "SELECT 1 AS hit FROM {$px}imp_photo_player WHERE imp_photo_id = :id AND mundane_id = :uid AND status = 'tagged'",
            ['id' => $photoId, 'uid' => $this->actor]
        ) === null) {
            return $this->fail("You aren't tagged in that photo.");
        }
        if (!$this->exec(
            "UPDATE {$px}imp_photo_player SET status = 'untagged' WHERE imp_photo_id = :id AND mundane_id = :uid",
            ['id' => $photoId, 'uid' => $this->actor]
        )) {
            return $this->fail("Your name couldn't be removed. Please try again.");
        }
        $this->audit('untagSelf', ['imp_photo_id' => $photoId], 'imp_photo', $photoId, ['tagged' => 1], ['tagged' => 0]);
        return $this->ok(['PhotoId' => $photoId]);
    }

    /** Has $uid turned tagging off? */
    public function optedOut(int $uid): bool
    {
        return $uid > 0 && $this->row(
            'SELECT 1 AS hit FROM ' . DB_PREFIX . 'imp_user_mark WHERE mundane_id = :uid AND mark = :mark',
            ['uid' => $uid, 'mark' => self::OPT_OUT]
        ) !== null;
    }

    /** The actor turns tagging off ($off; this also takes their name off every photo) or back on. */
    public function setOptOut(bool $off): array
    {
        if ($this->actor <= 0) {
            return $this->fail('Sign in first.');
        }
        $px = DB_PREFIX;
        $bind = ['uid' => $this->actor, 'mark' => self::OPT_OUT];
        $ok = $off
            ? $this->exec("INSERT INTO {$px}imp_user_mark (mundane_id, mark, marked_at) VALUES (:uid, :mark, NOW()) ON DUPLICATE KEY UPDATE marked_at = NOW()", $bind)
                && $this->exec("UPDATE {$px}imp_photo_player SET status = 'untagged' WHERE mundane_id = :uid AND status = 'tagged'", ['uid' => $this->actor])
            : $this->exec("DELETE FROM {$px}imp_user_mark WHERE mundane_id = :uid AND mark = :mark", $bind);
        return $ok ? $this->ok(['OptedOut' => $off]) : $this->fail('That could not be saved. Please try again.');
    }

    // -----------------------------------------------------------------------
    // Notices
    // -----------------------------------------------------------------------

    /** Tell newly tagged players, once however many photos they were tagged in. @param list<int> $ids */
    public function notifyTagged(array $ids, int $k, int $p, int $by): void
    {
        foreach (self::ids($ids) as $id) {
            if ($id !== $by) {
                $this->notifyOnce($id, 'You were tagged in photos from ' . self::group($k, $p) . '. See them, or take your name off.');
            }
        }
    }

    /** An ORK notification linking to My photos, unless the same one still waits unread. Never throws. */
    public function notifyOnce(int $uid, string $message): void
    {
        try {
            if ($this->row(
                'SELECT 1 AS hit FROM ' . DB_PREFIX . 'notification
                  WHERE mundane_id = :uid AND type = :type AND message = :msg AND read_at IS NULL AND dismissed_at IS NULL LIMIT 1',
                ['uid' => $uid, 'type' => self::NOTICE, 'msg' => $message]
            ) === null) {
                Ork3::$Lib->notification->Add($uid, self::NOTICE, $message, (defined('UIR') ? UIR : '') . 'Imp/myphotos');
            }
        } catch (\Throwable $e) {
            error_log('ImpPhotoPlayer: notice to ' . $uid . ' failed: ' . $e->getMessage());
        }
    }

    /** The name of the group that owns a photo. */
    public static function group(int $k, int $p): string
    {
        $s = Ork3::$Lib->impaccess->resolveScope(ImpAccess::scopeToken($k, $p));
        return $s === null ? 'Amtgard' : (string) $s['name'];
    }

    private static function name(array $r): string
    {
        $n = trim((string) $r['persona']);
        return $n !== '' ? $n : 'Player ' . (int) $r['mundane_id'];
    }
}

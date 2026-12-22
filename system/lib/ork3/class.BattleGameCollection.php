<?php

require_once __DIR__ . '/BattleGameDb.php';

/**
 * BattleGameCollection — CA-06: named, shareable sets of games. All SQL of the addition lives here (ork_battlegame_collection,
 * ork_battlegame_collection_item, db-migrations/2026-12-15f). Reads the library only through its public API (viewer, canView,
 * visibleWhere, isOrkAdmin, profanityErrors); writes only its own tables. Cuttable with CA-06. Envelope as README 5.3: Status 0 ok;
 * 1 bad request or not found; 3 not allowed for a row the caller can see.
 *
 * Who sees what: a collection row has the columns BattleGame::canView reads, so its visibility is exactly a game's (owner, link, public,
 * kingdom, park, officers of the scope). Members are listed through BattleGame::visibleWhere, so a game the reader cannot see is neither
 * shown nor counted (a count would leak it). A save by the owner keeps the members the owner can no longer see (they are never named).
 * Officer moderation of collections is not built; an ORK admin may set status 'removed'.
 *
 * NOTE: startup.php instantiates every class in system/lib/ork3 with no arguments: public no-arg constructor, no I/O beyond `global $DB`.
 */
class BattleGameCollection
{
    use BattleGameDb;

    public const MAX_COLLECTIONS = 50;
    public const MAX_ITEMS       = 100;
    public const MAX_TITLE       = 120;
    public const MAX_DESC        = 1000;
    public const MAX_NOTE        = 200;
    public const PAGE            = 50;
    public const TABS            = ['mine', 'park', 'kingdom', 'public'];

    private $db;
    private ?BattleGame $game = null;

    public function __construct()
    {
        global $DB;
        $this->db = $DB;
    }

    private function game(): BattleGame
    {
        return $this->game ??= new BattleGame();
    }

    // -----------------------------------------------------------------------
    // Pure helpers
    // -----------------------------------------------------------------------

    /** @return array{title: string, description: string}|string the cleaned fields, or an error message */
    public static function cleanFields(string $title, string $description)
    {
        $title = trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', $title));
        if ($title === '' || mb_strlen($title) > self::MAX_TITLE) {
            return 'Give the collection a name of up to ' . self::MAX_TITLE . ' characters.';
        }
        $description = trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $description));
        if (mb_strlen($description) > self::MAX_DESC) {
            return 'Keep the description under ' . self::MAX_DESC . ' characters.';
        }
        return ['title' => $title, 'description' => $description];
    }

    /**
     * The ordered member list as {game_id, note, sort} rows (a game once, first place wins), or an error message.
     *
     * @return list<array{game_id: int, note: string, sort: int}>|string
     */
    public static function cleanItems(array $items)
    {
        $out  = [];
        $seen = [];
        foreach (array_values($items) as $it) {
            if (!is_array($it)) {
                return 'Bad request.';
            }
            $gid = $it['game_id'] ?? 0;
            $gid = is_int($gid) || (is_string($gid) && ctype_digit($gid)) ? (int) $gid : 0;
            if ($gid <= 0) {
                return 'Bad request.';
            }
            $note = is_string($it['note'] ?? null) ? trim($it['note']) : '';
            if (mb_strlen($note) > self::MAX_NOTE) {
                return 'Keep each note under ' . self::MAX_NOTE . ' characters.';
            }
            if (isset($seen[$gid])) {
                continue;
            }
            $seen[$gid] = true;
            $out[] = ['game_id' => $gid, 'note' => $note, 'sort' => count($out)];
        }
        if (count($out) > self::MAX_ITEMS) {
            return 'A collection holds at most ' . self::MAX_ITEMS . ' games.';
        }
        return $out;
    }

    public static function newSlug(): string
    {
        $chars = 'abcdefghijklmnopqrstuvwxyz0123456789';
        $out   = '';
        for ($i = 0; $i < 16; $i++) {
            $out .= $chars[random_int(0, 35)];
        }
        return $out;
    }

    // -----------------------------------------------------------------------
    // Reads
    // -----------------------------------------------------------------------

    /**
     * Collections the caller may see, by tab: mine (own, active), park (shared with the caller's home park: park or kingdom visibility),
     * kingdom (shared with the caller's kingdom), public. Each carries the count of members THIS caller can see.
     *
     * @return array Status, Tab, Collections list<{id, title, description, visibility, scope_label, item_count, mine, owner, updated_at}>, HasMore
     */
    public function listFor(int $uid, string $tab, int $offset = 0): array
    {
        if (!in_array($tab, self::TABS, true)) {
            return $this->fail('Pick a list.');
        }
        if (($tab !== 'public') && $uid <= 0) {
            return $this->denied('Sign in to see these collections.');
        }
        $viewer = $this->game()->viewer($uid);
        $where  = [$this->game()->visibleWhere($viewer, 'c', false, 'c.owner_mundane_id = ' . (int) ($viewer['uid'] ?? 0))];
        if ($tab === 'mine') {
            $where[] = 'c.owner_mundane_id = ' . (int) $uid;
        } elseif ($tab === 'park') {
            if ((int) $viewer['park_id'] <= 0) {
                return $this->ok(['Tab' => $tab, 'Collections' => [], 'HasMore' => false]);
            }
            $where[] = 'c.visibility IN (\'park\', \'kingdom\') AND c.scope_park_id = ' . (int) $viewer['park_id'];
        } elseif ($tab === 'kingdom') {
            $ids = array_filter(array_map('intval', (array) $viewer['kingdom_match_ids']), static fn ($i) => $i > 0);
            if (!$ids) {
                return $this->ok(['Tab' => $tab, 'Collections' => [], 'HasMore' => false]);
            }
            $where[] = 'c.visibility = \'kingdom\' AND c.scope_kingdom_id IN (' . implode(',', $ids) . ')';
        } else {
            $where[] = 'c.visibility = \'public\'';
        }
        $offset = max(0, min($offset, 100000));
        $rows = $this->fetchAll('SELECT c.*, (SELECT COUNT(*) FROM ' . DB_PREFIX . 'battlegame_collection_item i JOIN ' . DB_PREFIX . 'battlegame g ON g.battlegame_id = i.battlegame_id'
            . ' WHERE i.collection_id = c.collection_id AND ' . $this->game()->visibleWhere($viewer, 'g') . ') AS item_count FROM ' . DB_PREFIX . 'battlegame_collection c WHERE '
            . implode(' AND ', $where) . ' ORDER BY c.updated_at DESC, c.collection_id DESC LIMIT ' . $offset . ', ' . (self::PAGE + 1));
        $more = count($rows) > self::PAGE;
        $rows = array_slice($rows, 0, self::PAGE);
        $names = $this->personas(array_map(static fn ($r) => (int) $r['owner_mundane_id'], $rows));
        $out = [];
        foreach ($rows as $r) {
            $mine = (int) $r['owner_mundane_id'] === $uid;
            $out[] = [
                'id' => (int) $r['collection_id'], 'title' => (string) $r['title'], 'description' => (string) $r['description'],
                'visibility' => (string) $r['visibility'], 'scope_label' => $this->game()->scopeLabel($r), 'item_count' => (int) $r['item_count'],
                'mine' => $mine, 'owner' => (string) ($names[(int) $r['owner_mundane_id']] ?? ''), 'updated_at' => (string) $r['updated_at'],
            ];
        }
        return $this->ok(['Tab' => $tab, 'Collections' => $out, 'HasMore' => $more]);
    }

    /**
     * One collection by id, or by share slug when $slug is given. Not found for a collection the caller cannot see.
     *
     * @return array Status, Collection, Items list<{id, title, summary, total_min, total_max, duration_min, intensity, note}>
     */
    public function get(int $id, int $uid, ?string $slug = null): array
    {
        $row = $slug !== null ? $this->rowBySlug($slug) : $this->row($id);
        $viewer = $this->game()->viewer($uid, $slug);
        if ($row === null || !BattleGame::canView($row, $viewer)) {
            return $this->fail('Collection not found.');
        }
        $owner   = (int) $row['owner_mundane_id'] === $uid && $uid > 0;
        $canEdit = $owner && $row['status'] === 'active' && empty($viewer['read_only']);
        $members = $slug !== null ? $this->game()->viewer($uid) : $viewer;   // the collection's own slug is not a game's share slug (review N4)
        $items   = [];
        foreach ($this->fetchAll('SELECT g.battlegame_id, g.title, g.summary, g.total_min, g.total_max, g.duration_min, g.intensity, i.note FROM ' . DB_PREFIX . 'battlegame_collection_item i JOIN '
            . DB_PREFIX . 'battlegame g ON g.battlegame_id = i.battlegame_id WHERE i.collection_id = ' . (int) $row['collection_id'] . ' AND ' . $this->game()->visibleWhere($members, 'g')
            . ' ORDER BY i.sort, g.battlegame_id') as $r) {
            $items[] = [
                'id' => (int) $r['battlegame_id'], 'title' => (string) $r['title'], 'summary' => (string) ($r['summary'] ?? ''),
                'total_min' => $r['total_min'] === null ? null : (int) $r['total_min'], 'total_max' => $r['total_max'] === null ? null : (int) $r['total_max'],
                'duration_min' => $r['duration_min'] === null ? null : (int) $r['duration_min'], 'intensity' => $r['intensity'] === null ? null : (int) $r['intensity'], 'note' => (string) $r['note'],
            ];
        }
        $names = $this->personas([(int) $row['owner_mundane_id']]);
        $c = [
            'id' => (int) $row['collection_id'], 'title' => (string) $row['title'], 'description' => (string) $row['description'], 'visibility' => (string) $row['visibility'],
            'scope_label' => $this->game()->scopeLabel($row), 'owner' => (string) ($names[(int) $row['owner_mundane_id']] ?? ''), 'mine' => $owner, 'can_edit' => $canEdit,
            'status' => (string) $row['status'], 'updated_at' => (string) $row['updated_at'], 'via_slug' => $slug !== null,
            'can_remove' => !empty($viewer['is_admin']) && $row['status'] === 'active',
        ];
        if ($canEdit) {
            $c['share_slug'] = $row['share_slug'] === null ? null : (string) $row['share_slug'];   // only the owner learns it
        }
        return $this->ok(['Collection' => $c, 'Items' => $items]);
    }

    // -----------------------------------------------------------------------
    // Writes (owner only)
    // -----------------------------------------------------------------------

    /** @return array Status, CollectionId */
    public function create(int $uid, string $title, string $description): array
    {
        $bad = $this->mayWrite($uid);
        if ($bad !== null) {
            return $bad;
        }
        $clean = self::cleanFields($title, $description);
        if (is_string($clean)) {
            return $this->fail($clean);
        }
        // The count and the insert share one transaction behind a lock on the owner's row, so two tabs cannot both slip under the cap.
        if (!$this->exec('START TRANSACTION')) {
            return $this->fail('Could not save. Try again.');
        }
        if ($this->fetchRow('SELECT mundane_id FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ' . (int) $uid . ' FOR UPDATE') === null) {
            return $this->abort('Could not save. Try again.');
        }
        $mine = $this->fetchRow('SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'battlegame_collection WHERE owner_mundane_id = ' . (int) $uid . ' AND status = \'active\'');
        if ((int) ($mine['n'] ?? 0) >= self::MAX_COLLECTIONS) {
            return $this->abort('You have ' . self::MAX_COLLECTIONS . ' collections. Delete one first.');
        }
        $now = $this->now();
        if (!$this->exec('INSERT INTO ' . DB_PREFIX . 'battlegame_collection (owner_mundane_id, title, description, visibility, status, created_at, updated_at) VALUES ('
            . (int) $uid . ', ' . $this->val($clean['title']) . ', ' . $this->val($clean['description']) . ', \'private\', \'active\', ' . $now . ', ' . $now . ')')) {
            return $this->abort('Could not save. Try again.');
        }
        $id = $this->lastInsertId();
        if ($id <= 0) {
            return $this->abort('Could not save. Try again.');
        }
        if (!$this->exec('COMMIT')) {
            return $this->abort('Could not save. Try again.');
        }
        return $this->ok(['CollectionId' => $id]);
    }

    public function update(int $uid, int $id, string $title, string $description): array
    {
        $row = $this->ownedBy($id, $uid);
        if (isset($row['Status'])) {
            return $row;
        }
        $clean = self::cleanFields($title, $description);
        if (is_string($clean)) {
            return $this->fail($clean);
        }
        if ($this->isShared($row) && ($p = $this->profanity($clean['title'], $clean['description'], $this->storedNotes($id))) !== null) {
            return $this->fail($p);
        }
        return $this->exec('UPDATE ' . DB_PREFIX . 'battlegame_collection SET title = ' . $this->val($clean['title']) . ', description = ' . $this->val($clean['description'])
            . ', updated_at = ' . $this->now() . ' WHERE collection_id = ' . (int) $id) ? $this->ok() : $this->fail('Could not save. Try again.');
    }

    /** private | park | kingdom | public. Raising snapshots the owner's home park and kingdom and checks the words, as a game does. */
    public function setVisibility(int $uid, int $id, string $visibility): array
    {
        $row = $this->ownedBy($id, $uid);
        if (isset($row['Status'])) {
            return $row;
        }
        if (!isset(BattleGameCatalog::VISIBILITIES[$visibility])) {
            return $this->fail('Pick who can see this collection.');
        }
        $viewer = $this->game()->viewer($uid);
        $raising = $visibility !== 'private';
        if ($visibility === 'park' && $viewer['park_id'] <= 0) {
            return $this->fail('You need a home park to share with your park.');
        }
        if ($visibility === 'kingdom' && $viewer['kingdom_id'] <= 0) {
            return $this->fail('You need a home kingdom to share with your kingdom.');
        }
        if ($raising && ($p = $this->profanity((string) $row['title'], (string) $row['description'], $this->storedNotes($id))) !== null) {
            return $this->fail($p);
        }
        $set = ['visibility = \'' . $visibility . '\''];
        if ($raising) {
            $set[] = 'scope_park_id = ' . (int) $viewer['park_id'];
            $set[] = 'scope_kingdom_id = ' . (int) $viewer['kingdom_id'];
        }
        $set[] = 'updated_at = ' . $this->now();
        return $this->exec('UPDATE ' . DB_PREFIX . 'battlegame_collection SET ' . implode(', ', $set) . ' WHERE collection_id = ' . (int) $id)
            ? $this->ok(['Visibility' => $visibility, 'ScopeLabel' => $this->game()->scopeLabel($this->row($id) ?? $row)]) : $this->fail('Could not save. Try again.');
    }

    /** on | off | regenerate. @return array Status, Slug (null when off) */
    public function setShareLink(int $uid, int $id, string $mode): array
    {
        $row = $this->ownedBy($id, $uid);
        if (isset($row['Status'])) {
            return $row;
        }
        if (!in_array($mode, ['on', 'off', 'regenerate'], true)) {
            return $this->fail('Pick on, off or a new link.');
        }
        $current = $row['share_slug'] === null ? null : (string) $row['share_slug'];
        if ($mode === 'off') {
            if ($current !== null && !$this->exec('UPDATE ' . DB_PREFIX . 'battlegame_collection SET share_slug = NULL WHERE collection_id = ' . (int) $id)) {
                return $this->fail('Could not change the link.');
            }
            return $this->ok(['Slug' => null]);
        }
        if ($mode === 'on' && $current !== null) {
            return $this->ok(['Slug' => $current]);
        }
        if (($p = $this->profanity((string) $row['title'], (string) $row['description'], $this->storedNotes($id))) !== null) {
            return $this->fail($p);
        }
        for ($i = 0; $i < 5; $i++) {
            $try = self::newSlug();
            if ($this->fetchRow('SELECT 1 AS x FROM ' . DB_PREFIX . 'battlegame_collection WHERE share_slug = \'' . $try . '\'') === null) {
                if (!$this->exec('UPDATE ' . DB_PREFIX . 'battlegame_collection SET share_slug = \'' . $try . '\' WHERE collection_id = ' . (int) $id)) {
                    return $this->fail('Could not make a link. Try again.');
                }
                return $this->ok(['Slug' => $try]);
            }
        }
        return $this->fail('Could not make a link. Try again.');
    }

    /**
     * Replace the ordered member list with the caller's rows. A game is added only if the owner can view it (one already in stays). Members the
     * caller can no longer see are kept, after the listed ones, and never named.
     */
    public function itemsSave(int $uid, int $id, array $items): array
    {
        $row = $this->ownedBy($id, $uid);
        if (isset($row['Status'])) {
            return $row;
        }
        $clean = self::cleanItems($items);
        if (is_string($clean)) {
            return $this->fail($clean);
        }
        if ($this->isShared($row) && ($p = $this->profanity((string) $row['title'], (string) $row['description'], array_column($clean, 'note'))) !== null) {
            return $this->fail($p);
        }
        $viewer = $this->game()->viewer($uid);
        $existing = [];
        foreach ($this->fetchAll('SELECT battlegame_id, note FROM ' . DB_PREFIX . 'battlegame_collection_item WHERE collection_id = ' . (int) $id) as $r) {
            $existing[(int) $r['battlegame_id']] = (string) $r['note'];
        }
        $ids = array_map(static fn ($c) => $c['game_id'], $clean);
        $visible = [];
        $all = array_values(array_unique(array_merge($ids, array_keys($existing))));
        if ($all) {
            foreach ($this->fetchAll('SELECT g.battlegame_id FROM ' . DB_PREFIX . 'battlegame g WHERE g.battlegame_id IN (' . implode(',', $all) . ') AND ' . $this->game()->visibleWhere($viewer, 'g')) as $r) {
                $visible[(int) $r['battlegame_id']] = true;
            }
        }
        foreach ($ids as $g) {
            if (!isset($visible[$g])) {
                return $this->fail('Battle game not found.');
            }
        }
        // Members the owner cannot see stay where they are (after the listed ones).
        $keep = [];
        foreach ($existing as $g => $note) {
            if (!isset($visible[$g]) && !in_array($g, $ids, true)) {
                $keep[] = ['game_id' => $g, 'note' => $note, 'sort' => count($clean) + count($keep)];
            }
        }
        $rows = array_merge($clean, $keep);
        if (count($rows) > self::MAX_ITEMS) {
            return $this->fail('A collection holds at most ' . self::MAX_ITEMS . ' games.');
        }
        if (!$this->exec('START TRANSACTION')) {
            return $this->fail('Could not save. Try again.');
        }
        // Lock the collection row so a one-game add() waits for this replace instead of interleaving with it.
        if ($this->fetchRow('SELECT collection_id FROM ' . DB_PREFIX . 'battlegame_collection WHERE collection_id = ' . (int) $id . ' AND status = \'active\' FOR UPDATE') === null) {
            return $this->abort('Collection not found.');
        }
        $ok = $this->exec('DELETE FROM ' . DB_PREFIX . 'battlegame_collection_item WHERE collection_id = ' . (int) $id);
        foreach ($rows as $c) {
            $ok = $ok && $this->exec('INSERT INTO ' . DB_PREFIX . 'battlegame_collection_item (collection_id, battlegame_id, sort, note) VALUES ('
                . (int) $id . ', ' . (int) $c['game_id'] . ', ' . (int) $c['sort'] . ', ' . $this->val($c['note']) . ')');
        }
        $ok = $ok && $this->exec('UPDATE ' . DB_PREFIX . 'battlegame_collection SET updated_at = ' . $this->now() . ' WHERE collection_id = ' . (int) $id);
        if (!$ok) {
            return $this->abort('Could not save. Try again.');
        }
        if (!$this->exec('COMMIT')) {
            return $this->abort('Could not save. Try again.');
        }
        return $this->ok();
    }

    /** Add one game (from the game page). @return array Status, Existing */
    public function add(int $uid, int $id, int $gameId): array
    {
        $row = $this->ownedBy($id, $uid);
        if (isset($row['Status'])) {
            return $row;
        }
        $viewer = $this->game()->viewer($uid);
        $g = $this->fetchRow('SELECT g.battlegame_id FROM ' . DB_PREFIX . 'battlegame g WHERE g.battlegame_id = ' . (int) $gameId . ' AND ' . $this->game()->visibleWhere($viewer, 'g'));
        if ($g === null) {
            return $this->fail('Battle game not found.');
        }
        // The duplicate check, the count and the insert run behind a lock on the collection row, so two adds at 99 cannot make 101.
        if (!$this->exec('START TRANSACTION')) {
            return $this->fail('Could not add it. Try again.');
        }
        $locked = $this->fetchRow('SELECT status, owner_mundane_id FROM ' . DB_PREFIX . 'battlegame_collection WHERE collection_id = ' . (int) $id . ' FOR UPDATE');
        if ($locked === null || $locked['status'] !== 'active' || (int) $locked['owner_mundane_id'] !== $uid) {
            return $this->abort('Collection not found.');
        }
        if ($this->fetchRow('SELECT 1 AS x FROM ' . DB_PREFIX . 'battlegame_collection_item WHERE collection_id = ' . (int) $id . ' AND battlegame_id = ' . (int) $gameId) !== null) {
            $this->exec('ROLLBACK');
            return $this->ok(['Existing' => true]);
        }
        $n = $this->fetchRow('SELECT COUNT(*) AS n, COALESCE(MAX(sort), -1) AS top FROM ' . DB_PREFIX . 'battlegame_collection_item WHERE collection_id = ' . (int) $id);
        if ((int) ($n['n'] ?? 0) >= self::MAX_ITEMS) {
            return $this->abort('A collection holds at most ' . self::MAX_ITEMS . ' games.');
        }
        if (!$this->exec('INSERT INTO ' . DB_PREFIX . 'battlegame_collection_item (collection_id, battlegame_id, sort, note) VALUES (' . (int) $id . ', ' . (int) $gameId . ', ' . ((int) $n['top'] + 1) . ', \'\')')
            || !$this->exec('UPDATE ' . DB_PREFIX . 'battlegame_collection SET updated_at = ' . $this->now() . ' WHERE collection_id = ' . (int) $id)
            || !$this->exec('COMMIT')) {
            return $this->abort('Could not add it. Try again.');
        }
        return $this->ok(['Existing' => false]);
    }

    /** Soft delete: status 'deleted' and the link cleared. Owner only. */
    public function delete(int $uid, int $id): array
    {
        $row = $this->ownedBy($id, $uid);
        if (isset($row['Status'])) {
            return $row;
        }
        return $this->exec('UPDATE ' . DB_PREFIX . 'battlegame_collection SET status = \'deleted\', share_slug = NULL, updated_at = ' . $this->now() . ' WHERE collection_id = ' . (int) $id)
            ? $this->ok() : $this->fail('Could not delete it. Try again.');
    }

    /** ORK admins only: status 'removed' and the link cleared. */
    public function remove(int $uid, int $id): array
    {
        if ($uid <= 0) {
            return $this->denied('Sign in first.');
        }
        $viewer = $this->game()->viewer($uid);
        $row = $this->row($id);
        if ($row === null || !BattleGame::canView($row, $viewer)) {
            return $this->fail('Collection not found.');
        }
        if (empty($viewer['is_admin'])) {
            return $this->denied('Only an ORK admin can remove a collection.');
        }
        return $this->exec('UPDATE ' . DB_PREFIX . 'battlegame_collection SET status = \'removed\', share_slug = NULL, updated_at = ' . $this->now() . ' WHERE collection_id = ' . (int) $id)
            ? $this->ok() : $this->fail('Could not remove it. Try again.');
    }

    // -----------------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------------

    private function mayWrite(int $uid): ?array
    {
        if ($uid <= 0) {
            return $this->denied('Sign in to make a collection.');
        }
        if (!empty($this->game()->viewer($uid)['read_only'])) {
            return $this->denied('Your account cannot make collections right now.');
        }
        return null;
    }

    /** The row when the caller owns it (and may write), else an error envelope: not found for one they cannot see, refused for one they can. */
    private function ownedBy(int $id, int $uid): array
    {
        $bad = $this->mayWrite($uid);
        if ($bad !== null) {
            return $bad;
        }
        $row = $this->row($id);
        $viewer = $this->game()->viewer($uid);
        if ($row === null || $row['status'] !== 'active' || !BattleGame::canView($row, $viewer)) {
            return $this->fail('Collection not found.');
        }
        if ((int) $row['owner_mundane_id'] !== $uid) {
            return $this->denied('Only the collection\'s owner can change it.');
        }
        return $row;
    }

    private function isShared(array $row): bool
    {
        return $row['visibility'] !== 'private' || $row['share_slug'] !== null;
    }

    /** The profanity message for the shared short text, or null. Same filter and words as a game's title and summary. */
    private function profanity(string $title, string $description, array $notes = []): ?string
    {
        $e = BattleGame::profanityErrors(['core' => ['title' => $title, 'summary' => trim($description . "\n" . implode("\n", $notes))]]);
        return $e ? (string) reset($e) : null;
    }

    /** @return list<string> the notes stored on a collection's items (review M2: they are shared text too) */
    private function storedNotes(int $id): array
    {
        return array_values(array_filter(array_map(static fn ($r) => (string) $r['note'], $this->fetchAll('SELECT note FROM ' . DB_PREFIX . 'battlegame_collection_item WHERE collection_id = ' . (int) $id)), static fn ($n) => $n !== ''));
    }

    private function row(int $id): ?array
    {
        return $id > 0 ? $this->fetchRow('SELECT * FROM ' . DB_PREFIX . 'battlegame_collection WHERE collection_id = ' . (int) $id) : null;
    }

    private function rowBySlug(string $slug): ?array
    {
        return preg_match('/^[a-z0-9]{16}$/', $slug) ? $this->fetchRow('SELECT * FROM ' . DB_PREFIX . 'battlegame_collection WHERE share_slug = ' . $this->val($slug)) : null;
    }

    private function personas(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn ($i) => $i > 0)));
        $out = [];
        if ($ids) {
            foreach ($this->fetchAll('SELECT mundane_id, persona FROM ' . DB_PREFIX . 'mundane WHERE mundane_id IN (' . implode(',', $ids) . ')') as $r) {
                $out[(int) $r['mundane_id']] = (string) $r['persona'];
            }
        }
        return $out;
    }

    private function now(): string
    {
        return '\'' . date('Y-m-d H:i:s') . '\'';
    }

    private function val($s): string
    {
        return $s === null ? 'NULL' : '\'' . str_replace(["'", '\\'], ["''", '\\\\'], (string) $s) . '\'';
    }
}

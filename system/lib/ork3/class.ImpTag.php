<?php

require_once __DIR__ . '/imp_db.php';

/**
 * IMP tag vocabulary: name normalization, suggestions, photo tagging, and the
 * ORK-admin rename / merge / delete operations.
 *
 * Tag names are normalized slugs ([a-z0-9-], at most 40 characters). ensure()
 * and setPhotoTags() carry no permission check of their own: the photo layer
 * gates who may tag a photo. The admin operations require a global ORK admin
 * and are audited.
 */
class ImpTag
{
    use ImpDb;

    public const MAX_LENGTH = 40;

    /** Most tags one photo may carry (ImpPhoto::MAX_TAGS). */
    public const MAX_PER_PHOTO = 20;

    public function __construct()
    {
        global $DB;
        $this->db = $DB;
    }

    /** Raw input -> tag slug; '' when nothing usable is left. */
    public static function normalize(string $raw): string
    {
        $s = strtolower(trim($raw));
        $s = preg_replace('/[\s_]+/', '-', $s);
        $s = preg_replace('/[^a-z0-9-]/', '', $s);
        $s = trim(preg_replace('/-{2,}/', '-', $s), '-');
        return rtrim(substr($s, 0, self::MAX_LENGTH), '-');
    }

    // -----------------------------------------------------------------------
    // Vocabulary
    // -----------------------------------------------------------------------

    /**
     * Tags matching $q for the actor's typeahead: prefix matches first, then
     * substring matches; more uses first within each group. An empty query
     * lists the most-used tags.
     *
     * Only tags the actor could meet anyway are offered: those on an active
     * photo visible from one of the actor's scopes, plus the seeded starter
     * vocabulary (created_by 0). 'uses' counts those visible active photos.
     * So a tag planted on one kingdom's photos never reaches another
     * kingdom's typeahead. ORK admins see every tag on an active photo.
     *
     * @return list<array{id:int, name:string, uses:int}>
     */
    public function suggest(string $q, int $limit = 10): array
    {
        $q = self::normalize($q);
        $limit = max(1, min(100, $limit));
        $p = DB_PREFIX;
        $bind = ['pre' => $q . '%', 'sub' => '%' . $q . '%'];
        $visible = $this->visibleToActor($bind);
        if ($visible === null) {
            return [];
        }
        // normalize() leaves only [a-z0-9-], so the LIKE patterns carry no wildcards of their own.
        $rows = $this->rows(
            "SELECT t.imp_tag_id, t.name, COUNT(ph.imp_photo_id) AS uses,
                    (t.name LIKE :pre) AS is_prefix
               FROM {$p}imp_tag t
               LEFT JOIN {$p}imp_photo_tag pt ON pt.imp_tag_id = t.imp_tag_id
               LEFT JOIN {$p}imp_photo ph ON ph.imp_photo_id = pt.imp_photo_id AND ph.status = 'active' AND ({$visible})
              WHERE t.name LIKE :sub
              GROUP BY t.imp_tag_id, t.name, t.created_by
             HAVING uses > 0 OR t.created_by = 0
              ORDER BY is_prefix DESC, uses DESC, t.name
              LIMIT {$limit}",
            $bind
        );
        return array_map(static fn (array $r): array => [
            'id' => (int) $r['imp_tag_id'],
            'name' => (string) $r['name'],
            'uses' => (int) $r['uses'],
        ], $rows);
    }

    /**
     * SQL (on alias ph) for "photo visible from one of the actor's scopes",
     * adding its binds to $bind: owned at a rung of one of their scopes'
     * ladders, or shared into a kingdom-level rung. A kingdom officer also
     * reaches every park below (roleFor climbs down: they hold a role at each
     * of the kingdom's parks, and at its principalities and their parks, where
     * IMP is on), so photos owned anywhere under those kingdoms count too.
     * '1 = 1' for ORK admins; null for an actor with no scope at all.
     */
    private function visibleToActor(array &$bind): ?string
    {
        if ($this->actor <= 0) {
            return null;
        }
        if ($this->isAdmin()) {
            return '1 = 1';
        }
        $access = Ork3::$Lib->impaccess;
        $pairs = [];
        $kingdoms = [];
        $managed = [];
        foreach ($access->myScopes($this->actor) as $s) {
            if ((int) $s['park_id'] === 0 && (int) $s['kingdom_id'] > 0 && $access->isOfficer($this->actor, (int) $s['kingdom_id'], 0)) {
                $managed[(int) $s['kingdom_id']] = (int) $s['kingdom_id'];
            }
            foreach ($access->ancestors((int) $s['kingdom_id'], (int) $s['park_id']) as [$k, $pk]) {
                $pairs[(int) $k . ':' . (int) $pk] = [(int) $k, (int) $pk];
                if ((int) $pk === 0) {
                    $kingdoms[(int) $k] = (int) $k;
                }
            }
        }
        if (!$pairs) {
            return null;
        }
        $owner = [];
        $i = 0;
        foreach ($pairs as [$k, $pk]) {
            $owner[] = "(ph.owner_kingdom_id = :vk{$i} AND ph.owner_park_id = :vp{$i})";
            $bind["vk{$i}"] = $k;
            $bind["vp{$i}"] = $pk;
            $i++;
        }
        $sql = implode(' OR ', $owner);
        $below = $this->kingdomsBelow($managed);
        if ($below) {
            $sql .= ' OR ph.owner_kingdom_id IN (' . implode(',', $below) . ')';
        }
        if ($kingdoms) {
            $sql .= ' OR EXISTS (SELECT 1 FROM ' . DB_PREFIX . "imp_share vs
                                  WHERE vs.imp_photo_id = ph.imp_photo_id AND vs.status = 'approved'
                                    AND vs.target_kingdom_id IN (" . implode(',', array_map('intval', $kingdoms)) . '))';
        }
        return $sql;
    }

    /**
     * $kingdomIds plus their principalities (one level of parent_kingdom_id),
     * keeping only those where IMP is on. Their photos, parks included, are
     * the ones a manager of those kingdoms can reach.
     *
     * @param array<int, int> $kingdomIds
     * @return list<int>
     */
    private function kingdomsBelow(array $kingdomIds): array
    {
        if (!$kingdomIds) {
            return [];
        }
        $all = $kingdomIds;
        $children = $this->rows(
            'SELECT kingdom_id FROM ' . DB_PREFIX . 'kingdom WHERE parent_kingdom_id IN (' . implode(',', array_map('intval', $kingdomIds)) . ')'
        );
        foreach ($children as $r) {
            $all[(int) $r['kingdom_id']] = (int) $r['kingdom_id'];
        }
        $access = Ork3::$Lib->impaccess;
        return array_values(array_filter($all, static fn (int $k): bool => $k > 0 && $access->isEnabled($k, 0)));
    }

    /**
     * The distinct usable tag names in raw input, normalized, in first-seen order.
     *
     * @return list<string>
     */
    public static function distinct(array $names): array
    {
        $seen = [];
        foreach ($names as $n) {
            $n = is_scalar($n) ? self::normalize((string) $n) : '';
            if ($n !== '') {
                $seen[$n] = true;
            }
        }
        return array_map('strval', array_keys($seen)); // an all-digit name became an int key
    }

    /**
     * Tag ids for $names, in first-seen order: normalized, empties dropped,
     * duplicates collapsed; missing tags are created with created_by = actor.
     *
     * @return list<int>
     */
    public function ensure(array $names): array
    {
        $ids = [];
        foreach (self::distinct($names) as $name) {
            $hit = $this->row('SELECT imp_tag_id FROM ' . DB_PREFIX . 'imp_tag WHERE name = :name', ['name' => $name]);
            if ($hit === null) {
                // INSERT IGNORE + read-back: a concurrent insert of the same name is not an error.
                $this->exec(
                    'INSERT IGNORE INTO ' . DB_PREFIX . 'imp_tag (name, created_by, created_at) VALUES (:name, :by, NOW())',
                    ['name' => $name, 'by' => $this->actor]
                );
                $hit = $this->row('SELECT imp_tag_id FROM ' . DB_PREFIX . 'imp_tag WHERE name = :name', ['name' => $name]);
            }
            if ($hit !== null) {
                $ids[] = (int) $hit['imp_tag_id'];
            }
        }
        return array_values(array_unique($ids));
    }

    /**
     * Replace the photo's tags with $names (normalized; missing tags are created).
     * False when the photo's tag rows could not be replaced (they are left as
     * they were), and when $names holds more than MAX_PER_PHOTO distinct tags.
     */
    public function setPhotoTags(int $photoId, array $names): bool
    {
        if ($photoId <= 0) {
            return false;
        }
        $names = self::distinct($names);
        if (count($names) > self::MAX_PER_PHOTO) {
            return false;
        }
        $ids = $this->ensure($names);
        $p = DB_PREFIX;
        $values = implode(',', array_map(static fn (int $t): string => "({$photoId},{$t})", $ids));
        $ok = $this->inTransaction(fn (): bool => $this->exec("DELETE FROM {$p}imp_photo_tag WHERE imp_photo_id = {$photoId}")
            && ($values === '' || $this->exec("INSERT IGNORE INTO {$p}imp_photo_tag (imp_photo_id, imp_tag_id) VALUES {$values}")));
        if (!$ok) {
            error_log('ImpTag::setPhotoTags: no change for photo ' . $photoId);
        }
        return $ok;
    }

    /** @return array<int, list<string>> photoId => tag names (alphabetical); every requested id present. */
    public function tagsFor(array $photoIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $photoIds), static fn (int $i): bool => $i > 0)));
        $out = array_fill_keys($ids, []);
        if (!$ids) {
            return $out;
        }
        $p = DB_PREFIX;
        $rows = $this->rows(
            "SELECT pt.imp_photo_id, t.name
               FROM {$p}imp_photo_tag pt
               JOIN {$p}imp_tag t ON t.imp_tag_id = pt.imp_tag_id
              WHERE pt.imp_photo_id IN (" . implode(',', $ids) . ')
              ORDER BY pt.imp_photo_id, t.name'
        );
        foreach ($rows as $r) {
            $out[(int) $r['imp_photo_id']][] = (string) $r['name'];
        }
        return $out;
    }

    // -----------------------------------------------------------------------
    // ORK-admin operations
    // -----------------------------------------------------------------------

    private function isAdmin(): bool
    {
        return $this->actor > 0 && (bool) Ork3::$Lib->authorization->HasAuthority($this->actor, AUTH_ADMIN, 0, AUTH_ADMIN);
    }

    /** ['Tags' => [['id','name','uses','created_at']]], alphabetical. */
    public function adminList(): array
    {
        if (!$this->isAdmin()) {
            return $this->denied();
        }
        $p = DB_PREFIX;
        $rows = $this->rows(
            "SELECT t.imp_tag_id, t.name, COUNT(ph.imp_photo_id) AS uses, t.created_at
               FROM {$p}imp_tag t
               LEFT JOIN {$p}imp_photo_tag pt ON pt.imp_tag_id = t.imp_tag_id
               LEFT JOIN {$p}imp_photo ph ON ph.imp_photo_id = pt.imp_photo_id AND ph.status = 'active'
              GROUP BY t.imp_tag_id, t.name, t.created_at
              ORDER BY t.name"
        );
        return $this->ok(['Tags' => array_map(static fn (array $r): array => [
            'id' => (int) $r['imp_tag_id'],
            'name' => (string) $r['name'],
            'uses' => (int) $r['uses'],
            'created_at' => (string) $r['created_at'],
        ], $rows)]);
    }

    /** Rename a tag; when the new name already exists, merge this tag into it. */
    public function rename(int $id, string $newName): array
    {
        if (!$this->isAdmin()) {
            return $this->denied();
        }
        $name = self::normalize($newName);
        if ($name === '') {
            return $this->fail('Enter a tag name using letters, numbers or dashes.');
        }
        $tag = $this->tag($id);
        if ($tag === null) {
            return $this->fail('Unknown tag.');
        }
        if ($tag['name'] === $name) {
            return $this->ok(['Id' => $id, 'Name' => $name]);
        }
        $existing = $this->row('SELECT imp_tag_id FROM ' . DB_PREFIX . 'imp_tag WHERE name = :name', ['name' => $name]);
        if ($existing !== null) {
            $r = $this->merge([$id], (int) $existing['imp_tag_id']);
            return $r['Status'] === 0 ? $this->ok(['Id' => (int) $existing['imp_tag_id'], 'Name' => $name, 'Merged' => true]) : $r;
        }
        if (!$this->exec('UPDATE ' . DB_PREFIX . 'imp_tag SET name = :name WHERE imp_tag_id = ' . $id, ['name' => $name])) {
            return $this->fail('Could not rename the tag.');
        }
        $this->audit('renameTag', ['imp_tag_id' => $id, 'name' => $name], 'imp_tag', $id, ['name' => $tag['name']], ['name' => $name]);
        return $this->ok(['Id' => $id, 'Name' => $name]);
    }

    /**
     * Fold $sourceIds into $targetId: photos carrying a source tag carry the
     * target instead (once, even if they had both), and the source tags are deleted.
     */
    public function merge(array $sourceIds, int $targetId): array
    {
        if (!$this->isAdmin()) {
            return $this->denied();
        }
        $target = $this->tag($targetId);
        if ($target === null) {
            return $this->fail('Unknown target tag.');
        }
        $sources = $this->existingTags(array_diff(array_map('intval', $sourceIds), [$targetId]));
        if (!$sources) {
            return $this->fail('Choose at least one other tag to merge.');
        }
        $in = implode(',', array_keys($sources));
        $p = DB_PREFIX;
        $ok = $this->inTransaction(fn (): bool => $this->exec(
            "INSERT IGNORE INTO {$p}imp_photo_tag (imp_photo_id, imp_tag_id)
             SELECT imp_photo_id, {$targetId} FROM {$p}imp_photo_tag WHERE imp_tag_id IN ({$in})"
        ) && $this->exec("DELETE FROM {$p}imp_photo_tag WHERE imp_tag_id IN ({$in})")
          && $this->exec("DELETE FROM {$p}imp_tag WHERE imp_tag_id IN ({$in})"));
        if (!$ok) {
            return $this->fail('Could not merge the tags, so nothing was changed.');
        }
        foreach ($sources as $sid => $sname) {
            $this->audit('mergeTag', ['imp_tag_id' => $sid, 'target_id' => $targetId], 'imp_tag', $sid, ['name' => $sname], ['merged_into' => $target['name']]);
        }
        return $this->ok(['TargetId' => $targetId, 'Merged' => count($sources)]);
    }

    /** Delete tags and their photo rows. */
    public function delete(array $ids): array
    {
        if (!$this->isAdmin()) {
            return $this->denied();
        }
        $tags = $this->existingTags(array_map('intval', $ids));
        if (!$tags) {
            return $this->fail('Choose at least one tag to delete.');
        }
        $in = implode(',', array_keys($tags));
        $p = DB_PREFIX;
        $ok = $this->inTransaction(fn (): bool => $this->exec("DELETE FROM {$p}imp_photo_tag WHERE imp_tag_id IN ({$in})")
            && $this->exec("DELETE FROM {$p}imp_tag WHERE imp_tag_id IN ({$in})"));
        if (!$ok) {
            return $this->fail('Could not delete the tags, so nothing was changed.');
        }
        foreach ($tags as $tid => $tname) {
            $this->audit('deleteTag', ['imp_tag_id' => $tid], 'imp_tag', $tid, ['name' => $tname], null);
        }
        return $this->ok(['Deleted' => count($tags)]);
    }

    /** @return array{name:string}|null */
    private function tag(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $r = $this->row('SELECT name FROM ' . DB_PREFIX . 'imp_tag WHERE imp_tag_id = ' . $id);
        return $r === null ? null : ['name' => (string) $r['name']];
    }

    /** @return array<int, string> id => name, for the ids that exist */
    private function existingTags(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, static fn (int $i): bool => $i > 0)));
        if (!$ids) {
            return [];
        }
        $out = [];
        foreach ($this->rows('SELECT imp_tag_id, name FROM ' . DB_PREFIX . 'imp_tag WHERE imp_tag_id IN (' . implode(',', $ids) . ')') as $r) {
            $out[(int) $r['imp_tag_id']] = (string) $r['name'];
        }
        return $out;
    }

    /** Run $work in a transaction; true only when it returned true and committed. */
    private function inTransaction(callable $work): bool
    {
        $this->db->BeginTrans();
        try {
            if (!$work()) {
                $this->db->RollbackTrans();
                return false;
            }
            return (bool) $this->db->CommitTrans();
        } catch (Throwable $e) {
            $this->db->RollbackTrans();
            error_log('ImpTag: rolled back: ' . $e->getMessage());
            return false;
        }
    }
}

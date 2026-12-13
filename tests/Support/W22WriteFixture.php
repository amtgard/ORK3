<?php

declare(strict_types=1);

/**
 * The bonus-credit write world (W-22). Two kingdoms, so "the other kingdom's officer" is always a real, powerful,
 * wrong-tenant actor:
 *   $k (parks $park, $park2; principality $prin with $prinPark) and $far (park $farPark).
 * People: $admin (global admin, homed far), $definer (CREATE on $k), $editor (EDIT on $k), $parkOfficer (EDIT on $park),
 * $granter (an all-credits granter of $k, no grant), $farDefiner (CREATE on $far), $farOfficer (EDIT on $farPark),
 * $stranger (no home), $target and $target2 (homed in $park / $park2), $prinPlayer (homed in the principality) and
 * $farPlayer (homed in $far).
 * Categories: $catOnce ($k, worth 2, once only), $catRepeat ($k, worth 1, repeatable), $catArchived ($k, archived),
 * $catOrk (Amtgard-wide), $catFar ($far), $catSource (an archived survey-owned category of $k).
 *
 * cleanup() removes every row the API made here, found by the fixture's kingdoms, players and categories, never by a
 * whole-table count (parallel worktrees share the sandbox).
 */
final class W22WriteFixture
{
    public readonly ApiFactsFixture $fx;
    public readonly string $tag;
    public int $k;
    public int $park;
    public int $park2;
    public int $prin;
    public int $prinPark;
    public int $far;
    public int $farPark;
    public int $admin;
    public int $definer;
    public int $editor;
    public int $parkOfficer;
    public int $granter;
    public int $farDefiner;
    public int $farOfficer;
    public int $stranger;
    public int $target;
    public int $target2;
    public int $prinPlayer;
    public int $farPlayer;
    public int $catOnce;
    public int $catRepeat;
    public int $catArchived;
    public int $catOrk;
    public int $catFar;
    public int $catSource;
    public int $classId;
    public int $classId2;
    public int $inactiveClass;

    public function __construct(private readonly PDO $pdo)
    {
        $this->fx = new ApiFactsFixture($pdo);
        $fx = $this->fx;
        $this->tag = 'W22' . bin2hex(random_bytes(3));
        $t = $this->tag;
        $this->k = $fx->insert('kingdom', ['name' => "{$t}K", 'abbreviation' => 'WK', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->park = $fx->insert('park', ['kingdom_id' => $this->k, 'name' => "{$t}Park", 'abbreviation' => 'WP', 'active' => 'Active']);
        $this->park2 = $fx->insert('park', ['kingdom_id' => $this->k, 'name' => "{$t}Park2", 'abbreviation' => 'W2', 'active' => 'Active']);
        $this->prin = $fx->insert('kingdom', ['name' => "{$t}Prin", 'abbreviation' => 'WR', 'parent_kingdom_id' => $this->k, 'active' => 'Active']);
        $this->prinPark = $fx->insert('park', ['kingdom_id' => $this->prin, 'name' => "{$t}PrinPark", 'abbreviation' => 'WQ', 'active' => 'Active']);
        $this->far = $fx->insert('kingdom', ['name' => "{$t}Far", 'abbreviation' => 'WF', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->farPark = $fx->insert('park', ['kingdom_id' => $this->far, 'name' => "{$t}FarPark", 'abbreviation' => 'WG', 'active' => 'Active']);

        $this->admin = $this->person($this->far, $this->farPark, 'Admin');
        $this->definer = $this->person($this->k, $this->park, 'Definer');
        $this->editor = $this->person($this->k, $this->park, 'Editor');
        $this->parkOfficer = $this->person($this->k, $this->park, 'ParkOfficer');
        $this->granter = $this->person($this->k, $this->park, 'Granter');
        $this->farDefiner = $this->person($this->far, $this->farPark, 'FarDefiner');
        $this->farOfficer = $this->person($this->far, $this->farPark, 'FarOfficer');
        $this->stranger = $this->person(0, 0, 'Stranger');
        $this->target = $this->person($this->k, $this->park, 'Target');
        $this->target2 = $this->person($this->k, $this->park2, 'Target2');
        $this->prinPlayer = $this->person($this->prin, $this->prinPark, 'PrinPlayer');
        $this->farPlayer = $this->person($this->far, $this->farPark, 'FarPlayer');

        $this->grant($this->admin, [], 'admin');
        $this->grant($this->definer, ['kingdom_id' => $this->k], 'create');
        $this->grant($this->editor, ['kingdom_id' => $this->k], 'edit');
        $this->grant($this->parkOfficer, ['park_id' => $this->park], 'edit');
        $this->grant($this->farDefiner, ['kingdom_id' => $this->far], 'create');
        $this->grant($this->farOfficer, ['park_id' => $this->farPark], 'edit');
        $fx->insert('bonus_credit_granter', ['kingdom_id' => $this->k, 'mundane_id' => $this->granter, 'category_id' => 0, 'added_by' => $this->definer, 'added_at' => '2026-11-01 00:00:00']);

        $this->catOnce = $this->category(['name' => "{$t}Once", 'default_credits' => 2.0]);
        $this->catRepeat = $this->category(['name' => "{$t}Repeat", 'repeatable' => 1]);
        $this->catArchived = $this->category(['name' => "{$t}Archived", 'archived_at' => '2026-11-01 00:00:00', 'archived_by' => $this->definer]);
        $this->catOrk = $this->category(['name' => "{$t}Ork", 'scope_type' => 'ork', 'scope_id' => 0]);
        $this->catFar = $this->category(['name' => "{$t}FarCat", 'scope_id' => $this->far, 'created_by' => $this->farDefiner]);
        $this->catSource = $this->category(['name' => "{$t}Survey", 'source_type' => 'survey', 'source_id' => 2147000001, 'archived_at' => '2026-11-01 00:00:00']);

        $classes = $pdo->query('SELECT class_id FROM ' . DB_PREFIX . 'class WHERE active = 1 ORDER BY class_id LIMIT 2')->fetchAll(PDO::FETCH_COLUMN);
        [$this->classId, $this->classId2] = array_map('intval', $classes);
        $this->inactiveClass = $fx->insert('class', ['name' => "{$t}Old", 'active' => 0]);
    }

    public function person(int $kingdom, int $park, string $label): int
    {
        return $this->fx->player([
            'kingdom_id' => $kingdom, 'park_id' => $park, 'persona' => $this->tag . $label,
            'has_heraldry' => 0, 'has_image' => 0, 'is_legend' => 0, 'legend_year' => 0, 'waivered' => 0, 'suspended_at' => null, 'suspension' => '',
        ]);
    }

    /** @param array<string,int> $scope */
    public function grant(int $player, array $scope, string $role): int
    {
        return $this->fx->insert('authorization', $scope + ['mundane_id' => $player, 'park_id' => 0, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => $role]);
    }

    /** @param array<string,mixed> $o */
    public function category(array $o): int
    {
        return $this->fx->insert('bonus_credit_category', $o + [
            'scope_type' => 'kingdom', 'scope_id' => $this->k, 'description' => '', 'default_credits' => 1.0, 'repeatable' => 0,
            'source_type' => 'manual', 'source_id' => 0, 'created_by' => $this->definer, 'created_at' => '2026-10-14 09:30:00',
        ]);
    }

    /** A credit put straight into the table (no API call). @param array<string,mixed> $o */
    public function credit(int $player, int $category, array $o = []): int
    {
        return $this->fx->insert('bonus_credit', $o + [
            'mundane_id' => $player, 'category_id' => $category, 'class_id' => $this->classId, 'credits' => 1.0, 'credit_date' => '2026-11-02',
            'note' => $this->tag, 'granted_by' => $this->definer, 'granted_at' => '2026-11-02 20:15:00', 'revoke_note' => '',
        ]);
    }

    public function value(string $sql, array $args = []): mixed
    {
        $st = $this->pdo->prepare($sql);
        $st->execute($args);
        return $st->fetchColumn();
    }

    /** @return list<array<string,mixed>> */
    public function rows(string $sql, array $args = []): array
    {
        $st = $this->pdo->prepare($sql);
        $st->execute($args);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    public function row(string $table, string $pk, int $id): ?array
    {
        $r = $this->rows('SELECT * FROM ' . DB_PREFIX . $table . ' WHERE ' . $pk . ' = ?', [$id]);
        return $r[0] ?? null;
    }

    /** @return list<int> */
    public function kingdoms(): array
    {
        return [$this->k, $this->prin, $this->far];
    }

    /** @return list<int> */
    public function players(): array
    {
        return [$this->admin, $this->definer, $this->editor, $this->parkOfficer, $this->granter, $this->farDefiner, $this->farOfficer,
            $this->stranger, $this->target, $this->target2, $this->prinPlayer, $this->farPlayer];
    }

    /** Live credits of one player for one category. */
    public function live(int $player, int $category): float
    {
        return (float) $this->value('SELECT COALESCE(SUM(credits), 0) FROM ' . DB_PREFIX . 'bonus_credit WHERE mundane_id = ? AND category_id = ? AND revoked_at IS NULL', [$player, $category]);
    }

    /** Every credit row of the fixture's players, live or revoked. */
    public function creditCount(): int
    {
        $in = implode(',', array_map('intval', $this->players()));
        return (int) $this->value('SELECT COUNT(*) FROM ' . DB_PREFIX . "bonus_credit WHERE mundane_id IN ($in)");
    }

    /** Danger audit rows BonusCredit wrote for a call (`BonusCredit::<action>`) about one entity. @return list<array<string,mixed>> */
    public function dangerAudit(string $action, string $entity, int $entityId): array
    {
        return $this->rows('SELECT * FROM ' . DB_PREFIX . 'danger_audit WHERE method_call = ? AND entity = ? AND entity_id = ? ORDER BY danger_audit_id', ['BonusCredit::' . $action, $entity, $entityId]);
    }

    public function cleanup(): void
    {
        $p = DB_PREFIX;
        $kin = implode(',', array_map('intval', $this->kingdoms()));
        $pin = implode(',', array_map('intval', $this->players()));
        $cats = $this->pdo->query("SELECT category_id FROM {$p}bonus_credit_category WHERE (scope_type = 'kingdom' AND scope_id IN ($kin))"
            . " OR (scope_type = 'ork' AND name LIKE " . $this->pdo->quote($this->tag . '%') . ')')->fetchAll(PDO::FETCH_COLUMN);
        $cin = implode(',', array_map('intval', $cats ?: [0]));
        $this->pdo->exec("DELETE FROM {$p}bonus_credit WHERE mundane_id IN ($pin) OR category_id IN ($cin)");
        $this->pdo->exec("DELETE FROM {$p}bonus_credit_granter WHERE kingdom_id IN ($kin) OR mundane_id IN ($pin)");
        $this->pdo->exec("DELETE FROM {$p}bonus_credit_adoption WHERE kingdom_id IN ($kin) OR category_id IN ($cin)");
        $this->pdo->exec("DELETE FROM {$p}bonus_credit_kingdom_setting WHERE kingdom_id IN ($kin)");
        $this->pdo->exec("DELETE FROM {$p}bonus_credit_category WHERE category_id IN ($cin)");
        $this->pdo->exec("DELETE FROM {$p}danger_audit WHERE method_call LIKE 'BonusCredit::%' AND (by_whom_id IN ($pin)"
            . " OR (entity = 'Player' AND entity_id IN ($pin)) OR (entity = 'Kingdom' AND entity_id IN ($kin)))");
        $this->fx->cleanup();
    }
}

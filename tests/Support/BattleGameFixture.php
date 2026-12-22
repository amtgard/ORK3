<?php

declare(strict_types=1);

/**
 * Org and battle game fixture for the battle game library integration tests
 * (README 5.13). Self-contained: its own PDO. Every row it creates has a name
 * containing BGLTEST, so teardown (and the stray sweep in setUp) can find them.
 * Do not `use` this together with SurveyOrgFixture: both define kingdom(), park() ...
 */
trait BattleGameFixture
{
    private PDO $pdo;

    /** @var array<string, list<int>> */
    private array $fx = ['game' => [], 'mundane' => [], 'auth' => [], 'park' => [], 'kingdom' => [], 'class' => []];

    private int $bglSeq = 0;

    /** Every table holding rows keyed by battlegame_id. */
    private const BGL_CHILD_TABLES = [
        'battlegame_team', 'battlegame_role', 'battlegame_objective', 'battlegame_restriction', 'battlegame_prop',
        'battlegame_variant', 'battlegame_credit', 'battlegame_object', 'battlegame_zone', 'battlegame_staff',
        'battlegame_mode', 'battlegame_purpose', 'battlegame_tag', 'battlegame_save',
    ];

    /** list => [table, columns every insert must supply, with the defaults used when a test gives none]. */
    private const BGL_CHILD_DEFAULTS = [
        'teams'        => ['battlegame_team', ['name' => 'BGLTEST team']],
        'roles'        => ['battlegame_role', ['name' => 'BGLTEST role']],
        'objectives'   => ['battlegame_objective', ['type' => 'last_player_standing', 'params' => '{}']],
        'restrictions' => ['battlegame_restriction', ['kind' => 'equipment', 'rule' => 'banned', 'subject' => 'BGLTEST']],
        'props'        => ['battlegame_prop', ['kind' => 'other', 'label' => 'BGLTEST prop']],
        'variants'     => ['battlegame_variant', ['title' => 'BGLTEST variant', 'description_md' => '']],
        // Confirmed by default (review gatekeeper-18); a test of consent passes 'confirmed_at' => null.
        'credits'      => ['battlegame_credit', ['role' => 'original_author', 'person_name' => 'BGLTEST', 'confirmed_at' => '2026-01-01 00:00:00']],
        'objects'      => ['battlegame_object', ['name' => 'BGLTEST object']],
        'zones'        => ['battlegame_zone', ['kind' => 'other', 'name' => 'BGLTEST zone']],
        'staff'        => ['battlegame_staff', ['role' => 'head_reeve']],
    ];

    private function setUpBattleGameFixture(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        unset($_SESSION['is_authorized_mundane_id']);
        $this->pdo = new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', DB_HOSTNAME, DB_PORT, DB_DATABASE),
            DB_USERNAME,
            DB_PASSWORD,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $this->fx = ['game' => [], 'mundane' => [], 'auth' => [], 'park' => [], 'kingdom' => [], 'class' => []];
        $this->bglSweepStrays();
    }

    /** Remove games left behind by a crashed run (titles begin BGLTEST). */
    private function bglSweepStrays(): void
    {
        $ids = $this->pdo->query("SELECT battlegame_id FROM " . DB_PREFIX . "battlegame WHERE title LIKE 'BGLTEST%'")->fetchAll(PDO::FETCH_COLUMN);
        $this->bglDeleteGames(array_map('intval', $ids));
    }

    private function bglDeleteGames(array $ids): void
    {
        if (!$ids) {
            return;
        }
        $p  = DB_PREFIX;
        $in = implode(',', array_map('intval', $ids));
        foreach (self::BGL_CHILD_TABLES as $t) {
            $this->pdo->exec("DELETE FROM {$p}{$t} WHERE battlegame_id IN ($in)");
        }
        $this->pdo->exec("DELETE FROM {$p}battlegame_play WHERE battlegame_id IN ($in)");
        $this->pdo->exec("DELETE FROM {$p}battlegame_layout WHERE battlegame_id IN ($in)");
        $this->pdo->exec("DELETE FROM {$p}battlegame_site_rule WHERE battlegame_id IN ($in)");
        $this->pdo->exec("DELETE FROM {$p}battlegame_activity WHERE subject_type = 'game' AND subject_id IN ($in)");
        $this->pdo->exec("DELETE FROM {$p}battlegame WHERE battlegame_id IN ($in)");
    }

    private function tearDownBattleGameFixture(): void
    {
        unset($_SESSION['is_authorized_mundane_id']);
        $p = DB_PREFIX;
        $this->bglDeleteGames($this->fx['game']);
        // Games a test made through the domain class for a fixture player are found by owner.
        if ($this->fx['mundane']) {
            $in  = implode(',', array_map('intval', $this->fx['mundane']));
            $own = $this->pdo->query("SELECT battlegame_id FROM {$p}battlegame WHERE owner_mundane_id IN ($in)")->fetchAll(PDO::FETCH_COLUMN);
            $this->bglDeleteGames(array_map('intval', $own));
            $this->pdo->exec("DELETE FROM {$p}battlegame_save WHERE mundane_id IN ($in)");
        }
        foreach ($this->fx['auth'] as $id) {
            $this->pdo->exec("DELETE FROM {$p}authorization WHERE authorization_id = " . (int) $id);
        }
        foreach ($this->fx['mundane'] as $id) {
            $this->pdo->exec("DELETE FROM {$p}session WHERE mundane_id = " . (int) $id);
            $this->pdo->exec("DELETE FROM {$p}mundane WHERE mundane_id = " . (int) $id);
        }
        foreach ($this->fx['class'] as $id) {
            $this->pdo->exec("DELETE FROM {$p}class WHERE class_id = " . (int) $id);
        }
        foreach ($this->fx['park'] as $id) {
            $this->pdo->exec("DELETE FROM {$p}park WHERE park_id = " . (int) $id);
        }
        foreach ($this->fx['kingdom'] as $id) {
            $this->pdo->exec("DELETE FROM {$p}kingdom WHERE kingdom_id = " . (int) $id);
        }
        $this->fx = ['game' => [], 'mundane' => [], 'auth' => [], 'park' => [], 'kingdom' => [], 'class' => []];
    }

    private function kingdom(string $suffix, int $parentId = 0): int
    {
        $st = $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'kingdom (name, abbreviation, parent_kingdom_id, active) VALUES (?, ?, ?, \'Active\')');
        $st->execute(['BGLTEST ' . $suffix . ' ' . bin2hex(random_bytes(3)), strtoupper(substr(bin2hex(random_bytes(2)), 0, 3)), $parentId]);
        return $this->fx['kingdom'][] = (int) $this->pdo->lastInsertId();
    }

    private function park(int $kingdomId, string $suffix): int
    {
        $st = $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'park
             (kingdom_id, name, abbreviation, url, address, city, province, postal_code,
              google_geocode, latitude, longitude, location, map_url, description, directions, active)
             VALUES (?, ?, ?, \'\', \'\', \'\', \'\', \'\', \'\', 0, 0, \'\', \'\', \'\', \'\', \'Active\')'
        );
        $st->execute([$kingdomId, 'BGLTEST ' . $suffix . ' ' . bin2hex(random_bytes(3)), strtoupper(substr(bin2hex(random_bytes(2)), 0, 3))]);
        return $this->fx['park'][] = (int) $this->pdo->lastInsertId();
    }

    /** @param array<string, mixed> $set extra mundane columns, e.g. ['suspended' => 1] */
    private function player(string $suffix, int $parkId, int $kingdomId, array $set = []): int
    {
        $token = md5('BGLTEST' . $suffix . bin2hex(random_bytes(8)));
        $user  = strtolower('bgltest_' . $suffix . '_' . substr($token, 0, 8));
        $st = $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'mundane
             (given_name, surname, other_name, username, persona, email, park_id, kingdom_id, token,
              waiver_ext, password_expires, password_salt, xtoken, reeve_qualified_until,
              penalty_box, active, suspended)
             VALUES (\'Test\', ?, \'\', ?, ?, ?, ?, ?, ?, \'\', NOW(), \'\', ?, \'0000-00-00\', 0, 1, 0)'
        );
        $st->execute([$suffix, $user, 'BGLTEST ' . $suffix, $user . '@example.test', $parkId, $kingdomId, $token, md5($token)]);
        $id = $this->fx['mundane'][] = (int) $this->pdo->lastInsertId();
        foreach ($set as $col => $val) {
            $up = $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'mundane SET `' . str_replace('`', '', (string) $col) . '` = ? WHERE mundane_id = ?');
            $up->execute([$val, $id]);
        }
        return $id;
    }

    /** $type 'park' | 'kingdom' | 'admin' ('admin' ignores $scopeId and gives a site-wide admin row). */
    private function officer(int $mundaneId, string $type, int $scopeId, string $role = AUTH_CREATE): void
    {
        $type = strtolower($type);
        if ($type === 'admin') {
            $scopeId = 0;
            $role    = AUTH_ADMIN;
        }
        $st = $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'authorization (mundane_id, park_id, kingdom_id, event_id, unit_id, role) VALUES (?, ?, ?, 0, 0, ?)');
        $st->execute([$mundaneId, $type === 'park' ? $scopeId : 0, $type === 'kingdom' ? $scopeId : 0, $role]);
        $this->fx['auth'][] = (int) $this->pdo->lastInsertId();
    }

    /**
     * Insert one ork_battlegame row directly: title 'BGLTEST <n>', private, active, rev 1.
     * $core is column => value; $sqlSet overrides any column (also status, visibility, created_at ...).
     */
    private function game(int $ownerUid, array $core = [], array $sqlSet = []): int
    {
        $now  = date('Y-m-d H:i:s');
        // owner_type / owner_id default to the author as the player-owner (phase 11, D95); $core or $sqlSet may override them.
        $cols = ['owner_mundane_id' => $ownerUid, 'owner_type' => 'player', 'owner_id' => $ownerUid, 'title' => 'BGLTEST ' . (++$this->bglSeq), 'visibility' => 'private',
                 'status' => 'active', 'rev' => 1, 'created_at' => $now, 'updated_at' => $now];
        $cols = array_merge($cols, $core, $sqlSet);
        return $this->fx['game'][] = $this->bglInsert('battlegame', $cols);
    }

    /** Insert one child row (a CHILD_LISTS list name such as 'teams'); returns its id. */
    private function child(string $list, int $gameId, array $row): int
    {
        [$table, $defaults] = self::BGL_CHILD_DEFAULTS[$list];
        return $this->bglInsert($table, ['battlegame_id' => $gameId] + $row + $defaults);
    }

    private function bglInsert(string $table, array $cols): int
    {
        $names = [];
        foreach (array_keys($cols) as $c) {
            $names[] = '`' . str_replace('`', '', (string) $c) . '`';
        }
        $st = $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . $table . ' (' . implode(', ', $names) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')');
        $st->execute(array_values($cols));
        return (int) $this->pdo->lastInsertId();
    }

    /** An active ork_class row (for restriction tests); removed in teardown. */
    private function classRow(string $suffix, int $active = 1): int
    {
        $st = $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'class (name, active) VALUES (?, ?)');
        $st->execute(['BGLTEST ' . $suffix, $active]);
        return $this->fx['class'][] = (int) $this->pdo->lastInsertId();
    }

    private function gameRow(int $gameId): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'battlegame WHERE battlegame_id = ?');
        $st->execute([$gameId]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    private function scalar(string $sql)
    {
        return $this->pdo->query($sql)->fetchColumn();
    }

    // ---- Phase 2 helpers (shared by the share, agreement and search tests) ----

    /**
     * The org the sharing tests use. Kingdom K with principality P; parks A and A2 in K, B in P; an
     * unrelated kingdom X with park XP. Players: owner and aMate (A), kMate (A2), pMember (B),
     * outsider, parkOfficer (officer of A), kingOfficer (officer of K) and admin (all living in XP),
     * homeless (no park, no kingdom).
     *
     * @return array<string, int>
     */
    private function shareOrg(): array
    {
        $o = [];
        $o['K']  = $this->kingdom('K');
        $o['P']  = $this->kingdom('P', $o['K']);
        $o['X']  = $this->kingdom('X');
        $o['A']  = $this->park($o['K'], 'A');
        $o['A2'] = $this->park($o['K'], 'A2');
        $o['B']  = $this->park($o['P'], 'B');
        $o['XP'] = $this->park($o['X'], 'XP');
        $o['owner']    = $this->player('owner', $o['A'], $o['K']);
        $o['aMate']    = $this->player('amate', $o['A'], $o['K']);
        $o['kMate']    = $this->player('kmate', $o['A2'], $o['K']);
        $o['pMember']  = $this->player('pmember', $o['B'], $o['P']);
        $o['outsider'] = $this->player('outsider', $o['XP'], $o['X']);
        $o['parkOfficer'] = $this->player('parkoff', $o['XP'], $o['X']);
        $this->officer($o['parkOfficer'], 'park', $o['A']);
        $o['kingOfficer'] = $this->player('kingoff', $o['XP'], $o['X']);
        $this->officer($o['kingOfficer'], 'kingdom', $o['K']);
        $o['admin'] = $this->player('admin', $o['XP'], $o['X']);
        $this->officer($o['admin'], 'admin', 0);
        $o['homeless'] = $this->player('homeless', 0, 0);
        return $o;
    }

    /** A game that passes the share check: summary, players_min, team structure, lives, respawn, a mode and an objective. */
    private function completeGame(int $ownerUid, array $core = [], array $sqlSet = []): int
    {
        $id = $this->game($ownerUid, $core + [
            'summary' => 'BGLTEST objective', 'rules_md' => 'BGLTEST rules', 'players_min' => 6, 'team_structure' => 'two_team',
            'lives_mode' => 'single', 'respawn_trigger' => 'none',
        ], $sqlSet);
        $this->bglInsert('battlegame_mode', ['battlegame_id' => $id, 'mode' => 'ditch', 'fit' => 'designed', 'rule_note' => '']);
        $this->child('objectives', $id, ['type' => 'strike_target']);
        return $id;
    }

    // ---- Phase 11 helpers (games kept by a park or kingdom) ----

    /** A game kept by a park or kingdom; the author is $authorUid (owner_mundane_id). */
    private function orgGame(string $ownerType, int $orgId, int $authorUid, array $core = [], array $sqlSet = []): int
    {
        return $this->game($authorUid, $core, ['owner_type' => $ownerType, 'owner_id' => $orgId] + $sqlSet);
    }

    /** completeGame() for an org owner (passes the share check). */
    private function completeOrgGame(string $ownerType, int $orgId, int $authorUid, array $core = [], array $sqlSet = []): int
    {
        return $this->completeGame($authorUid, $core, ['owner_type' => $ownerType, 'owner_id' => $orgId] + $sqlSet);
    }

    /** A row as written by pre-phase-11 code: owner_id 0. */
    private function legacyGame(int $authorUid, array $core = [], array $sqlSet = []): int
    {
        return $this->game($authorUid, $core, ['owner_id' => 0] + $sqlSet);
    }

    /** Remember a game a test created through the domain class so teardown removes it. */
    private function trackGame(int $gameId): void
    {
        $this->fx['game'][] = $gameId;
    }
}

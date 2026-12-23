<?php

declare(strict_types=1);

/**
 * Ephemeral DB fixtures for Court Planner Thread 0 tests.
 * Every row created here is tracked and removed by cleanup().
 */
final class CourtFixture
{
    private const MARKER = 'T0CRT';

    /** @var list<int> */
    private array $mundaneIds = [];
    /** @var list<int> */
    private array $courtIds = [];
    /** @var list<int> */
    private array $awardIds = [];
    /** @var list<int> */
    private array $officerIds = [];
    /** @var list<array{officer_id: int, mundane_id: int}> */
    private array $officerSeats = [];
    /** @var list<int> */
    private array $recIds = [];
    /** @var list<int> */
    private array $authIds = [];
    /** @var list<int> ork_awards rows (the permanent record) seeded by createLedgerAward */
    private array $ledgerIds = [];
    /** @var list<string> */
    private array $tokens = [];
    /** @var list<int> */
    private array $kingdomAwardIds = [];

    public function __construct(private readonly PDO $pdo)
    {
    }

    public static function create(): self
    {
        $pdo = new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8', DB_HOSTNAME, DB_PORT, DB_DATABASE),
            DB_USERNAME,
            DB_PASSWORD,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );

        return new self($pdo);
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    public function firstKingdomId(): int
    {
        return (int) $this->pdo->query(
            'SELECT kingdom_id FROM ' . DB_PREFIX . "kingdom WHERE active = 'Active' ORDER BY kingdom_id ASC LIMIT 1"
        )->fetchColumn();
    }

    public function firstParkId(int $kingdomId): int
    {
        return (int) $this->pdo->query(
            'SELECT park_id FROM ' . DB_PREFIX . 'park WHERE kingdom_id = ' . $kingdomId . ' ORDER BY park_id ASC LIMIT 1'
        )->fetchColumn();
    }

    /**
     * Clone an existing mundane row, then override what we care about.
     * ork_mundane has ~15 NOT NULL columns with no defaults (given_name,
     * surname, username, email, token, ...), so a bare three-column INSERT
     * throws. Mirrors KingdomProfileFixture's INSERT ... SELECT approach,
     * building the column list dynamically so it survives schema drift.
     */
    public function createPlayer(string $tag, int $kingdomId, int $parkId = 0): array
    {
        $template = (int) $this->pdo->query(
            'SELECT mundane_id FROM ' . DB_PREFIX . 'mundane ORDER BY mundane_id ASC LIMIT 1'
        )->fetchColumn();

        if ($template <= 0) {
            throw new RuntimeException('No template mundane row to clone.');
        }

        $persona = self::MARKER . '-' . $tag . '-' . bin2hex(random_bytes(3));

        // ork_mundane.username carries a UNIQUE key, so it must be supplied
        // fresh in the INSERT itself — cloning it and fixing it up afterwards
        // fails on the INSERT with "Duplicate entry ... for key 'username'".
        $cols = $this->pdo->query('SHOW COLUMNS FROM ' . DB_PREFIX . 'mundane')
            ->fetchAll(PDO::FETCH_COLUMN, 0);
        $cols = array_values(array_diff($cols, ['mundane_id', 'username', 'persona', 'kingdom_id', 'park_id']));
        $list = '`' . implode('`, `', $cols) . '`';

        $st = $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'mundane (`username`, `persona`, `kingdom_id`, `park_id`, ' . $list . ')
             SELECT ?, ?, ?, ?, ' . $list . ' FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ?'
        );
        $st->execute([$persona, $persona, $kingdomId, $parkId, $template]);
        $id = (int) $this->pdo->lastInsertId();
        $this->mundaneIds[] = $id;

        return ['mundane_id' => $id, 'persona' => $persona];
    }

    public function createCourt(array $overrides = []): int
    {
        $row = array_merge([
            'kingdom_id'   => 0,
            'park_id'      => 0,
            'name'         => self::MARKER . '-court',
            'court_date'   => null,
            'status'       => 'published',
            'mode'         => 'plan',
            'created_by'   => 0,
        ], $overrides);

        $st = $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'court (kingdom_id, park_id, name, court_date, status, mode, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $st->execute([
            $row['kingdom_id'], $row['park_id'], $row['name'], $row['court_date'],
            $row['status'], $row['mode'], $row['created_by'],
        ]);
        $id = (int) $this->pdo->lastInsertId();
        $this->courtIds[] = $id;

        return $id;
    }

    public function createAward(int $courtId, int $mundaneId, array $overrides = []): int
    {
        $row = array_merge([
            'kingdomaward_id' => 1,
            'rank'            => 0,
            'status'          => 'planned',
            'sort_order'      => 0,
            'notes'           => '',
            'public_comment'  => '',
            'pass_to_local'   => 0,
            'scroll_maker_id' => null,
            'regalia_maker_id' => null,
            'scroll_status'   => 0,
            'given_by_mundane_id' => null,
            'recommendations_id' => null,
        ], $overrides);

        $st = $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'court_award
             (court_id, mundane_id, kingdomaward_id, rank, status, sort_order, notes, public_comment,
              pass_to_local, scroll_maker_id, regalia_maker_id, scroll_status, given_by_mundane_id, recommendations_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $st->execute([
            $courtId, $mundaneId, $row['kingdomaward_id'], $row['rank'], $row['status'],
            $row['sort_order'], $row['notes'], $row['public_comment'], $row['pass_to_local'],
            $row['scroll_maker_id'], $row['regalia_maker_id'], $row['scroll_status'],
            $row['given_by_mundane_id'], $row['recommendations_id'],
        ]);
        $id = (int) $this->pdo->lastInsertId();
        $this->awardIds[] = $id;

        return $id;
    }

    /**
     * Seat a player in an officer role.
     *
     * ork_officer is UNIQUE on (kingdom_id, park_id, role) — one holder per seat —
     * and the sandbox already seats most roles, so a blind INSERT collides. Take
     * over an occupied seat instead and remember who held it, so cleanup() puts
     * the original officer back rather than leaving the shared sandbox altered.
     */
    public function insertOfficer(int $mundaneId, int $kingdomId, int $parkId, string $role): void
    {
        $st = $this->pdo->prepare(
            'SELECT officer_id, mundane_id FROM ' . DB_PREFIX . 'officer
             WHERE kingdom_id = ? AND park_id = ? AND role = ?'
        );
        $st->execute([$kingdomId, $parkId, $role]);
        $existing = $st->fetch(PDO::FETCH_ASSOC);

        if ($existing) {
            $this->officerSeats[] = [
                'officer_id' => (int) $existing['officer_id'],
                'mundane_id' => (int) $existing['mundane_id'],
            ];
            $up = $this->pdo->prepare(
                'UPDATE ' . DB_PREFIX . 'officer SET mundane_id = ? WHERE officer_id = ?'
            );
            $up->execute([$mundaneId, (int) $existing['officer_id']]);

            return;
        }

        // system and authorization_id are NOT NULL without defaults — match
        // ReportsFixture and pass 0 for both.
        $st = $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'officer
             (kingdom_id, park_id, mundane_id, role, system, authorization_id)
             VALUES (?, ?, ?, ?, 0, 0)'
        );
        $st->execute([$kingdomId, $parkId, $mundaneId, $role]);
        $this->officerIds[] = (int) $this->pdo->lastInsertId();
    }

    /**
     * Give a player a live login token: ork_session is the authoritative token
     * store IsAuthorized() reads, so a row there is all a token needs.
     */
    public function issueToken(int $mundaneId): string
    {
        $token = md5(self::MARKER . $mundaneId . bin2hex(random_bytes(8)));
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'session (mundane_id, token, created, last_seen, expires)
             VALUES (?, ?, NOW(), NOW(), DATE_ADD(NOW(), INTERVAL 72 HOUR))'
        )->execute([$mundaneId, $token]);
        $this->tokens[] = $token;

        return $token;
    }

    /**
     * First kingdomaward in a kingdom — recommendations need a real one to join to.
     */
    public function firstKingdomAwardId(int $kingdomId): array
    {
        $st = $this->pdo->prepare(
            'SELECT kingdomaward_id, award_id FROM ' . DB_PREFIX . 'kingdomaward
             WHERE kingdom_id = ? ORDER BY kingdomaward_id ASC LIMIT 1'
        );
        $st->execute([$kingdomId]);

        return $st->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * Create an award recommendation. Pass dismissed_by to soft-delete it the way
     * Player::DeleteAwardRecommendation does (both columns together — the active
     * queries filter on deleted_by while the deleted-recs report keys on deleted_at,
     * so a row with only one set would be invisible to both).
     */
    public function createRecommendation(int $mundaneId, int $kaId, int $awardId, array $overrides = []): int
    {
        $row = array_merge([
            'rank'              => 1,
            'recommended_by_id' => $mundaneId,
            'date_recommended'  => date('Y-m-d'),
            'mask_giver'        => 0,
            'reason'            => 'Fixture recommendation.',
            'dismissed_by'      => null,
            'monarchy_only'     => 0,
            'passed_to_local'   => 0,
        ], $overrides);

        $st = $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'recommendations
             (mundane_id, kingdomaward_id, award_id, rank, recommended_by_id,
              date_recommended, mask_giver, reason, deleted_at, deleted_by, monarchy_only, passed_to_local)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $st->execute([
            $mundaneId, $kaId, $awardId, $row['rank'], $row['recommended_by_id'],
            $row['date_recommended'], $row['mask_giver'], $row['reason'],
            $row['dismissed_by'] ? date('Y-m-d H:i:s') : null,
            $row['dismissed_by'] ?: null,
            (int) $row['monarchy_only'], (int) $row['passed_to_local'],
        ]);
        $id = (int) $this->pdo->lastInsertId();
        $this->recIds[] = $id;

        return $id;
    }

    /** Any active kingdom other than $excludeKingdomId. */
    public function otherKingdomId(int $excludeKingdomId): int
    {
        $st = $this->pdo->prepare(
            'SELECT kingdom_id FROM ' . DB_PREFIX . "kingdom
             WHERE active = 'Active' AND kingdom_id <> ? ORDER BY kingdom_id ASC LIMIT 1"
        );
        $st->execute([$excludeKingdomId]);

        return (int) $st->fetchColumn();
    }

    /** The kingdom's lowest kingdomaward row for a catalog award: ladder tests pass 21 (Rose). */
    public function kingdomAwardFor(int $kingdomId, int $awardId): array
    {
        $st = $this->pdo->prepare(
            'SELECT kingdomaward_id, award_id FROM ' . DB_PREFIX . 'kingdomaward
             WHERE kingdom_id = ? AND award_id = ? ORDER BY kingdomaward_id ASC LIMIT 1'
        );
        $st->execute([$kingdomId, $awardId]);

        return $st->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    public function createKingdomAward(int $kingdomId, int $awardId, string $name): int
    {
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'kingdomaward (kingdom_id, award_id, name) VALUES (?, ?, ?)'
        )->execute([$kingdomId, $awardId, self::MARKER . '-' . $name]);
        $id = (int) $this->pdo->lastInsertId();
        $this->kingdomAwardIds[] = $id;

        return $id;
    }

    public function addSecond(int $recId, int $supporterId): void
    {
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . "recommendation_seconds (recommendations_id, supporter_mundane_id, notes)
             VALUES (?, ?, '')"
        )->execute([$recId, $supporterId]);
    }

    /** Snooze a rec against the sitting Monarch and Regent of the recipient's kingdom and park. */
    public function snoozeRecommendation(int $recId): void
    {
        $this->pdo->prepare(
            'UPDATE ' . DB_PREFIX . "recommendations r
                JOIN " . DB_PREFIX . "mundane m ON m.mundane_id = r.mundane_id
                SET r.snoozed_monarch_id = COALESCE((SELECT o.mundane_id FROM " . DB_PREFIX . "officer o
                        WHERE o.kingdom_id = m.kingdom_id AND o.park_id = m.park_id AND o.role = 'Monarch'
                        ORDER BY o.officer_id DESC LIMIT 1), 0),
                    r.snoozed_regent_id = COALESCE((SELECT o.mundane_id FROM " . DB_PREFIX . "officer o
                        WHERE o.kingdom_id = m.kingdom_id AND o.park_id = m.park_id AND o.role = 'Regent'
                        ORDER BY o.officer_id DESC LIMIT 1), 0)
              WHERE r.recommendations_id = ?"
        )->execute([$recId]);
    }

    /** A player with a live ork_session token, so domain calls can IsAuthorized() them. */
    /**
     * A row on the player's permanent record (ork_awards), e.g. the award that backs
     * granting a recommendation. entered_at defaults to now.
     */
    public function createLedgerAward(int $mundaneId, int $kaId, int $awardId, int $rank, string $date = '', string $enteredAt = '', int $revoked = 0): int
    {
        $st = $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'awards
             (kingdomaward_id, mundane_id, rank, date, given_by_id, note, at_park_id,
              at_kingdom_id, at_event_id, custom_name, award_id, by_whom_id, entered_at, revoked)
             VALUES (?, ?, ?, ?, 0, \'\', 0, 0, 0, \'\', ?, 0, ?, ?)'
        );
        $st->execute([
            $kaId, $mundaneId, $rank, $date !== '' ? $date : date('Y-m-d'), $awardId,
            $enteredAt !== '' ? $enteredAt : date('Y-m-d H:i:s'), $revoked,
        ]);
        $id = (int) $this->pdo->lastInsertId();
        $this->ledgerIds[] = $id;

        return $id;
    }

    public function createPlayerWithToken(string $tag, int $kingdomId, int $parkId): array
    {
        $p = $this->createPlayer($tag, $kingdomId, $parkId);
        $token = $this->issueToken((int) $p['mundane_id']);
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'mundane SET token = ?, penalty_box = 0, suspended = 0 WHERE mundane_id = ?')
            ->execute([$token, $p['mundane_id']]);

        return $p + ['token' => $token];
    }

    public function insertScopedAuth(int $mundaneId, int $parkId, int $kingdomId, string $role = 'create'): int
    {
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'authorization
             (mundane_id, park_id, kingdom_id, event_id, unit_id, role, modified)
             VALUES (?, ?, ?, 0, 0, ?, NOW())'
        )->execute([$mundaneId, $parkId, $kingdomId, $role]);
        $id = (int) $this->pdo->lastInsertId();
        $this->authIds[] = $id;

        return $id;
    }

    public function insertGlobalAdmin(int $mundaneId): int
    {
        return $this->insertScopedAuth($mundaneId, 0, 0, 'admin');
    }

    public function setPassedToLocal(int $recId, bool $passed): void
    {
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'recommendations SET passed_to_local = ? WHERE recommendations_id = ?')
            ->execute([$passed ? 1 : 0, $recId]);
    }

    public function secondParkId(int $kingdomId, int $excludeParkId): int
    {
        $st = $this->pdo->prepare(
            'SELECT park_id FROM ' . DB_PREFIX . 'park WHERE kingdom_id = ? AND park_id <> ? ORDER BY park_id ASC LIMIT 1'
        );
        $st->execute([$kingdomId, $excludeParkId]);

        return (int) $st->fetchColumn();
    }

    public function fetchRecommendation(int $recId): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'recommendations WHERE recommendations_id = ?');
        $st->execute([$recId]);

        return $st->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    public function fetchCourt(int $courtId): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'court WHERE court_id = ?');
        $st->execute([$courtId]);

        return $st->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    public function fetchAward(int $courtAwardId): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'court_award WHERE court_award_id = ?');
        $st->execute([$courtAwardId]);

        return $st->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    public function fetchNote(int $courtNoteId): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'court_note WHERE court_note_id = ?');
        $st->execute([$courtNoteId]);

        return $st->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * The court's running order across BOTH line tables, read straight from the
     * database: 'a:<court_award_id>' for an award, 'n:<court_note_id>' for a note.
     *
     * @return list<string>
     */
    public function lineOrder(int $courtId): array
    {
        $st = $this->pdo->prepare(
            "SELECT CONCAT('a:', court_award_id) AS line, sort_order, 0 AS kind, court_award_id AS id
               FROM " . DB_PREFIX . "court_award WHERE court_id = ?
             UNION ALL
             SELECT CONCAT('n:', court_note_id), sort_order, 1, court_note_id
               FROM " . DB_PREFIX . 'court_note WHERE court_id = ?
             ORDER BY sort_order, kind, id'
        );
        $st->execute([$courtId, $courtId]);

        return $st->fetchAll(PDO::FETCH_COLUMN, 0);
    }

    public function cleanup(): void
    {
        // Notes are created through Court::addNote, so they are swept by court — their
        // associated people first, which hang off the note rather than the court.
        if ($this->courtIds) {
            $this->pdo->exec(
                'DELETE np FROM ' . DB_PREFIX . 'court_note_person np
                   JOIN ' . DB_PREFIX . 'court_note n ON n.court_note_id = np.court_note_id
                  WHERE n.court_id IN (' . implode(',', array_map('intval', $this->courtIds)) . ')'
            );
        }
        if ($this->courtIds) {
            $this->pdo->exec(
                'DELETE i FROM ' . DB_PREFIX . 'court_regalia_item i
                   JOIN ' . DB_PREFIX . 'court_award ca ON ca.court_award_id = i.court_award_id
                  WHERE ca.court_id IN (' . implode(',', array_map('intval', $this->courtIds)) . ')'
            );
        }
        $this->deleteIn('court_regalia_item', 'court_award_id', $this->awardIds);
        $this->deleteIn('court_note', 'court_id', $this->courtIds);
        $this->deleteIn('court_award', 'court_id', $this->courtIds);
        $this->deleteIn('court_award', 'court_award_id', $this->awardIds);
        $this->deleteIn('court', 'court_id', $this->courtIds);
        $this->deleteIn('recommendation_seconds', 'recommendations_id', $this->recIds);
        $this->deleteIn('recommendations', 'recommendations_id', $this->recIds);
        $this->deleteIn('awards', 'awards_id', $this->ledgerIds);
        $this->ledgerIds = [];
        $this->deleteIn('kingdomaward', 'kingdomaward_id', $this->kingdomAwardIds);

        // Put borrowed officer seats back before the stand-in players go away.
        $restore = $this->pdo->prepare(
            'UPDATE ' . DB_PREFIX . 'officer SET mundane_id = ? WHERE officer_id = ?'
        );
        // Newest first: a seat borrowed twice ends with the holder it started with.
        foreach (array_reverse($this->officerSeats) as $seat) {
            $restore->execute([$seat['mundane_id'], $seat['officer_id']]);
        }
        $this->officerSeats = [];

        $this->deleteIn('officer', 'officer_id', $this->officerIds);
        $this->deleteIn('authorization', 'authorization_id', $this->authIds);
        if ($this->tokens) {
            $in = implode(',', array_fill(0, count($this->tokens), '?'));
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'session WHERE token IN (' . $in . ')')
                ->execute($this->tokens);
        }
        $this->deleteIn('mundane', 'mundane_id', $this->mundaneIds);
        $this->awardIds = $this->courtIds = $this->officerIds = $this->mundaneIds = $this->recIds = $this->authIds = $this->tokens = $this->kingdomAwardIds = $this->ledgerIds = [];
    }

    private function deleteIn(string $table, string $pk, array $ids): void
    {
        if (!$ids) {
            return;
        }
        $this->pdo->exec(
            'DELETE FROM ' . DB_PREFIX . $table . ' WHERE ' . $pk . ' IN (' . implode(',', array_map('intval', $ids)) . ')'
        );
    }
}

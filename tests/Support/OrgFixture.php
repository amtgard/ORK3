<?php

declare(strict_types=1);

/**
 * Ephemeral DB fixtures for org-structure tests (OrgStore and the libs built
 * on it). Every row it creates, and every org row created through the store
 * under the fixture's private scope, is removed by cleanup().
 */
final class OrgFixture
{
    private const MARKER = 'T3ORG';

    /** @var list<int> */
    private array $mundaneIds = [];

    /** @var list<int> */
    private array $kingdomIds = [];

    /** @var list<int> */
    private array $officerIds = [];

    /** @var list<int> */
    private array $bodyIds = [];

    /** @var list<int> */
    private array $authIds = [];

    /** Private park-type scope id so list queries never see other rows. */
    private int $scopeId;

    /** Highest danger_audit_id when the fixture was created (OrgManage audit rows after it are removed). */
    private int $auditMark;

    public function __construct(
        private readonly PDO $pdo,
    ) {
        $this->scopeId = 900000000 + random_int(1, 99999999);
        $this->auditMark = (int) $this->pdo->query(
            'SELECT COALESCE(MAX(danger_audit_id), 0) FROM ' . DB_PREFIX . 'danger_audit'
        )->fetchColumn();
    }

    /** A player holding a true (all-zero-scope) ORK admin grant. */
    public function createAdmin(string $suffix = 'admin'): int
    {
        $id = $this->createPlayer($suffix);
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'authorization (mundane_id, park_id, kingdom_id, event_id, unit_id, role)
             VALUES (?, 0, 0, 0, 0, ?)'
        )->execute([$id, AUTH_ADMIN]);
        $this->authIds[] = (int) $this->pdo->lastInsertId();

        return $id;
    }

    /**
     * OrgManage audit rows written since this fixture was created.
     *
     * @return list<array<string, mixed>>
     */
    public function auditRows(?string $methodCall = null, ?int $entityId = null): array
    {
        $sql = 'SELECT danger_audit_id, method_call, parameters, entity, entity_id, prior_state, post_state
                FROM ' . DB_PREFIX . "danger_audit
                WHERE danger_audit_id > ? AND method_call LIKE 'OrgManage::%'";
        $args = [$this->auditMark];
        if ($methodCall !== null) {
            $sql .= ' AND method_call = ?';
            $args[] = $methodCall;
        }
        if ($entityId !== null) {
            $sql .= ' AND entity_id = ?';
            $args[] = $entityId;
        }
        $stmt = $this->pdo->prepare($sql . ' ORDER BY danger_audit_id ASC');
        $stmt->execute($args);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function create(): self
    {
        $pdo = new PDO(
            sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                DB_HOSTNAME,
                DB_PORT,
                DB_DATABASE,
            ),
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

    /**
     * A scope no other fixture or real data uses.
     *
     * @return array{type: string, id: int}
     */
    public function scope(): array
    {
        return ['type' => 'park', 'id' => $this->scopeId];
    }

    /**
     * A second private scope, for cross-scope tests.
     *
     * @return array{type: string, id: int}
     */
    public function otherScope(): array
    {
        return ['type' => 'park', 'id' => $this->scopeId + 1];
    }

    /** Register a body created outside the private scopes (e.g. global) for cleanup. */
    public function trackBody(int $bodyId): void
    {
        $this->bodyIds[] = $bodyId;
    }

    public function createPlayer(string $suffix = 'player', int $restricted = 0): int
    {
        $token = md5(self::MARKER . $suffix . bin2hex(random_bytes(8)));
        $username = strtolower(self::MARKER . '_' . $suffix . '_' . substr($token, 0, 8));

        $templateId = (int) $this->pdo->query(
            'SELECT mundane_id FROM ' . DB_PREFIX . 'mundane ORDER BY mundane_id ASC LIMIT 1'
        )->fetchColumn();
        if ($templateId <= 0) {
            throw new RuntimeException('No template mundane row available for org fixtures.');
        }
        $scope = $this->pdo->query(
            'SELECT park_id, kingdom_id FROM ' . DB_PREFIX . 'park ORDER BY park_id ASC LIMIT 1'
        )->fetch(PDO::FETCH_ASSOC);

        $clone = $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'mundane
             (given_name, surname, other_name, pronoun_id, pronoun_custom, username, persona, email,
              park_id, kingdom_id, token, restricted, waivered, waiver_ext, has_heraldry, has_banner,
              banner_show_logo, banner_vignette, banner_offset_x, banner_offset_y, has_image, company_id,
              token_expires, password_expires, password_salt, xtoken, penalty_box, active, suspended,
              suspended_by_id, suspended_at, suspended_until, suspension, suspension_propagates,
              reeve_qualified, reeve_qualified_until, corpora_qualified, corpora_qualified_until,
              park_member_since, milestone_config, basic_fonts, dyslexia_fonts)
             SELECT ?, ?, other_name, pronoun_id, pronoun_custom, ?, ?, ?,
                    ?, ?, ?, ?, waivered, waiver_ext, has_heraldry, has_banner,
                    banner_show_logo, banner_vignette, banner_offset_x, banner_offset_y, has_image, company_id,
                    token_expires, password_expires, password_salt, xtoken, penalty_box, active, suspended,
                    suspended_by_id, suspended_at, suspended_until, suspension, suspension_propagates,
                    reeve_qualified, reeve_qualified_until, corpora_qualified, corpora_qualified_until,
                    park_member_since, milestone_config, basic_fonts, dyslexia_fonts
             FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ?'
        );
        $clone->execute([
            'Given' . $suffix,
            'Sur' . $suffix,
            $username,
            self::MARKER . ' ' . $suffix,
            $username . '@example.test',
            (int) $scope['park_id'],
            (int) $scope['kingdom_id'],
            $token,
            $restricted,
            $templateId,
        ]);

        $id = (int) $this->pdo->lastInsertId();
        if ($id <= 0) {
            $stmt = $this->pdo->prepare('SELECT mundane_id FROM ' . DB_PREFIX . 'mundane WHERE username = ?');
            $stmt->execute([$username]);
            $id = (int) $stmt->fetchColumn();
        }
        $this->mundaneIds[] = $id;

        return $id;
    }

    /**
     * @param string $active 'Active' | 'Retired'
     */
    public function createKingdom(string $suffix, int $parentKingdomId = 0, string $active = 'Active'): int
    {
        $name = self::MARKER . ' ' . $suffix . ' ' . bin2hex(random_bytes(3));
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'kingdom (name, abbreviation, parent_kingdom_id, active)
             VALUES (?, ?, ?, ?)'
        )->execute([$name, 'T3O', $parentKingdomId, $active]);

        $stmt = $this->pdo->prepare('SELECT kingdom_id FROM ' . DB_PREFIX . 'kingdom WHERE name = ?');
        $stmt->execute([$name]);
        $id = (int) $stmt->fetchColumn();
        $this->kingdomIds[] = $id;

        return $id;
    }

    /** $mundaneId 0 records a vacant office (officer row with no player). */
    public function makeMonarch(int $kingdomId, int $mundaneId): int
    {
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'officer (kingdom_id, park_id, mundane_id, role, authorization_id)
             VALUES (?, 0, ?, \'Monarch\', 0)'
        )->execute([$kingdomId, $mundaneId]);
        $id = (int) $this->pdo->lastInsertId();
        $this->officerIds[] = $id;

        return $id;
    }

    /**
     * Overwrite identity columns of a fixture player (persona, given_name,
     * surname, email, restricted) — e.g. an empty persona for disclosure tests.
     *
     * @param array<string, string|int> $cols
     */
    public function updatePlayer(int $mundaneId, array $cols): void
    {
        $allowed = ['persona', 'given_name', 'surname', 'email', 'restricted'];
        $sets = [];
        $args = [];
        foreach ($cols as $col => $value) {
            if (!in_array($col, $allowed, true)) {
                throw new InvalidArgumentException('updatePlayer: unsupported column ' . $col);
            }
            $sets[] = $col . ' = ?';
            $args[] = $value;
        }
        if ($sets === [] || !in_array($mundaneId, $this->mundaneIds, true)) {
            throw new InvalidArgumentException('updatePlayer: nothing to set, or not a fixture player');
        }
        $args[] = $mundaneId;
        $this->pdo->prepare(
            'UPDATE ' . DB_PREFIX . 'mundane SET ' . implode(', ', $sets) . ' WHERE mundane_id = ?'
        )->execute($args);
    }

    /** The email ORK holds for a fixture player. */
    public function playerEmail(int $mundaneId): string
    {
        $stmt = $this->pdo->prepare('SELECT email FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ?');
        $stmt->execute([$mundaneId]);

        return (string) $stmt->fetchColumn();
    }

    /** Raw consent row, bypassing the store, for read-back assertions. */
    public function rawConsent(int $mundaneId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT name_consent, email_consent FROM ' . DB_PREFIX . 'org_consent WHERE mundane_id = ?'
        );
        $stmt->execute([$mundaneId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    public function cleanup(): void
    {
        $sid = (int) $this->scopeId;
        $scopeWhere = "scope_type = 'park' AND scope_id IN ($sid, " . ($sid + 1) . ')';
        // Seats are found by their own scope AND by owning body, so a seat
        // written with a wrong scope (a store bug) is still removed.
        $bodyIds = array_map('intval', $this->pdo->query(
            'SELECT body_id FROM ' . DB_PREFIX . 'org_body WHERE ' . $scopeWhere
        )->fetchAll(PDO::FETCH_COLUMN));
        $bodyIn = implode(',', array_merge([0], $bodyIds, array_map('intval', $this->bodyIds)));
        $seatWhere = "($scopeWhere) OR body_id IN ($bodyIn)";
        // Detach seat parents first: the self-referential FK is ON DELETE RESTRICT.
        $this->pdo->exec('UPDATE ' . DB_PREFIX . 'org_seat SET parent_seat_id = NULL WHERE ' . $seatWhere);
        $this->pdo->exec(
            'DELETE FROM ' . DB_PREFIX . 'org_holder WHERE seat_id IN (SELECT seat_id FROM '
            . DB_PREFIX . 'org_seat WHERE ' . $seatWhere . ')'
        );
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'org_seat WHERE ' . $seatWhere);
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'org_body WHERE body_id IN (' . $bodyIn . ')');

        $this->pdo->prepare(
            'DELETE FROM ' . DB_PREFIX . "danger_audit WHERE danger_audit_id > ? AND method_call LIKE 'OrgManage::%'"
        )->execute([$this->auditMark]);
        foreach ($this->authIds as $id) {
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'authorization WHERE authorization_id = ' . (int) $id);
        }

        foreach ($this->officerIds as $id) {
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'officer WHERE officer_id = ' . (int) $id);
        }
        foreach ($this->kingdomIds as $id) {
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'officer WHERE kingdom_id = ' . (int) $id);
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = ' . (int) $id);
        }
        foreach ($this->mundaneIds as $id) {
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'org_holder WHERE mundane_id = ' . (int) $id);
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'org_consent WHERE mundane_id = ' . (int) $id);
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'session WHERE mundane_id = ' . (int) $id);
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ' . (int) $id);
        }
    }
}

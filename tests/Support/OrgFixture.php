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

    /** Private park-type scope id so list queries never see other rows. */
    private int $scopeId;

    public function __construct(
        private readonly PDO $pdo,
    ) {
        $this->scopeId = 900000000 + random_int(1, 99999999);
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
        // Detach seat parents first: the self-referential FK is ON DELETE RESTRICT.
        $this->pdo->exec(
            'UPDATE ' . DB_PREFIX . 'org_seat SET parent_seat_id = NULL WHERE scope_type = \'park\' AND scope_id = ' . $sid
        );
        $this->pdo->exec(
            'DELETE h FROM ' . DB_PREFIX . 'org_holder h JOIN ' . DB_PREFIX . 'org_seat s ON s.seat_id = h.seat_id'
            . ' WHERE s.scope_type = \'park\' AND s.scope_id = ' . $sid
        );
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'org_seat WHERE scope_type = \'park\' AND scope_id = ' . $sid);
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'org_body WHERE scope_type = \'park\' AND scope_id = ' . $sid);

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

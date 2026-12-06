<?php

/**
 * Account Helper: in-person account recovery.
 *
 * A player who can't get into the ORK stands next to an officer. The officer
 * opens Update Account on them and issues a recovery code (shown as a QR code)
 * good for TTL_SECONDS. The player scans it and, logged out, sets a new
 * password, optionally a new username, and an email.
 *
 * Only officers who could already edit the player and change their password
 * may issue a code (mayIssue), and the same rule is re-checked against the
 * issuer whenever the code is read, so a code dies with its issuer's authority.
 * The token is 48 hex characters; only its SHA-256 is stored. Issuing a new
 * code for a player deletes their open ones, so only the newest QR works.
 *
 * Methods return ['Status' => 0, ...] on success, Status 1 for a bad or dead
 * code and 3 for not authorized, with the reason in 'Error'.
 *
 * startup.php instantiates every class in this directory. These methods take a
 * caller uid, not a token, so AccountRecovery must never be added to the class
 * list in orkservice/Json/index.php. Callers reach it through
 * Model_AccountRecovery.
 */
class AccountRecovery
{
    /** How long a code lives: 15 minutes. */
    public const TTL_SECONDS = 900;

    /** Token length in hex characters (random_bytes(24)). */
    public const TOKEN_LENGTH = 48;

    public const NOT_AUTHORIZED = 'You are not allowed to issue an account recovery code for this player.';
    public const INVALID = 'This account recovery code is not valid. Please ask the officer for a new code.';
    public const EXPIRED = 'This account recovery code has expired. Please ask the officer for a new code.';
    public const USED = 'This account recovery code has already been used. Please ask the officer for a new code.';
    public const REVOKED = 'This account recovery code is no longer valid. Please ask the officer for a new code.';

    /**
     * May $uid issue a recovery code for this player? The rule the Account
     * Helper button follows: park EDIT on the player's park (an ORK admin holds
     * it everywhere), never for oneself, never for a Legend, and only an ORK
     * admin may issue one for an ORK admin.
     */
    public static function mayIssue(int $uid, int $mundaneId): bool
    {
        if ($uid <= 0 || $mundaneId <= 0 || $uid === $mundaneId) {
            return false;
        }
        $player = self::player($mundaneId);
        if ($player === null || Legend::isLegend($mundaneId)) {
            return false;
        }
        $parkId = (int) $player['park_id'];
        $mayEdit = Legend::isOrkAdmin($uid)
            || (valid_id($parkId) && (bool) Ork3::$Lib->authorization->HasAuthority($uid, AUTH_PARK, $parkId, AUTH_EDIT));
        if (!$mayEdit) {
            return false;
        }
        return !Legend::isOrkAdmin($mundaneId) || Legend::isOrkAdmin($uid);
    }

    /**
     * Issue a new code for this player, deleting their open ones first.
     *
     * @return array{Status: int, Token?: string, ExpiresAt?: string, SecondsRemaining?: int, Error?: string}
     */
    public static function issue(int $uid, int $mundaneId): array
    {
        if (!self::mayIssue($uid, $mundaneId)) {
            return ['Status' => 3, 'Error' => self::NOT_AUTHORIZED];
        }

        global $DB;
        $now = time();
        $nowSql = date('Y-m-d H:i:s', $now);
        $expiresAt = date('Y-m-d H:i:s', $now + self::TTL_SECONDS);
        $token = bin2hex(random_bytes(self::TOKEN_LENGTH / 2));

        $DB->Clear();
        $DB->now = $nowSql;
        if (!$DB->ExecuteChecked('DELETE FROM ' . DB_PREFIX . 'account_recovery WHERE mundane_id = ' . $mundaneId
            . ' AND used_at IS NULL AND expires_at > :now')) {
            return ['Status' => 1, 'Error' => 'Could not create an account recovery code.'];
        }

        $DB->Clear();
        $DB->token_hash = hash('sha256', $token);
        $DB->created_at = $nowSql;
        $DB->expires_at = $expiresAt;
        if (!$DB->ExecuteChecked('INSERT INTO ' . DB_PREFIX . 'account_recovery'
            . ' (mundane_id, token_hash, created_by, created_at, expires_at, used_at)'
            . ' VALUES (' . $mundaneId . ', :token_hash, ' . $uid . ', :created_at, :expires_at, NULL)')) {
            return ['Status' => 1, 'Error' => 'Could not create an account recovery code.'];
        }

        return [
            'Status'           => 0,
            'Token'            => $token,
            'ExpiresAt'        => $expiresAt,
            'SecondsRemaining' => self::TTL_SECONDS,
        ];
    }

    /**
     * Whose account does this code open? For the recovery page. Refuses a code
     * that is malformed, unknown, expired or used, whose issuer may no longer
     * issue one for this player, or whose player has since become a Legend.
     *
     * @return array{Status: int, MundaneId?: int, Persona?: string, RealName?: string, UserName?: string, Email?: string, SecondsRemaining?: int, Error?: string}
     */
    public static function describe(string $token): array
    {
        $row = self::openRow($token);
        if (isset($row['Error'])) {
            return $row;
        }
        $player = self::player((int) $row['mundane_id']);
        if ($player === null) {
            return ['Status' => 1, 'Error' => self::INVALID];
        }

        return [
            'Status'           => 0,
            'MundaneId'        => (int) $row['mundane_id'],
            'Persona'          => (string) $player['persona'],
            'RealName'         => trim($player['given_name'] . ' ' . $player['surname']),
            'UserName'         => (string) $player['username'],
            'Email'            => (string) $player['email'],
            'SecondsRemaining' => max(0, strtotime($row['expires_at']) - time()),
        ];
    }

    /**
     * The live row for a code, or ['Status' => 1, 'Error' => ...]. Live means
     * well-formed, known, unused, unexpired, and its issuer may still issue it.
     *
     * @return array<string, mixed>
     */
    private static function openRow(string $token): array
    {
        $token = preg_replace('/[^a-f0-9]/', '', $token);
        if (strlen($token) !== self::TOKEN_LENGTH) {
            return ['Status' => 1, 'Error' => self::INVALID];
        }

        global $DB;
        $DB->Clear();
        $DB->token_hash = hash('sha256', $token);
        $rs = $DB->DataSet('SELECT recovery_id, mundane_id, created_by, expires_at, used_at FROM '
            . DB_PREFIX . 'account_recovery WHERE token_hash = :token_hash');
        if (!$rs || !$rs->Next()) {
            return ['Status' => 1, 'Error' => self::INVALID];
        }
        $row = [
            'recovery_id' => (int) $rs->recovery_id,
            'mundane_id'  => (int) $rs->mundane_id,
            'created_by'  => (int) $rs->created_by,
            'expires_at'  => (string) $rs->expires_at,
            'used_at'     => (string) $rs->used_at,
        ];

        if ($row['used_at'] !== '') {
            return ['Status' => 1, 'Error' => self::USED];
        }
        if (strtotime($row['expires_at']) <= time()) {
            return ['Status' => 1, 'Error' => self::EXPIRED];
        }
        if (!self::mayIssue($row['created_by'], $row['mundane_id'])) {
            return ['Status' => 1, 'Error' => self::REVOKED];
        }
        return $row;
    }

    /** @return array<string, string>|null the player's row, or null if there is none */
    private static function player(int $mundaneId): ?array
    {
        global $DB;
        $DB->Clear();
        $rs = $DB->DataSet('SELECT mundane_id, park_id, persona, given_name, surname, username, email FROM '
            . DB_PREFIX . 'mundane WHERE mundane_id = ' . (int) $mundaneId);
        if (!$rs || !$rs->Next()) {
            return null;
        }
        return [
            'park_id'    => (string) $rs->park_id,
            'persona'    => (string) $rs->persona,
            'given_name' => (string) $rs->given_name,
            'surname'    => (string) $rs->surname,
            'username'   => (string) $rs->username,
            'email'      => (string) $rs->email,
        ];
    }
}

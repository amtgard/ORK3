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
 * Redeeming a code (redeem) sets a new password, optionally a new username,
 * and a required email in one transaction, marks the code used, ends the
 * player's other sessions and signs them in unless they are suspended or in
 * the penalty box.
 *
 * Methods return ['Status' => 0, ...] on success, Status 1 for a bad or dead
 * code or a rejected field, 2 for a database failure and 3 for not
 * authorized, with the reason in 'Error'.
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
    public const INVALID = 'This account recovery code is no longer valid. Please ask the officer for a new code.';
    public const EXPIRED = 'This account recovery code has expired. Please ask the officer for a new code.';
    public const USED = 'This account recovery code has already been used. Please ask the officer for a new code.';
    public const REVOKED = 'This account recovery code is no longer valid. Please ask the officer for a new code.';

    public const PASSWORD_SHORT = 'Your password must be at least 8 characters.';
    public const PASSWORD_MISMATCH = 'The two passwords do not match.';
    public const USERNAME_SHORT = 'Your username must be at least 4 characters.';
    public const USERNAME_TAKEN = 'That username is already in use. Please choose another.';
    public const EMAIL_REQUIRED = 'To complete account recovery, you are required to provide a valid email address.';
    public const SIGN_IN_OUT_OF_REACH = 'This player holds an office or access beyond yours, so you cannot change their password, username or email. Ask a kingdom officer, or an ORK admin if the player is one.';
    public const SAVE_FAILED = 'Your account could not be updated. Please try again, or ask the officer for a new code.';
    public const RESTRICTED = "Your access to the ORK has been restricted. If you believe this is a mistake, contact your kingdom's officers.";

    public const SIGN_IN_FAILED = 'Your changes are saved, but we could not sign you in. Please sign in with your new password.';

    /** Minimum lengths, as in Update Account and SelfReg. */
    public const MIN_PASSWORD = 8;
    public const MIN_USERNAME = 4;

    /**
     * May $uid issue a recovery code for this player? The rule the Account
     * Helper button follows: park EDIT on the player's park (an ORK admin holds
     * it everywhere) or player.recovery.issue there, never for oneself, never for
     * a Legend, and only an ORK admin may issue one for an ORK admin or for anyone
     * holding an installation-wide role.
     *
     * A code hands over the account and everything it may do, so nobody but an ORK admin
     * may issue one for a player holding a seat, authorization or role outside their own
     * authority: that would be a way to take the office.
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
        if (Legend::isOrkAdmin($uid)) {
            return true;
        }
        return valid_id($parkId)
            && Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($uid, 'player.recovery.issue', 'park', $parkId, AUTH_EDIT)
            && self::mayControlSignIn($uid, $mundaneId);
    }

    /**
     * Is this player within $uid's reach for changing how they sign in: a recovery code, or
     * their password, username or email? Whoever controls those holds the account and all it
     * may do, so a park officer reaches people whose access is at that park, a kingdom officer
     * is needed for a kingdom officer, and only an ORK admin reaches an ORK admin. This does
     * not say that $uid may edit the player at all; callers check that too.
     */
    public static function mayControlSignIn(int $uid, int $mundaneId): bool
    {
        if ($uid <= 0 || $mundaneId <= 0) {
            return false;
        }
        return $uid === $mundaneId || Legend::isOrkAdmin($uid)
            || (!Legend::isOrkAdmin($mundaneId)
                && Ork3::$Lib->rbacservice->GetUserRoles($mundaneId, 'global', 0) === []
                && !Legend::holdsMoreThan($uid, $mundaneId));
    }

    /**
     * Issue a new code for this player, deleting their open ones first.
     * Status 3 when $uid may not issue one, 2 when the database refuses.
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
            return ['Status' => 2, 'Error' => 'Could not create an account recovery code.'];
        }

        // Housekeeping: this player's spent and expired codes after a day. Only
        // the hashes of dead codes go; a failure here never blocks issuing.
        $DB->Clear();
        $DB->now = $nowSql;
        $DB->cutoff = date('Y-m-d H:i:s', $now - 86400);
        $DB->ExecuteChecked('DELETE FROM ' . DB_PREFIX . 'account_recovery WHERE mundane_id = ' . $mundaneId
            . ' AND created_at < :cutoff AND (used_at IS NOT NULL OR expires_at <= :now)');

        $DB->Clear();
        $DB->token_hash = hash('sha256', $token);
        $DB->created_at = $nowSql;
        $DB->expires_at = $expiresAt;
        if (!$DB->ExecuteChecked('INSERT INTO ' . DB_PREFIX . 'account_recovery'
            . ' (mundane_id, token_hash, created_by, created_at, expires_at, used_at)'
            . ' VALUES (' . $mundaneId . ', :token_hash, ' . $uid . ', :created_at, :expires_at, NULL)')) {
            return ['Status' => 2, 'Error' => 'Could not create an account recovery code.'];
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
     * Redeem a code: set the player's password, optionally a new username, and
     * a required email. Request keys: Token, Password, PasswordAgain, UserName,
     * Email.
     *
     * Checks run Token, then Password, UserName, Email, and the first failure
     * comes back as ['Status' => 1, 'Field' => ..., 'Error' => ...] with
     * nothing written. The write is one transaction holding the code's row
     * lock, so a double submit changes the password once. Afterwards every
     * session the player had is ended; a new one is opened for them unless they
     * are suspended or in the penalty box, in which case LoggedIn is false and
     * Notice carries the standard restriction message. Status 2 when the
     * database refuses the write.
     *
     * The password never leaves this method: not in a log, the audit row, or an
     * error.
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public static function redeem(array $request): array
    {
        $token = (string) ($request['Token'] ?? '');
        $password = trim((string) ($request['Password'] ?? ''));
        $passwordAgain = trim((string) ($request['PasswordAgain'] ?? ''));
        $email = trim((string) ($request['Email'] ?? ''));

        $row = self::openRow($token);
        if (isset($row['Error'])) {
            return self::refuse('Token', $row['Error']);
        }
        $mundaneId = $row['mundane_id'];
        $player = self::player($mundaneId);
        if ($player === null) {
            return self::refuse('Token', self::INVALID);
        }

        if (strlen($password) < self::MIN_PASSWORD) {
            return self::refuse('Password', self::PASSWORD_SHORT);
        }
        if ($password !== $passwordAgain) {
            return self::refuse('Password', self::PASSWORD_MISMATCH);
        }
        $username = self::chooseUsername($player['username'], $request['UserName'] ?? null, $mundaneId);
        if (isset($username['Error'])) {
            return self::refuse('UserName', $username['Error']);
        }
        $username = $username['UserName'];
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return self::refuse('Email', self::EMAIL_REQUIRED);
        }

        global $DB;
        $DB->Clear();
        $DB->Execute('START TRANSACTION');
        $rollback = static function () use ($DB): void {
            $DB->Clear();
            $DB->Execute('ROLLBACK');
        };

        // Re-read under the row lock: a concurrent redeem, a newer code, or the
        // issuer losing authority since the checks above all stop it here.
        $locked = self::openRow($token, true);
        if (isset($locked['Error']) || $locked['recovery_id'] !== $row['recovery_id']) {
            $rollback();
            return self::refuse('Token', $locked['Error'] ?? self::INVALID);
        }
        $player = self::player($mundaneId);
        if ($player === null) {
            $rollback();
            return self::refuse('Token', self::INVALID);
        }
        $username = self::chooseUsername($player['username'], $request['UserName'] ?? null, $mundaneId);
        if (isset($username['Error'])) {
            $rollback();
            return self::refuse('UserName', $username['Error']);
        }
        $username = $username['UserName'];

        $now = date('Y-m-d H:i:s');
        $expires = date('Y-m-d H:i:s', time() + 60 * 60 * 24 * 365 * 2);
        $salt = md5(rand() . microtime() . $email);

        $DB->Clear();
        $DB->username = $username;
        $DB->email = $email;
        $DB->password_salt = $salt;
        $DB->password_expires = $expires;
        $DB->modified = $now;
        if (!$DB->ExecuteChecked('UPDATE ' . DB_PREFIX . 'mundane SET username = :username, email = :email,'
            . ' password_salt = :password_salt, password_expires = :password_expires, modified = :modified'
            . ' WHERE mundane_id = ' . $mundaneId)) {
            $rollback();
            // The username's UNIQUE index is the only constraint a valid update
            // can trip: someone took it between the check and the write.
            return self::taken($username, $mundaneId)
                ? self::refuse('UserName', self::USERNAME_TAKEN)
                : ['Status' => 2, 'Error' => self::SAVE_FAILED];
        }

        // As UpdatePlayer: the key is the upper-cased username plus the password.
        $DB->Clear();
        Authorization::SaltPassword($salt, strtoupper($username) . $password, $expires);
        // SaltPassword reports nothing, and the new salt already kills the old
        // password: without a credential row for the new one the player would be
        // locked out with the code burned. Read it back before committing.
        if (!Authorization::KeyExists($salt, strtoupper($username) . $password)) {
            $rollback();
            return ['Status' => 2, 'Error' => self::SAVE_FAILED];
        }

        $DB->Clear();
        $DB->used_at = $now;
        $used = $DB->DataSet('UPDATE ' . DB_PREFIX . 'account_recovery SET used_at = :used_at'
            . ' WHERE recovery_id = ' . $row['recovery_id'] . ' AND used_at IS NULL');
        if (!$used || $used->Size() !== 1) {
            $rollback();
            return self::refuse('Token', self::USED);
        }

        $DB->Clear();
        $DB->Execute('COMMIT');

        // The credentials are committed and the code is spent. Nothing after this
        // may turn the save into an error page: if signing the phone in fails,
        // the player is told to sign in with the new password instead.
        $restricted = $player['restricted'] === '1';
        $sessionToken = '';
        $signInFailed = false;
        try {
            Legend::purgeSessions($mundaneId);
            if (!$restricted) {
                // As SelfRegister: a device session, and the vestigial mundane.token pointer.
                $sessionToken = (string) Ork3::$Lib->authorization->CreateSession($mundaneId);
                if ($sessionToken !== '') {
                    $DB->Clear();
                    $DB->token = $sessionToken;
                    $DB->token_expires = date('Y-m-d H:i:s', time() + LOGIN_TIMEOUT);
                    $DB->Execute('UPDATE ' . DB_PREFIX . 'mundane SET token = :token, token_expires = :token_expires'
                        . ' WHERE mundane_id = ' . $mundaneId);
                }
            }
        } catch (\Throwable $e) {
            $sessionToken = '';
            $signInFailed = !$restricted;
        }

        try {
            self::auditRedeem($row, $player, $username, $email, $sessionToken !== '');
        } catch (\Throwable $e) {
            // The audit row is a record, not part of the save.
        }

        $place = self::place((int) $player['park_id']);
        return [
            'Status'       => 0,
            'MundaneId'    => $mundaneId,
            'UserName'     => $username,
            'LoggedIn'     => $sessionToken !== '',
            'SessionToken' => $sessionToken,
            'ParkId'       => (int) $player['park_id'],
            'ParkName'     => $place['ParkName'],
            'KingdomId'    => $place['KingdomId'],
            'KingdomName'  => $place['KingdomName'],
            'Notice'       => $restricted ? self::RESTRICTED : ($signInFailed ? self::SIGN_IN_FAILED : ''),
        ];
    }

    /**
     * Live username check for the recovery page, gated by the code so it is not
     * an open enumeration oracle. The same payload as
     * Model_Player::username_check_payload_for, except that the code's own
     * player's current username (in any case, with any surrounding whitespace)
     * is available. A dead code gives status 5, as SelfReg's check does.
     *
     * @return array{status: int, available: bool, username: string, reason?: string, error?: string}
     */
    public static function checkUsername(string $token, string $candidate): array
    {
        $candidate = trim($candidate);
        $row = self::openRow($token);
        $player = isset($row['Error']) ? null : self::player($row['mundane_id']);
        if ($player === null) {
            return ['status' => 5, 'available' => false, 'username' => $candidate, 'error' => $row['Error'] ?? self::INVALID];
        }
        if (self::sameUsername($player['username'], $candidate)) {
            return ['status' => 0, 'available' => true, 'username' => $candidate];
        }
        if (strlen($candidate) < self::MIN_USERNAME) {
            return ['status' => 0, 'available' => false, 'reason' => 'too-short', 'username' => $candidate];
        }
        return ['status' => 0, 'available' => !self::taken($candidate, $row['mundane_id']), 'username' => $candidate];
    }

    /**
     * The username to store. Unchanged (ignoring case and surrounding
     * whitespace) keeps the current one, trimmed; a changed one needs
     * MIN_USERNAME characters and must not belong to another player.
     *
     * @return array{UserName?: string, Error?: string}
     */
    private static function chooseUsername(string $current, $requested, int $mundaneId): array
    {
        $current = trim($current);
        $candidate = $requested === null ? $current : trim((string) $requested);
        if ($current !== '' && self::sameUsername($current, $candidate)) {
            return ['UserName' => $current];
        }
        if (strlen($candidate) < self::MIN_USERNAME) {
            return ['Error' => self::USERNAME_SHORT];
        }
        if (self::taken($candidate, $mundaneId)) {
            return ['Error' => self::USERNAME_TAKEN];
        }
        return ['UserName' => $candidate];
    }

    private static function sameUsername(string $a, string $b): bool
    {
        return mb_strtolower(trim($a)) === mb_strtolower(trim($b));
    }

    /** Does another player hold this username? (The column collation is case-insensitive.) */
    private static function taken(string $username, int $mundaneId): bool
    {
        return !Ork3::$Lib->player->CheckUsernameAvailable($username, $mundaneId);
    }

    /** @return array{Status: int, Field: string, Error: string} */
    private static function refuse(string $field, string $error): array
    {
        return ['Status' => 1, 'Field' => $field, 'Error' => $error];
    }

    /** @return array{ParkName: string, KingdomId: int, KingdomName: string} */
    private static function place(int $parkId): array
    {
        global $DB;
        $DB->Clear();
        $rs = $DB->DataSet('SELECT p.name AS park_name, k.kingdom_id, k.name AS kingdom_name FROM ' . DB_PREFIX . 'park p'
            . ' LEFT JOIN ' . DB_PREFIX . 'kingdom k ON k.kingdom_id = p.kingdom_id WHERE p.park_id = ' . $parkId);
        if (!$rs || !$rs->Next()) {
            return ['ParkName' => '', 'KingdomId' => 0, 'KingdomName' => ''];
        }
        return [
            'ParkName'    => (string) $rs->park_name,
            'KingdomId'   => (int) $rs->kingdom_id,
            'KingdomName' => (string) $rs->kingdom_name,
        ];
    }

    /**
     * Danger-audit the redeem, credited to the issuing officer (who vouched for
     * the player in person) even when the phone that redeemed was signed in as
     * someone else. Flags only for the password; usernames and emails as before
     * and after.
     *
     * @param array<string, mixed> $row
     * @param array<string, string> $before
     */
    private static function auditRedeem(array $row, array $before, string $username, string $email, bool $loggedIn): void
    {
        $ip = (string) ($_SERVER['HTTP_CF_CONNECTING_IP'] ?? '');
        if ($ip === '' && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $ip = trim(explode(',', (string) $_SERVER['HTTP_X_FORWARDED_FOR'])[0]);
        }
        if ($ip === '') {
            $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        }

        $hadSession = array_key_exists('is_authorized_mundane_id', $_SESSION ?? []);
        $priorActor = $_SESSION['is_authorized_mundane_id'] ?? null;
        unset($_SESSION['is_authorized_mundane_id']);
        try {
            Ork3::$Lib->dangeraudit->audit(
                'AccountRecovery::Redeem',
                [
                    'by_whom_id'      => $row['created_by'],
                    'RecoveryId'      => $row['recovery_id'],
                    'RemoteAddr'      => substr($ip, 0, 45),
                    'PasswordChanged' => 1,
                    'UsernameChanged' => trim($before['username']) !== $username ? 1 : 0,
                    'EmailChanged'    => trim($before['email']) !== $email ? 1 : 0,
                    'LoggedIn'        => $loggedIn ? 1 : 0,
                ],
                'Player',
                $row['mundane_id'],
                ['UserName' => $before['username'], 'Email' => $before['email']],
                ['UserName' => $username, 'Email' => $email]
            );
        } finally {
            if ($hadSession) {
                $_SESSION['is_authorized_mundane_id'] = $priorActor;
            }
        }
    }

    /**
     * The live row for a code, or ['Status' => 1, 'Error' => ...]. Live means
     * well-formed, known, unused, unexpired, the player's newest open code
     * (two officers issuing at once can leave two open rows; only the later
     * one counts), and its issuer may still issue it. $forUpdate locks the row;
     * the caller must be inside a transaction.
     *
     * @return array<string, mixed>
     */
    private static function openRow(string $token, bool $forUpdate = false): array
    {
        $token = preg_replace('/[^a-f0-9]/', '', $token);
        if (strlen($token) !== self::TOKEN_LENGTH) {
            return ['Status' => 1, 'Error' => self::INVALID];
        }

        global $DB;
        $DB->Clear();
        $DB->token_hash = hash('sha256', $token);
        $rs = $DB->DataSet('SELECT recovery_id, mundane_id, created_by, expires_at, used_at FROM '
            . DB_PREFIX . 'account_recovery WHERE token_hash = :token_hash' . ($forUpdate ? ' FOR UPDATE' : ''));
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

        $DB->Clear();
        $DB->now = date('Y-m-d H:i:s');
        $rs = $DB->DataSet('SELECT MAX(recovery_id) AS newest FROM ' . DB_PREFIX . 'account_recovery'
            . ' WHERE mundane_id = ' . $row['mundane_id'] . ' AND used_at IS NULL AND expires_at > :now');
        if (!$rs || !$rs->Next() || (int) $rs->newest !== $row['recovery_id']) {
            return ['Status' => 1, 'Error' => self::REVOKED];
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
        $rs = $DB->DataSet('SELECT mundane_id, park_id, persona, given_name, surname, username, email,'
            . ' penalty_box, suspended FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ' . (int) $mundaneId);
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
            'restricted' => ((int) $rs->penalty_box === 1 || (int) $rs->suspended === 1) ? '1' : '0',
        ];
    }
}

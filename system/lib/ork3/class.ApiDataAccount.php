<?php

/**
 * Data-account operations for API v2 (F-24 extends this class; W-23 adds self-registration).
 */
class ApiDataAccount extends Ork3
{
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Read-only password check, both forms the login accepts: username-prefixed
     * (current) and bare (legacy). Creates no session, writes no tally and does
     * not re-salt a legacy password. Account state is the caller's concern.
     */
    public function verify_password(int $player_id, string $password): bool
    {
        if ($player_id <= 0) {
            return false;
        }
        $this->db->Clear();
        $this->db->id = $player_id;
        $rs = $this->db->DataSet('SELECT username, password_salt FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = :id');
        if (!$rs || !$rs->Next()) {
            return false;
        }
        $username = (string)$rs->username;
        $salt = (string)$rs->password_salt;
        if ($salt === '') {
            return false;
        }
        $password = trim($password);
        return Authorization::KeyExists($salt, strtoupper(trim($username)) . $password)
            || Authorization::KeyExists($salt, $password);
    }

    /** The collation ork_mundane.username must have for username_weight to mean what the login lookup compares. */
    private const USERNAME_COLLATION = 'utf8mb4_unicode_ci';

    /** @var array{collation_ok:bool,space:string}|null */
    private static ?array $username_probe = null;

    /**
     * The collation weight of a login username, hex, normalised to what the login lookup's `=` compares:
     * the column collation (PAD SPACE) ignores trailing spaces of any width (U+0020, U+00A0, U+3000, ...), so the
     * trailing space-weight groups are stripped. Names the database treats as one username have one weight, and
     * the value does not depend on whether such an account exists, so a throttle bucket keyed on it cannot reveal
     * whether a name is registered. An empty string means the name has no comparable characters (blank or
     * invisible only). Returns null when the weight cannot be computed or the column's collation is not the one
     * this method was written for: the caller must then refuse (fail closed), never fall back to another key.
     */
    public function username_weight(string $username): ?string
    {
        $probe = $this->username_probe();
        if ($probe === null || !$probe['collation_ok']) {
            return null;
        }
        $this->db->Clear();
        $this->db->username = trim($username);
        $rs = $this->db->DataSet("SELECT HEX(WEIGHT_STRING(CAST(:username AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci)) AS w");
        if (!$rs || !$rs->Next() || $rs->w === null) {
            return null;
        }
        $w = (string)$rs->w;
        $space = $probe['space'];
        while ($space !== '' && strlen($w) >= strlen($space) && substr($w, -strlen($space)) === $space) {
            $w = substr($w, 0, -strlen($space));
        }
        return $w;
    }

    /** Reads (once per process) the username column's real collation and the weight of one space under it. */
    private function username_probe(): ?array
    {
        if (self::$username_probe !== null) {
            return self::$username_probe;
        }
        $this->db->Clear();
        $this->db->tbl = DB_PREFIX . 'mundane';
        $rs = $this->db->DataSet("SELECT COLLATION_NAME AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :tbl AND COLUMN_NAME = 'username'");
        if (!$rs || !$rs->Next()) {
            return null;
        }
        $ok = (string)$rs->c === self::USERNAME_COLLATION;
        $this->db->Clear();
        $rs = $this->db->DataSet("SELECT HEX(WEIGHT_STRING(CAST(' ' AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci)) AS w");
        if (!$rs || !$rs->Next() || (string)$rs->w === '') {
            return null;
        }
        return self::$username_probe = ['collation_ok' => $ok, 'space' => (string)$rs->w];
    }

    /**
     * Created, last_seen and expiry of the session behind a token (bound by digest only), or null.
     *
     * @return array{created:string,last_seen:string,expires:string,client:string}|null
     */
    public function session_summary(string $token): ?array
    {
        if ($token === '') {
            return null;
        }
        $this->db->Clear();
        $this->db->token = SessionTokenDigest::digest_token($token);
        $rs = $this->db->DataSet('SELECT created, last_seen, expires, user_agent FROM ' . DB_PREFIX . 'session WHERE token = :token LIMIT 1');
        if (!$rs || !$rs->Next()) {
            return null;
        }
        return [
            'created' => (string)$rs->created,
            'last_seen' => (string)$rs->last_seen,
            'expires' => (string)$rs->expires,
            'client' => (string)$rs->user_agent,
        ];
    }

    /**
     * Persona and home park and kingdom (ids and names) of a player, or null.
     *
     * @return array{player_id:int,persona:string,park_id:?int,park_name:?string,kingdom_id:?int,kingdom_name:?string}|null
     */
    public function me_profile(int $player_id): ?array
    {
        if ($player_id <= 0) {
            return null;
        }
        $this->db->Clear();
        $this->db->id = $player_id;
        $rs = $this->db->DataSet(
            'SELECT m.mundane_id, m.persona, m.park_id, m.kingdom_id, p.name AS park_name, k.name AS kingdom_name FROM '
            . DB_PREFIX . 'mundane m LEFT JOIN ' . DB_PREFIX . 'park p ON p.park_id = m.park_id AND m.park_id > 0 LEFT JOIN '
            . DB_PREFIX . 'kingdom k ON k.kingdom_id = m.kingdom_id AND m.kingdom_id > 0 WHERE m.mundane_id = :id'
        );
        if (!$rs || !$rs->Next()) {
            return null;
        }
        $park = (int)$rs->park_id;
        $kingdom = (int)$rs->kingdom_id;
        return [
            'player_id' => (int)$rs->mundane_id,
            'persona' => (string)$rs->persona,
            'park_id' => $park > 0 ? $park : null,
            'park_name' => $park > 0 ? (string)$rs->park_name : null,
            'kingdom_id' => $kingdom > 0 ? $kingdom : null,
            'kingdom_name' => $kingdom > 0 ? (string)$rs->kingdom_name : null,
        ];
    }

    /**
     * The grants a player holds, with the name of the scope each applies to. At most 500 rows.
     *
     * @return list<array{authorization_id:int,role:string,scope_type:string,scope_id:int,scope_name:?string,modified:string}>
     */
    public function own_authorizations(int $player_id): array
    {
        if ($player_id <= 0) {
            return [];
        }
        $this->db->Clear();
        $this->db->id = $player_id;
        $rs = $this->db->DataSet(
            'SELECT a.authorization_id, a.role, a.park_id, a.kingdom_id, a.event_id, a.unit_id, a.modified, '
            . 'p.name AS park_name, k.name AS kingdom_name, e.name AS event_name, u.name AS unit_name FROM '
            . DB_PREFIX . 'authorization a LEFT JOIN ' . DB_PREFIX . 'park p ON p.park_id = a.park_id AND a.park_id > 0 LEFT JOIN '
            . DB_PREFIX . 'kingdom k ON k.kingdom_id = a.kingdom_id AND a.kingdom_id > 0 LEFT JOIN '
            . DB_PREFIX . 'event e ON e.event_id = a.event_id AND a.event_id > 0 LEFT JOIN '
            . DB_PREFIX . 'unit u ON u.unit_id = a.unit_id AND a.unit_id > 0 '
            . 'WHERE a.mundane_id = :id ORDER BY a.authorization_id LIMIT 500'
        );
        $out = [];
        while ($rs && $rs->Next()) {
            // Same precedence as the website's grant listing: unit, event, kingdom, park.
            if ((int)$rs->unit_id > 0) {
                [$type, $id, $name] = ['unit', (int)$rs->unit_id, (string)$rs->unit_name];
            } elseif ((int)$rs->event_id > 0) {
                [$type, $id, $name] = ['event', (int)$rs->event_id, (string)$rs->event_name];
            } elseif ((int)$rs->kingdom_id > 0) {
                [$type, $id, $name] = ['kingdom', (int)$rs->kingdom_id, (string)$rs->kingdom_name];
            } elseif ((int)$rs->park_id > 0) {
                [$type, $id, $name] = ['park', (int)$rs->park_id, (string)$rs->park_name];
            } else {
                [$type, $id, $name] = ['ork', 0, null];
            }
            $out[] = [
                'authorization_id' => (int)$rs->authorization_id,
                'role' => (string)$rs->role,
                'scope_type' => $type,
                'scope_id' => $id,
                'scope_name' => $name,
                'modified' => (string)$rs->modified,
            ];
        }
        return $out;
    }

    // ---- self-registration (W-23.2, P3-46) ------------------------------------------------------------------------

    /**
     * A self-registration link that can still register someone, or null: the token is 48 lower-case hex characters,
     * the row exists, nobody used it, it has not expired (on the PHP clock, the clock the domain writes and checks
     * `expires_at` with) and its park is active. Bound by token; never returns the token.
     *
     * @return array{selfreg_id:int,park_id:int,park_name:string,kingdom_id:int,kingdom_name:string,expires_at:string,created_by:int}|null
     */
    public function live_selfreg_link(string $token): ?array
    {
        if (preg_match('/^[0-9a-f]{48}$/D', $token) !== 1) {
            return null;
        }
        $this->db->Clear();
        $this->db->token = $token;
        $rs = $this->db->DataSet(
            'SELECT s.selfreg_id, s.park_id, s.created_by, s.used_by, s.expires_at, p.name AS park_name, p.active AS park_active, '
            . 'p.kingdom_id, k.name AS kingdom_name FROM ' . DB_PREFIX . 'selfreg_link s JOIN ' . DB_PREFIX . 'park p ON p.park_id = s.park_id '
            . 'LEFT JOIN ' . DB_PREFIX . 'kingdom k ON k.kingdom_id = p.kingdom_id WHERE s.token = :token LIMIT 1'
        );
        $this->fail_if_error($rs, 'live_selfreg_link');
        if (!$rs || !$rs->Next()) {
            return null;
        }
        $expires = (string)$rs->expires_at;
        $at = strtotime($expires);
        if ((int)$rs->used_by > 0 || $at === false || $at <= time() || (string)$rs->park_active !== 'Active') {
            return null;
        }
        return [
            'selfreg_id' => (int)$rs->selfreg_id,
            'park_id' => (int)$rs->park_id,
            'park_name' => (string)$rs->park_name,
            'kingdom_id' => (int)$rs->kingdom_id,
            'kingdom_name' => (string)$rs->kingdom_name,
            'expires_at' => $expires,
            'created_by' => (int)$rs->created_by,
        ];
    }

    /**
     * Creates (or, as the website does, reuses) a self-registration link for a park through Player::CreateSelfRegLink
     * and reads it back. The domain checks the caller's park `create` authority with the token. A retired park takes no
     * link (3). Standard flat status: 0 with Detail {token, park_id, expires_at}; 3 retired park; 4 not created; 5 no authority.
     */
    public function create_selfreg_link(string $token, int $park_id): array
    {
        $this->db->Clear();
        $this->db->pid = $park_id;
        $rs = $this->db->DataSet('SELECT active FROM ' . DB_PREFIX . 'park WHERE park_id = :pid');
        $this->fail_if_error($rs, 'create_selfreg_link');
        if (!$rs || !$rs->Next()) {
            return ['Status' => -1, 'Error' => 'Not found', 'Detail' => 'Park not found.'];
        }
        if ((string)$rs->active !== 'Active') {
            return ['Status' => 3, 'Error' => 'Conflict', 'Detail' => 'A retired park takes no new players.'];
        }
        for ($try = 0; ; $try++) {
            $r = (new Player())->CreateSelfRegLink(['Token' => $token, 'ParkId' => $park_id]);
            if (!is_array($r) || !isset($r['Status']) || is_array($r['Status'])) {
                throw new \RuntimeException('ApiDataAccount: unexpected domain answer');
            }
            if ((int)$r['Status'] !== 0) {
                // NoAuthorization (5) or InvalidParameter (4, the row did not save), unchanged.
                return $r;
            }
            $link = $this->live_selfreg_link((string)($r['Detail']['token'] ?? ''));
            if ($link !== null && $link['park_id'] === $park_id) {
                return Success(['token' => (string)$r['Detail']['token'], 'park_id' => $park_id, 'expires_at' => $link['expires_at']]);
            }
            // The domain's reuse check compares `expires_at` (written on PHP's clock) with the database's NOW(). On a database
            // whose clock runs behind PHP's it can hand back a link PHP already counts as expired (W-23 review minor 4). Retire
            // the park's unused links that PHP counts as expired, never one it counts as live, and ask once more (CL-P3D).
            if ($try >= 1 || $this->retire_stale_selfreg_links($park_id) === 0) {
                throw new \RuntimeException('ApiDataAccount::create_selfreg_link: the new link did not read back');
            }
        }
    }

    /**
     * Moves the expiry of the park's unused links that are expired on PHP's clock to before the database's NOW() as well, so
     * the domain's reuse check passes them over. Returns how many changed. A link live on PHP's clock is never touched.
     */
    private function retire_stale_selfreg_links(int $park_id): int
    {
        $this->db->Clear();
        $this->db->pid = $park_id;
        $this->db->php_now = date('Y-m-d H:i:s');
        $rs = $this->db->DataSet(
            'SELECT selfreg_id FROM ' . DB_PREFIX . 'selfreg_link WHERE park_id = :pid AND used_by IS NULL AND expires_at <= :php_now AND expires_at > NOW()'
        );
        $this->fail_if_error($rs, 'retire_stale_selfreg_links');
        $ids = [];
        while ($rs && $rs->Next()) {
            $ids[] = (int)$rs->selfreg_id;
        }
        foreach ($ids as $id) {
            $this->db->Clear();
            $this->db->sid = $id;
            $this->db->php_now = date('Y-m-d H:i:s');
            $this->db->Execute(
                'UPDATE ' . DB_PREFIX . 'selfreg_link SET expires_at = NOW() - INTERVAL 1 SECOND'
                . ' WHERE selfreg_id = :sid AND used_by IS NULL AND expires_at <= :php_now'
            );
        }
        return count($ids);
    }

    /** True when any player already uses this email address (compared as the database compares it). */
    public function email_registered(string $email): bool
    {
        $this->db->Clear();
        $this->db->email = trim($email);
        $rs = $this->db->DataSet('SELECT mundane_id FROM ' . DB_PREFIX . 'mundane WHERE email = :email LIMIT 1');
        $this->fail_if_error($rs, 'email_registered');
        return (bool)($rs && $rs->Next());
    }

    /**
     * Registers a new player through a live self-registration link (Player::SelfRegister) and returns who was created,
     * never a session: the session the domain mints for the website's auto-login is destroyed at once (P3-46a), so it
     * never counts against the device cap and nothing a client or the idempotency store keeps can sign in.
     *
     * The park, the kingdom and every flag of the account (active, not restricted, not suspended, no waiver, no grant,
     * not a Legend) come from the link and the domain, never from the caller. The fields are sent key by key (P3-12).
     *
     * Standard flat status: 0 with Detail {player_id, username, park_id, kingdom_id}; -1 the link is unknown, used,
     * expired or its park retired (one answer for all, so a probe learns nothing); 3 the email address already has an
     * account; 4 the domain refused the input.
     *
     * @param array{persona:string,given_name:string,surname:string,email:string,username:string,password:string} $fields
     */
    public function self_register(string $token, array $fields): array
    {
        $dead = ['Status' => -1, 'Error' => 'Not found', 'Detail' => 'Link not found.'];
        $taken = ['Status' => 3, 'Error' => 'Conflict', 'Detail' => 'An account with this email address already exists: sign in instead, or use another address.'];
        // Checked before the domain is asked, so its own refusals (each of which writes the token to its audit row)
        // happen only in a race with another registration.
        if ($this->live_selfreg_link($token) === null) {
            return $dead;
        }
        if ($this->email_registered($fields['email'])) {
            return $taken;
        }
        $r = (new Player())->SelfRegister([
            'SelfRegToken' => $token,
            'Persona' => $fields['persona'],
            'GivenName' => $fields['given_name'],
            'Surname' => $fields['surname'],
            'Email' => $fields['email'],
            'UserName' => $fields['username'],
            'Password' => $fields['password'],
        ]);
        if (!is_array($r) || !isset($r['Status']) || is_array($r['Status'])) {
            throw new \RuntimeException('ApiDataAccount: unexpected domain answer');
        }
        if ((int)$r['Status'] !== 0) {
            // Everything the domain checks was checked above, so a refusal now is a race: the link was used or expired
            // meanwhile, or the address was registered meanwhile. Anything else keeps the domain's status and text.
            if ($this->live_selfreg_link($token) === null) {
                return $dead;
            }
            if ($this->email_registered($fields['email'])) {
                return $taken;
            }
            return $r;
        }
        $d = is_array($r['Detail'] ?? null) ? $r['Detail'] : [];
        $session = (string)($d['token'] ?? '');
        if ($session !== '') {
            Ork3::$Lib->authorization->DestroySession($session);
        }
        $player_id = (int)($d['mundane_id'] ?? 0);
        if ($player_id <= 0) {
            throw new \RuntimeException('ApiDataAccount::self_register: no player id');
        }
        return Success([
            'player_id' => $player_id,
            'username' => (string)($d['username'] ?? ''),
            'park_id' => (int)($d['park_id'] ?? 0),
            'kingdom_id' => (int)($d['kingdom_id'] ?? 0),
        ]);
    }

    /** DataSet never returns false: a failed query shows only in the SQLSTATE of the result. */
    private function fail_if_error($rs, string $method): void
    {
        $err = is_object($rs) && isset($rs->__ERROR[0]) ? $rs->__ERROR[0] : null;
        if (is_array($err) && ($err[1] ?? '00000') !== '00000') {
            throw new \RuntimeException('ApiDataAccount::' . $method . ' failed: SQLSTATE ' . $err[1]);
        }
    }
}

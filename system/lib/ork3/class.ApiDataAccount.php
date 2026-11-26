<?php

/**
 * Data-account operations for API v2 (F-24 extends this class).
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

    /**
     * The collation weight of a login username, hex. Two names the database treats as the same username
     * (ork_mundane.username is utf8mb4_unicode_ci: case, accents and the like fold) have the same weight, and
     * the result does not depend on whether such an account exists, so a throttle bucket keyed on it cannot
     * tell a caller whether a name is registered. Trimmed like the login lookup.
     */
    public function username_weight(string $username): string
    {
        $this->db->Clear();
        $this->db->username = trim($username);
        $rs = $this->db->DataSet("SELECT HEX(WEIGHT_STRING(CAST(:username AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci)) AS w");
        return ($rs && $rs->Next()) ? (string)$rs->w : '';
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
}

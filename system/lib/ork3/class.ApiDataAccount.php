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
}

<?php

class SessionToken extends Ork3
{
    /**
     * Compare session token to the current DB token (T-INF-03).
     *
     * The vestigial ork_mundane.token mirror stores the token's digest
     * (SessionTokenDigest), so the presented token is digested before the
     * comparison; presenting the stored digest itself never matches.
     */
    public function ValidateSessionToken(int $mundaneId, string $token): bool
    {
        if (!valid_id($mundaneId) || $token === '') {
            return false;
        }
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT token FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ' . (int) $mundaneId . ' LIMIT 1'
        );
        if (!$rs || !$rs->Next()) {
            return false;
        }

        return hash_equals((string) $rs->token, SessionTokenDigest::digest_token($token));
    }
}

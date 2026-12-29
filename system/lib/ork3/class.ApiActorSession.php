<?php

/**
 * Short-lived per-request session for an acts_as_owner API key (overview 5.2).
 *
 * The row is created for one request and deleted afterwards. It is written
 * straight into ork_session, never through Authorization::CreateSession, so it
 * neither evicts the owner's device sessions (cap of 6) nor writes the sign-in
 * tally. Times come from the database clock (NOW()), the one session expiry is
 * judged by. Only the SHA-256 digest of the token is stored (SessionTokenDigest).
 */
class ApiActorSession extends Ork3
{
    public const TTL_SECONDS = 300;
    public const AGENT_PREFIX = 'ApiKey/';

    /** @var array<string,true> tokens begun here and not yet ended; shutdown ends what is left */
    private array $open_tokens = [];
    private bool $shutdown_registered = false;

    public function __construct()
    {
        parent::__construct();
    }

    /** Raw token for a fresh actor session, or '' when the key cannot act or the owner is restricted. */
    public function begin_actor_session(array $key_record): string
    {
        if ((int)($key_record['acts_as_owner'] ?? 0) !== 1) {
            return '';
        }
        $owner = (int)($key_record['owner_mundane_id'] ?? 0);
        if ($owner <= 0) {
            return '';
        }
        $state = (new ApiFacts())->account_state($owner);
        if ($state === null || $state['restricted_now']) {
            return '';
        }
        $token = bin2hex(random_bytes(16));
        $digest = SessionTokenDigest::digest_token($token);
        $agent = substr(self::AGENT_PREFIX . preg_replace('/[^A-Za-z0-9_-]/', '', (string)($key_record['key_prefix'] ?? '')), 0, 255);
        $ip = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);

        $this->db->Clear();
        $this->db->owner = $owner;
        $this->db->token = $digest;
        $this->db->ttl = self::TTL_SECONDS;
        $this->db->agent = $agent;
        $this->db->ip = $ip;
        $this->db->Execute('INSERT INTO ' . DB_PREFIX . 'session (mundane_id, token, created, last_seen, expires, user_agent, ip)'
            . ' VALUES (:owner, :token, NOW(), NOW(), NOW() + INTERVAL :ttl SECOND, :agent, :ip)');

        // Yapo swallows insert errors: confirm the row exists.
        $this->db->Clear();
        $this->db->token = $digest;
        $rs = $this->db->DataSet('SELECT session_id FROM ' . DB_PREFIX . 'session WHERE token = :token');
        if (!$rs || !$rs->Next()) {
            return '';
        }
        $this->open_tokens[$token] = true;
        if (!$this->shutdown_registered) {
            $this->shutdown_registered = true;
            // A fatal error or timeout skips the caller's finally; shutdown still runs.
            register_shutdown_function([$this, 'run_shutdown_cleanup']);
        }
        return $token;
    }

    /** Ends every actor session this instance began and has not ended. Safe to call repeatedly. */
    public function run_shutdown_cleanup(): void
    {
        foreach (array_keys($this->open_tokens) as $token) {
            $this->end_actor_session((string)$token);
        }
    }

    /** Idempotent: ending an unknown or already-ended token deletes nothing. */
    public function end_actor_session(string $token): void
    {
        if ($token === '') {
            return;
        }
        unset($this->open_tokens[$token]);
        $this->db->Clear();
        $this->db->token = SessionTokenDigest::digest_token($token);
        $this->db->Execute('DELETE FROM ' . DB_PREFIX . "session WHERE token = :token AND user_agent LIKE BINARY 'ApiKey/%'");
    }

    /** Removes actor rows left behind by crashed requests; returns the number deleted. */
    public function purge_stale(): int
    {
        $this->db->Clear();
        // created-age as well as expires: v1's ValidateSessionByToken slides expires to 30 days
        // once a request outlives 60 s, so a crashed long request would otherwise survive the purge.
        $this->db->ttl = self::TTL_SECONDS;
        $this->db->Execute('DELETE FROM ' . DB_PREFIX . "session WHERE user_agent LIKE BINARY 'ApiKey/%'"
            . ' AND (expires < NOW() OR created < NOW() - INTERVAL :ttl SECOND)');
        $this->db->Clear();
        $n = $this->db->DataSet('SELECT ROW_COUNT() AS n');
        return ($n && $n->Next()) ? (int)$n->n : 0;
    }
}

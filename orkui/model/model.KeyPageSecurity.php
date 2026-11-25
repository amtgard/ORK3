<?php

/**
 * Shared security helper for the API key pages: the admin keys backend (F-22) and the
 * owner key page (F-32). One copy; the older survey token in Model_Survey is separate.
 *
 *  - CSRF: one random token per PHP session, sent back as X-CSRF-Token.
 *  - Step-up: password re-entry before issuing, requesting, rotating or revealing a key.
 *    Failed attempts are counted per player in memcached (so a new PHP session does not
 *    reset the count) and the check fails closed when the counter is unreachable.
 *
 * No SQL here: the password check goes through ApiDataAccount::verify_password.
 */
class Model_KeyPageSecurity extends Model
{
    public const MAX_FAILURES = 5;
    public const WINDOW_SECONDS = 900;
    private const CSRF_KEY = 'key_page_csrf';
    private const STEPUP_KEY = 'key_page_stepup_at';
    private const STEPUP_UID_KEY = 'key_page_stepup_uid';

    /** @var object session-like object with magic __get/__set (the ORK Session) */
    private $sess;
    /** @var object|null Memcached or a stand-in with add/increment/delete/getStats */
    private $store;
    /** @var callable|null fn(int $player_id, string $password): bool */
    private $verifier;
    /** @var callable|null returns the unix time */
    private $clock;

    /** All arguments are test seams; the defaults are the live session, memcached and ApiDataAccount. */
    public function __construct($session = null, $store = null, $verifier = null, $clock = null)
    {
        parent::__construct();
        $this->sess = $session ?? $this->session;
        $this->store = $store;
        $this->verifier = $verifier;
        $this->clock = $clock;
    }

    /** Mints the session's token once, then keeps returning it. */
    public function csrf_token(): string
    {
        $token = $this->sess->{self::CSRF_KEY};
        if (!is_string($token) || strlen($token) !== 64) {
            $token = bin2hex(random_bytes(32));
            $this->sess->{self::CSRF_KEY} = $token;
        }
        return $token;
    }

    /** True when $presented matches the session token. Never mints one. */
    public function csrf_valid($presented): bool
    {
        $token = $this->sess->{self::CSRF_KEY};
        return is_string($token) && strlen($token) === 64
            && is_string($presented) && hash_equals($token, $presented);
    }

    /**
     * Verify the player's password. Refuses after 5 failures in 15 minutes without
     * checking the password, and when the failure counter cannot be reached. On success
     * the time is recorded on the PHP session (see step_up_fresh).
     */
    public function step_up(int $player_id, string $password): bool
    {
        if ($player_id <= 0 || $this->step_up_locked($player_id)) {
            return false;
        }
        if ($this->verify($player_id, $password)) {
            $this->forget_failures($player_id);
            $this->sess->{self::STEPUP_UID_KEY} = $player_id;
            $this->sess->{self::STEPUP_KEY} = $this->now();
            return true;
        }
        $this->record_failure($player_id);
        return false;
    }

    /** True when the logged-in player stepped up on this PHP session within $minutes. */
    public function step_up_fresh(int $minutes = 10): bool
    {
        // The proof belongs to the player who gave the password, not to the browser session:
        // a logout leaves the PHP session behind, so the next user must not inherit it.
        $uid = (int)($this->sess->user_id ?? 0);
        $at = $this->sess->{self::STEPUP_KEY};
        return $uid > 0 && (int)$this->sess->{self::STEPUP_UID_KEY} === $uid && is_int($at) && $at <= $this->now() && ($this->now() - $at) <= $minutes * 60;
    }

    /** True when the player has used up the attempts, or the counter is unavailable (fail closed). */
    public function step_up_locked(int $player_id): bool
    {
        $n = $this->failures($player_id);
        return $n === null || $n >= self::MAX_FAILURES;
    }

    // ---- internals --------------------------------------------------------

    private function verify(int $player_id, string $password): bool
    {
        if ($this->verifier !== null) {
            return (bool)($this->verifier)($player_id, $password);
        }
        return (new ApiDataAccount())->verify_password($player_id, $password);
    }

    private function now(): int
    {
        return $this->clock !== null ? (int)($this->clock)() : time();
    }

    private function counter_key(int $player_id): string
    {
        return 'ork.keystepup.fail.' . $player_id;
    }

    /** @return object|null null when memcached cannot be reached */
    private function memcache()
    {
        if ($this->store === null) {
            if (!class_exists('Memcached')) {
                return null;
            }
            $m = new \Memcached();
            $m->addServer('localhost', 11211);
            $this->store = $m;
        }
        $stats = method_exists($this->store, 'getStats') ? $this->store->getStats() : [];
        if (!is_array($stats) || !$stats) {
            return null;
        }
        foreach ($stats as $s) {
            if (!is_array($s) || (int)($s['pid'] ?? 0) === -1) {
                return null;
            }
        }
        return $this->store;
    }

    /** @return int|null failed attempts in the window, null when the counter is unavailable */
    private function failures(int $player_id): ?int
    {
        $m = $this->memcache();
        if ($m === null) {
            return null;
        }
        $v = $m->increment($this->counter_key($player_id), 0);
        if ($v === false) {
            // A missing key is zero failures; any other result code means the server is not answering.
            if (method_exists($m, 'getResultCode') && $m->getResultCode() !== \Memcached::RES_NOTFOUND) {
                return null;
            }
            return 0;
        }
        return (int)$v;
    }

    private function record_failure(int $player_id): void
    {
        $m = $this->memcache();
        if ($m === null) {
            return;
        }
        $key = $this->counter_key($player_id);
        $m->add($key, 0, self::WINDOW_SECONDS);   // keeps the original expiry when the key exists
        $m->increment($key, 1);
    }

    private function forget_failures(int $player_id): void
    {
        $m = $this->memcache();
        if ($m !== null) {
            $m->delete($this->counter_key($player_id));
        }
    }
}

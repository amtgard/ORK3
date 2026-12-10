<?php

/**
 * Identity-provider claim wrappers for API v2 (orkservice/Api/src/V2/Resources/IdpResource.php, task W-24, ruling P3-47).
 *
 * The identity provider (a secret key with `idp:integration`, no actor) links one of its accounts to an ORK player by
 * proving the player's mailbox: `begin_claim` has `IdpIntegration::BeginClaimOrkMail` check the IdP's send nonce and mail a
 * code; `verify_claim` has `IdpIntegration::ValidateClaimOrkCode` check it and write the `ork_idp_auth` link. Both
 * return the standard FLAT status (0; 3 -> 409; 4 -> 422; P3-06), plus `Busy`/`Unavailable` flags for 503.
 *
 * What the wrappers add to the domain:
 * - begin: refuses (Unavailable) unless the IdP and outbound mail are configured, so no environment without mail ever
 *   mints a code nobody can receive (and no test reaches `Mail`); an accepted nonce answers no sooner than
 *   MIN_ACCEPTED_SECONDS after the call began, whatever the domain did (mailed, skipped, throttled); one that took longer
 *   than that is logged (CL-P3D), since its time is then not padded.
 * - verify: one named lock per player and per IdP account, so the attempt count and the one-account-one-player rule are
 *   decided under the lock; every refusal is the same status 4 and costs about one hash check; an IdP account already
 *   linked to another player is status 3 before the code is tried (the link table's unique key would otherwise make the
 *   domain report a success it did not write); after the domain's success the link is read back, and the first link of a
 *   player with none, which the domain reports but never writes (a yapo insert that runs as an UPDATE), is written here.
 *
 * Nothing here logs or returns the code, the nonce or the player's email address. New SQL uses bound parameters only;
 * public methods have an underscore in their name.
 */
class ApiDataIdp extends Ork3
{
    /** Shortest answer, in seconds, to an accepted nonce (the mail send's own time varies by outcome). */
    public const MIN_ACCEPTED_SECONDS = 1.5;
    /** Seconds the IdP should wait after a busy answer. */
    public const BUSY_RETRY_AFTER = 5;

    private const LOCK_WAIT = 5;
    private const PURPOSE = 'claim_ork';
    /** The domain's attempt cap (`IdpIntegration::MAX_CODE_ATTEMPTS`, private there). */
    private const MAX_ATTEMPTS = 8;
    /** A bcrypt hash of a random value nobody knows, checked when no live challenge exists, so a refusal costs what a miss costs. */
    private const DUMMY_HASH = '$2y$10$.c3kTSV30iG0jkSIUU0qC.frTw648ywrCdTCBEIZEMMCa1os9gy2K';

    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Asks the domain to check the IdP's send nonce and, for the player it names, mail a claim code. Status 0 whatever
     * happened to the player (no mailbox, a Legend, suspended, throttled: the domain answers success to all of them);
     * 4 when the IdP did not vouch for the nonce; 1 with `Unavailable` when the IdP or outbound mail is not configured.
     *
     * @return array{Status:int,Error:string,Detail:mixed}
     */
    public function begin_claim(string $send_nonce): array
    {
        if (!$this->ready()) {
            return ['Status' => 1, 'Error' => 'Unavailable', 'Detail' => null, 'Unavailable' => true];
        }
        $start = microtime(true);
        $r = $this->integration()->BeginClaimOrkMail(['SendNonce' => $send_nonce]);
        $status = is_array($r) && isset($r['Status']) && !is_array($r['Status']) ? (int)$r['Status'] : 1;
        if ($status === 0) {
            $floor = $this->accepted_floor();
            $took = microtime(true) - $start;
            if ($took < $floor) {
                usleep((int)ceil(($floor - $took) * 1000000));
            } else {
                // The domain's work outlasted the floor, so this answer's time is not padded and may tell a mailed player from a
                // skipped one (CL-P3D, W-24 gate note): log it so a floor too low for production shows up. Names nothing.
                error_log(sprintf('ApiDataIdp::begin_claim: an accepted claim took %.3f s, over the %.3f s floor', $took, $floor));
            }
            return ['Status' => 0, 'Error' => '', 'Detail' => null];
        }
        if ($status === 5) {
            return ['Status' => 4, 'Error' => 'Not accepted', 'Detail' => 'The identity provider did not accept the send nonce.'];
        }
        return ['Status' => 1, 'Error' => 'Internal error', 'Detail' => null];
    }

    /**
     * Checks a claim code and links the IdP account to the player. Status 0 with `Detail` `{player_id, idp_user_id}`;
     * 3 when this IdP account is already linked to another player; 4 for every refusal of the code (no live challenge for
     * this exact account id and player, expired, attempts used up, wrong code, a Legend, a suspended or banned player, an
     * unknown player); 1 with `Busy` when
     * the lock is not granted in time; 1 when the domain reports a link it did not write.
     *
     * @return array{Status:int,Error:string,Detail:mixed}
     */
    public function verify_claim(string $idp_user_id, int $player_id, string $code): array
    {
        $locks = [
            ApiNamedLock::lock_name('idpclaim:p:' . $player_id),
            ApiNamedLock::lock_name('idpclaim:u:' . substr(sha1($idp_user_id), 0, 20)),
        ];
        $lock = new ApiNamedLock();
        $held = [];
        try {
            foreach ($locks as $name) {
                if (!$lock->acquire_lock($name, $this->lock_wait())) {
                    return ['Status' => 1, 'Error' => 'Busy', 'Detail' => null, 'Busy' => true];
                }
                $held[] = $name;
            }
            return $this->verify_locked($idp_user_id, $player_id, $code);
        } finally {
            $lock->release_all($held);
        }
    }

    /** Everything that decides the outcome is read here, under both locks. */
    private function verify_locked(string $idp_user_id, int $player_id, string $code): array
    {
        if ($this->link_state($idp_user_id, $player_id) === 'other') {
            return self::conflict();
        }
        $challenge = $this->open_challenge($idp_user_id, $player_id);
        $expires = $challenge === null ? false : strtotime((string)$challenge['expires_at']);
        $standing = $this->standing($player_id);
        // The id is compared byte for byte: the columns' collation is case-insensitive, so `=` alone would let a
        // case variant of the account id reach this account's challenge (review M1).
        $live = $challenge !== null
            && hash_equals((string)$challenge['idp_user_id'], $idp_user_id)
            && (int)$challenge['attempts'] < self::MAX_ATTEMPTS
            && $expires !== false && $expires >= time()
            // A record restricted since the code was mailed (suspended, banned, a Legend), or gone, is refused alike (M3).
            && $standing !== null && (int)$standing['suspended'] === 0 && (int)$standing['penalty_box'] === 0 && (int)$standing['is_legend'] === 0;
        if (!$live) {
            password_verify($code, self::DUMMY_HASH); // the same cost as a miss
            return self::refused();
        }

        $r = $this->validate_code(['IdpUserId' => $idp_user_id, 'MundaneId' => $player_id, 'Code' => $code]);
        $status = is_array($r) && isset($r['Status']) && !is_array($r['Status']) ? (int)$r['Status'] : 1;
        if ($status !== 0) {
            return $status === 5 ? self::refused() : ['Status' => 1, 'Error' => 'Internal error', 'Detail' => null];
        }
        $now = $this->link_state($idp_user_id, $player_id);
        if ($now === 'none') {
            // The domain's first-link branch never inserts: its yapo record keeps the failed find's `mundane_id` filter,
            // so `save()` runs an UPDATE that matches nothing, and it still reports success. Write the row that branch
            // means to write (no OAuth tokens: the account signs in afresh), under the same locks. A website sign-in
            // (`Authorization::AuthorizeIdp`, which takes no lock) may write the row first: the unique key then refuses
            // the insert, and the re-read decides (M4).
            $this->insert_link($idp_user_id, $player_id);
            $now = $this->link_state($idp_user_id, $player_id);
        }
        if ($now === 'other') {
            return self::conflict();
        }
        if ($now !== 'self') {
            error_log('ApiDataIdp::verify_claim: the link was not written (player ' . $player_id . ')');
            return ['Status' => 1, 'Error' => 'Internal error', 'Detail' => null];
        }
        return ['Status' => 0, 'Error' => '', 'Detail' => ['player_id' => $player_id, 'idp_user_id' => $idp_user_id]];
    }

    /** @return array{Status:int,Error:string,Detail:string} */
    private static function conflict(): array
    {
        return ['Status' => 3, 'Error' => 'Conflict', 'Detail' => 'This identity provider account is already linked to another player.'];
    }

    /** @return array{Status:int,Error:string,Detail:string} */
    private static function refused(): array
    {
        return ['Status' => 4, 'Error' => 'Not accepted', 'Detail' => 'The code was not accepted.'];
    }

    /** The challenge the domain would check: the newest unconsumed claim challenge for this account and player. */
    private function open_challenge(string $idp_user_id, int $player_id): ?array
    {
        $this->db->Clear();
        $this->db->idp = $idp_user_id;
        $this->db->pid = $player_id;
        $rs = $this->db->DataSet(
            'SELECT id, idp_user_id, attempts, expires_at FROM ' . DB_PREFIX . 'idp_mailbox_challenge'
            . " WHERE mundane_id = :pid AND purpose = '" . self::PURPOSE . "' AND idp_user_id = :idp AND consumed_at IS NULL"
            . ' ORDER BY created_at DESC, id DESC LIMIT 1'
        );
        $this->check($rs, 'open_challenge');
        return $rs && $rs->Next() ? $rs->CurrentFieldSet() : null;
    }

    /**
     * How this IdP account id stands in `ork_idp_auth`: 'none' (no row), 'self' (a row with exactly this id for this player)
     * or 'other' (another player's row, or a row whose id differs from this one only in case: `idp_user_id` is unique
     * under a case-insensitive collation, so such a row blocks this id too).
     */
    private function link_state(string $idp_user_id, int $player_id): string
    {
        $this->db->Clear();
        $this->db->idp = $idp_user_id;
        $rs = $this->db->DataSet('SELECT mundane_id, idp_user_id FROM ' . DB_PREFIX . 'idp_auth WHERE idp_user_id = :idp LIMIT 1');
        $this->check($rs, 'link_state');
        if (!$rs || !$rs->Next()) {
            return 'none';
        }
        $row = $rs->CurrentFieldSet();
        return (int)$row['mundane_id'] === $player_id && hash_equals((string)$row['idp_user_id'], $idp_user_id) ? 'self' : 'other';
    }

    /** The player's standing, read fresh under the locks; null for an unknown player. */
    private function standing(int $player_id): ?array
    {
        $this->db->Clear();
        $this->db->pid = $player_id;
        $rs = $this->db->DataSet('SELECT suspended, penalty_box, is_legend FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = :pid');
        $this->check($rs, 'standing');
        return $rs && $rs->Next() ? $rs->CurrentFieldSet() : null;
    }

    /** Inserts the link; a duplicate-key refusal (a concurrent website sign-in wrote it) is left to the caller's re-read. */
    private function insert_link(string $idp_user_id, int $player_id): void
    {
        $this->db->Clear();
        $this->db->pid = $player_id;
        $this->db->idp = $idp_user_id;
        $this->db->now = date('Y-m-d H:i:s'); // the domain's own clock for this table
        $rs = $this->db->DataSet(
            'INSERT INTO ' . DB_PREFIX . "idp_auth (mundane_id, idp_user_id, access_token, refresh_token, expires_at, created_at) VALUES (:pid, :idp, '', '', NULL, :now)"
        );
        $err = is_object($rs) && isset($rs->__ERROR[0]) ? $rs->__ERROR[0] : null;
        if (is_array($err) && ($err[1] ?? '00000') === '23000') {
            return; // integrity constraint: the row exists now; link_state() decides
        }
        $this->check($rs, 'insert_link');
    }

    private function check(mixed $rs, string $what): void
    {
        $err = is_object($rs) && isset($rs->__ERROR[0]) ? $rs->__ERROR[0] : null;
        if (is_array($err) && ($err[1] ?? '00000') !== '00000') {
            throw new \RuntimeException('ApiDataIdp::' . $what . ' failed: SQLSTATE ' . $err[1]);
        }
    }

    /**
     * The IdP's endpoint and credentials, and outbound mail, are configured. The domain reads every one of these
     * constants unguarded once a nonce is accepted. A DEV environment without mail is allowed: the domain then logs the
     * code to the server log for the developer, as it always has.
     */
    protected function ready(): bool
    {
        foreach (['IDP_API_URL', 'IDP_CLIENT_ID', 'IDP_CLIENT_SECRET'] as $c) {
            if (!defined($c) || trim((string)constant($c)) === '') {
                return false;
            }
        }
        foreach (['AMAZON_SES_HOST', 'AMAZON_SES_USERNAME', 'AMAZON_SES_PASSWORD', 'AMAZON_SES_FROM_EMAIL', 'AMAZON_SES_PORT'] as $c) {
            if (!defined($c)) {
                return false;
            }
        }
        $mail = trim((string)AMAZON_SES_HOST) !== '' && trim((string)AMAZON_SES_USERNAME) !== '' && trim((string)AMAZON_SES_PASSWORD) !== '';
        return $mail || (getenv('ENVIRONMENT') ?: '') === 'DEV';
    }

    protected function integration(): IdpIntegration
    {
        return new IdpIntegration();
    }

    /** `IdpIntegration::ValidateClaimOrkCode` (a seam: tests interleave a concurrent sign-in here). */
    protected function validate_code(array $request): array
    {
        $r = (new IdpIntegration())->ValidateClaimOrkCode($request);
        return is_array($r) ? $r : ['Status' => 1];
    }

    protected function accepted_floor(): float
    {
        return self::MIN_ACCEPTED_SECONDS;
    }

    protected function lock_wait(): int
    {
        return self::LOCK_WAIT;
    }
}

<?php

/**
 * Model_Ballot — the one place under orkui/ that reaches the elections and
 * Althings domain classes. ballot() and corpora() hand back the domain
 * object, whose methods already take the acting player first and check authority.
 */
class Model_Ballot extends Model
{
    private ?Ballot $ballot = null;
    private ?Corpora $corpora = null;

    public function ballot(): Ballot
    {
        return $this->ballot ??= new Ballot();
    }

    /** Ballot::forPlayer() for a page about something else, which must load even if this fails. */
    public function todo(int $uid): array
    {
        try {
            return $this->ballot()->forPlayer($uid);
        } catch (Throwable $e) {
            error_log('Ballot reminders failed: ' . $e->getMessage());
            return [];
        }
    }

    public function corpora(): Corpora
    {
        return $this->corpora ??= new Corpora();
    }

    /** Per-session token every BallotAjax call must send in X-CSRF-Token. */
    public function csrf_token(): string
    {
        $token = $this->session->ballot_csrf;
        if (!is_string($token) || strlen($token) !== 64) {
            $token = bin2hex(random_bytes(32));
            $this->session->ballot_csrf = $token;
        }
        return $token;
    }

    public function csrf_valid($presented): bool
    {
        $token = $this->session->ballot_csrf;
        return is_string($token) && strlen($token) === 64 && is_string($presented) && hash_equals($token, $presented);
    }
}

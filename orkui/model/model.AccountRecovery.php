<?php

/**
 * Thin pass-through to the AccountRecovery domain class
 * (system/lib/ork3/class.AccountRecovery.php): Account Helper, in-person
 * account recovery codes.
 *
 * No SQL and no business logic here; every method forwards unchanged. The
 * domain takes the acting user's id, which the controller reads from the
 * session.
 */
class Model_AccountRecovery extends Model
{
    /**
     * The limits and messages the recovery page shows, so the controller and
     * template read them here rather than from the domain class.
     */
    public function rules(): array
    {
        return [
            'MinPassword'      => AccountRecovery::MIN_PASSWORD,
            'MinUsername'      => AccountRecovery::MIN_USERNAME,
            'Invalid'          => AccountRecovery::INVALID,
            'SaveFailed'       => AccountRecovery::SAVE_FAILED,
            'PasswordShort'    => AccountRecovery::PASSWORD_SHORT,
            'PasswordMismatch' => AccountRecovery::PASSWORD_MISMATCH,
            'UsernameShort'    => AccountRecovery::USERNAME_SHORT,
            'EmailRequired'    => AccountRecovery::EMAIL_REQUIRED,
        ];
    }

    public function may_issue(int $uid, int $mundaneId): bool
    {
        return AccountRecovery::mayIssue($uid, $mundaneId);
    }

    /** Why $uid cannot change this player's password, username or email, or '' when they can. */
    public function sign_in_lock(int $uid, int $mundaneId): string
    {
        return AccountRecovery::mayControlSignIn($uid, $mundaneId) ? '' : AccountRecovery::SIGN_IN_OUT_OF_REACH;
    }

    public function issue(int $uid, int $mundaneId): array
    {
        return AccountRecovery::issue($uid, $mundaneId);
    }

    public function describe(string $token): array
    {
        return AccountRecovery::describe($token);
    }

    public function redeem(array $request): array
    {
        return AccountRecovery::redeem($request);
    }

    public function check_username(string $token, string $candidate): array
    {
        return AccountRecovery::checkUsername($token, $candidate);
    }

    /**
     * The player a session token belongs to, or 0 when it is missing, expired,
     * revoked, or its player is restricted. For Ajax controllers that skip the
     * per-request token check.
     */
    public function session_uid(string $token): int
    {
        return (int) Ork3::$Lib->authorization->IsAuthorized($token);
    }
}

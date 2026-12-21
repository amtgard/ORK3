<?php

/**
 * Digital waivers: the pure classification behind the MyAmtgard waiver alert
 * and the expiry bell notifications. No database; the caller supplies the
 * state from Waiver::statusFor() and the kingdom's mode and warning window.
 * Mirrors DuesNotice.
 */
final class WaiverNotice
{
    /**
     * @param string      $state     statusFor()['State']: none|pending|active|expired
     * @param string|null $expiresOn Y-m-d, '' or null for no date
     * @param string      $mode      the kingdom's waiver mode
     * @param int         $warnDays  days before expiry the "expiring" notice shows
     * @param string|null $today     Y-m-d, defaults to the PHP (Central) date, never CURDATE()
     * @return array{State:string, Days:int, Until:string, Level:string, Mode:string}|null
     */
    public static function classify(string $state, ?string $expiresOn, string $mode, int $warnDays, ?string $today = null): ?array
    {
        $expiresOn = trim((string) $expiresOn);
        $exp = null;
        if ($expiresOn !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $expiresOn)) {
            $exp = DateTime::createFromFormat('!Y-m-d', $expiresOn) ?: null;
            if ($exp !== null && $exp->format('Y-m-d') !== $expiresOn) {
                $exp = null;
            }
        }
        $until = $exp !== null ? $expiresOn : '';
        $now = DateTime::createFromFormat('!Y-m-d', $today ?: date('Y-m-d'));
        $delta = ($exp !== null && $now) ? (int) $now->diff($exp)->format('%r%a') : null;  // positive = future

        switch ($state) {
            case 'active':
                if ($delta === null) {
                    return null;
                }
                if ($delta < 0) {
                    return ['State' => 'expired', 'Days' => -$delta, 'Until' => $until, 'Level' => 'danger', 'Mode' => $mode];
                }
                if ($delta <= $warnDays) {
                    return ['State' => 'expiring', 'Days' => $delta, 'Until' => $until, 'Level' => 'warning', 'Mode' => $mode];
                }
                return null;
            case 'expired':
                $days = ($delta !== null && $delta < 0) ? -$delta : 0;
                return ['State' => 'expired', 'Days' => $days, 'Until' => $until, 'Level' => 'danger', 'Mode' => $mode];
            case 'pending':
                return ['State' => 'pending', 'Days' => 0, 'Until' => '', 'Level' => 'info', 'Mode' => $mode];
            case 'none':
                $level = in_array($mode, ['none', 'manual'], true) ? 'info' : 'warning';
                return ['State' => 'none', 'Days' => 0, 'Until' => '', 'Level' => $level, 'Mode' => $mode];
        }
        return null;
    }

    /** The sentence shown to the player. Plain text, no HTML. */
    public static function message(array $notice): string
    {
        $days = (int) ($notice['Days'] ?? 0);
        $when = (($notice['Until'] ?? '') !== '') ? ' (' . date('M j', strtotime($notice['Until'])) . ')' : '';
        switch ($notice['State'] ?? '') {
            case 'none':
                return in_array($notice['Mode'] ?? '', ['none', 'manual'], true)
                    ? 'No waiver on file at your park.'
                    : 'No waiver on file. Your kingdom asks every player to sign its waiver.';
            case 'pending':
                return 'Waiver submitted — awaiting officer verification.';
            case 'expiring':
                if ($days === 0) {
                    return 'Your waiver expires today.';
                }
                if ($days === 1) {
                    return 'Your waiver expires tomorrow' . $when . '.';
                }
                return 'Your waiver expires in ' . $days . ' days' . $when . '.';
            case 'expired':
                if ($days === 0) {
                    return 'Your waiver has expired.';
                }
                if ($days === 1) {
                    return 'Your waiver expired yesterday' . $when . '.';
                }
                return 'Your waiver expired ' . $days . ' days ago' . $when . '.';
        }
        return '';
    }

    /** The button text, or null when the player cannot sign here or the state has no action. */
    public static function actionLabel(array $notice, bool $canSign): ?string
    {
        if (!$canSign) {
            return null;
        }
        switch ($notice['State'] ?? '') {
            case 'none':
                return 'Sign your waiver';
            case 'expiring':
                return 'Renew now';
            case 'expired':
                return 'Sign again';
        }
        return null;
    }

    public static function icon(array $notice): string
    {
        return ($notice['State'] ?? '') === 'expired' ? 'fa-exclamation-circle' : 'fa-file-signature';
    }

    public static function dismissKey(array $notice): string
    {
        return ($notice['State'] ?? '') . ':' . ($notice['Until'] ?? '');
    }

    /** Bell stage: 0 nothing; 1 expiring with more than 7 days left; 2 expiring in 7 or fewer; 3 expired. */
    public static function stageFor(?array $notice): int
    {
        if ($notice === null) {
            return 0;
        }
        switch ($notice['State'] ?? '') {
            case 'expiring':
                return ((int) ($notice['Days'] ?? 0)) > 7 ? 1 : 2;
            case 'expired':
                return 3;
        }
        return 0;
    }

    /** The bell notification text for stages 1-3, otherwise null. */
    public static function bellMessage(array $notice): ?string
    {
        $stage = self::stageFor($notice);
        if ($stage === 3) {
            return 'Your waiver has expired. Sign a new one from your profile.';
        }
        if ($stage === 0) {
            return null;
        }
        $days = (int) $notice['Days'];
        $in = $days === 0 ? 'expires today' : ($days === 1 ? 'expires tomorrow' : 'expires in ' . $days . ' days');
        return 'Your waiver ' . $in . '. Renew it from your profile.';
    }
}

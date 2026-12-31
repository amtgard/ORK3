<?php

/**
 * Dues pay helper: the pure rules behind a park's online dues-payment modal.
 * No database. A park stores three things (ork_park.dues_instructions,
 * dues_cta_type, dues_cta_url); this class validates what a park officer
 * enters and turns the stored values into the button the member sees.
 *
 * CTA types: PayPal, Zelle, CashApp and Venmo get a "Pay via X" button;
 * Other (any https site the park uses) gets an "Open Dues Payment Site" button;
 * PrimeMinister gets a disabled button telling the member to reach out to
 * their Prime Minister; None switches the feature off for the park.
 */
class DuesPayment
{
    public const TYPES = ['None', 'PayPal', 'Zelle', 'CashApp', 'Venmo', 'PrimeMinister', 'Other'];

    public const MAX_INSTRUCTIONS = 2000;
    public const MAX_VALUE        = 500;

    /** A payment button press counts as converted when dues are recorded within this many days of it. */
    public const CONVERSION_DAYS  = 7;

    /** Label for the admin dropdown. */
    public static function typeLabel(string $type): string
    {
        switch ($type) {
            case 'PayPal':        return 'PayPal';
            case 'Zelle':         return 'Zelle';
            case 'CashApp':       return 'Cash App';
            case 'Venmo':         return 'Venmo';
            case 'Other':         return 'Other website';
            case 'PrimeMinister': return 'Prime Minister (in person / no online option)';
            default:              return 'Off (no dues payment helper)';
        }
    }

    /**
     * FontAwesome 7.0.1 icon classes for the payment button (full class
     * string), or '' when the type has none (Venmo has no FA brand icon;
     * None and PrimeMinister show no icon). Zelle's button copies the address.
     */
    public static function icon($type): string
    {
        switch ($type) {
            case 'PayPal':  return 'fa-brands fa-paypal';
            case 'CashApp': return 'fa-brands fa-cash-app';
            case 'Other':   return 'fa-solid fa-globe';
            case 'Zelle':   return 'fa-solid fa-copy';
            default:        return '';
        }
    }

    public static function isValidType($type): bool
    {
        return is_string($type) && in_array($type, self::TYPES, true);
    }

    /**
     * Official hosts per link type. A pasted link for these types must point at
     * one of them (compared lower-case, exact match: no subdomain wildcards, so
     * paypal.me.evil.example and evilpaypal.me are refused). 'Other' has no
     * allowlist: any plausible https host is accepted.
     */
    public const LINK_HOSTS = [
        'PayPal'  => ['paypal.me', 'www.paypal.me', 'paypal.com', 'www.paypal.com'],
        'Venmo'   => ['venmo.com', 'www.venmo.com', 'account.venmo.com'],
        'CashApp' => ['cash.app', 'www.cash.app'],
        'Other'   => null,
    ];

    /** True for the types whose button opens a link (Href). */
    public static function isLinkType($type): bool
    {
        return is_string($type) && array_key_exists($type, self::LINK_HOSTS);
    }

    /**
     * Validate and normalize what an officer typed.
     *
     * None and PrimeMinister offer no link, but the officer's previously entered
     * link or handle is not wiped: when no Value is sent, KeepValue is true and
     * the caller leaves the stored value untouched; when one is sent it is kept
     * trimmed and capped at MAX_VALUE, unvalidated (present() never turns it
     * into a link for these types, and switching back re-validates it).
     *
     * @return array{Ok: bool, Error: string, Type: string, Value: string, Instructions: string, KeepValue: bool}
     */
    public static function normalize($type, $value, $instructions): array
    {
        $type         = is_string($type) ? trim($type) : '';
        $value        = is_scalar($value) ? trim((string) $value) : '';
        $instructions = is_scalar($instructions) ? trim(str_replace("\r\n", "\n", (string) $instructions)) : '';
        $fail = function (string $why) use ($type, $value, $instructions): array {
            return ['Ok' => false, 'Error' => $why, 'Type' => $type, 'Value' => $value, 'Instructions' => $instructions, 'KeepValue' => false];
        };

        if (!self::isValidType($type)) {
            return $fail('Choose a payment method.');
        }
        if (mb_strlen($instructions) > self::MAX_INSTRUCTIONS) {
            return $fail('Instructions are limited to ' . self::MAX_INSTRUCTIONS . ' characters.');
        }

        if ($type === 'None' || $type === 'PrimeMinister') {
            // Nothing to pay to, but keep what the officer entered before.
            return [
                'Ok' => true, 'Error' => '', 'Type' => $type,
                'Value' => mb_substr($value, 0, self::MAX_VALUE),
                'Instructions' => $instructions, 'KeepValue' => $value === '',
            ];
        }
        if ($value === '') {
            return $fail($type === 'Zelle'
                ? 'Enter the email address or phone number members send Zelle payments to.'
                : ($type === 'Other'
                    ? 'Enter the https:// link to your dues payment site.'
                    : 'Enter your ' . self::typeLabel($type) . ' payment link or handle.'));
        }
        if (mb_strlen($value) > self::MAX_VALUE) {
            return $fail('The payment link is too long.');
        }
        if ($type === 'Zelle') {
            if (!filter_var($value, FILTER_VALIDATE_EMAIL) && !preg_match('/^\+?[0-9][0-9 ().\-]{6,19}$/', $value)) {
                return $fail('Zelle needs an email address or a phone number.');
            }
        } else {
            $url = self::normalizeUrl($type, $value);
            if ($url === null) {
                return $fail($type === 'Other'
                    ? 'That does not look like a web address. Paste the full https:// link to your dues payment site.'
                    : 'That does not look like a ' . self::typeLabel($type) . ' link. Paste the full https:// ' . self::typeLabel($type) . ' link or just your handle.');
            }
            $value = $url;
        }
        if (mb_strlen($value) > self::MAX_VALUE) {
            return $fail('The payment link is too long.');
        }

        return ['Ok' => true, 'Error' => '', 'Type' => $type, 'Value' => $value, 'Instructions' => $instructions, 'KeepValue' => false];
    }

    /**
     * Turn a pasted link or bare handle into a safe https URL, or null.
     *
     * Policy: only https ever comes out. An http:// link is upgraded to https://
     * (every allowlisted provider serves https, and an officer pasting http://
     * means the same page); a bare domain ("paypal.me/name") gets https://. Any
     * other scheme (javascript:, data:, ftp:, ...) is refused. The URL may not
     * carry userinfo (user@host) or a port, may not contain whitespace, control
     * characters or backslashes, and must have a path. For PayPal, Venmo and
     * Cash App the host must be in LINK_HOSTS; for Other any dotted hostname is
     * allowed. The host comes back lower-case. Bare handles build the canonical
     * link: PayPal "name"/"@name", Cash App "$name", Venmo "@name".
     */
    public static function normalizeUrl(string $type, string $value): ?string
    {
        if (!self::isLinkType($type)) {
            return null;
        }
        $value = trim($value);
        if ($value === '' || strlen($value) > self::MAX_VALUE || preg_match('/[\s\x00-\x1f\x7f\\\\]/', $value)) {
            return null;
        }
        if (preg_match('#^[a-z][a-z0-9+.\-]*:#i', $value)) {
            // Has a scheme (or a bare "host:port", which is not a handle either).
            if (!preg_match('#^https?://#i', $value)) {
                return null;
            }
            $url = 'https://' . preg_replace('#^https?://#i', '', $value);
        } elseif (preg_match('#^[a-z0-9\-]+(\.[a-z0-9\-]+)+\.?(/|$)#i', $value)) {
            $url = 'https://' . $value;  // paypal.me/name, cash.app/$name, pay.example.com/dues
        } else {
            $url = self::handleUrl($type, $value);
            if ($url === null) {
                return null;
            }
        }

        $parts = parse_url($url);
        if ($parts === false || strtolower($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port']) || self::authorityHasAt($url)) {
            return null;
        }
        $host = strtolower($parts['host']);
        // A plausible DNS name: dotted labels, no trailing dot, no IP literal brackets.
        if (!preg_match('/^(?=.{4,253}$)([a-z0-9](?:[a-z0-9\-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9\-]{0,61}[a-z0-9]$/', $host)) {
            return null;
        }
        $allowed = self::LINK_HOSTS[$type];
        if ($allowed !== null && !in_array($host, $allowed, true)) {
            return null;
        }
        $path = (string) ($parts['path'] ?? '');
        if ($path === '' || $path === '/') {
            return null;  // a bare home page is not a payment link
        }

        return 'https://' . $host . $path
            . (isset($parts['query']) ? '?' . $parts['query'] : '')
            . (isset($parts['fragment']) ? '#' . $parts['fragment'] : '');
    }

    /** True when an '@' sits in the authority part (before the first / ? #) of an https:// URL. */
    private static function authorityHasAt(string $url): bool
    {
        $rest = substr($url, 8);
        $end  = strcspn($rest, '/?#');
        return strpos(substr($rest, 0, $end), '@') !== false;
    }

    /** The canonical link for a bare handle, or null. */
    private static function handleUrl(string $type, string $value): ?string
    {
        switch ($type) {
            case 'PayPal':
                $handle = ltrim($value, '@');
                return preg_match('/^[A-Za-z0-9._\-]{1,60}$/', $handle) ? 'https://www.paypal.me/' . $handle : null;
            case 'CashApp':
                $handle = ltrim($value, '$');
                return preg_match('/^[A-Za-z0-9_]{1,40}$/', $handle) ? 'https://cash.app/$' . $handle : null;
            case 'Venmo':
                $handle = ltrim($value, '@');
                return preg_match('/^[A-Za-z0-9_\-]{1,40}$/', $handle) ? 'https://venmo.com/u/' . $handle : null;
            default:
                return null;  // Other has no handle form
        }
    }

    /** True when the park has turned the helper on. */
    public static function isConfigured(?string $type): bool
    {
        return self::isValidType($type) && $type !== 'None';
    }

    /**
     * What the modal renders for a park.
     *
     * @param string      $type
     * @param string      $value        stored dues_cta_url
     * @param string      $instructions stored dues_instructions
     * @param string|null $pmName       the park's Prime Minister persona, or null when the seat is empty
     * @param int         $pmId         the Prime Minister's mundane_id, 0 when the seat is empty
     * @return array{Configured: bool, Type: string, Label: string, Mode: string, Href: string, Copy: string, Disabled: bool, Instructions: string, PmName: string, PmId: int, PmUrl: string, Icon: string}
     *   Mode is 'link' (open Href), 'copy' (Zelle: copy Copy) or 'disabled' (Prime Minister).
     *   PmUrl is the Prime Minister's profile link ('' when there is none or UIR is undefined).
     *   Icon is the FontAwesome class string for the button (see icon()).
     */
    public static function present($type, $value, $instructions, ?string $pmName = null, int $pmId = 0): array
    {
        $type  = self::isValidType($type) ? $type : 'None';
        $value = trim((string) $value);
        $pm    = trim((string) $pmName);
        $pmId  = max(0, $pmId);
        $out = [
            'Configured'   => self::isConfigured($type),
            'Type'         => $type,
            'Label'        => '',
            'Mode'         => 'disabled',
            'Href'         => '',
            'Copy'         => '',
            'Disabled'     => true,
            'Instructions' => trim((string) $instructions),
            'PmName'       => $pm,
            'PmId'         => $pmId,
            'PmUrl'        => ($pmId > 0 && defined('UIR')) ? UIR . 'Player/profile/' . $pmId : '',
            'Icon'         => self::icon($type),
        ];
        if (!$out['Configured']) {
            return $out;
        }
        if ($type === 'PrimeMinister') {
            $out['Label'] = 'Reach out to your local Prime Minister' . ($pm !== '' ? ', ' . $pm : '');
            return $out;
        }
        if ($type === 'Zelle') {
            $out['Label']    = 'Pay via Zelle';
            $out['Mode']     = 'copy';
            $out['Copy']     = $value;
            $out['Disabled'] = $value === '';
            return $out;
        }
        $href = self::normalizeUrl($type, $value);
        $out['Label']    = $type === 'Other' ? 'Open Dues Payment Site' : 'Pay via ' . self::typeLabel($type);
        $out['Mode']     = 'link';
        $out['Href']     = (string) $href;
        $out['Disabled'] = $href === null;
        return $out;
    }
}

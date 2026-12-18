<?php

/**
 * Dues pay helper: the pure rules behind a park's online dues-payment modal.
 * No database. A park stores three things (ork_park.dues_instructions,
 * dues_cta_type, dues_cta_url); this class validates what a park officer
 * enters and turns the stored values into the button the member sees.
 *
 * CTA types: PayPal, Zelle, CashApp and Venmo get a "Pay via X" button;
 * PrimeMinister gets a disabled button telling the member to reach out to
 * their Prime Minister; None switches the feature off for the park.
 */
class DuesPayment
{
    public const TYPES = ['None', 'PayPal', 'Zelle', 'CashApp', 'Venmo', 'PrimeMinister'];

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
            case 'PrimeMinister': return 'Prime Minister (in person / no online option)';
            default:              return 'Off (no dues payment helper)';
        }
    }

    public static function isValidType($type): bool
    {
        return is_string($type) && in_array($type, self::TYPES, true);
    }

    /**
     * Validate and normalize what an officer typed.
     *
     * @return array{Ok: bool, Error: string, Type: string, Value: string, Instructions: string}
     */
    public static function normalize($type, $value, $instructions): array
    {
        $type         = is_string($type) ? trim($type) : '';
        $value        = trim((string) $value);
        $instructions = trim(str_replace("\r\n", "\n", (string) $instructions));
        $fail = function (string $why) use ($type, $value, $instructions): array {
            return ['Ok' => false, 'Error' => $why, 'Type' => $type, 'Value' => $value, 'Instructions' => $instructions];
        };

        if (!self::isValidType($type)) {
            return $fail('Choose a payment method.');
        }
        if (mb_strlen($instructions) > self::MAX_INSTRUCTIONS) {
            return $fail('Instructions are limited to ' . self::MAX_INSTRUCTIONS . ' characters.');
        }

        if ($type === 'None' || $type === 'PrimeMinister') {
            $value = '';  // nothing to pay to
        } elseif ($value === '') {
            return $fail($type === 'Zelle'
                ? 'Enter the email address or phone number members send Zelle payments to.'
                : 'Enter your ' . self::typeLabel($type) . ' payment link or handle.');
        } elseif ($type === 'Zelle') {
            if (!filter_var($value, FILTER_VALIDATE_EMAIL) && !preg_match('/^\+?[0-9][0-9 ().\-]{6,19}$/', $value)) {
                return $fail('Zelle needs an email address or a phone number.');
            }
        } else {
            $url = self::normalizeUrl($type, $value);
            if ($url === null) {
                return $fail('That does not look like a ' . self::typeLabel($type) . ' link. Paste the full https:// link or just your handle.');
            }
            $value = $url;
        }
        if (mb_strlen($value) > self::MAX_VALUE) {
            return $fail('The payment link is too long.');
        }

        return ['Ok' => true, 'Error' => '', 'Type' => $type, 'Value' => $value, 'Instructions' => $instructions];
    }

    /**
     * Turn a pasted link or bare handle into a safe https URL, or null.
     * Only http(s) ever comes out, so a stored value can never be a
     * javascript: or data: link.
     */
    public static function normalizeUrl(string $type, string $value): ?string
    {
        $value = trim($value);
        if ($value === '' || preg_match('/\s/', $value)) {
            return null;
        }
        if (preg_match('#^[a-z][a-z0-9+.\-]*:#i', $value)) {
            // Has a scheme: must be http or https. (Bare "host:port" is not a handle either.)
            if (!preg_match('#^https?://#i', $value)) {
                return null;
            }
            $url = $value;
        } elseif (preg_match('#^[a-z0-9\-]+(\.[a-z0-9\-]+)+(/|$)#i', $value)) {
            $url = 'https://' . $value;  // paypal.me/name, cash.app/$name, venmo.com/u/name
        } else {
            // Bare handle.
            switch ($type) {
                case 'PayPal':
                    $handle = ltrim($value, '@');
                    if (!preg_match('/^[A-Za-z0-9._\-]{1,60}$/', $handle)) {
                        return null;
                    }
                    $url = 'https://www.paypal.me/' . $handle;
                    break;
                case 'CashApp':
                    $handle = ltrim($value, '$');
                    if (!preg_match('/^[A-Za-z0-9_]{1,40}$/', $handle)) {
                        return null;
                    }
                    $url = 'https://cash.app/$' . $handle;
                    break;
                case 'Venmo':
                    $handle = ltrim($value, '@');
                    if (!preg_match('/^[A-Za-z0-9_\-]{1,40}$/', $handle)) {
                        return null;
                    }
                    $url = 'https://venmo.com/u/' . $handle;
                    break;
                default:
                    return null;
            }
        }
        $parts = parse_url($url);
        if ($parts === false || empty($parts['host']) || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) {
            return null;
        }
        return $url;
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
     * @return array{Configured: bool, Type: string, Label: string, Mode: string, Href: string, Copy: string, Disabled: bool, Instructions: string, PmName: string}
     *   Mode is 'link' (open Href), 'copy' (Zelle: copy Copy) or 'disabled' (Prime Minister).
     */
    public static function present($type, $value, $instructions, ?string $pmName = null): array
    {
        $type  = self::isValidType($type) ? $type : 'None';
        $value = trim((string) $value);
        $pm    = trim((string) $pmName);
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
        $out['Label']    = 'Pay via ' . self::typeLabel($type);
        $out['Mode']     = 'link';
        $out['Href']     = (string) $href;
        $out['Disabled'] = $href === null;
        return $out;
    }
}

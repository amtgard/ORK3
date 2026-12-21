<?php

/**
 * Digital waivers: symmetric encryption for provider API keys, plus the
 * derived keys that sign per-player QR tokens and webhook URLs.
 *
 * One 64-hex-character master secret (WAIVER_SECRET_KEY, or the environment
 * variable of the same name) is never used directly. Every purpose derives its
 * own 32-byte key with HKDF-SHA256 using a context string, so a blob copied
 * from one kingdom's row will not decrypt under another's, and the token and
 * webhook keys can never decrypt a secret.
 *
 * With no (or a malformed) master secret isConfigured() is false and the
 * provider modes, per-player tokens and webhooks are unavailable; nothing here
 * ever falls back to a built-in key.
 *
 * All static, so startup.php can instantiate it with no arguments.
 */
final class SecretBox
{
    /** Length of the master secret in hex characters (32 bytes). */
    public const KEY_HEX_LENGTH = 64;

    /** The master secret, or '' when it is not set. */
    private static function master(): string
    {
        $key = defined('WAIVER_SECRET_KEY') ? (string) constant('WAIVER_SECRET_KEY') : '';
        if ($key === '') {
            $env = getenv('WAIVER_SECRET_KEY');
            $key = $env === false ? '' : (string) $env;
        }
        return $key;
    }

    public static function isConfigured(): bool
    {
        return (bool) preg_match('/^[0-9a-fA-F]{' . self::KEY_HEX_LENGTH . '}$/', self::master());
    }

    /**
     * 32 raw bytes derived for one purpose.
     *
     * @throws LogicException when the master secret is not configured
     */
    public static function deriveKey(string $context): string
    {
        if (!self::isConfigured()) {
            throw new LogicException('WAIVER_SECRET_KEY is not configured.');
        }
        return hash_hkdf('sha256', hex2bin(self::master()), 32, $context);
    }

    /** base64(nonce24 . secretbox(plaintext)), bound to $context (e.g. 'kingdom:12'). */
    public static function encrypt(string $plaintext, string $context): string
    {
        $key = self::deriveKey('ork-waiver-secrets:' . $context);
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $blob = base64_encode($nonce . sodium_crypto_secretbox($plaintext, $nonce, $key));
        sodium_memzero($key);
        return $blob;
    }

    /** The plaintext, or null on any failure (bad base64, too short, MAC mismatch, not configured). */
    public static function decrypt(string $blob, string $context): ?string
    {
        if (!self::isConfigured()) {
            return null;
        }
        $raw = base64_decode($blob, true);
        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES - 1) {
            return null;
        }
        $nonce = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $key = self::deriveKey('ork-waiver-secrets:' . $context);
        $plain = sodium_crypto_secretbox_open($cipher, $nonce, $key);
        sodium_memzero($key);
        return $plain === false ? null : $plain;
    }

    /** What the admin UI shows in place of a stored secret. */
    public static function mask(string $secret): string
    {
        if ($secret === '') {
            return '';
        }
        if (strlen($secret) <= 4) {
            return '••••';
        }
        return '••••' . substr($secret, -4);
    }
}

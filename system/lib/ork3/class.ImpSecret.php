<?php

/**
 * Marketing: encryption for the webhook links of connected channels, and the
 * signature on the image links handed to a webhook.
 *
 * The master secret (IMP_SECRET_KEY, or the environment variable of the same
 * name) is never used directly: each purpose derives its own key from it with
 * HKDF-SHA256 and a context string, so a blob copied to another channel's row
 * does not decrypt there. Without a valid master secret isConfigured() is
 * false and channels can't be connected; there is no built-in fallback key.
 *
 * All static, so startup.php can instantiate it with no arguments.
 */
class ImpSecret
{
    private static function master(): string
    {
        $key = defined('IMP_SECRET_KEY') ? (string) constant('IMP_SECRET_KEY') : '';
        return $key !== '' ? $key : (string) getenv('IMP_SECRET_KEY');
    }

    public static function isConfigured(): bool
    {
        return preg_match('/^[0-9a-fA-F]{64}$/D', self::master()) === 1 && function_exists('sodium_crypto_secretbox');
    }

    /** base64(nonce . ciphertext), readable only with the same $context. */
    public static function encrypt(string $plain, string $context): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, self::key('secret:' . $context)));
    }

    /** The plaintext, or null when it can't be read (not configured, another key or context, damaged). */
    public static function decrypt(string $blob, string $context): ?string
    {
        $raw = base64_decode($blob, true);
        if (!self::isConfigured() || $raw === false
            || strlen($raw) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            return null;
        }
        $plain = sodium_crypto_secretbox_open(
            substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            self::key('secret:' . $context)
        );
        return $plain === false ? null : $plain;
    }

    /** A 40-character hex signature of $data for one purpose. */
    public static function sign(string $data, string $purpose): string
    {
        return substr(hash_hmac('sha256', $data, self::key('sign:' . $purpose)), 0, 40);
    }

    private static function key(string $context): string
    {
        if (!self::isConfigured()) {
            throw new LogicException('IMP_SECRET_KEY is not configured.');
        }
        return hash_hkdf('sha256', (string) hex2bin(self::master()), 32, 'ork-imp:' . $context);
    }
}

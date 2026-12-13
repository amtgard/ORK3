<?php

/**
 * The stored form of a session token.
 *
 * ork_session.token and the vestigial ork_mundane.token mirror hold the
 * SHA-256 digest of a session token, never the token itself, so a copy of
 * either table (a backup, a database dump, an injection on a v1 path) holds
 * no usable session. Clients are unaffected: the token they receive and send
 * is still the same opaque 32-character string; only its storage changes.
 *
 * This is the only way any code turns a presented token into its stored
 * form. Static, no I/O, and not exposed on the JSON bridge. startup.php
 * instantiates every class in this folder, which is harmless here: there is
 * no constructor.
 */
class SessionTokenDigest
{
    /** Lower-case hex SHA-256 of the presented token (64 characters). */
    public static function digest_token(string $token): string
    {
        return hash('sha256', $token);
    }
}

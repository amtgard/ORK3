<?php

declare(strict_types=1);

namespace Ork\Api\RateLimit;

/**
 * Case- and accent-fold for username bucket ids (overview 5.3). The column
 * collation ignores case, accents and trailing spaces, so the bucket must too.
 * No intl (the 8.1 images have none): iconv transliteration instead.
 */
final class UsernameFold
{
    public static function fold(string $username): string
    {
        $s = trim($username);
        // glibc transliterates to '?' under the "C" locale that php-fpm may run in.
        $previous = setlocale(LC_CTYPE, '0');
        setlocale(LC_CTYPE, 'C.UTF-8', 'en_US.UTF-8');
        $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
        if (is_string($previous)) {
            setlocale(LC_CTYPE, $previous);
        }
        if ($ascii === false) {
            $ascii = $s;
        }
        // libiconv (macOS) renders accents as stray marks (O -> "O); drop them.
        $ascii = str_replace(['"', "'", '`', '^', '~'], '', $ascii);
        return mb_strtolower($ascii, 'UTF-8');
    }

    /** Bucket id for a username that did not resolve to a player. */
    public static function bucketId(string $username): string
    {
        return hash('sha256', self::fold($username));
    }
}

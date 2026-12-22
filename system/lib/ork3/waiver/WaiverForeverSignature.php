<?php

/**
 * Digital waivers: the WaiverForever webhook signature check (spec §15.5),
 * exactly the recipe in the WaiverForever docs ("Check the webhook
 * signatures"):
 *
 *   header:  X-WaiverForever-Signature: t=<unix>,signature=<hex>
 *   payload: "<t>,<raw body>,<app_secret>"
 *   expected signature: plain sha256 hex of the payload (not an HMAC)
 *
 * The docs' sample code is incomplete (it references undefined variables), so
 * the recipe is unproven until a real delivery is checked. If a real delivery
 * shows otherwise, only this class changes. Hex is compared lowercase only (the
 * docs show lowercase); an uppercase signature fails.
 */
final class WaiverForeverSignature
{
    public const HEADER = 'x-waiverforever-signature';
    public const TOLERANCE = 600;

    /** @return array{T:int,Signature:string}|null */
    public static function parseHeader(string $header): ?array
    {
        $t = null;
        $sig = null;
        foreach (explode(',', $header) as $part) {
            $part = trim($part);
            $eq = strpos($part, '=');
            if ($eq === false) {
                return null;
            }
            $k = trim(substr($part, 0, $eq));
            $v = trim(substr($part, $eq + 1));
            if ($k === 't' && $t === null && preg_match('/^\d{1,12}$/', $v)) {
                $t = (int) $v;
            } elseif ($k === 'signature' && $sig === null && preg_match('/^[0-9a-f]{64}$/', $v)) {
                $sig = $v;
            } else {
                return null;
            }
        }
        return ($t === null || $sig === null) ? null : ['T' => $t, 'Signature' => $sig];
    }

    public static function expected(int $t, string $rawBody, string $secret): string
    {
        return hash('sha256', $t . ',' . $rawBody . ',' . $secret);
    }

    /**
     * @param array<string,string> $headers request headers (names lowercased by the controller; matched case-insensitively here)
     * @return 'verified'|'failed'
     */
    public static function check(array $headers, string $rawBody, string $secret, int $now): string
    {
        if ($secret === '') {
            return 'failed';
        }
        $headers = array_change_key_case($headers, CASE_LOWER);
        $h = $headers[self::HEADER] ?? null;
        if (!is_string($h) || $h === '') {
            return 'failed';
        }
        $p = self::parseHeader($h);
        if ($p === null || abs($now - $p['T']) > self::TOLERANCE) {
            return 'failed';
        }
        return hash_equals(self::expected($p['T'], $rawBody, $secret), $p['Signature']) ? 'verified' : 'failed';
    }
}

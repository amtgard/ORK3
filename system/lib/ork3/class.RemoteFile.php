<?php

/**
 * Fetches a file from an address a caller typed in (HeraldryUrl, ImageUrl,
 * WaiverUrl), without letting them point the server at its own network: http(s) on
 * the usual ports only, public IPv4 addresses only, and every redirect is checked
 * again. The connection goes to the address that was checked, so a DNS answer that
 * changes in between gains nothing. NOT in the orkservice/Json whitelist.
 */
class RemoteFile
{
    private const MAX_REDIRECTS = 3;

    /**
     * The file's bytes, or null when it may not or could not be fetched (the caller
     * is not told which). At most $maxBytes + 1 are read: enough to be refused for
     * its size.
     */
    public static function get(string $url, int $maxBytes): ?string
    {
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $target = self::target($url);
            if ($target === null) {
                return null;
            }
            $reply = self::fetch($url, $target, $maxBytes + 1);
            if ($reply['Redirect'] === '') {
                return $reply['Body'];
            }
            $url = $reply['Redirect'];
        }

        return null;
    }

    /**
     * Where a URL would connect, or null when it may not be fetched.
     *
     * @return array{Host:string,Port:int,Ip:string}|null
     */
    public static function target(string $url): ?array
    {
        $parts  = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host   = strtolower((string) ($parts['host'] ?? ''));
        $ports  = ['http' => 80, 'https' => 443];
        if (!isset($ports[$scheme]) || !preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/', $host)
            || isset($parts['user']) || isset($parts['pass'])
            || !in_array($parts['port'] ?? $ports[$scheme], $ports, true)) {
            return null;
        }
        $ips = gethostbynamel($host) ?: [];
        foreach ($ips as $ip) {
            if (!self::isPublic($ip)) {
                return null;
            }
        }

        return $ips ? ['Host' => $host, 'Port' => (int) ($parts['port'] ?? $ports[$scheme]), 'Ip' => $ips[0]] : null;
    }

    /** An IPv4 address on the open internet: not private, loopback, link-local, shared, multicast or reserved. */
    public static function isPublic(string $ip): bool
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }
        // Ranges the filter lets through on some PHP versions.
        $n = ip2long($ip);
        foreach (['0.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '192.0.0.0/24', '198.18.0.0/15', '224.0.0.0/3'] as $range) {
            [$net, $bits] = explode('/', $range);
            if (($n >> (32 - (int) $bits)) === (ip2long($net) >> (32 - (int) $bits))) {
                return false;
            }
        }

        return true;
    }

    /**
     * One request to the checked address. Follows nothing itself.
     *
     * @return array{Body:?string,Redirect:string}
     */
    private static function fetch(string $url, array $target, int $limit): array
    {
        $body = '';
        $ch   = curl_init($url);
        if ($ch === false) {
            return ['Body' => null, 'Redirect' => ''];
        }
        curl_setopt_array($ch, [
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY          => '',
            CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
            CURLOPT_RESOLVE        => [$target['Host'] . ':' . $target['Port'] . ':' . $target['Ip']],
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (compatible; ORK)',
            CURLOPT_WRITEFUNCTION  => function ($ch, $chunk) use (&$body, $limit) {
                $body .= substr($chunk, 0, $limit - strlen($body));

                // Anything but the chunk's length stops the transfer.
                return strlen($body) >= $limit ? 0 : strlen($chunk);
            },
        ]);
        $ok       = curl_exec($ch) !== false || strlen($body) >= $limit;
        $code     = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $redirect = $code >= 300 && $code < 400 ? (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL) : '';
        curl_close($ch);

        return ['Body' => $ok && $code === 200 && $body !== '' ? $body : null, 'Redirect' => $redirect];
    }
}

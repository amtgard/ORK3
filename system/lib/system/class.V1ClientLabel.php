<?php

/**
 * Client label for v1 usage recording (ork_api_usage), telemetry only.
 *
 * Returns 'ORK-Web' for requests that look like the website's own
 * same-origin calls, otherwise the same label the ork_api_tally write uses
 * (X-ORK-Client, else User-Agent, through ork_session_client_label()).
 *
 * Both Sec-Fetch-Site and Referer can be forged by any non-browser client.
 * The result must never be used as access control.
 */
class V1ClientLabel
{
    public const WEB = 'ORK-Web';

    /**
     * @param array $server A $_SERVER-shaped array.
     */
    public static function resolve(array $server): string
    {
        if (self::isSameOrigin($server)) {
            return self::WEB;
        }
        return self::fallback($server);
    }

    private static function isSameOrigin(array $server): bool
    {
        $site = $server['HTTP_SEC_FETCH_SITE'] ?? null;
        if (is_string($site) && $site !== '') {
            // A present header is authoritative: cross-site, same-site and
            // none never fall through to the Referer check.
            return strtolower(trim($site)) === 'same-origin';
        }

        $referer = $server['HTTP_REFERER'] ?? null;
        if (!is_string($referer) || $referer === '' || strlen($referer) > 2048) {
            return false;
        }
        $refHost = self::normalizeHost((string)parse_url($referer, PHP_URL_HOST));
        $reqHost = self::normalizeHost((string)self::requestHost($server));
        return $refHost !== '' && $reqHost !== '' && $refHost === $reqHost;
    }

    private static function requestHost(array $server): string
    {
        $host = $server['HTTP_HOST'] ?? ($server['SERVER_NAME'] ?? '');
        if (!is_string($host)) {
            return '';
        }
        // Reuse the URL parser so "host:port" and "[::1]:80" lose the port.
        $parsed = parse_url('//' . $host, PHP_URL_HOST);
        return is_string($parsed) ? $parsed : '';
    }

    private static function normalizeHost(string $host): string
    {
        return rtrim(strtolower(trim($host)), '.');
    }

    private static function fallback(array $server): string
    {
        $label = $server['HTTP_X_ORK_CLIENT'] ?? '';
        $label = is_string($label) ? trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $label) ?? '') : '';
        $ua = $server['HTTP_USER_AGENT'] ?? '';
        $raw = $label !== '' ? $label : (is_string($ua) ? $ua : '');

        $client = function_exists('ork_session_client_label')
            ? (string)ork_session_client_label($raw)
            : (($raw === '') ? 'Unknown client' : substr($raw, 0, 40));
        return substr($client, 0, 40);
    }
}

<?php

require_once __DIR__ . '/WaiverHttpTransport.php';

/**
 * Digital waivers: curl transport. 5 s connect and 10 s total timeouts, HTTPS
 * only, no redirects. Proxy and CA settings come from curl's own environment.
 */
final class CurlWaiverTransport implements WaiverHttpTransport
{
    public function request(string $method, string $url, array $headers, ?string $body): array
    {
        if (!function_exists('curl_init')) {
            return ['Status' => 0, 'Headers' => [], 'Body' => '', 'Error' => 'The curl extension is not available.'];
        }
        $ch = curl_init($url);
        if ($ch === false) {
            return ['Status' => 0, 'Headers' => [], 'Body' => '', 'Error' => 'Could not start the request.'];
        }
        $responseHeaders = [];
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_HTTPHEADER => array_values($headers),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_HEADERFUNCTION => static function ($c, string $line) use (&$responseHeaders): int {
                $pos = strpos($line, ':');
                if ($pos !== false) {
                    $responseHeaders[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
                }
                return strlen($line);
            },
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $raw = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = $errno !== 0 ? curl_error($ch) : null;
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($raw === false || $errno !== 0) {
            return ['Status' => 0, 'Headers' => $responseHeaders, 'Body' => '', 'Error' => $error ?: 'The request failed.'];
        }
        return ['Status' => $status, 'Headers' => $responseHeaders, 'Body' => (string) $raw, 'Error' => null];
    }
}

<?php

/**
 * Marketing: the one place that makes an outbound request (connected
 * channels). HTTPS only, no redirects, 5 s to connect and 20 s in all, and at
 * most 64 KB of the answer is kept. Callers decide which hosts are allowed.
 * Tests extend it and replace request().
 */
class ImpHttp
{
    private const MAX_ANSWER = 65536;

    /**
     * Code is the HTTP status, 0 when no answer came. Reached is false only
     * when the request certainly never left, so a retry can't post twice.
     *
     * @param list<string> $headers
     * @return array{Code:int, Body:string, Reached:bool}
     */
    public function request(string $method, string $url, array $headers = [], string $body = ''): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            return ['Code' => 0, 'Body' => '', 'Reached' => false];
        }
        $answer = '';
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            // An empty Expect stops curl from waiting for "100 Continue" before an image.
            CURLOPT_HTTPHEADER => array_merge(['User-Agent: ORK-Marketing (https://ork.amtgard.com, 1.0)', 'Expect:'], $headers),
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_WRITEFUNCTION => static function ($c, string $part) use (&$answer): int {
                $answer .= substr($part, 0, max(0, self::MAX_ANSWER - strlen($answer)));
                return strlen($part);
            },
        ]);
        if ($body !== '') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        curl_exec($ch);
        $errno = curl_errno($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $reached = (float) curl_getinfo($ch, CURLINFO_PRETRANSFER_TIME) > 0;
        curl_close($ch);
        if ($errno !== 0) {
            // The number only: curl's text can carry the address, which is a secret here.
            error_log('ImpHttp: curl error ' . $errno);
            // An answer cut short still says what happened when its status line arrived.
            return ['Code' => $code, 'Body' => '', 'Reached' => $reached];
        }
        return ['Code' => $code, 'Body' => $answer, 'Reached' => true];
    }
}

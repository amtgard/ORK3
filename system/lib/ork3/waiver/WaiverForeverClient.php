<?php

require_once __DIR__ . '/WaiverHttpTransport.php';

/**
 * Digital waivers: a WaiverForever API failure. Messages are plain text and
 * never contain the API key.
 */
class WaiverForeverException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $httpStatus = 0,
        public readonly ?int $retryAfter = null
    ) {
        parent::__construct($message, $httpStatus);
    }
}

/**
 * Digital waivers: thin WaiverForever OpenAPI v1 client (spec §15.1).
 *
 * WaiverForever allows 300 requests/minute per key. This client keeps its own
 * per-key window of 270 and, once full, refuses locally with a 429 exception
 * (retryAfter = seconds until the window clears) rather than sleeping.
 *
 * Responses normally use the envelope {result, msg, data}; the docs' waiver
 * examples show a bare Waiver object instead, so waiver() accepts both.
 */
final class WaiverForeverClient
{
    public const DEFAULT_BASE_URL = 'https://api.waiverforever.com';
    public const LOCAL_LIMIT = 270;
    public const LOCAL_WINDOW = 60;
    public const ID_PATTERN = '/^[A-Za-z0-9]{1,64}$/';
    public const SUBSCRIPTION_ID_PATTERN = '/^[A-Za-z0-9_-]{1,64}$/';
    public const TRACKING_PATTERN = '/^[A-Za-z0-9_-]{1,128}$/';

    /** @var array<string,list<int>> request timestamps per hashed key, for the local window */
    private static array $window = [];

    private string $baseUrl;

    public function __construct(private string $apiKey, private WaiverHttpTransport $transport, string $baseUrl = self::DEFAULT_BASE_URL)
    {
        if (!self::isAllowedBaseUrl($baseUrl)) {
            throw new InvalidArgumentException('The WaiverForever API URL must be https on waiverforever.com.');
        }
        $this->baseUrl = rtrim($baseUrl, '/');
    }

    /** https; host is waiverforever.com or *.waiverforever.com; no userinfo, port, path, query or fragment. */
    public static function isAllowedBaseUrl(string $url): bool
    {
        if (!self::isWaiverForeverUrl($url)) {
            return false;
        }
        $p = parse_url($url);
        $path = $p['path'] ?? '';
        return ($path === '' || $path === '/') && !isset($p['query']) && !isset($p['fragment']);
    }

    /** https on waiverforever.com or a subdomain, any path: the guard for a signing link handed to a player. */
    public static function isWaiverForeverUrl(string $url): bool
    {
        if ($url === '' || preg_match('/[\x00-\x20\x7f\\\\]/', $url)) {
            return false;
        }
        $p = parse_url($url);
        if ($p === false || strtolower((string) ($p['scheme'] ?? '')) !== 'https') {
            return false;
        }
        if (isset($p['user']) || isset($p['pass']) || isset($p['port'])) {
            return false;
        }
        $host = strtolower((string) ($p['host'] ?? ''));
        return $host === 'waiverforever.com' || (strlen($host) > 18 && substr($host, -18) === '.waiverforever.com');
    }

    /** Tests: forget the local request window. */
    public static function resetThrottle(): void
    {
        self::$window = [];
    }

    /** GET auth/userInfo. @return array{username?:string} */
    public function userInfo(): array
    {
        return $this->data($this->call('GET', 'auth/userInfo'), 'user info');
    }

    /** @return list<array> */
    public function templates(): array
    {
        return array_values($this->data($this->call('GET', 'templates'), 'templates'));
    }

    /** @return array{tracking_id?:string,request_waiver_url?:string,ttl?:int} */
    public function requestWaiver(string $templateId, int $ttl): array
    {
        $this->requireId($templateId, 'template id');
        $ttl = max(60, $ttl);
        return $this->data($this->call('GET', 'template/' . $templateId . '/requestWaiver?ttl=' . $ttl), 'signing request');
    }

    /** A Waiver object: the envelope's data, or the bare object. */
    public function waiver(string $waiverId): array
    {
        $this->requireId($waiverId, 'waiver id');
        return $this->waiverBody($this->call('GET', 'waiver/' . $waiverId));
    }

    /** Null on 404, on result:false, or when the body carries no waiver id (the docs do not say what an unsigned tracking id returns). */
    public function waiverByTracking(string $trackingId): ?array
    {
        if (!preg_match(self::TRACKING_PATTERN, $trackingId)) {
            throw new InvalidArgumentException('Invalid WaiverForever tracking id.');
        }
        try {
            $r = $this->call('GET', 'waiver/tracking/' . $trackingId);
        } catch (WaiverForeverException $e) {
            if ($e->httpStatus === 404) {
                return null;
            }
            throw $e;
        }
        if (array_key_exists('result', $r) && $r['result'] === false) {
            return null;
        }
        try {
            $w = $this->waiverBody($r);
        } catch (WaiverForeverException $e) {
            return null;
        }
        return isset($w['id']) && is_string($w['id']) && $w['id'] !== '' ? $w : null;
    }

    /**
     * @param array $body search conditions (start_timestamp, page, per_page, template_ids, status ...)
     * @return array{waivers:list<array>,per_page:int,page:int,total:int}
     */
    public function search(array $body): array
    {
        if (isset($body['template_ids'])) {
            foreach ((array) $body['template_ids'] as $t) {
                $this->requireId((string) $t, 'template id');
            }
        }
        $json = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $d = $this->data($this->call('POST', 'waiver/search', $json === false ? '{}' : $json), 'search');
        $waivers = isset($d['waivers']) && is_array($d['waivers']) ? array_values($d['waivers']) : [];
        return [
            'waivers' => $waivers,
            'per_page' => (int) ($d['per_page'] ?? count($waivers)),
            'page' => (int) ($d['page'] ?? 1),
            'total' => (int) ($d['total'] ?? count($waivers)),
        ];
    }

    /** @return list<array> */
    public function webhooks(): array
    {
        return array_values($this->data($this->call('GET', 'webhooks/'), 'webhooks'));
    }

    /** @return array{id?:string,event?:string,template_id?:string,secret_key?:string} */
    public function subscribe(string $event, string $targetUrl, string $templateId): array
    {
        $this->requireId($templateId, 'template id');
        if (!preg_match('/^[a-z_]{1,64}$/', $event)) {
            throw new InvalidArgumentException('Invalid WaiverForever event name.');
        }
        $json = json_encode(['event' => $event, 'target_url' => $targetUrl, 'template_id' => $templateId], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return $this->data($this->call('POST', 'webhooks/', $json === false ? '{}' : $json), 'subscription');
    }

    public function unsubscribe(string $subscriptionId): void
    {
        if (!preg_match(self::SUBSCRIPTION_ID_PATTERN, $subscriptionId)) {
            throw new InvalidArgumentException('Invalid WaiverForever subscription id.');
        }
        $this->call('DELETE', 'webhooks/' . $subscriptionId . '/');
    }

    // ------------------------------------------------------------------

    private function requireId(string $id, string $what): void
    {
        if (!preg_match(self::ID_PATTERN, $id)) {
            throw new InvalidArgumentException('Invalid WaiverForever ' . $what . '.');
        }
    }

    /** The envelope's data (call() already refused result:false). */
    private function data(array $response, string $what): array
    {
        if (!isset($response['data']) || !is_array($response['data'])) {
            throw new WaiverForeverException('WaiverForever returned an unexpected ' . $what . ' response.', 200);
        }
        return $response['data'];
    }

    private function waiverBody(array $r): array
    {
        // A bare Waiver has its own 'data' key (the field list), so tell the two apart by 'result'.
        $w = array_key_exists('result', $r) ? ($r['data'] ?? null) : $r;
        if (!is_array($w) || !isset($w['id']) || !is_string($w['id'])) {
            throw new WaiverForeverException('WaiverForever returned an unexpected waiver response.', 200);
        }
        return $w;
    }

    private function call(string $method, string $path, ?string $body = null): array
    {
        $this->throttle();
        $url = $this->baseUrl . '/openapi/v1/' . $path;
        $headers = ['X-API-Key: ' . $this->apiKey, 'Accept: application/json'];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
        }
        $res = $this->transport->request($method, $url, $headers, $body);
        $status = (int) ($res['Status'] ?? 0);
        if ($status === 0) {
            throw new WaiverForeverException($this->clean('Could not reach WaiverForever: ' . (string) ($res['Error'] ?? 'no response')), 0);
        }
        $data = json_decode((string) ($res['Body'] ?? ''), true);
        $retry = null;
        $ra = $res['Headers']['retry-after'] ?? null;
        if ($ra !== null && ctype_digit(trim((string) $ra))) {
            $retry = (int) trim((string) $ra);
        }
        if ($status < 200 || $status > 299) {
            $msg = is_array($data) && isset($data['msg']) && is_string($data['msg']) ? $data['msg'] : '';
            if ($status === 429) {
                $this->noteLimited($retry ?? 60);
            }
            if ($status === 403) {
                $text = 'WaiverForever rejected the API key (HTTP 403).';
            } else {
                $text = 'WaiverForever returned HTTP ' . $status . ($msg !== '' ? ': ' . $msg : '');
            }
            throw new WaiverForeverException($this->clean($text), $status, $retry);
        }
        if (!is_array($data)) {
            throw new WaiverForeverException('WaiverForever returned a response that is not JSON.', $status);
        }
        if (array_key_exists('result', $data) && $data['result'] === false) {
            // Callers that tolerate "not found" in a 200 body (waiverByTracking) look at 'result' themselves.
            if ($method === 'GET' && strpos($path, 'waiver/tracking/') === 0) {
                return $data;
            }
            $msg = isset($data['msg']) && is_string($data['msg']) ? $data['msg'] : '';
            throw new WaiverForeverException($this->clean('WaiverForever reported a failure' . ($msg !== '' ? ': ' . $msg : '.')), $status);
        }
        return $data;
    }

    private function clean(string $msg): string
    {
        if ($this->apiKey !== '') {
            $msg = str_replace($this->apiKey, '***', $msg);
        }
        return substr($msg, 0, 255);
    }

    private function bucket(): string
    {
        return hash('sha256', $this->apiKey);
    }

    private function throttle(): void
    {
        $now = time();
        $b = $this->bucket();
        $w = array_values(array_filter(self::$window[$b] ?? [], static fn (int $t): bool => $t > $now - self::LOCAL_WINDOW));
        if (count($w) >= self::LOCAL_LIMIT) {
            self::$window[$b] = $w;
            throw new WaiverForeverException('WaiverForever request limit reached; try again shortly.', 429, max(1, $w[0] + self::LOCAL_WINDOW - $now));
        }
        $w[] = $now;
        self::$window[$b] = $w;
    }

    /** A real 429: fill the local window so we stop sending until the provider's window clears. */
    private function noteLimited(int $seconds): void
    {
        $now = time();
        $seconds = max(1, min(self::LOCAL_WINDOW, $seconds));
        self::$window[$this->bucket()] = array_fill(0, self::LOCAL_LIMIT, $now - self::LOCAL_WINDOW + $seconds);
    }
}

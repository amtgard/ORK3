<?php

require_once __DIR__ . '/WaiverHttpTransport.php';

/**
 * Digital waivers: a SmartWaiver API failure. Messages are plain text and never
 * contain the API key.
 */
class SmartWaiverException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $httpStatus = 0,
        public readonly string $type = '',
        public readonly ?int $retryAfter = null
    ) {
        parent::__construct($message, $httpStatus);
    }
}

/**
 * Digital waivers: thin SmartWaiver v4 REST client (docs: api.smartwaiver.com/docs/v4).
 *
 * SmartWaiver allows 100 requests/minute per account (fixed window) and answers
 * 429 with a Retry-After header. This client keeps its own per-key window of
 * 90 requests/minute and, once full, refuses locally with a 429 exception
 * (retryAfter = seconds until the window clears) rather than sleeping. Callers
 * that can wait (the sweep) honour retryAfter.
 */
final class SmartWaiverClient
{
    public const DEFAULT_BASE_URL = 'https://api.smartwaiver.com';
    public const LOCAL_LIMIT = 90;
    public const LOCAL_WINDOW = 60;
    public const ID_PATTERN = '/^[A-Za-z0-9]{1,64}$/';
    public const EXTERNAL_ID_PATTERN = '/^[A-Za-z0-9_]{1,128}$/';

    /** @var array<string,list<int>> request timestamps per hashed key, for the local window */
    private static array $window = [];

    private string $baseUrl;

    public function __construct(private string $apiKey, private WaiverHttpTransport $transport, string $baseUrl = self::DEFAULT_BASE_URL)
    {
        if (!self::isAllowedBaseUrl($baseUrl)) {
            throw new InvalidArgumentException('The SmartWaiver API URL must be https on smartwaiver.com.');
        }
        $this->baseUrl = rtrim($baseUrl, '/');
    }

    /** https; host is smartwaiver.com or *.smartwaiver.com; no userinfo, port, path, query or fragment. */
    public static function isAllowedBaseUrl(string $url): bool
    {
        if (!self::isSmartWaiverUrl($url)) {
            return false;
        }
        $p = parse_url($url);
        $path = $p['path'] ?? '';
        return ($path === '' || $path === '/') && !isset($p['query']) && !isset($p['fragment']);
    }

    /** Same host rules for any URL we are about to hand to a player (open-redirect guard). */
    public static function isSmartWaiverUrl(string $url): bool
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
        return $host === 'smartwaiver.com' || (strlen($host) > 16 && substr($host, -16) === '.smartwaiver.com');
    }

    /** Tests: forget the local request window. */
    public static function resetThrottle(): void
    {
        self::$window = [];
    }

    /** @return list<array> */
    public function templates(bool $publishedOnly = true): array
    {
        $r = $this->call('GET', 'v4/templates', $publishedOnly ? ['published' => 'true'] : []);
        return $this->part($r, 'templates');
    }

    public function settings(): array
    {
        return $this->part($this->call('GET', 'v4/settings', []), 'settings');
    }

    /** @return array{uuid?:string,expiration?:int,url?:string} */
    public function prefill(string $templateId, array $body): array
    {
        $this->requireId($templateId, 'template id');
        $json = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return $this->part($this->call('POST', 'v4/templates/' . $templateId . '/prefill', [], $json === false ? '{}' : $json), 'prefill');
    }

    /**
     * @param array{templateId?:string,externalId?:string,fromDts?:string,limit?:int,offset?:int} $query
     * @return list<array>
     */
    public function waivers(array $query): array
    {
        $out = [];
        foreach ($query as $k => $v) {
            switch ($k) {
                case 'templateId':
                    $this->requireId((string) $v, 'template id');
                    $out[$k] = (string) $v;
                    break;
                case 'externalId':
                    if (!preg_match(self::EXTERNAL_ID_PATTERN, (string) $v)) {
                        throw new InvalidArgumentException('Invalid external id.');
                    }
                    $out[$k] = (string) $v;
                    break;
                case 'fromDts':
                    $out[$k] = (string) $v;
                    break;
                case 'limit':
                    $out[$k] = (string) max(1, min(300, (int) $v));
                    break;
                case 'offset':
                    $out[$k] = (string) max(0, (int) $v);
                    break;
                default:
                    throw new InvalidArgumentException('Unsupported waiver query parameter.');
            }
        }
        return $this->part($this->call('GET', 'v4/waivers', $out), 'waivers');
    }

    public function waiver(string $waiverId): array
    {
        $this->requireId($waiverId, 'waiver id');
        return $this->part($this->call('GET', 'v4/waivers/' . $waiverId, ['pdf' => 'false']), 'waiver');
    }

    private function requireId(string $id, string $what): void
    {
        if (!preg_match(self::ID_PATTERN, $id)) {
            throw new InvalidArgumentException('Invalid SmartWaiver ' . $what . '.');
        }
    }

    private function part(array $response, string $key): array
    {
        if (!isset($response[$key]) || !is_array($response[$key])) {
            throw new SmartWaiverException('SmartWaiver returned an unexpected response.', 200, 'invalid_response');
        }
        return $response[$key];
    }

    /** @param array<string,string> $query */
    private function call(string $method, string $path, array $query, ?string $body = null): array
    {
        $this->throttle();
        $url = $this->baseUrl . '/' . $path;
        if ($query) {
            $pairs = [];
            foreach ($query as $k => $v) {
                $pairs[] = rawurlencode((string) $k) . '=' . rawurlencode((string) $v);
            }
            $url .= '?' . implode('&', $pairs);
        }
        $headers = [
            'Authorization: Bearer ' . $this->apiKey,
            'Accept: application/json',
            'Content-Type: application/json',
        ];
        $res = $this->transport->request($method, $url, $headers, $body);
        $status = (int) ($res['Status'] ?? 0);
        if ($status === 0) {
            throw new SmartWaiverException($this->clean('Could not reach SmartWaiver: ' . (string) ($res['Error'] ?? 'no response')), 0, 'transport');
        }
        $data = json_decode((string) ($res['Body'] ?? ''), true);
        $retry = null;
        $ra = $res['Headers']['retry-after'] ?? null;
        if ($ra !== null && ctype_digit(trim((string) $ra))) {
            $retry = (int) trim((string) $ra);
        }
        if ($status < 200 || $status > 299) {
            $type = is_array($data) ? (string) ($data['type'] ?? '') : '';
            $msg = is_array($data) ? (string) ($data['message'] ?? '') : '';
            if ($status === 429) {
                $this->noteLimited($retry ?? 60);
            }
            throw new SmartWaiverException(
                $this->clean('SmartWaiver returned HTTP ' . $status . ($msg !== '' ? ': ' . $msg : '')),
                $status,
                $type !== '' ? $type : 'http_error',
                $retry
            );
        }
        if (!is_array($data)) {
            throw new SmartWaiverException('SmartWaiver returned a response that is not JSON.', $status, 'invalid_response');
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
            throw new SmartWaiverException('SmartWaiver request limit reached; try again shortly.', 429, 'rate_limited', max(1, $w[0] + self::LOCAL_WINDOW - $now));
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

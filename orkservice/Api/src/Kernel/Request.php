<?php

declare(strict_types=1);

namespace Ork\Api\Kernel;

final class Request
{
    /** @var array path params, cast and range-checked by the Router (F-04); never coerced again */
    public array $params = [];
    /** @var array validated input (F-05); policy refs query.<name> / body.<name> read these halves */
    public array $input = ['query' => [], 'body' => []];
    /** @var array|null matched entry of routes.v2.php 'ops' */
    public ?array $route = null;
    /** Set by KeyAuth/BearerAuth (F-17); read by Cors, RateLimit, ScopeCheck, PolicyCheck, Context. */
    public ?\Ork\Api\Auth\Principal $principal = null;
    /** Set by PolicyCheck when the request reaches it with a matched route (WriteAudit, G-07). */
    public bool $policyReached = false;
    /** Set by RateLimit once the limiter charged the request (UsageRecorder keeps the client label only then, H-13 F-2). */
    public bool $rateCharged = false;
    /** Parsed, unvalidated JSON body (BodyLimits, F-10); InputValidation validates it into $input['body']. */
    public mixed $body = null;
    /** Credential-like query names fromGlobals found; CredentialsInQuery throws the 400. */
    public array $queryCredentials = [];

    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query,
        public readonly array $headers,
        public readonly string $rawBody,
        public readonly array $files,
        public readonly string $clientIp,
        public readonly string $requestId,
        /**
         * Form fields of a multipart/form-data POST, as PHP parsed them into `$_POST` (W-00.1, P3-02); `[]` for
         * any other request. A PUT/PATCH multipart body is never parsed by PHP: it stays in `$rawBody`, and
         * `V2\Support\UploadReader` (through `Multipart`) is the only reader of either form.
         */
        public readonly array $form = []
    ) {
    }

    private const CREDENTIAL_QUERY_NAMES = ['token', 'Token', 'key', 'x-ork-key'];

    /**
     * The most of `php://input` ever read: one byte over `BodyCap::MAX_BYTES`, so an oversize body (chunked, or
     * with a lying Content-Length) is still refused with 413 by `BodyCap` without being held whole in memory.
     */
    public const RAW_BODY_READ_LIMIT = Middleware\BodyCap::MAX_BYTES + 1;

    /**
     * Builds the request from PHP globals. Never throws and never answers: credential-like
     * query names are only recorded in $queryCredentials (CredentialsInQuery answers 400).
     */
    public static function fromGlobals(): self
    {
        $server = $_SERVER;
        $query = is_array($_GET) ? $_GET : [];

        $headers = [];
        foreach ($server as $name => $value) {
            if (!is_string($name) || !is_scalar($value)) {
                continue;
            }
            if (strncmp($name, 'HTTP_', 5) === 0) {
                $headers[strtolower(str_replace('_', '-', substr($name, 5)))] = (string) $value;
            } elseif ($name === 'CONTENT_TYPE' || $name === 'CONTENT_LENGTH') {
                $headers[strtolower(str_replace('_', '-', $name))] = (string) $value;
            }
        }
        if (isset($server['HTTP_AUTHORIZATION']) && is_scalar($server['HTTP_AUTHORIZATION'])) {
            $headers['authorization'] = (string) $server['HTTP_AUTHORIZATION'];
        }

        $path = null;
        if (Env::isDevOrTest() && isset($query['_path']) && is_string($query['_path'])) {
            $path = $query['_path'];
        }
        if ($path === null) {
            $uri = isset($server['REQUEST_URI']) && is_string($server['REQUEST_URI']) ? $server['REQUEST_URI'] : '/';
            $qpos = strpos($uri, '?');
            $path = $qpos === false ? $uri : substr($uri, 0, $qpos);
            if ($path === '/api' || strncmp($path, '/api/', 5) === 0) {
                $path = substr($path, 4);
                if ($path === '') {
                    $path = '/';
                }
            }
        }

        $credentials = [];
        foreach (self::CREDENTIAL_QUERY_NAMES as $name) {
            if (array_key_exists($name, $query)) {
                $credentials[] = $name;
            }
        }

        $method = isset($server['REQUEST_METHOD']) && is_string($server['REQUEST_METHOD'])
            ? strtoupper($server['REQUEST_METHOD']) : 'GET';
        $raw = file_get_contents('php://input', false, null, 0, self::RAW_BODY_READ_LIMIT);
        $ip = isset($server['REMOTE_ADDR']) && is_string($server['REMOTE_ADDR']) ? $server['REMOTE_ADDR'] : '';

        $request = new self(
            $method,
            $path,
            $query,
            $headers,
            $raw === false ? '' : $raw,
            is_array($_FILES) ? $_FILES : [],
            $ip,
            self::newRequestId(),
            is_array($_POST) && Multipart::isFormData($headers['content-type'] ?? '') ? $_POST : []
        );
        $request->queryCredentials = $credentials;
        return $request;
    }

    /** 26-character Crockford base32 ULID (48-bit ms timestamp, 80 random bits). */
    public static function newRequestId(): string
    {
        $alphabet = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
        $ms = (int) floor(microtime(true) * 1000);
        $time = '';
        for ($i = 0; $i < 10; $i++) {
            $time = $alphabet[$ms & 31] . $time;
            $ms >>= 5;
        }
        $bytes = random_bytes(10);
        $bits = '';
        foreach (str_split($bytes) as $b) {
            $bits .= str_pad(decbin(ord($b)), 8, '0', STR_PAD_LEFT);
        }
        $rand = '';
        for ($i = 0; $i < 16; $i++) {
            $rand .= $alphabet[bindec(substr($bits, $i * 5, 5))];
        }
        return $time . $rand;
    }

    /**
     * The request path with capability tokens hidden: the value of a `link_token` path parameter, or (before the
     * route matched) the segment after `by-token`, becomes `{link_token}`. Every audit row, log line and
     * `links.self` that records the path uses this and never the raw `$path`.
     */
    public function redactedPath(): string
    {
        $path = $this->path;
        $token = $this->params['link_token'] ?? null;
        if (is_string($token) && $token !== '') {
            $path = str_replace([$token, rawurlencode($token)], '{link_token}', $path);
        }
        return preg_replace('#(/by-token/)[^/{][^/]*#', '$1{link_token}', $path) ?? $path;
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }
}

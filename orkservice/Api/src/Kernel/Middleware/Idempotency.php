<?php

declare(strict_types=1);

namespace Ork\Api\Kernel\Middleware;

use Ork\Api\Kernel\Env;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Middleware as MiddlewareContract;
use Ork\Api\Kernel\Multipart;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Response;
use Ork\Api\Kernel\SensitiveName;

/**
 * Idempotency (plan 3.10 position 17). Wraps CacheHeaders, Present and the handler, so
 * the response from $next is the final presented one; that is what is stored and replayed.
 *
 * Stored outcomes are the handler's own: 2xx, and a 409/410/422 Problem it raised. An unexpected failure (another
 * exception, a 5xx other than 503, or a process that died) may come after the write was made, so a retry gets 409
 * `idempotency_outcome_unknown` instead of writing again. Anything else (503, 429, streams) wrote nothing or has nothing
 * to replay: the record is deleted so the same key can retry.
 *
 * Nothing stored in `ork_api_idempotency` may serve as an offline oracle for a credential. The request hash
 * is an HMAC-SHA256 under ORK_API_IDEMPOTENCY_SECRET over a canonical body whose credential-named fields
 * (`SensitiveName::matches`) were first replaced by a keyed digest; a response or Problem body that carries a
 * credential (`SensitiveName::isCredential`, non-empty string value) is stored without its body, like an oversize
 * one (status, Location and ETag only), so a retry still replays instead of repeating the write. A survey respondent
 * write (route `audit => respondent`) is always stored that way (a refusal keeps only its bare problem:
 * type, title, status and code), and its record holds neither the player
 * nor the key nor the survey: it is stored under key id 0 and actor 0, with both folded into
 * the key (`respondentRecordKey`, an HMAC under the secret), and its `Location` is kept only as the part after the request
 * path, rebuilt from the path on replay (a replay always arrives on the same path). So the same player retrying with the same
 * key and app key still replays, two players or two keys never share a record, and nothing in the row joins to a player
 * (the key id would, through its owner). Only its exact time remains, until `bin/api-maintenance.php
 * --only=respondent-idempotency` (hourly) removes it: up to about an hour. Outside DEV/TEST an
 * empty, short or dev-default secret makes every keyed request answer 503 `unavailable` (logged once).
 */
final class Idempotency implements MiddlewareContract
{
    private const STORED_PROBLEMS = [409, 410, 422];

    /**
     * How long a survey respondent write's record is kept. The hourly maintenance step
     * (`bin/api-maintenance.php --only=respondent-idempotency`) deletes older ones.
     */
    public const RESPONDENT_RETENTION_SECONDS = 600;

    /**
     * Operations whose responses carry a credential: always run, never stored (plan 3.11). The
     * constructor list adds to this and cannot remove from it. Catalog section 2: POST /sessions
     * and POST /me/sessions/current/rotate (the key pages are not v2 REST operations); the key
     * names are reserved so a later key reveal/rotate/confirm operation fails closed.
     */
    public const NEVER_STORE = [
        'createSession',
        'rotateCurrentSession',
        'rotateSession',
        'createApiKey',
        'rotateApiKey',
        'confirmApiKey',
        'revealApiKey',
    ];

    /** Shortest secret accepted outside DEV/TEST (the plan 3.12 rule shared with the pepper and the cursor secret). */
    private const MIN_SECRET_BYTES = 32;

    /** Test seam, as Cursor's: when non-null, replaces the ORK_API_IDEMPOTENCY_SECRET constant. */
    private static ?string $secretOverride = null;
    private static bool $secretLogged = false;

    /** @var object|null ApiIdempotency or a fake with the same four methods */
    private ?object $store;

    /** @var \WeakMap<Request, array{0:string,1:string}>|null secret and hash per request */
    private ?\WeakMap $hashes = null;

    /** @var string[] */
    private array $neverStore;

    /**
     * @param object|null $store           null builds the real ApiIdempotency on first use
     * @param string[]    $neverStore      operation ids whose responses carry a credential
     *                                     added to NEVER_STORE
     */
    public function __construct(?object $store = null, array $neverStore = [])
    {
        $this->store = $store;
        $this->neverStore = array_values(array_unique(array_merge(self::NEVER_STORE, $neverStore)));
    }

    public function handle(Request $request, callable $next): Response
    {
        $route = $request->route;
        $mode = (string) ($route['idempotency'] ?? 'none');
        if ($route === null || $mode === 'none') {
            return $next($request);
        }
        $idemKey = $request->header('idempotency-key');
        if ($idemKey === null || $idemKey === '') {
            return $next($request); // Preconditions already refused a missing key on `required` routes
        }

        $requestHash = $this->requestHash($request); // 503 before anything is stored when the secret is unusable
        $operation = (string) ($route['id'] ?? '');
        $respondent = self::isRespondent($route);
        [$keyId, $actorId, $idemKey] = self::recordScope($request, $respondent, $idemKey);
        $store = $this->store ??= new \ApiIdempotency();

        $rec = $store->begin_request($keyId, $actorId, $operation, $idemKey, $requestHash);
        switch ($rec['state']) {
            case 'replay':
                return $this->replay($rec, $request);
            case 'mismatch':
                throw new Problem(
                    422,
                    ErrorCodes::IDEMPOTENCY_KEY_REUSE,
                    'Idempotency-Key reused',
                    'This Idempotency-Key was already used with a different request.'
                );
            case 'in_progress':
                throw new Problem(
                    409,
                    ErrorCodes::IDEMPOTENCY_IN_PROGRESS,
                    'Request in progress',
                    'A request with this Idempotency-Key is still being processed.',
                    [],
                    ['Retry-After' => '1']
                );
            case 'unknown':
                throw self::outcomeUnknown();
        }

        $id = (int) $rec['id'];
        try {
            $response = $next($request);
        } catch (Problem $p) {
            if (in_array($p->status, self::STORED_PROBLEMS, true) && !in_array($operation, $this->neverStore, true)) {
                $this->finish($store, $id, $p->status, $this->problemBody($p, $request->requestId), $p->headers, $respondent ? $request : null);
            } else {
                $this->unstored($store, $id, $p->status, $request, $operation, $respondent);
            }
            throw $p;
        } catch (\Throwable $e) {
            $this->unstored($store, $id, 500, $request, $operation, $respondent);
            throw $e;
        }

        $storable = $response->status >= 200 && $response->status < 300
            && $response->emit === null
            && !in_array($operation, $this->neverStore, true);
        if ($storable) {
            $this->finish($store, $id, $response->status, (string) ($response->body ?? ''), $response->headers, $respondent ? $request : null);
        } else {
            $this->unstored($store, $id, $response->status, $request, $operation, $respondent);
        }
        return $response;
    }

    /** Settles the record of an answer that is not itself stored: see the class docblock. */
    private function unstored(object $store, int $id, int $status, Request $request, string $operation, bool $respondent): void
    {
        if ($status < 500 || $status === 503 || in_array($operation, $this->neverStore, true)) {
            $this->abandon($store, $id);
            return;
        }
        $p = self::outcomeUnknown();
        $this->finish($store, $id, $p->status, $this->problemBody($p, $request->requestId), [], $respondent ? $request : null);
    }

    private static function outcomeUnknown(): Problem
    {
        return new Problem(
            409,
            ErrorCodes::IDEMPOTENCY_OUTCOME_UNKNOWN,
            ErrorCodes::TITLES[ErrorCodes::IDEMPOTENCY_OUTCOME_UNKNOWN],
            'The first request with this Idempotency-Key failed unexpectedly and may have been applied. Check the resource, then send a new key if it was not.'
        );
    }

    /**
     * The stored answer of a COMPLETED record for this request (same key id, actor, operation, Idempotency-Key and request
     * hash), or null. Called by `IdempotencyReplay` before the policy; everything else stays in `handle()`. Null too when
     * the route takes no key, the operation is never stored, the store cannot look a record up without claiming it (a
     * test fake), or the secret is unusable (`handle()` then answers 503 after the policy, as before).
     */
    public function completedReplay(Request $request): ?Response
    {
        $route = $request->route;
        if ($route === null || (string) ($route['idempotency'] ?? 'none') === 'none') {
            return null;
        }
        $idemKey = $request->header('idempotency-key');
        $operation = (string) ($route['id'] ?? '');
        if ($idemKey === null || $idemKey === '' || in_array($operation, $this->neverStore, true)) {
            return null;
        }
        $store = $this->store ??= new \ApiIdempotency();
        if (!method_exists($store, 'completed_request')) {
            return null;
        }
        try {
            $requestHash = $this->requestHash($request);
        } catch (Problem $e) {
            return null;
        }
        [$keyId, $actorId, $idemKey] = self::recordScope($request, self::isRespondent($route), $idemKey);
        $rec = $store->completed_request($keyId, $actorId, $operation, $idemKey, $requestHash);
        return $rec === null ? null : $this->replay($rec, $request);
    }

    /**
     * HMAC-SHA256 (hex, so it still fits `request_hash CHAR(64)`) under ORK_API_IDEMPOTENCY_SECRET over `hashInput()`.
     * Throws 503 `unavailable` when the secret is unusable (see `secret()`).
     */
    public function requestHash(Request $request): string
    {
        $secret = self::secret();
        $this->hashes ??= new \WeakMap(); // the replay check and the claim both need it, and an upload is hashed whole
        $memo = $this->hashes[$request] ?? null;
        if ($memo === null || $memo[0] !== $secret) {
            $memo = $this->hashes[$request] = [$secret, hash_hmac('sha256', self::canonicalInput($request, $secret), $secret)];
        }
        return $memo[1];
    }

    /**
     * The text `requestHash()` signs: method, matched path and the canonical body, every credential-named field's
     * value replaced by a keyed digest. Public so tests can prove no plaintext secret reaches the hash input.
     *
     * JSON: the validated body with sorted keys. Multipart: the sorted field names and values and
     * the sha256 of each file part's bytes, so the hash ignores the boundary, part order and the client's
     * filename and part type, and is the same whether PHP parsed a POST (`$form`/`$files`, `rawBody` is '') or
     * `Multipart` parses a PUT/PATCH body. A raw body `Multipart` refuses hashes as its keyed digest (the handler
     * refuses it anyway).
     */
    public function hashInput(Request $request): string
    {
        return self::canonicalInput($request, self::secret());
    }

    private static function canonicalInput(Request $request, string $secret): string
    {
        $contentType = strtolower((string) ($request->header('content-type') ?? ''));
        if (strncmp($contentType, 'multipart/', 10) === 0) {
            $body = self::multipartCanonical($request, $contentType, $secret);
        } else {
            $body = json_encode(
                self::canonical(self::redactRoute(self::redact($request->input['body'] ?? [], $secret), $request, $secret)),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION
            );
        }
        return $request->method . "\n" . $request->path . "\n" . $body;
    }

    /**
     * Replaces the value of every credential-named key (at any depth) with a keyed digest of it. The digest key is
     * derived from the secret and separate from the outer HMAC's; equal values still give equal digests, so a
     * reused Idempotency-Key with a different password is still a mismatch (422).
     */
    private static function redact(mixed $value, string $secret): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $out = [];
        foreach ($value as $k => $v) {
            $out[$k] = is_string($k) && SensitiveName::matches($k) ? self::fieldDigest($v, $secret) : self::redact($v, $secret);
        }
        return $out;
    }

    /**
     * The route's own `redact` list (`x-ork-redact`, lint OP-19): top-level body fields that carry a one-time secret
     * no name rule recognises (the IdP claim's `code` and `send_nonce`) get the same keyed digest, so the signed text never
     * holds them either.
     */
    private static function redactRoute(mixed $body, Request $request, string $secret): mixed
    {
        $names = (array) ($request->route['redact'] ?? []);
        if (!is_array($body) || $names === []) {
            return $body;
        }
        foreach ($names as $name) {
            if (is_string($name) && array_key_exists($name, $body) && !SensitiveName::matches($name)) { // matched names are digested already
                $body[$name] = self::fieldDigest($body[$name], $secret);
            }
        }
        return $body;
    }

    private static function fieldDigest(mixed $value, string $secret): string
    {
        // serialize(): binary-safe and type-exact (1 and "1" differ), like the canonical bodies
        return 'redacted:' . hash_hmac('sha256', serialize($value), hash_hmac('sha256', 'ork-api-idempotency-field', $secret, true));
    }

    /**
     * ORK_API_IDEMPOTENCY_SECRET. Outside DEV/TEST an empty value, one under 32 bytes or the development default is
     * refused (fail closed, plan 3.12): 503 `unavailable`, logged once per process. In DEV/TEST the dev default is
     * accepted; an empty value is refused everywhere.
     */
    private static function secret(): string
    {
        $secret = self::$secretOverride ?? (defined('ORK_API_IDEMPOTENCY_SECRET') ? (string) ORK_API_IDEMPOTENCY_SECRET : '');
        $isDev = defined('ORK_API_DEV_IDEMPOTENCY_SECRET') && hash_equals((string) ORK_API_DEV_IDEMPOTENCY_SECRET, $secret);
        $weak = $secret === '' || strlen($secret) < self::MIN_SECRET_BYTES || $isDev;
        if ($secret === '' || ($weak && !Env::isDevOrTest())) {
            if (!self::$secretLogged) {
                self::$secretLogged = true;
                error_log('ORK API: ORK_API_IDEMPOTENCY_SECRET is empty, shorter than 32 bytes or the development default; idempotent writes are refused.');
            }
            throw new Problem(503, ErrorCodes::UNAVAILABLE, 'Service unavailable', 'Idempotent writes are unavailable.');
        }
        return $secret;
    }

    private static function multipartCanonical(Request $request, string $contentType, string $secret): string
    {
        $fields = [];
        $files = [];
        if ($request->rawBody !== '') {
            try {
                $parts = Multipart::parse($contentType, $request->rawBody);
            } catch (Problem $e) {
                return 'raw:' . hash_hmac('sha256', $request->rawBody, $secret); // keyed: the raw bytes may hold a password
            }
            foreach ($parts as $part) {
                if (!$part['is_file']) { // a file part carries `filename` or `filename*` (Multipart)
                    $fields[$part['name']] = $part['body'];
                } else {
                    $files[$part['name']] = hash('sha256', $part['body']);
                }
            }
        } else {
            $fields = $request->form;
            foreach ($request->files as $name => $file) {
                $files[(string) $name] = self::uploadedFileDigest($file);
            }
        }
        ksort($files, SORT_STRING);
        // serialize(), not json_encode(): binary-safe, so field values that are not valid UTF-8 never collide
        return 'multipart:' . serialize(['fields' => self::canonical(self::redact($fields, $secret)), 'files' => $files]);
    }

    /** sha256 of one `$_FILES` entry's bytes (recursing into `name[]` arrays); the upload error code otherwise. */
    private static function uploadedFileDigest(mixed $file): mixed
    {
        if (!is_array($file)) {
            return 'invalid';
        }
        $tmp = $file['tmp_name'] ?? null;
        if (is_array($tmp)) {
            $out = [];
            foreach ($tmp as $i => $_) {
                $out[(string) $i] = self::uploadedFileDigest([
                    'tmp_name' => $tmp[$i],
                    'error' => is_array($file['error'] ?? null) ? ($file['error'][$i] ?? null) : null,
                ]);
            }
            ksort($out, SORT_STRING);
            return $out;
        }
        $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error !== UPLOAD_ERR_OK || !is_string($tmp) || $tmp === '' || !is_file($tmp)) {
            return 'error:' . $error;
        }
        $digest = hash_file('sha256', $tmp);
        return $digest === false ? 'error:unreadable' : $digest;
    }

    /** Sorts the keys of every associative array, recursively; lists keep their order. */
    private static function canonical(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $isList = $value === [] || array_keys($value) === range(0, count($value) - 1);
        $out = [];
        foreach ($value as $k => $v) {
            $out[$k] = self::canonical($v);
        }
        if (!$isList) {
            ksort($out, SORT_STRING);
        }
        return $out;
    }

    private function replay(array $rec, Request $request): Response
    {
        $status = (int) $rec['status'];
        $body = (string) $rec['body'];
        $headers = [];
        if ($body !== '') {
            $headers['Content-Type'] = $status >= 400 ? 'application/problem+json' : 'application/json; charset=utf-8';
        }
        foreach ((array) $rec['headers'] as $name => $value) {
            $value = (string) $value;
            if (strcasecmp((string) $name, 'Location') === 0 && str_starts_with($value, self::PATH_RELATIVE)) {
                $value = self::pathPrefix($request) . substr($value, strlen(self::PATH_RELATIVE)); // a respondent record
            }
            $headers[$name] = $value;
        }
        $headers['Idempotent-Replayed'] = 'true';
        if ($status >= 400) {
            $headers['Cache-Control'] = 'no-store'; // as the first answer's ErrorBoundary rendering said
        }
        if ($status >= 400 && $body !== '') {
            $problem = json_decode($body, true);
            if (is_array($problem) && !array_key_exists('request_id', $problem)) {
                // A bare respondent problem names the replaying request, as every problem does.
                $problem['request_id'] = $request->requestId;
                $body = json_encode($problem, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: $body;
            }
        }
        return new Response($status, $headers, $body === '' ? null : $body);
    }

    private function problemBody(Problem $p, string $requestId): string
    {
        return json_encode($p->toArray($requestId), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * The key id, actor and key a record is stored under. A respondent route's record names no player or key: key id 0, actor 0, and both folded into the key by `respondentRecordKey`.
     *
     * @return array{0:int,1:int,2:string}
     */
    private static function recordScope(Request $request, bool $respondent, string $idemKey): array
    {
        $keyId = $request->principal !== null ? $request->principal->keyId() : 0;
        $actorId = $request->principal !== null ? $request->principal->actorId : 0;
        return $respondent ? [0, 0, self::respondentRecordKey($keyId, $actorId, $idemKey)] : [$keyId, $actorId, $idemKey];
    }

    /** Marks a stored `Location` that is relative to the request path (respondent records). */
    private const PATH_RELATIVE = '~';

    /** The public path a `Location` of this request starts with: `/api` and the request path. */
    private static function pathPrefix(Request $request): string
    {
        return (str_starts_with($request->path, '/api/') ? '' : '/api') . rtrim($request->path, '/');
    }

    /**
     * The key a respondent record is stored under in place of the client's Idempotency-Key: an HMAC under
     * ORK_API_IDEMPOTENCY_SECRET over the key id, the actor and the Idempotency-Key, so the record stays per key and player
     * while its stored hash leads to neither without both the secret and the client's key. Throws 503 `unavailable` when the
     * secret is unusable. Public so tests can find a record.
     */
    public static function respondentRecordKey(int $keyId, int $actorId, string $idemKey): string
    {
        return 'respondent:' . hash_hmac('sha256', $keyId . "\n" . $actorId . "\n" . $idemKey, self::secret());
    }

    /** A survey respondent write (route `audit => respondent`). */
    private static function isRespondent(array $route): bool
    {
        return ($route['audit'] ?? null) === 'respondent';
    }

    /** $respondent: the request of a respondent route (its record keeps no survey id), or null. */
    private function finish(object $store, int $id, int $status, string $body, array $headers, ?Request $respondent = null): void
    {
        $keep = [];
        foreach ($headers as $name => $value) {
            if ($respondent !== null) {
                // Round 2 R-2: only the part of the Location after the request path, which names no survey; no ETag.
                $prefix = self::pathPrefix($respondent);
                if (strcasecmp((string) $name, 'Location') === 0 && str_starts_with((string) $value, $prefix)) {
                    $keep[(string) $name] = self::PATH_RELATIVE . substr((string) $value, strlen($prefix));
                }
                continue;
            }
            if (strcasecmp((string) $name, 'Location') === 0 || strcasecmp((string) $name, 'ETag') === 0) {
                $keep[(string) $name] = (string) $value;
            }
        }
        if ($respondent !== null) {
            // A respondent write keeps status and Location only: the body would date and describe a player's
            // answering. A refusal keeps its bare problem (type, title, status, code), which names nothing, so a
            // retrying client can still tell "already answered" from another conflict; never the detail, the field errors
            // (they name the survey's questions) or the request id.
            $body = $status >= 400 ? self::bareProblem($body) : '';
        } elseif (self::carriesCredential($body)) {
            $body = ''; // stored like an oversize body: status and headers only, so a retry still replays
        }
        try {
            $store->complete_request($id, $status, $body, $keep);
        } catch (\Throwable $e) {
            // The write stands. The record stays in progress, so a retry is refused rather than run again.
            error_log('ORK API idempotency: record ' . $id . ' could not be completed: ' . $e->getMessage());
        }
    }

    /** The type, title, status and code of a stored problem body, or '' when it is not one. */
    private static function bareProblem(string $body): string
    {
        $data = json_decode($body, true);
        if (!is_array($data) || !isset($data['type'], $data['code'])) {
            return '';
        }
        $bare = [];
        foreach (['type', 'title', 'status', 'code'] as $k) {
            if (array_key_exists($k, $data)) {
                $bare[$k] = $data[$k];
            }
        }
        return json_encode($bare, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
    }

    /** True when a JSON body has a credential-named key (`SensitiveName::isCredential`) with a non-empty string value. */
    private static function carriesCredential(string $body): bool
    {
        if ($body === '') {
            return false;
        }
        $data = json_decode($body, true);
        return is_array($data) && self::hasCredential($data, 0);
    }

    private static function hasCredential(array $data, int $depth): bool
    {
        foreach ($data as $k => $v) {
            if (is_string($k) && is_string($v) && $v !== '' && SensitiveName::isCredential($k)) {
                return true;
            }
            if (is_array($v) && ($depth >= 32 || self::hasCredential($v, $depth + 1))) {
                return true; // deeper than any v2 schema: treat as unsafe rather than store it
            }
        }
        return false;
    }

    private function abandon(object $store, int $id): void
    {
        try {
            $store->abandon_request($id);
        } catch (\Throwable $e) {
            // never mask the original outcome
        }
    }
}

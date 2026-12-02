<?php

declare(strict_types=1);

namespace Ork\Api\Kernel\Middleware;

use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Middleware as MiddlewareContract;
use Ork\Api\Kernel\Multipart;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Response;

/**
 * Idempotency (plan 3.10 position 17). Wraps CacheHeaders, Present and the handler, so
 * the response from $next is the final presented one; that is what is stored and replayed.
 *
 * Stored outcomes are the handler's own: 2xx, and a 409/410/422 Problem it raised. Anything
 * else (5xx, 429, other exceptions, streams) deletes the record so the same key can retry.
 */
final class Idempotency implements MiddlewareContract
{
    private const STORED_PROBLEMS = [409, 410, 422];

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

    /** @var object|null ApiIdempotency or a fake with the same four methods */
    private ?object $store;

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

        $operation = (string) ($route['id'] ?? '');
        $keyId = $request->principal !== null ? $request->principal->keyId() : 0;
        $actorId = $request->principal !== null ? $request->principal->actorId : 0;
        $store = $this->store ??= new \ApiIdempotency();

        $rec = $store->begin_request($keyId, $actorId, $operation, $idemKey, $this->requestHash($request));
        switch ($rec['state']) {
            case 'replay':
                return $this->replay($rec);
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
        }

        $id = (int) $rec['id'];
        try {
            $response = $next($request);
        } catch (Problem $p) {
            if (in_array($p->status, self::STORED_PROBLEMS, true) && !in_array($operation, $this->neverStore, true)) {
                $this->finish($store, $id, $p->status, $this->problemBody($p, $request->requestId), $p->headers);
            } else {
                $this->abandon($store, $id);
            }
            throw $p;
        } catch (\Throwable $e) {
            $this->abandon($store, $id);
            throw $e;
        }

        $storable = $response->status >= 200 && $response->status < 300
            && $response->emit === null
            && !in_array($operation, $this->neverStore, true);
        if ($storable) {
            $this->finish($store, $id, $response->status, (string) ($response->body ?? ''), $response->headers);
        } else {
            $this->abandon($store, $id);
        }
        return $response;
    }

    /**
     * SHA-256 over method, matched path and the canonical body.
     *
     * JSON: the validated body with sorted keys. Multipart (W-00.1, P3-02): the sorted field names and values and
     * the sha256 of each file part's bytes, so the hash ignores the boundary, part order and the client's
     * filename and part type, and is the same whether PHP parsed a POST (`$form`/`$files`, `rawBody` is '') or
     * `Multipart` parses a PUT/PATCH body. A raw body `Multipart` refuses hashes as its bytes (the handler
     * refuses it anyway).
     */
    public function requestHash(Request $request): string
    {
        $contentType = strtolower((string) ($request->header('content-type') ?? ''));
        if (strncmp($contentType, 'multipart/', 10) === 0) {
            $body = self::multipartCanonical($request, $contentType);
        } else {
            $body = json_encode(
                self::canonical($request->input['body'] ?? []),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION
            );
        }
        return hash('sha256', $request->method . "\n" . $request->path . "\n" . $body);
    }

    private static function multipartCanonical(Request $request, string $contentType): string
    {
        $fields = [];
        $files = [];
        if ($request->rawBody !== '') {
            try {
                $parts = Multipart::parse($contentType, $request->rawBody);
            } catch (Problem $e) {
                return 'raw:' . hash('sha256', $request->rawBody);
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
        return 'multipart:' . serialize(['fields' => self::canonical($fields), 'files' => $files]);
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

    private function replay(array $rec): Response
    {
        $status = (int) $rec['status'];
        $body = (string) $rec['body'];
        $headers = [];
        if ($body !== '') {
            $headers['Content-Type'] = $status >= 400 ? 'application/problem+json' : 'application/json; charset=utf-8';
        }
        foreach ((array) $rec['headers'] as $name => $value) {
            $headers[$name] = (string) $value;
        }
        $headers['Idempotent-Replayed'] = 'true';
        return new Response($status, $headers, $body === '' ? null : $body);
    }

    private function problemBody(Problem $p, string $requestId): string
    {
        return json_encode($p->toArray($requestId), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private function finish(object $store, int $id, int $status, string $body, array $headers): void
    {
        $keep = [];
        foreach ($headers as $name => $value) {
            if (strcasecmp((string) $name, 'Location') === 0 || strcasecmp((string) $name, 'ETag') === 0) {
                $keep[(string) $name] = (string) $value;
            }
        }
        try {
            $store->complete_request($id, $status, $body, $keep);
        } catch (\Throwable $e) {
            $this->abandon($store, $id);
        }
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

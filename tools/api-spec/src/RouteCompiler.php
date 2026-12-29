<?php

declare(strict_types=1);

namespace Ork\ApiSpec;

use Ork\Api\Kernel\RouteCases;

/**
 * Compiles the document's operations into the route table of plan 3.9 and the
 * v1 map. Pure: works on the decoded document (associative arrays) plus the
 * operationId => [class, method] map from the Scanner.
 *
 * Decisions the plan leaves to the compiler (documented in the F-16 report):
 * - Bodyless operations: `body => null`, `body_types => []`, `max_body` the
 *   default 65536. BodyLimits then answers any non-empty body with 415
 *   "does not accept a request body" (a body over 64 KiB is 413 first).
 * - `max_body` comes from `x-ork-max-body` (bytes), default 65536.
 * - A multipart-only body compiles to `body => null` (the form is not JSON;
 *   upload handlers validate their fields), with `body_types => ['multipart/form-data']`.
 * - A success response without content (204) compiles to
 *   `response => ['schema' => null, 'collection' => false]`.
 * - Dynamic regexes use the `D` modifier so `$` never matches before a trailing newline,
 *   and per method they are ordered most specific first (literal segments before
 *   parameter segments, then by path).
 * - `x-ork-audit: respondent` compiles to `audit => 'respondent'` (only when declared).
 * - `x-ork-redact` (a list of top-level body property names) compiles to `redact => [...]` (only when declared): the
 *   idempotency request hash digests those values.
 * - `x-ork-scope` and `x-ork-policy` are mandatory here (fail closed); the rest of
 *   the declaration rules are the linter's.
 */
final class RouteCompiler
{
    public const DEFAULT_MAX_BODY = 65536;

    /** Values of `x-ork-audit`: `respondent`, a survey respondent route, write or read (see WriteAudit, Idempotency, UsageRecorder; lint OP-18). */
    public const AUDIT_MODES = ['respondent'];

    private SchemaCompiler $schemas;
    private string $apiVersion;

    public function __construct(SchemaCompiler $schemas, string $apiVersion)
    {
        $this->schemas = $schemas;
        $this->apiVersion = $apiVersion;
    }

    /**
     * @param array $spec document as associative arrays
     * @param array<string, array{0: string, 1: string}> $handlers
     */
    public function compile(array $spec, array $handlers): array
    {
        $ops = [];
        foreach ($this->operations($spec) as [$path, $method, $op, $pathItem]) {
            $ops[] = $this->compileOperation($spec, $path, $method, $op, $pathItem, $handlers);
        }

        $static = [];
        $dynamic = [];
        $shapes = [];
        $ids = [];
        foreach ($ops as $i => $entry) {
            [$path, $method] = [$entry['_path'], $entry['_method']];
            $shape = $method . ' ' . preg_replace('/\{[^}]+\}/', '{}', $path);
            if (isset($shapes[$shape])) {
                throw new BuildError("$method $path collides with {$shapes[$shape]}");
            }
            $shapes[$shape] = "$method $path";
            if (isset($ids[$entry['id']])) {
                throw new BuildError("duplicate operationId {$entry['id']}");
            }
            $ids[$entry['id']] = true;
            if (strpos($path, '{') === false) {
                $static[$method . ' ' . $path] = $i;
            } else {
                $dynamic[$method][] = [$path, $entry['_regex'], $entry['_names'], $i];
            }
        }
        ksort($static, SORT_STRING);
        ksort($dynamic, SORT_STRING);
        foreach ($dynamic as $method => $list) {
            usort($list, [self::class, 'bySpecificity']);
            $dynamic[$method] = array_map(static fn (array $r): array => [$r[1], $r[2], $r[3]], $list);
        }
        foreach ($ops as $i => $entry) {
            unset($ops[$i]['_path'], $ops[$i]['_method'], $ops[$i]['_regex'], $ops[$i]['_names']);
        }

        return [
            'api_version' => $this->apiVersion,
            'static' => $static,
            'dynamic' => $dynamic,
            'ops' => $ops,
        ];
    }

    /**
     * `v1-map.json`: v1 `Class/Method` => sorted list of operation ids.
     *
     * @return array<string, list<string>>
     */
    public function v1Map(array $spec): array
    {
        $map = [];
        foreach ($this->operations($spec) as [$path, $method, $op]) {
            foreach ((array) ($op['x-ork-replaces'] ?? []) as $v1) {
                $map[(string) $v1][] = (string) $op['operationId'];
            }
        }
        foreach ($map as $k => $list) {
            $list = array_values(array_unique($list));
            sort($list, SORT_STRING);
            $map[$k] = $list;
        }
        ksort($map, SORT_STRING);
        return $map;
    }

    /** @return list<array{0: string, 1: string, 2: array, 3: array}> [path, METHOD, operation, path item], sorted */
    public function operations(array $spec): array
    {
        $paths = $spec['paths'] ?? [];
        $keys = array_map('strval', array_keys($paths));
        sort($keys, SORT_STRING);
        $out = [];
        foreach ($keys as $path) {
            $item = $paths[$path];
            foreach (Scanner::METHODS as $method) {
                if (isset($item[$method]) && is_array($item[$method])) {
                    $out[] = [$path, strtoupper($method), $item[$method], $item];
                }
            }
        }
        return $out;
    }

    private static function bySpecificity(array $a, array $b): int
    {
        $sa = explode('/', $a[0]);
        $sb = explode('/', $b[0]);
        $n = min(count($sa), count($sb));
        for ($i = 0; $i < $n; $i++) {
            $pa = strpos($sa[$i], '{') !== false;
            $pb = strpos($sb[$i], '{') !== false;
            if ($pa !== $pb) {
                return $pa ? 1 : -1;
            }
        }
        return count($sa) <=> count($sb) ?: strcmp($a[0], $b[0]);
    }

    private function compileOperation(array $spec, string $path, string $method, array $op, array $pathItem, array $handlers): array
    {
        $id = $op['operationId'] ?? null;
        $where = "$method $path";
        if (!is_string($id) || $id === '') {
            throw new BuildError("$where has no operationId");
        }
        $where .= " ($id)";
        if (!isset($handlers[$id])) {
            throw new BuildError("$where has no handler in the scan");
        }
        foreach (['x-ork-scope', 'x-ork-policy'] as $ext) {
            if (!array_key_exists($ext, $op)) {
                throw new BuildError("$where has no $ext (an undeclared rule never routes)");
            }
        }
        if (!RouteCases::is($op['x-ork-scope']) && (!is_string($op['x-ork-scope']) || $op['x-ork-scope'] === '')) {
            throw new BuildError("$where: x-ork-scope must be a string, or a rule by path parameter");
        }
        if (!is_array($op['x-ork-policy']) || $op['x-ork-policy'] === []) {
            throw new BuildError("$where: x-ork-policy must be an object");
        }

        [$params, $query, $names] = $this->parameters($spec, $path, $op, $pathItem, $where);
        [$body, $bodyTypes] = $this->requestBody($spec, $op, $where);

        $cost = $op['x-ork-cost'] ?? 1;
        $cache = $op['x-ork-cache'] ?? null;
        $idem = $op['x-ork-idempotent'] ?? 'none';
        $ifMatch = $op['x-ork-if-match'] ?? false;
        $maxBody = $op['x-ork-max-body'] ?? self::DEFAULT_MAX_BODY;
        $sunset = $op['x-ork-sunset'] ?? null;
        if (!is_int($cost)) {
            throw new BuildError("$where: x-ork-cost must be an integer");
        }
        if ($cache !== null && (!is_int($cache) || $cache < 0)) {
            throw new BuildError("$where: x-ork-cache must be a non-negative integer (seconds)");
        }
        if (!in_array($idem, ['none', 'optional', 'required'], true)) {
            throw new BuildError("$where: x-ork-idempotent must be optional or required");
        }
        if (!is_bool($ifMatch)) {
            throw new BuildError("$where: x-ork-if-match must be a boolean");
        }
        if (!is_int($maxBody) || $maxBody < 0) {
            throw new BuildError("$where: x-ork-max-body must be a non-negative integer (bytes)");
        }
        $personLevel = $op['x-ork-person-level'] ?? null;
        if ($personLevel !== null && !is_bool($personLevel)) {
            throw new BuildError("$where: x-ork-person-level must be a boolean");
        }
        if ($sunset !== null && !is_string($sunset)) {
            throw new BuildError("$where: x-ork-sunset must be a date string");
        }
        $audit = $op['x-ork-audit'] ?? null;
        if ($audit !== null && !in_array($audit, self::AUDIT_MODES, true)) {
            throw new BuildError("$where: x-ork-audit must be one of " . implode('|', self::AUDIT_MODES));
        }
        $redact = $op['x-ork-redact'] ?? null;
        if ($redact !== null && (!is_array($redact) || $redact === [] || !array_is_list($redact)
            || array_filter($redact, static fn ($n): bool => !is_string($n) || $n === '') !== [])) {
            throw new BuildError("$where: x-ork-redact must be a non-empty list of body property names");
        }

        $entry = [
            'id' => $id,
            'handler' => [$handlers[$id][0], $handlers[$id][1]],
            'scope' => $op['x-ork-scope'],
            'policy' => $op['x-ork-policy'],
            'cost' => $cost,
            'cache' => $cache,
            'idempotency' => $idem,
            'if_match' => $ifMatch,
            'max_body' => $maxBody,
            'body_types' => $bodyTypes,
            'params' => $params,
            'query' => $query,
            'body' => $body,
            'response' => $this->response($spec, $op, $where),
            'replaces' => array_values(array_map('strval', (array) ($op['x-ork-replaces'] ?? []))),
            'deprecated' => ($op['deprecated'] ?? false) === true,
            'sunset' => $sunset,
            '_path' => $path,
            '_method' => $method,
            '_regex' => $this->regex($path, $params),
            '_names' => $names,
        ];
        // Emitted only when declared (the linter, OP-13, requires it on every `key` route); the kernel treats a
        // `key` route without it as person-level (fail closed).
        if ($personLevel !== null) {
            $entry['person_level'] = $personLevel;
        }
        // `audit`: emitted only when declared. `respondent` marks a survey respondent write: the
        // kernel writes no `request.write` row for its success and keeps no idempotency body, so nothing time-stamps a
        // player's answering beside the day-stamped anonymous responses.
        if ($audit !== null) {
            $entry['audit'] = $audit;
        }
        // `redact`: emitted only when declared. Idempotency digests these top-level body values in the request hash,
        // like credential-named fields, for one-time secrets no name rule recognises (the IdP claim `code`, `send_nonce`).
        if ($redact !== null) {
            $entry['redact'] = array_values($redact);
        }
        // `successor` (3.9): the path of a deprecated route's replacement, from x-ork-successor (an operationId or
        // a path); emitted only when declared. The linter (OP-15) requires it on deprecated routes.
        if (isset($op['x-ork-successor'])) {
            $entry['successor'] = $this->successor($spec, $op['x-ork-successor'], $where);
        }
        return $entry;
    }

    private function successor(array $spec, mixed $target, string $where): string
    {
        if (!is_string($target) || $target === '') {
            throw new BuildError("$where: x-ork-successor must be an operationId or a path");
        }
        foreach ($this->operations($spec) as [$path, , $other]) {
            if ($path === $target || ($other['operationId'] ?? null) === $target) {
                return $path;
            }
        }
        throw new BuildError("$where: x-ork-successor '$target' is neither an operationId nor a path of this document");
    }

    /** @return array{0: array, 1: array, 2: list<string>} params node, query node, path param names in path order */
    private function parameters(array $spec, string $path, array $op, array $pathItem, string $where): array
    {
        $declared = [];
        foreach ([(array) ($pathItem['parameters'] ?? []), (array) ($op['parameters'] ?? [])] as $list) {
            foreach ($list as $p) {
                $p = $this->resolve($spec, $p, 'parameters', $where);
                $name = (string) ($p['name'] ?? '');
                $in = (string) ($p['in'] ?? '');
                if ($name === '' || $in === '') {
                    throw new BuildError("$where: parameter without name or in");
                }
                $declared[$in . ':' . $name] = $p; // operation-level overrides path-level
            }
        }

        preg_match_all('/\{([^}]+)\}/', $path, $m);
        $names = $m[1];
        $params = ['type' => 'object', 'nullable' => false, 'properties' => []];
        $query = ['type' => 'object', 'nullable' => false, 'properties' => []];
        $pathRequired = [];
        $queryRequired = [];
        foreach ($names as $name) {
            if (!isset($declared['path:' . $name])) {
                throw new BuildError("$where: path parameter {{$name}} is not declared");
            }
        }
        foreach ($declared as $key => $p) {
            $name = (string) $p['name'];
            if (!isset($p['schema']) || !is_array($p['schema'])) {
                throw new BuildError("$where: parameter $name has no schema");
            }
            switch ($p['in']) {
                case 'path':
                    if (!in_array($name, $names, true)) {
                        throw new BuildError("$where: path parameter $name is not in the path");
                    }
                    $params['properties'][$name] = $this->schemas->compile($p['schema'], "$where.path.$name");
                    $pathRequired[] = $name;
                    break;
                case 'query':
                    $query['properties'][$name] = $this->schemas->compile($p['schema'], "$where.query.$name");
                    if (($p['required'] ?? false) === true) {
                        $queryRequired[] = $name;
                    }
                    break;
                case 'header':
                    break; // Idempotency-Key, If-Match, ...: read by their middleware, not validated as input
                default:
                    throw new BuildError("$where: parameters in '{$p['in']}' are not supported");
            }
        }
        // Path params in path order; query params in declared order.
        $ordered = [];
        foreach ($names as $name) {
            $ordered[$name] = $params['properties'][$name];
        }
        $params['properties'] = $ordered;
        if ($pathRequired !== []) {
            $params['required'] = $names;
        }
        if ($queryRequired !== []) {
            $query['required'] = $queryRequired;
        }
        return [$params, $query, $names];
    }

    /** @return array{0: ?array, 1: list<string>} */
    private function requestBody(array $spec, array $op, string $where): array
    {
        if (!isset($op['requestBody'])) {
            return [null, []];
        }
        $rb = $this->resolve($spec, $op['requestBody'], 'requestBodies', $where);
        $content = (array) ($rb['content'] ?? []);
        $types = array_map('strval', array_keys($content));
        sort($types, SORT_STRING);
        if ($types === []) {
            throw new BuildError("$where: requestBody declares no media type");
        }
        $body = null;
        if (isset($content['application/json'])) {
            $schema = $content['application/json']['schema'] ?? null;
            if (!is_array($schema)) {
                throw new BuildError("$where: application/json request body has no schema");
            }
            $body = $this->schemas->compile($schema, "$where.body");
            if ($body['type'] !== 'object') {
                throw new BuildError("$where: a JSON request body must be an object");
            }
        }
        return [$body, $types];
    }

    private function response(array $spec, array $op, string $where): array
    {
        $codes = [];
        foreach (array_keys((array) ($op['responses'] ?? [])) as $code) {
            if (preg_match('/^2\d\d$/', (string) $code) === 1) {
                $codes[] = (int) $code;
            }
        }
        if ($codes === []) {
            throw new BuildError("$where declares no 2xx response");
        }
        sort($codes);
        $response = $this->resolve($spec, $op['responses'][$codes[0]], 'responses', $where);
        $content = (array) ($response['content'] ?? []);

        if (($op['x-ork-stream'] ?? false) === true) {
            $types = array_values(array_filter(array_map('strval', array_keys($content)), static fn (string $t): bool => $t !== 'application/json'));
            sort($types, SORT_STRING);
            if ($types === []) {
                throw new BuildError("$where: x-ork-stream operation declares no non-JSON media type");
            }
            return ['stream' => $types[0]];
        }
        if ($content === []) {
            return ['schema' => null, 'collection' => false];
        }
        // An operation with declared extra meta publishes allOf: [{$ref envelope}, {meta extension}].
        $schema = $content['application/json']['schema'] ?? [];
        $ref = $schema['$ref'] ?? ($schema['allOf'][0]['$ref'] ?? null);
        if (!is_string($ref) || preg_match('#^\#/components/schemas/([A-Za-z0-9]+)$#', $ref, $m) !== 1
            || preg_match(SchemaCompiler::ENVELOPE_PATTERN, $m[1], $e) !== 1) {
            throw new BuildError("$where: the {$codes[0]} JSON response must reference a <Name>Envelope or <Name>ListEnvelope schema");
        }
        $name = $e['name'];
        if (!$this->schemas->has($name)) {
            throw new BuildError("$where: envelope data schema '$name' does not exist");
        }
        $this->schemas->assertPresentable($this->schemas->compileNamed($name), "components.schemas.$name");
        $out = ['schema' => $name, 'collection' => ($e['list'] ?? '') === 'List'];
        $meta = array_map('strval', array_keys((array) ($op['x-ork-list-meta'] ?? [])));
        if ($meta !== []) {
            sort($meta, SORT_STRING);
            $out['meta'] = $meta; // the declared extra meta keys, emitted only when declared (Present enforces them in DEV/TEST)
        }
        return $out;
    }

    private function resolve(array $spec, mixed $obj, string $section, string $where): array
    {
        if (!is_array($obj)) {
            throw new BuildError("$where: malformed $section entry");
        }
        $seen = [];
        while (isset($obj['$ref'])) {
            $ref = (string) $obj['$ref'];
            if (preg_match('#^\#/components/' . $section . '/([A-Za-z0-9_.-]+)$#', $ref, $m) !== 1) {
                throw new BuildError("$where: unsupported \$ref $ref");
            }
            if (isset($seen[$ref])) {
                throw new BuildError("$where: \$ref cycle at $ref");
            }
            $seen[$ref] = true;
            $target = $spec['components'][$section][$m[1]] ?? null;
            if (!is_array($target)) {
                throw new BuildError("$where: \$ref $ref not found");
            }
            $obj = $target;
        }
        return $obj;
    }

    private function regex(string $path, array $params): string
    {
        $parts = preg_split('/(\{[^}]+\})/', $path, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        $re = '';
        foreach ($parts as $part) {
            if (preg_match('/^\{([^}]+)\}$/', $part, $m) === 1) {
                $re .= ($params['properties'][$m[1]]['type'] ?? 'string') === 'integer' ? '(\d+)' : '([^/]+)';
            } else {
                $re .= preg_quote($part, '#');
            }
        }
        return '#^' . $re . '$#D';
    }
}

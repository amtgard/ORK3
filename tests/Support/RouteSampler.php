<?php

declare(strict_types=1);

use Ork\Api\Kernel\RouteCases;
use Ork\Api\Kernel\Router;
use Ork\Api\Kernel\Validation\PatternSubset;
use Ork\Api\Kernel\Validation\SchemaValidator;

/**
 * Builds one syntactically valid request for any operation of the compiled route table
 * (`orkservice/Api/generated/routes.v2.php`), from the operation's own compiled path, query and body nodes
 * (reused by the other Phase 4 security suites). Data-driven: a route added to the table is sampled with no
 * change here, so a suite that loops over operationIds() covers it automatically.
 *
 * "Syntactically valid" means the request matches its route in the Router and passes InputValidation
 * (types, formats, patterns, lengths, bounds, enums, required, closed objects) and Preconditions (an
 * Idempotency-Key where the route takes one, If-Match `*` where it needs one). It says nothing about whether the ids
 * exist or the caller may act on them: ids come from the map you give, else the lowest value the schema allows (1).
 *
 * Usage:
 *
 *     $sampler = RouteSampler::fromGenerated(['player_id' => $p, 'kingdom_id' => $k]);
 *     foreach ($sampler->operationIds() as $op) {
 *         $s = $sampler->sample($op);                  // see sample() for the shape
 *         $r = $this->call($s['method'], $s['path'], RouteSampler::callOptions($s));   // ApiTestCase::call
 *     }
 *
 * Ids: a value in the id map is used wherever a path parameter, a query parameter or a body property (at any depth)
 * has that exact name, e.g. 'player_id', 'kingdom_id', 'event_id', 'link_token'. Only REQUIRED query parameters and
 * body properties are generated; optional ones are added only when the id map names them (query) or the caller
 * overrides them. Multipart-only routes (uploads) get no body: the sampler builds no files.
 *
 * Failure: sample() throws RouteSamplerFailure when it cannot build a valid request (an unknown operation, a
 * pattern no candidate value satisfies, a path that does not route back to its operation, or a value the validator
 * refuses). A suite must let that fail the test, never skip the route.
 */
final class RouteSampler
{
    /** The id used for any integer the id map does not name (the lowest valid id). */
    public const DEFAULT_ID = 1;

    /**
     * Candidate strings tried, in order, for a string node with a pattern (or when the format value fails). Add one
     * when a new request pattern appears that none of these satisfy: sample() then throws, naming the pattern.
     */
    private const STRING_CANDIDATES = [
        'sample',
        'sample-text',
        'ABCDEF123456',
        'ABCDEFGH12345678',
        'sample_link_token_0001',
        '#336699',
        '336699',
        'abc',
        'fa-star',
        'fab fa-facebook',
        'sample_field',
        '12:00',
        'https://example.com/',
        'route-sampler@example.com',
    ];

    private readonly Router $router;
    /** @var array<string,int> operation id => index in ops */
    private array $index = [];
    /** @var array<string,array> operation id => its route entry */
    private array $entries = [];
    /** @var array<int,array{0:string,1:string}> op index => [METHOD, template] */
    private array $templates = [];

    /**
     * @param array $routes the compiled table (keys static, dynamic, ops)
     * @param array<string,int|string> $ids parameter or property name => value, used wherever that name appears
     */
    public function __construct(private readonly array $routes, private readonly array $ids = [])
    {
        $this->router = new Router($routes);
        foreach ($routes['ops'] ?? [] as $i => $op) {
            foreach (self::perType($op) as $entry) {
                $this->index[$entry['id']] = (int) $i;
                $this->entries[$entry['id']] = $entry;
            }
        }
        foreach ($routes['static'] ?? [] as $key => $i) {
            [$method, $path] = explode(' ', (string) $key, 2);
            $this->templates[(int) $i] = [$method, $path];
        }
        foreach ($routes['dynamic'] ?? [] as $method => $entries) {
            foreach ($entries as [$regex, $names, $i]) {
                $this->templates[(int) $i] = [(string) $method, self::templateOf((string) $regex, $names)];
            }
        }
    }

    /** A sampler over the committed compiled table. */
    public static function fromGenerated(array $ids = []): self
    {
        return new self(require dirname(__DIR__, 2) . '/orkservice/Api/generated/routes.v2.php', $ids);
    }

    /** The compiled table this sampler reads. */
    public function routes(): array
    {
        return $this->routes;
    }

    /** @return list<string> every operation id, in table order */
    public function operationIds(): array
    {
        return array_keys($this->index);
    }

    /** The compiled route-table entry of an operation. */
    public function route(string $operationId): array
    {
        if (!isset($this->index[$operationId])) {
            throw new RouteSamplerFailure("unknown operation $operationId");
        }
        return $this->entries[$operationId];
    }

    /**
     * The entries to test for one compiled operation: itself, or, when its path names a type and an id (`{x_type}/{x_id}`),
     * one per type, with that type's own policy and scope where they depend on it (RouteCases). The entry's id is
     * `<operationId>@<type>` and its type parameter allows only that type, so a suite that loops over the ids tests
     * every type.
     *
     * @return list<array>
     */
    public static function perType(array $op): array
    {
        $props = $op['params']['properties'] ?? [];
        foreach ($props as $name => $node) {
            if (str_ends_with((string) $name, '_type') && isset($node['enum'], $props[substr((string) $name, 0, -5) . '_id'])) {
                $out = [];
                foreach ($node['enum'] as $type) {
                    $entry = RouteCases::resolve($op, [$name => $type]) ?? throw new RouteSamplerFailure("{$op['id']}: no rule for $type");
                    $entry['id'] .= "@$type";
                    $entry['params']['properties'][$name]['enum'] = [$type];
                    $out[] = $entry;
                }
                return $out;
            }
        }
        return [$op];
    }

    /** The fixture id a path parameter of a perType() entry stands for: `park_id` for `owner_id` where `owner_type` is `park`. */
    public static function idName(array $entry, string $name): string
    {
        $type = str_ends_with($name, '_id') ? $entry['params']['properties'][substr($name, 0, -3) . '_type']['enum'] ?? [] : [];
        return count($type) === 1 ? $type[0] . '_id' : $name;
    }

    /** Every compiled operation as perType() expands it. @return list<array> */
    public static function expand(array $routes): array
    {
        return array_merge(...array_map(self::perType(...), $routes['ops']));
    }

    /** The id map with each `{x_id}` of the path set to the id of the entity its `{x_type}` names. */
    private static function typedIds(array $route, array $ids): array
    {
        foreach (array_keys($route['params']['properties'] ?? []) as $name) {
            $entity = self::idName($route, (string) $name);
            if ($entity !== $name && isset($ids[$entity])) {
                $ids[$name] = $ids[$entity];
            }
        }
        return $ids;
    }

    /** @return array{0:string,1:string} [METHOD, path template with {name} placeholders] */
    public function template(string $operationId): array
    {
        $this->route($operationId);
        return $this->templates[$this->index[$operationId]] ?? throw new RouteSamplerFailure("$operationId has no path in the route table");
    }

    /**
     * One valid request for the operation.
     *
     * $overrides (all optional):
     *   ids     array  merged over the constructor's id map for this call
     *   path    array  path parameter values (win over ids)
     *   query   array  merged over the generated query; a null value removes the parameter
     *   body    array  merged over the generated body's top level; a null value removes the property
     *   headers array  merged over the generated headers (lower-case names)
     *
     * @return array{
     *   operation_id:string, method:string, template:string, path:string,
     *   params:array, query:array<string,string>, body:?array, raw_body:string,
     *   headers:array<string,string>, multipart:bool, route:array
     * }
     *   params are the typed path parameters, query the query string as the client sends it (strings), body the
     *   decoded JSON body (null when the route takes none), raw_body its encoding, headers what the route needs
     *   (Content-Type, Idempotency-Key, If-Match), multipart true for an upload-only route.
     * @throws RouteSamplerFailure
     */
    public function sample(string $operationId, array $overrides = []): array
    {
        $route = $this->route($operationId);
        [$method, $template] = $this->template($operationId);
        $ids = self::typedIds($route, ($overrides['ids'] ?? []) + $this->ids);

        $params = [];
        foreach ($route['params']['properties'] ?? [] as $name => $node) {
            $params[$name] = array_key_exists($name, $overrides['path'] ?? [])
                ? $overrides['path'][$name]
                : $this->value($node, (string) $name, "$operationId:path.$name", $ids);
        }
        $path = preg_replace_callback('/\{([A-Za-z0-9_]+)\}/', static function (array $m) use ($params, $operationId): string {
            if (!array_key_exists($m[1], $params)) {
                throw new RouteSamplerFailure("$operationId: path parameter {$m[1]} has no schema");
            }
            return rawurlencode((string) $params[$m[1]]);
        }, $template);

        $query = [];
        $qNode = $route['query'] ?? [];
        $required = $qNode['required'] ?? [];
        foreach ($qNode['properties'] ?? [] as $name => $node) {
            $name = (string) $name;
            if (in_array($name, $required, true) || array_key_exists($name, $ids)) {
                $query[$name] = $this->value($node, $name, "$operationId:query.$name", $ids);
            }
        }
        foreach ($overrides['query'] ?? [] as $name => $v) {
            if ($v === null) {
                unset($query[$name]);
            } else {
                $query[$name] = $v;
            }
        }
        $query = array_map(self::queryString(...), $query);

        $headers = [];
        $body = null;
        $raw = '';
        $types = array_map('strtolower', (array) ($route['body_types'] ?? []));
        $json = in_array('application/json', $types, true) && is_array($route['body'] ?? null);
        if ($json) {
            $body = $this->value($route['body'], '', "$operationId:body", $ids);
            foreach ($overrides['body'] ?? [] as $name => $v) {
                if ($v === null) {
                    unset($body[$name]);
                } else {
                    $body[$name] = $v;
                }
            }
            $raw = $body === [] ? '{}' : json_encode($body, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $headers['content-type'] = 'application/json';
        }
        $idem = (string) ($route['idempotency'] ?? 'none');
        if ($idem === 'required' || $idem === 'optional') {
            $headers['idempotency-key'] = 'sampler-' . bin2hex(random_bytes(8));
        }
        if (!empty($route['if_match'])) {
            $headers['if-match'] = '*';
        }
        foreach ($overrides['headers'] ?? [] as $name => $v) {
            $headers[strtolower((string) $name)] = (string) $v;
        }

        $sample = [
            'operation_id' => $operationId,
            'method' => $method,
            'template' => $template,
            'path' => $path,
            'params' => $params,
            'query' => $query,
            'body' => $body,
            'raw_body' => $raw,
            'headers' => $headers,
            'multipart' => !$json && in_array('multipart/form-data', $types, true),
            'route' => $route,
        ];
        $this->verify($sample);
        return $sample;
    }

    /**
     * Options for ApiTestCase::call() that send the sample as is: query, headers and the raw body. Merge your
     * credentials over it (key, headers['authorization'], ip).
     */
    public static function callOptions(array $sample): array
    {
        $opts = ['query' => $sample['query'], 'headers' => $sample['headers']];
        if ($sample['raw_body'] !== '') {
            $opts['body'] = $sample['raw_body'];
        }
        return $opts;
    }

    /**
     * A valid value for one compiled schema node. $name is the parameter or property name (looked up in $ids);
     * $field names the place in failure messages.
     *
     * @throws RouteSamplerFailure
     */
    public function value(array $node, string $name, string $field, array $ids = []): mixed
    {
        $ids += $this->ids;
        if (array_key_exists('const', $node)) {
            return $node['const'];
        }
        if ($name !== '' && array_key_exists($name, $ids) && !isset($node['properties'])) {
            return $ids[$name];
        }
        if (isset($node['enum']) && is_array($node['enum']) && $node['enum'] !== []) {
            foreach ($node['enum'] as $v) {
                if ($v !== null) {
                    return $v;
                }
            }
        }
        $type = $node['type'] ?? (isset($node['properties']) ? 'object' : 'string');
        switch ($type) {
            case 'integer':
            case 'number':
                return self::clamp(self::DEFAULT_ID, $node);
            case 'boolean':
                return false;
            case 'array':
                return $this->arrayValue($node, $name, $field, $ids);
            case 'object':
                $out = [];
                foreach ($node['required'] ?? [] as $prop) {
                    $sub = $node['properties'][$prop] ?? null;
                    if (!is_array($sub)) {
                        throw new RouteSamplerFailure("$field: required property $prop has no schema");
                    }
                    $out[$prop] = $this->value($sub, (string) $prop, "$field.$prop", $ids);
                }
                // optional properties the id map names (a body's player_id, kingdom_id ...)
                foreach ($node['properties'] ?? [] as $prop => $sub) {
                    if (!array_key_exists($prop, $out) && array_key_exists($prop, $ids) && is_array($sub) && !isset($sub['properties'])) {
                        $out[$prop] = $ids[$prop];
                    }
                }
                return $out;
            case 'string':
                return $this->stringValue($node, $field);
        }
        throw new RouteSamplerFailure("$field: unsupported type " . json_encode($type));
    }

    private function arrayValue(array $node, string $name, string $field, array $ids): array
    {
        $min = max(0, (int) ($node['minItems'] ?? 0));
        $items = $node['items'] ?? null;
        if ($min === 0 || !is_array($items)) {
            return [];
        }
        $out = [];
        $enum = isset($items['enum']) && is_array($items['enum']) ? array_values(array_filter($items['enum'], static fn ($v) => $v !== null)) : null;
        for ($i = 0; $i < $min; $i++) {
            if ($enum !== null) {
                $out[] = $enum[$i % count($enum)];
                continue;
            }
            $v = $this->value($items, '', $field . '[' . $i . ']', $ids);
            if (!empty($node['uniqueItems']) && $i > 0) {
                if (is_int($v) || is_float($v)) {
                    $v = self::clamp(self::DEFAULT_ID + $i, $items);
                } elseif (is_string($v)) {
                    $v = $this->stringValue($items, $field . '[' . $i . ']', (string) $i);
                }
            }
            $out[] = $v;
        }
        return $out;
    }

    private function stringValue(array $node, string $field, string $suffix = ''): string
    {
        $candidates = [];
        $today = gmdate('Y-m-d');
        $byFormat = match ($node['format'] ?? null) {
            'date' => $today,
            'date-time' => $today . 'T12:00:00Z',
            'local-date-time' => $today . 'T12:00:00',
            'time' => '12:00',
            'email' => 'route-sampler' . $suffix . '@example.com',
            'uri' => 'https://example.com/' . $suffix,
            default => null,
        };
        if ($byFormat !== null) {
            $candidates[] = $byFormat;
        }
        foreach (self::STRING_CANDIDATES as $c) {
            $candidates[] = $suffix === '' ? $c : $c . $suffix;
            $candidates[] = $c;
        }
        $candidates[] = $today;
        $min = (int) ($node['minLength'] ?? 0);
        $max = isset($node['maxLength']) ? (int) $node['maxLength'] : null;
        $validator = new SchemaValidator();
        foreach ($candidates as $c) {
            if (strlen($c) < $min) {
                $c = str_pad($c, $min, 'x');
            }
            if ($max !== null && strlen($c) > $max) {
                $c = substr($c, 0, $max);
            }
            if (isset($node['pattern']) && !PatternSubset::matches((string) $node['pattern'], $c)) {
                continue;
            }
            [, $errors] = $validator->validateValue($c, $node, $field);
            if ($errors === []) {
                return $c;
            }
        }
        throw new RouteSamplerFailure("$field: no candidate string satisfies " . json_encode(array_intersect_key($node, array_flip(['format', 'pattern', 'minLength', 'maxLength']))) . ' (add one to RouteSampler::STRING_CANDIDATES)');
    }

    private static function clamp(int|float $v, array $node): int|float
    {
        if (isset($node['minimum']) && $v < $node['minimum']) {
            $v = $node['minimum'];
        }
        if (isset($node['maximum']) && $v > $node['maximum']) {
            $v = $node['maximum'];
        }
        return ($node['type'] ?? 'integer') === 'integer' ? (int) $v : $v;
    }

    private static function queryString(mixed $v): string
    {
        if (is_bool($v)) {
            return $v ? 'true' : 'false';
        }
        if (is_array($v)) {
            return implode(',', array_map(self::queryString(...), $v));
        }
        return (string) $v;
    }

    /** `#^/v2/parks/(\d+)/days$#D` with names [park_id] -> `/v2/parks/{park_id}/days`. */
    private static function templateOf(string $regex, array $names): string
    {
        if (preg_match('/^#\^(.*)\$#D?$/s', $regex, $m) !== 1) {
            throw new RouteSamplerFailure("unreadable route pattern $regex");
        }
        $i = 0;
        $body = preg_replace_callback('/(?<!\\\\)\((?:[^()\\\\]|\\\\.)*\)/', static function () use (&$i, $names, $regex): string {
            $name = $names[$i++] ?? throw new RouteSamplerFailure("route pattern $regex has more groups than names");
            return "\x00" . $name . "\x01";
        }, $m[1]);
        $plain = preg_replace('/\\\\(.)/s', '$1', (string) $body);
        return str_replace(["\x00", "\x01"], ['{', '}'], (string) $plain);
    }

    /** The sample routes back to its own operation and passes the kernel's validator and header checks. */
    private function verify(array $s): void
    {
        $op = $s['operation_id'];
        try {
            [$matched, $typed] = $this->router->match($s['method'], $s['path']);
        } catch (\Throwable $e) {
            throw new RouteSamplerFailure("$op: {$s['method']} {$s['path']} does not route (" . $e->getMessage() . ')');
        }
        if (($matched['id'] ?? null) !== strstr($op . '@', '@', true)) {
            throw new RouteSamplerFailure("$op: {$s['method']} {$s['path']} routes to " . ($matched['id'] ?? '?'));
        }
        $v = new SchemaValidator();
        $route = $s['route'];
        $errors = [];
        if (is_array($route['params'] ?? null)) {
            array_push($errors, ...$v->validateParams($typed, $route['params']));
        }
        if (is_array($route['query'] ?? null)) {
            array_push($errors, ...$v->validateQuery($s['query'], $route['query'])[1]);
        }
        if (is_array($route['body'] ?? null) && $s['raw_body'] !== '') {
            array_push($errors, ...$v->validateBody(json_decode($s['raw_body'], true), $route['body'])[1]);
        }
        if ($errors !== []) {
            throw new RouteSamplerFailure("$op: sampled request is invalid: " . json_encode($errors));
        }
    }
}

/** RouteSampler could not build a valid request for an operation; a suite fails on it, never skips the route. */
final class RouteSamplerFailure extends RuntimeException
{
}

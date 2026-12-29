<?php

declare(strict_types=1);

use Ork\Api\Kernel\Validation\PatternSubset;
use Ork\Api\Kernel\Validation\SchemaValidator;

/**
 * Validates a response body (or an example) against the PUBLISHED OpenAPI document
 * (`orkservice/Api/spec/openapi.v2.json`), not against the compiled tables, so it catches drift between what the
 * document promises and what the server sends.
 *
 * Scope: the OpenAPI 3.1 subset the build emits (`$ref` into components, `allOf`, `type` as string or list with
 * `null`, `enum`, `const`, `format`, `pattern`, bounds, `required`, `properties`, `additionalProperties`, `items`).
 * Leaf checks (types, formats, bounds, patterns) are delegated to the kernel's SchemaValidator, so the document is held
 * to the same rules the server applies to requests. Strict mode is the kernel's closed-object rule: an object that
 * declares `properties` refuses any other key (unless `additionalProperties` is a schema); an object with no
 * `properties` is free-form.
 *
 * `oneOf` (exactly one branch) and `anyOf` (at least one) are checked by trying each branch.
 * `allOf` is flattened first (properties merged recursively, `required` united), so the list envelope plus an
 * `x-ork-list-meta` extension validates as one schema, and a key declared by either half is allowed.
 *
 * Errors are strings `path: message`; an empty list means valid. A schema keyword outside the subset throws
 * LogicException so the validator can never silently pass what it cannot check.
 */
final class OpenApiResponseValidator
{
    private const SUPPORTED = [
        '$ref', 'allOf', 'type', 'enum', 'const', 'format', 'pattern', 'minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum',
        'minLength', 'maxLength', 'minItems', 'maxItems', 'uniqueItems', 'items', 'properties', 'required', 'additionalProperties',
        'default', 'nullable', 'oneOf', 'anyOf',
    ];
    /** Annotation keywords and ORK extensions: never constraints. */
    private const IGNORED = ['description', 'title', 'summary', 'example', 'examples', 'deprecated', 'readOnly', 'writeOnly', 'externalDocs', '$comment', 'xml'];

    private readonly SchemaValidator $leaf;
    /** @var array<string,string> operation id => "METHOD /path" */
    private array $ops = [];

    public function __construct(private readonly array $doc)
    {
        $this->leaf = new SchemaValidator();
        foreach ($doc['paths'] ?? [] as $path => $item) {
            foreach ($item as $method => $op) {
                if (is_array($op) && isset($op['operationId'])) {
                    $this->ops[(string) $op['operationId']] = strtoupper((string) $method) . ' ' . $path;
                }
            }
        }
    }

    public static function fromFile(?string $file = null): self
    {
        $file ??= dirname(__DIR__, 2) . '/orkservice/Api/spec/openapi.v2.json';
        return new self(json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR));
    }

    public function document(): array
    {
        return $this->doc;
    }

    /** @return list<string> */
    public function operationIds(): array
    {
        return array_keys($this->ops);
    }

    public function operation(string $operationId): array
    {
        $operationId = strtok($operationId, '@'); // "<op>@<type>" (RouteSampler::perType) documents the same responses
        [$method, $path] = explode(' ', $this->ops[$operationId] ?? throw new LogicException("unknown operation $operationId"), 2);
        return $this->doc['paths'][$path][strtolower($method)];
    }

    /** The response object an operation documents for $status (shared `$ref` resolved), or null. */
    public function response(string $operationId, int $status): ?array
    {
        $responses = $this->operation($operationId)['responses'] ?? [];
        $r = $responses[(string) $status] ?? null;
        return $r === null ? null : $this->resolve($r);
    }

    /** @return list<int> */
    public function documentedStatuses(string $operationId): array
    {
        return array_map('intval', array_keys($this->operation($operationId)['responses'] ?? []));
    }

    /**
     * One response of an operation: the status is documented, the content type is one of the documented media types,
     * and the decoded body satisfies that media type's schema. A 204 (or any response with no `content`) must have a
     * null body.
     *
     * @return list<string>
     */
    public function validateResponse(string $operationId, int $status, string $contentType, mixed $body): array
    {
        $response = $this->response($operationId, $status);
        if ($response === null) {
            return ["status $status is not documented (documented: " . implode(', ', $this->documentedStatuses($operationId)) . ')'];
        }
        return $this->validateAgainst($response, $status, $contentType, $body);
    }

    /** Like validateResponse, for a shared `components/responses/<name>` instead of one operation's. @return list<string> */
    public function validateSharedResponse(string $name, int $status, string $contentType, mixed $body): array
    {
        $response = $this->doc['components']['responses'][$name] ?? throw new LogicException("unknown shared response $name");
        return $this->validateAgainst($response, $status, $contentType, $body);
    }

    /** @return list<string> */
    private function validateAgainst(array $response, int $status, string $contentType, mixed $body): array
    {
        $media = $response['content'] ?? [];
        if ($media === []) {
            return $body === null || $body === '' ? [] : ["$status: the response documents no body but one was sent"];
        }
        $type = strtolower(trim(explode(';', $contentType)[0]));
        if (!isset($media[$type])) {
            return ["$status: content type '$type' is not documented (documented: " . implode(', ', array_keys($media)) . ')'];
        }
        $schema = $media[$type]['schema'] ?? null;
        if (!is_array($schema)) {
            return [];
        }
        return $this->validate($body, $schema, 'body');
    }

    /**
     * How the body of a documented response is compared: a media type whose schema is a plain `string` (CSV, ICS, text,
     * the spec document itself) takes the raw text; everything else is decoded JSON.
     */
    public function bodyFor(string $operationId, int $status, string $rawBody): mixed
    {
        $media = $this->response($operationId, $status)['content'] ?? [];
        foreach ($media as $m) {
            $schema = isset($m['schema']) ? $this->flatten($m['schema']) : [];
            if (($schema['type'] ?? null) === 'string') {
                return $rawBody;
            }
        }
        return $rawBody === '' ? null : json_decode($rawBody, true);
    }

    /** @return list<string> */
    public function validate(mixed $value, array $schema, string $path = 'value'): array
    {
        $errors = [];
        $this->check($value, $schema, $path, $errors);
        return $errors;
    }

    /** `#/components/...` reference to its target (recursively when a reference points at a reference). */
    public function resolve(array $node): array
    {
        $guard = 0;
        while (isset($node['$ref'])) {
            if (++$guard > 20) {
                throw new LogicException('$ref chain too deep at ' . $node['$ref']);
            }
            $ref = (string) $node['$ref'];
            if (!str_starts_with($ref, '#/')) {
                throw new LogicException("external \$ref $ref");
            }
            $target = $this->doc;
            foreach (explode('/', substr($ref, 2)) as $part) {
                $part = str_replace(['~1', '~0'], ['/', '~'], $part);
                if (!is_array($target) || !array_key_exists($part, $target)) {
                    throw new LogicException("dangling \$ref $ref");
                }
                $target = $target[$part];
            }
            $siblings = array_diff_key($node, ['$ref' => 1]);
            $node = $siblings === [] ? $target : $siblings + $target;
        }
        return $node;
    }

    /** The schema with every `$ref` at its root resolved and every `allOf` merged into one. */
    public function flatten(array $schema): array
    {
        $schema = $this->resolve($schema);
        if (!isset($schema['allOf'])) {
            return $schema;
        }
        $parts = $schema['allOf'];
        unset($schema['allOf']);
        $merged = $schema;
        foreach ($parts as $part) {
            $merged = $this->merge($merged, $this->flatten($part));
        }
        return $merged;
    }

    private function merge(array $a, array $b): array
    {
        foreach ($b as $key => $v) {
            if (!array_key_exists($key, $a)) {
                $a[$key] = $v;
            } elseif ($key === 'properties') {
                foreach ($v as $name => $prop) {
                    $a['properties'][$name] = isset($a['properties'][$name])
                        ? $this->merge($this->flatten($a['properties'][$name]), $this->flatten($prop))
                        : $prop;
                }
            } elseif ($key === 'required') {
                $a['required'] = array_values(array_unique(array_merge($a['required'], $v)));
            }
            // other keywords: the first one wins; the build never gives two halves conflicting constraints
        }
        return $a;
    }

    private function check(mixed $v, array $schema, string $path, array &$errors): void
    {
        $s = $this->flatten($schema);
        foreach (array_keys($s) as $k) {
            if (!in_array($k, self::SUPPORTED, true) && !in_array($k, self::IGNORED, true) && !str_starts_with((string) $k, 'x-')) {
                throw new LogicException("$path: schema keyword '$k' is outside the validator's subset");
            }
        }
        foreach (['oneOf', 'anyOf'] as $kw) {
            if (!isset($s[$kw])) {
                continue;
            }
            $hits = 0;
            foreach ($s[$kw] as $branch) {
                $sub = [];
                $this->check($v, $branch, $path, $sub);
                $hits += $sub === [] ? 1 : 0;
            }
            if ($kw === 'oneOf' ? $hits !== 1 : $hits < 1) {
                $errors[] = "$path: matches $hits of the " . count($s[$kw]) . " $kw branches";
                return;
            }
            unset($s[$kw]);
        }
        $types = isset($s['type']) ? (array) $s['type'] : [];
        $nullable = in_array('null', $types, true) || !empty($s['nullable']);
        $nullOnly = $types === ['null'];
        $types = array_values(array_diff($types, ['null']));
        if ($nullOnly && $v !== null) {
            $errors[] = "$path: expected null, got " . get_debug_type($v);
            return;
        }
        if ($v === null) {
            if (!$nullable && $types !== []) {
                $errors[] = "$path: null is not allowed (type " . implode('|', $types) . ')';
            }
            return;
        }
        if ($types === [] && isset($s['properties'])) {
            $types = ['object'];
        }
        $node = ['nullable' => false];
        $matched = null;
        foreach ($types as $t) {
            [, $e] = $this->leaf->validateValue($v, ['type' => $t, 'nullable' => false], $path);
            if ($e === []) {
                $matched = $t;
                break;
            }
        }
        if ($types !== [] && $matched === null) {
            $errors[] = "$path: expected " . implode('|', $types) . ', got ' . get_debug_type($v);
            return;
        }
        $node += array_intersect_key($s, array_flip(['enum', 'const', 'format', 'pattern', 'minimum', 'maximum', 'minLength', 'maxLength']));
        if ($matched !== null) {
            $node['type'] = $matched;
        }
        if (isset($node['format']) && !in_array($node['format'], SchemaValidator::FORMATS, true)) {
            unset($node['format']); // a format the kernel does not know is an annotation here
        }
        if (isset($node['pattern']) && !PatternSubset::isSubset($node['pattern'])) {
            unset($node['pattern']);
        }
        if (array_key_exists('exclusiveMinimum', $s) && is_numeric($v) && $v <= $s['exclusiveMinimum']) {
            $errors[] = "$path: must be greater than {$s['exclusiveMinimum']}";
        }
        if (array_key_exists('exclusiveMaximum', $s) && is_numeric($v) && $v >= $s['exclusiveMaximum']) {
            $errors[] = "$path: must be less than {$s['exclusiveMaximum']}";
        }
        // The leaf node is type + enum/const/format/pattern/bounds only: containers recurse below.
        if ($matched !== 'array' && $matched !== 'object' && !is_array($v)) {
            [, $e] = $this->leaf->validateValue($v, $node, $path);
            foreach ($e as $err) {
                $errors[] = "$path: " . $err['message'];
            }
        }
        if (is_array($v) && $matched === 'array') {
            $this->checkArray($v, $s, $path, $errors);
        } elseif (is_array($v) && $matched === 'object') {
            $this->checkObject($v, $s, $path, $errors);
        }
    }

    private function checkArray(array $v, array $s, string $path, array &$errors): void
    {
        if (isset($s['minItems']) && count($v) < $s['minItems']) {
            $errors[] = "$path: needs at least {$s['minItems']} items";
        }
        if (isset($s['maxItems']) && count($v) > $s['maxItems']) {
            $errors[] = "$path: allows at most {$s['maxItems']} items";
        }
        if (!empty($s['uniqueItems']) && count(array_unique(array_map('json_encode', $v))) !== count($v)) {
            $errors[] = "$path: items are not unique";
        }
        if (isset($s['items']) && is_array($s['items'])) {
            foreach ($v as $i => $item) {
                $this->check($item, $s['items'], $path . "[$i]", $errors);
            }
        }
    }

    private function checkObject(array $v, array $s, string $path, array &$errors): void
    {
        $props = $s['properties'] ?? [];
        foreach ($s['required'] ?? [] as $name) {
            if (!array_key_exists($name, $v)) {
                $errors[] = "$path: missing required property '$name'";
            }
        }
        $extra = $s['additionalProperties'] ?? null;
        foreach ($v as $name => $value) {
            $name = (string) $name;
            if (isset($props[$name])) {
                $this->check($value, $props[$name], $path . '.' . $name, $errors);
            } elseif (is_array($extra)) {
                $this->check($value, $extra, $path . '.' . $name, $errors);
            } elseif ($extra === false || ($props !== [] && $extra !== true)) {
                $errors[] = "$path: property '$name' is not declared";
            }
        }
    }

    /**
     * Every `example` / `examples` in the document, each checked against the schema it sits on. Returns a list of
     * `where: error`. Covers schema property and object examples, parameter examples (against the parameter's
     * schema) and media-type examples (`examples` map of `{value}` objects, and a single `example`).
     *
     * @return array{checked:int,errors:list<string>}
     */
    public function validateExamples(): array
    {
        $checked = 0;
        $errors = [];
        $this->walk($this->doc, '#', $checked, $errors);
        return ['checked' => $checked, 'errors' => $errors];
    }

    private function walk(mixed $node, string $where, int &$checked, array &$errors): void
    {
        if (!is_array($node)) {
            return;
        }
        if (!array_is_list($node)) {
            $schema = isset($node['schema']) && is_array($node['schema']) ? $node['schema'] : ($this->isSchema($node) ? $node : null);
            if ($schema !== null) {
                if (array_key_exists('example', $node)) {
                    $this->exampleOf($node['example'], $schema, "$where/example", $checked, $errors);
                }
                if (isset($node['examples']) && is_array($node['examples'])) {
                    foreach ($node['examples'] as $k => $ex) {
                        // OpenAPI map of named {value} objects (media type, parameter), or a JSON Schema list of values
                        $val = is_array($ex) && array_key_exists('value', $ex) && !array_is_list($node['examples']) ? $ex['value'] : $ex;
                        $this->exampleOf($val, $schema, "$where/examples/$k", $checked, $errors);
                    }
                }
            }
        }
        foreach ($node as $k => $child) {
            if ($k === 'example' || $k === 'examples') {
                continue; // a value, not a schema
            }
            $this->walk($child, "$where/$k", $checked, $errors);
        }
    }

    private function isSchema(array $n): bool
    {
        // a schema node, not a container that merely has a property NAMED type or example
        return (isset($n['type']) && (is_string($n['type']) || array_is_list((array) $n['type'])) && !isset($n['in']))
            || isset($n['$ref']) || isset($n['allOf']);
    }

    private function exampleOf(mixed $value, array $schema, string $where, int &$checked, array &$errors): void
    {
        $checked++;
        foreach ($this->validate($value, $schema, 'example') as $e) {
            $errors[] = "$where: $e";
        }
    }
}

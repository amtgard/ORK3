<?php

declare(strict_types=1);

namespace Ork\ApiSpec;

use Ork\Api\Kernel\Tier;
use Ork\Api\Kernel\Validation\SchemaValidator;
use Ork\Api\Kernel\Visibility\RuleRegistry;

/**
 * Compiles OpenAPI schema objects (decoded as associative arrays) into the
 * node shape of plan 3.13, which SchemaValidator and Presenter
 * consume. Pure: no swagger-php, no I/O.
 *
 * - `$ref`s are inlined; a cycle fails the build. Siblings of a `$ref`
 *   (`x-ork-visibility`, documentation keywords) apply to the referencing
 *   property, so its visibility survives inlining.
 * - `type: [T, 'null']` becomes `type => T, nullable => true`; any other list fails.
 * - Documentation keywords and other `x-` extensions are dropped. Any keyword the
 *   node shape cannot carry (composition, multipleOf, exclusive bounds, maps,
 *   ...) fails the build rather than being silently unenforced.
 */
final class SchemaCompiler
{
    /**
     * Structural keywords the compiler handles itself; every other validator keyword is copied to the node.
     * The copied list is derived from SchemaValidator::SUPPORTED_KEYWORDS (one copy of the keyword list).
     */
    private const STRUCTURAL = ['type', 'nullable', 'items', 'properties', 'required', 'additionalProperties', 'default'];

    /** @return list<string> the validator keywords copied as they are, in SUPPORTED_KEYWORDS order */
    private static function copied(): array
    {
        return array_values(array_diff(SchemaValidator::SUPPORTED_KEYWORDS, self::STRUCTURAL));
    }

    /** Accepted and dropped: they document, they do not constrain. */
    private const DOC_KEYS = [
        'description', 'title', 'summary', 'example', 'examples', 'deprecated', 'readOnly', 'writeOnly',
        'externalDocs', '$comment',
    ];

    private const COMPOSITION = ['oneOf', 'anyOf', 'allOf', 'not'];

    public const ENVELOPE_PATTERN = '/^(?<name>[A-Z][A-Za-z0-9]*?)(?<list>List)?Envelope$/';

    /** The names OpenApi::envelopeParts() defines. */
    private const ENVELOPE_PARTS = ['ItemLinks', 'ItemMeta', 'ListLinks', 'ListMeta'];

    /** @var array<string, array> component name => schema object */
    private array $components;
    private RuleRegistry $rules;

    /** @param array<string, array> $componentSchemas `components.schemas` of the document */
    public function __construct(array $componentSchemas)
    {
        $this->components = $componentSchemas;
        $this->rules = new RuleRegistry();
    }

    public static function isEnvelope(string $name): bool
    {
        return preg_match(self::ENVELOPE_PATTERN, $name) === 1;
    }

    /** An envelope, or a component the envelopes share: written by the build, and nothing the presenter compiles. */
    public static function isSynthesised(string $name): bool
    {
        return self::isEnvelope($name) || in_array($name, self::ENVELOPE_PARTS, true);
    }

    /**
     * `schemas.v2.php`: every component except the synthesised ones, sorted by name.
     *
     * @return array<string, array>
     */
    public function compileComponents(): array
    {
        $out = [];
        $names = array_map('strval', array_keys($this->components));
        sort($names, SORT_STRING);
        foreach ($names as $name) {
            if (self::isSynthesised($name)) {
                continue;
            }
            $out[$name] = $this->compileNamed($name);
        }
        return $out;
    }

    public function has(string $name): bool
    {
        return isset($this->components[$name]);
    }

    /** Compiles one component by name. */
    public function compileNamed(string $name): array
    {
        if (!isset($this->components[$name]) || !is_array($this->components[$name])) {
            throw new BuildError("unknown schema component '$name'");
        }
        return $this->compile($this->components[$name], "components.schemas.$name", [$name]);
    }

    /**
     * @param array        $schema a schema object
     * @param string       $where  location for error messages
     * @param list<string> $stack  component names being inlined (cycle detection)
     */
    public function compile(array $schema, string $where, array $stack = []): array
    {
        if (array_key_exists('$ref', $schema)) {
            return $this->compileRef($schema, $where, $stack);
        }
        $nullableRef = $this->nullableRef($schema);
        if ($nullableRef !== null) {
            $node = $this->compileRef($nullableRef, $where, $stack);
            $node['nullable'] = true;
            return $node;
        }
        foreach (self::COMPOSITION as $k) {
            if (array_key_exists($k, $schema)) {
                throw new BuildError("$where: '$k' is not allowed in v2 schemas (standard section 3, SC-06); the only composition accepted is the nullable reference oneOf: [{\$ref: X}, {type: 'null'}]");
            }
        }

        [$type, $nullable] = $this->type($schema, $where);
        if (($schema['nullable'] ?? false) === true) {
            $nullable = true;
        }
        $node = ['type' => $type, 'nullable' => $nullable];

        foreach ($schema as $key => $value) {
            $key = (string) $key;
            if (in_array($key, array_merge(self::STRUCTURAL, ['x-ork-visibility']), true)
                || in_array($key, self::copied(), true) || in_array($key, self::DOC_KEYS, true) || str_starts_with($key, 'x-')) {
                continue;
            }
            throw new BuildError("$where: keyword '$key' is not supported by the compiled schema shape (plan 3.13)");
        }

        foreach (self::copied() as $key) {
            if (array_key_exists($key, $schema)) {
                $node[$key] = $schema[$key];
            }
        }

        if (array_key_exists('items', $schema)) {
            if ($type !== 'array' || !is_array($schema['items'])) {
                throw new BuildError("$where: 'items' needs type array and a schema");
            }
            $node['items'] = $this->compile($schema['items'], "$where.items", $stack);
        }
        if (array_key_exists('properties', $schema)) {
            if ($type !== 'object' || !is_array($schema['properties'])) {
                throw new BuildError("$where: 'properties' needs type object");
            }
            $props = [];
            foreach ($schema['properties'] as $name => $prop) {
                if (!is_array($prop)) {
                    throw new BuildError("$where.$name: property schema must be an object");
                }
                $props[(string) $name] = $this->compile($prop, "$where.$name", $stack);
            }
            $node['properties'] = $props;
        }
        if (array_key_exists('required', $schema)) {
            $required = array_values(array_map('strval', (array) $schema['required']));
            foreach ($required as $r) {
                if (!isset($node['properties'][$r])) {
                    throw new BuildError("$where: required property '$r' is not declared");
                }
            }
            $node['required'] = $required;
        }
        if (array_key_exists('additionalProperties', $schema)) {
            $ap = $schema['additionalProperties'];
            if ($ap === false) {
                $node['additionalProperties'] = false;
            } elseif ($ap !== true) {
                throw new BuildError("$where: additionalProperties may only be false (maps are not supported)");
            }
        }
        if (array_key_exists('default', $schema)) {
            $node['default'] = $schema['default'];
        }
        if (array_key_exists('x-ork-visibility', $schema)) {
            $node['visibility'] = $this->visibility($schema['x-ork-visibility'], $where);
        }
        return $node;
    }

    /**
     * Asserts that a compiled data schema can be presented: every object declares
     * properties, every array declares items, and every property carries a
     * visibility (F-06 treats each gap as a contract bug, so it fails the build here).
     */
    public function assertPresentable(array $node, string $where): void
    {
        $type = $node['type'];
        if ($type === 'object') {
            if (!isset($node['properties'])) {
                throw new BuildError("$where: a response object must declare its properties");
            }
            foreach ($node['properties'] as $name => $prop) {
                if (!isset($prop['visibility'])) {
                    throw new BuildError("$where.$name: response property has no x-ork-visibility");
                }
                $this->assertPresentable($prop, "$where.$name");
            }
        } elseif ($type === 'array') {
            if (!isset($node['items'])) {
                throw new BuildError("$where: a response array must declare its items");
            }
            $this->assertPresentable($node['items'], "$where.items");
        }
    }

    /**
     * The one composition v2 accepts (SC-06): a nullable reference, exactly
     * `oneOf: [{$ref: X}, {type: 'null'}]`, which is how swagger-php renders
     * `ref: X, nullable: true` in OpenAPI 3.1. Returns the equivalent `$ref`
     * schema (wrapper siblings such as `x-ork-visibility` carried over), or null
     * when $schema is not that shape. Any other use of oneOf is left to the caller
     * to reject.
     */
    public function nullableRef(array $schema): ?array
    {
        $one = $schema['oneOf'] ?? null;
        if (!is_array($one) || count($one) !== 2 || !array_is_list($one)) {
            return null;
        }
        [$ref, $null] = $one;
        if (!is_array($ref) || !is_string($ref['$ref'] ?? null) || $null !== ['type' => 'null']) {
            return null;
        }
        foreach ($ref as $k => $_) {
            if (!in_array((string) $k, ['$ref', 'summary', 'description'], true)) {
                return null;
            }
        }
        $out = ['$ref' => $ref['$ref']];
        foreach ($schema as $k => $v) {
            $k = (string) $k;
            if ($k === 'oneOf') {
                continue;
            }
            if ($k === 'nullable' || in_array($k, self::COMPOSITION, true)) {
                return null;
            }
            $out[$k] = $v; // compileRef rejects anything but documentation keys and x- extensions
        }
        return $out;
    }

    private function compileRef(array $schema, string $where, array $stack): array
    {
        $ref = $schema['$ref'];
        if (!is_string($ref) || preg_match('#^\#/components/schemas/([A-Za-z0-9_.-]+)$#', $ref, $m) !== 1) {
            throw new BuildError("$where: unsupported \$ref " . json_encode($ref));
        }
        $name = $m[1];
        if (in_array($name, $stack, true)) {
            throw new BuildError("$where: \$ref cycle " . implode(' -> ', array_merge($stack, [$name])));
        }
        if (!isset($this->components[$name]) || !is_array($this->components[$name])) {
            throw new BuildError("$where: \$ref to unknown schema '$name'");
        }
        foreach ($schema as $key => $value) {
            $key = (string) $key;
            if ($key === '$ref' || $key === 'x-ork-visibility' || in_array($key, self::DOC_KEYS, true) || str_starts_with($key, 'x-')) {
                continue;
            }
            throw new BuildError("$where: '$key' beside a \$ref is not supported (declare it on the component)");
        }
        $node = $this->compile($this->components[$name], "$where(\$ref $name)", array_merge($stack, [$name]));
        // The referencing property's visibility wins; the component's own (if any) is the fallback.
        if (array_key_exists('x-ork-visibility', $schema)) {
            $node['visibility'] = $this->visibility($schema['x-ork-visibility'], $where);
        }
        return $node;
    }

    /** @return array{0: string, 1: bool} */
    private function type(array $schema, string $where): array
    {
        if (!array_key_exists('type', $schema)) {
            throw new BuildError("$where: schema has no type");
        }
        $type = $schema['type'];
        $nullable = false;
        if (is_array($type)) {
            $nonNull = array_values(array_filter($type, static fn ($t): bool => $t !== 'null'));
            $nullable = count($nonNull) !== count($type);
            if (count($nonNull) !== 1) {
                throw new BuildError("$where: type must be one type or [T, 'null'], got " . json_encode($type));
            }
            $type = $nonNull[0];
        }
        if (!is_string($type) || !in_array($type, SchemaValidator::TYPES, true)) {
            throw new BuildError("$where: unknown type " . json_encode($type));
        }
        return [$type, $nullable];
    }

    private function visibility(mixed $value, string $where): string
    {
        $tiers = [Tier::PUBLIC, Tier::AUTHENTICATED, Tier::SELF, Tier::OFFICER, Tier::ADMIN];
        if (is_string($value) && (in_array($value, $tiers, true) || $this->rules->has($value))) {
            return $value;
        }
        throw new BuildError("$where: x-ork-visibility " . json_encode($value) . ' is neither a tier nor a named rule');
    }
}

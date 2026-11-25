<?php

declare(strict_types=1);

namespace Ork\ApiSpec;

/**
 * Turns the scanned document into the four build outputs, byte for byte
 * deterministic:
 *
 *   spec/openapi.v2.json        the published OpenAPI 3.1 document
 *   generated/routes.v2.php     route table (plan 3.9)
 *   generated/schemas.v2.php    compiled schemas (plan 3.13)
 *   generated/v1-map.json       v1 Class/Method => sorted operation ids
 *
 * Stable order: top-level keys in a fixed order, paths sorted, methods in a
 * fixed order, every components section sorted by name; everything inside a
 * schema keeps its declared order (property order is the presented order).
 */
final class SpecWriter
{
    public const SPEC_FILE = 'spec/openapi.v2.json';
    public const ROUTES_FILE = 'generated/routes.v2.php';
    public const SCHEMAS_FILE = 'generated/schemas.v2.php';
    public const V1_MAP_FILE = 'generated/v1-map.json';

    private const TOP_ORDER = ['openapi', 'info', 'jsonSchemaDialect', 'servers', 'security', 'tags', 'paths', 'webhooks', 'components', 'externalDocs'];
    private const PATH_ITEM_ORDER = ['summary', 'description', 'servers', 'parameters', 'get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace'];
    private const COMPONENT_ORDER = ['schemas', 'responses', 'parameters', 'examples', 'requestBodies', 'headers', 'securitySchemes', 'links', 'callbacks', 'pathItems'];

    private const JSON_FLAGS = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    /**
     * Scans the sources and returns every output, relative path => bytes.
     *
     * @param list<string> $sources
     * @return array<string, string>
     */
    public static function build(array $sources): array
    {
        $scan = (new Scanner($sources))->scan();
        return (new self())->outputs($scan['spec'], $scan['handlers']);
    }

    /**
     * @param \stdClass $spec raw scanned document (objects preserved)
     * @param array<string, array{0: string, 1: string}> $handlers
     * @return array<string, string>
     */
    public function outputs(\stdClass $spec, array $handlers): array
    {
        $doc = $this->compose($spec);
        $arr = self::toArray($doc);
        $version = (string) ($arr['info']['version'] ?? '');
        if ($version === '') {
            throw new BuildError('info.version is missing');
        }
        $schemas = new SchemaCompiler((array) ($arr['components']['schemas'] ?? []));
        $routes = new RouteCompiler($schemas, $version);

        return [
            self::SPEC_FILE => json_encode($doc, self::JSON_FLAGS) . "\n",
            self::ROUTES_FILE => self::php($routes->compile($arr, $handlers), 'Route table (plan 3.9)'),
            self::SCHEMAS_FILE => self::php($schemas->compileComponents(), 'Compiled schemas (plan 3.13)'),
            self::V1_MAP_FILE => json_encode((object) $routes->v1Map($arr), self::JSON_FLAGS) . "\n",
        ];
    }

    /** The published document: version forced to 3.1.0, stable order. */
    public function compose(\stdClass $spec): \stdClass
    {
        $doc = self::copy($spec);
        $doc->openapi = Scanner::OPENAPI_VERSION;
        self::fixSecurity($doc);
        return self::order($doc);
    }

    /** Deep copy of a decoded JSON tree. */
    public static function copy(\stdClass $o): \stdClass
    {
        return json_decode(json_encode($o, self::JSON_FLAGS), false, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array the tree as associative arrays (for the compilers) */
    public static function toArray(\stdClass $o): array
    {
        return json_decode(json_encode($o, self::JSON_FLAGS), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * A security requirement is an object; swagger-php serialises the empty
     * requirement `[]` (public routes, `[[], ['orkKey' => []]]`) as a JSON array.
     */
    private static function fixSecurity(\stdClass $doc): void
    {
        $fix = static function (array $reqs): array {
            return array_map(static fn ($r) => $r === [] ? new \stdClass() : $r, $reqs);
        };
        if (isset($doc->security) && is_array($doc->security)) {
            $doc->security = $fix($doc->security);
        }
        foreach ((array) ($doc->paths ?? []) as $item) {
            foreach (Scanner::METHODS as $m) {
                if (isset($item->{$m}->security) && is_array($item->{$m}->security)) {
                    $item->{$m}->security = $fix($item->{$m}->security);
                }
            }
        }
    }

    private static function order(\stdClass $doc): \stdClass
    {
        $doc = self::orderKeys($doc, self::TOP_ORDER);
        if (isset($doc->paths) && $doc->paths instanceof \stdClass) {
            $paths = self::sortKeys($doc->paths);
            foreach (get_object_vars($paths) as $p => $item) {
                if ($item instanceof \stdClass) {
                    $paths->{$p} = self::orderKeys($item, self::PATH_ITEM_ORDER);
                }
            }
            $doc->paths = $paths;
        }
        if (isset($doc->components) && $doc->components instanceof \stdClass) {
            $c = self::orderKeys($doc->components, self::COMPONENT_ORDER);
            foreach (get_object_vars($c) as $section => $entries) {
                if ($entries instanceof \stdClass) {
                    $c->{$section} = self::sortKeys($entries);
                }
            }
            $doc->components = $c;
        }
        return $doc;
    }

    /** Keys in $order first (in that order), then the rest in their existing order. */
    private static function orderKeys(\stdClass $o, array $order): \stdClass
    {
        $vars = get_object_vars($o);
        $out = new \stdClass();
        foreach ($order as $k) {
            if (array_key_exists($k, $vars)) {
                $out->{$k} = $vars[$k];
                unset($vars[$k]);
            }
        }
        foreach ($vars as $k => $v) {
            $out->{$k} = $v;
        }
        return $out;
    }

    private static function sortKeys(\stdClass $o): \stdClass
    {
        $vars = get_object_vars($o);
        $keys = array_map('strval', array_keys($vars));
        sort($keys, SORT_STRING);
        $out = new \stdClass();
        foreach ($keys as $k) {
            $out->{$k} = $vars[$k];
        }
        return $out;
    }

    /** A PHP file returning $value, PSR-12 formatted, deterministic. */
    public static function php(array $value, string $what): string
    {
        return "<?php\n\n"
            . "// $what. Generated by tools/api-spec/build.php from the OpenAPI attributes\n"
            . "// in orkservice/Api/src/V2. Do not edit; rebuild instead.\n\n"
            . 'return ' . self::export($value, 0) . ";\n";
    }

    private static function export(mixed $v, int $depth): string
    {
        if (is_array($v)) {
            if ($v === []) {
                return '[]';
            }
            $pad = str_repeat('    ', $depth + 1);
            $list = array_is_list($v);
            $lines = [];
            foreach ($v as $k => $item) {
                $lines[] = $pad . ($list ? '' : var_export($k, true) . ' => ') . self::export($item, $depth + 1) . ',';
            }
            return "[\n" . implode("\n", $lines) . "\n" . str_repeat('    ', $depth) . ']';
        }
        if ($v === null) {
            return 'null';
        }
        if (is_bool($v)) {
            return $v ? 'true' : 'false';
        }
        if (is_float($v)) {
            $s = var_export($v, true);
            return $s;
        }
        if (is_int($v) || is_string($v)) {
            return var_export($v, true);
        }
        throw new BuildError('cannot export a ' . get_debug_type($v));
    }
}

<?php

declare(strict_types=1);

namespace Ork\ApiSpec;

use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\RouteCases;

/**
 * Turns the scanned document into the four build outputs, byte for byte
 * deterministic:
 *
 *   spec/openapi.v2.json        the published OpenAPI 3.1 document
 *   generated/routes.v2.php     route table (plan 3.9)
 *   generated/schemas.v2.php    compiled schemas (plan 3.13)
 *   generated/v1-map.json       v1 Class/Method => sorted operation ids
 *
 * Stable order: top-level keys in a fixed order, paths in navigation-manifest
 * order (DOC-IA; sorted by name when no manifest is given), methods in a fixed
 * order, every components section sorted by name; everything inside a schema
 * keeps its declared order (property order is the presented order).
 *
 * Tags come only from the navigation manifest (tools/api-spec/nav): it assigns
 * each operation's tag and emits `tags` and `x-tagGroups`.
 */
final class SpecWriter
{
    public const SPEC_FILE = 'spec/openapi.v2.json';
    public const ROUTES_FILE = 'generated/routes.v2.php';
    public const SCHEMAS_FILE = 'generated/schemas.v2.php';
    public const V1_MAP_FILE = 'generated/v1-map.json';

    private const TOP_ORDER = ['openapi', 'info', 'jsonSchemaDialect', 'servers', 'security', 'tags', 'x-tagGroups', 'paths', 'webhooks', 'components', 'externalDocs'];
    private const PATH_ITEM_ORDER = ['summary', 'description', 'servers', 'parameters', 'get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace'];
    private const COMPONENT_ORDER = ['schemas', 'responses', 'parameters', 'examples', 'requestBodies', 'headers', 'securitySchemes', 'links', 'callbacks', 'pathItems'];

    private const JSON_FLAGS = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    /**
     * Scans the sources and returns every output, relative path => bytes. With a navigation manifest directory, a
     * manifest gate failure (NAV-01 to NAV-04) is a build error.
     *
     * @param list<string> $sources
     * @return array<string, string>
     */
    public static function build(array $sources, ?string $navDir = null): array
    {
        $scan = (new Scanner($sources))->scan();
        $nav = $navDir === null ? null : NavManifest::load($navDir);
        $outputs = (new self())->outputs($scan['spec'], $scan['handlers'], $nav);
        if ($nav !== null) {
            $violations = $nav->violations(json_decode($outputs[self::SPEC_FILE], true, 512, JSON_THROW_ON_ERROR));
            if ($violations !== []) {
                throw new BuildError("navigation manifest:\n" . Linter::format($violations));
            }
        }
        return $outputs;
    }

    /**
     * @param \stdClass $spec raw scanned document (objects preserved)
     * @param array<string, array{0: string, 1: string}> $handlers
     * @param NavManifest|null $nav the navigation manifest; null keeps the scanned tags (none in the real sources) and sorts paths by name
     * @return array<string, string>
     */
    public function outputs(\stdClass $spec, array $handlers, ?NavManifest $nav = null): array
    {
        $doc = $this->compose($spec, $nav);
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

    /**
     * The published document: version forced to 3.1.0, envelopes synthesised,
     * the Problem code enum filled from ErrorCodes, the access line appended to
     * every operation description, stable order.
     */
    public function compose(\stdClass $spec, ?NavManifest $nav = null): \stdClass
    {
        $doc = self::copy($spec);
        $doc->openapi = Scanner::OPENAPI_VERSION;
        self::fixSecurity($doc);
        self::synthesiseEnvelopes($doc);
        self::applyListMeta($doc);
        self::decorateProblem($doc);
        self::appendAccessLines($doc);
        if ($nav !== null) {
            $nav->apply($doc, class_exists(\Ork\Api\V2\OpenApi::class) ? \Ork\Api\V2\OpenApi::TOLERANCE : '');
        }
        return self::order($doc, $nav);
    }

    // --------------------------------------------------------------- envelopes

    /**
     * Creates `<Name>Envelope` / `<Name>ListEnvelope` for every reference to one,
     * from the data schema `<Name>` (shape: OpenApi::envelopeSchema), and the
     * components they share (OpenApi::envelopeParts). A hand-written one of
     * either kind is a build error.
     */
    private static function synthesiseEnvelopes(\stdClass $doc): void
    {
        $schemas = $doc->components->schemas ?? new \stdClass();
        foreach (array_keys(get_object_vars($schemas)) as $name) {
            if (SchemaCompiler::isSynthesised((string) $name)) {
                throw new BuildError("components.schemas.$name: envelope schemas are synthesised by the build, never hand-written");
            }
        }
        $wanted = [];
        self::collectRefs($doc, $wanted);
        ksort($wanted, SORT_STRING);
        if ($wanted !== [] && !class_exists(\Ork\Api\V2\OpenApi::class)) {
            throw new BuildError('Ork\\Api\\V2\\OpenApi is not loadable, so envelopes cannot be synthesised');
        }
        $add = static function (string $name, array $schema) use ($schemas): void {
            $schemas->{$name} = json_decode(json_encode($schema, self::JSON_FLAGS), false, 512, JSON_THROW_ON_ERROR);
        };
        foreach ($wanted === [] ? [] : \Ork\Api\V2\OpenApi::envelopeParts() as $part => $schema) {
            $add($part, $schema);
        }
        foreach (array_keys($wanted) as $envelope) {
            preg_match(SchemaCompiler::ENVELOPE_PATTERN, $envelope, $m);
            $data = $m['name'];
            if (!property_exists($schemas, $data)) {
                throw new BuildError("$envelope is referenced but its data schema '$data' does not exist");
            }
            $add($envelope, \Ork\Api\V2\OpenApi::envelopeSchema($data, ($m['list'] ?? '') === 'List'));
        }
        if (!isset($doc->components)) {
            $doc->components = new \stdClass();
        }
        $doc->components->schemas = $schemas;
    }

    /**
     * An operation that declares `x-ork-list-meta` publishes its 200 schema as
     * `allOf: [{$ref: <Name>ListEnvelope}, {meta extension}]` (OpenApi::listMetaExtension). The declaration
     * is kept on the operation, where the linter and the route compiler read it.
     */
    private static function applyListMeta(\stdClass $doc): void
    {
        foreach ((array) ($doc->paths ?? []) as $path => $item) {
            foreach (Scanner::METHODS as $m) {
                $op = $item->{$m} ?? null;
                if (!$op instanceof \stdClass || !property_exists($op, 'x-ork-list-meta')) {
                    continue;
                }
                $where = strtoupper($m) . " $path";
                $declared = $op->{'x-ork-list-meta'};
                if (!$declared instanceof \stdClass || get_object_vars($declared) === []) {
                    throw new BuildError("$where: x-ork-list-meta must be an object of meta key => property schema");
                }
                $media = null;
                foreach ((array) ($op->responses ?? []) as $code => $response) {
                    if (preg_match('/^2\d\d$/', (string) $code) === 1 && $response instanceof \stdClass && isset($response->content->{'application/json'})) {
                        $media = $response->content->{'application/json'};
                        break;
                    }
                }
                $ref = $media->schema->{'$ref'} ?? null;
                if (!is_string($ref) || preg_match('#^\#/components/schemas/([A-Za-z0-9]+)$#', $ref, $r) !== 1
                    || preg_match(SchemaCompiler::ENVELOPE_PATTERN, $r[1], $e) !== 1 || ($e['list'] ?? '') !== 'List') {
                    throw new BuildError("$where: x-ork-list-meta needs a 2xx JSON response that references a <Name>ListEnvelope");
                }
                if (!class_exists(\Ork\Api\V2\OpenApi::class)) {
                    throw new BuildError('Ork\\Api\\V2\\OpenApi is not loadable, so list meta cannot be published');
                }
                $extension = json_decode(json_encode(\Ork\Api\V2\OpenApi::listMetaExtension(self::toArray($declared)), self::JSON_FLAGS), false, 512, JSON_THROW_ON_ERROR);
                $media->schema = (object) ['allOf' => [(object) ['$ref' => $ref], $extension]];
            }
        }
    }

    /** @param array<string, true> $wanted */
    private static function collectRefs(mixed $node, array &$wanted): void
    {
        if ($node instanceof \stdClass) {
            $ref = $node->{'$ref'} ?? null;
            if (is_string($ref) && preg_match('#^\#/components/schemas/([A-Za-z0-9]+)$#', $ref, $m) === 1 && SchemaCompiler::isEnvelope($m[1])) {
                $wanted[$m[1]] = true;
            }
            foreach (get_object_vars($node) as $v) {
                self::collectRefs($v, $wanted);
            }
        } elseif (is_array($node)) {
            foreach ($node as $v) {
                self::collectRefs($v, $wanted);
            }
        }
    }

    // ----------------------------------------------------------------- Problem

    /** Problem.code gets the closed enum from ErrorCodes and the per-code title list. */
    private static function decorateProblem(\stdClass $doc): void
    {
        $code = $doc->components->schemas->Problem->properties->code ?? null;
        if (!$code instanceof \stdClass) {
            return;
        }
        $codes = array_keys(ErrorCodes::TITLES);
        $lines = [];
        foreach (ErrorCodes::TITLES as $c => $title) {
            $lines[] = "- `$c`: $title";
        }
        $out = new \stdClass();
        foreach (get_object_vars($code) as $k => $v) {
            $out->{$k} = $v;
            if ($k === 'type') {
                $out->enum = $codes;
            }
        }
        $out->description = trim(($code->description ?? '') . "\n\nEach code has one fixed `title`:\n\n" . implode("\n", $lines));
        $doc->components->schemas->Problem->properties->code = $out;
    }

    // ------------------------------------------------------------- access line

    /** Appends the generated access table to every operation description. */
    private static function appendAccessLines(\stdClass $doc): void
    {
        foreach ((array) ($doc->paths ?? []) as $item) {
            foreach (Scanner::METHODS as $m) {
                $op = $item->{$m} ?? null;
                if (!$op instanceof \stdClass) {
                    continue;
                }
                $line = self::accessLine(self::toArray($op), $m);
                $desc = isset($op->description) && is_string($op->description) ? rtrim($op->description) : '';
                $adds = $op->{'x-ork-actor-adds'} ?? null;
                if (is_string($adds) && trim($adds) !== '') {
                    $desc = ($desc === '' ? '' : $desc . "\n\n") . 'With a Bearer token: ' . trim($adds);
                }
                $op->description = $desc === '' ? $line : $desc . "\n\n" . $line;
            }
        }
    }

    /**
     * The access summary as a small markdown table (RapiDoc renders it as a grid), e.g.
     * "| Access | |\n|---|---|\n| Scope | `players:sensitive` |\n| Policy | officer with edit authority over the player's home park |\n| Cost | 1 |".
     */
    public static function accessLine(array $op, string $method): string
    {
        $scope = $op['x-ork-scope'] ?? null;
        $rows = [];
        $rows[] = ['Scope', self::scopeText($scope)];
        $rows[] = ['Policy', isset($op['x-ork-policy']) && is_array($op['x-ork-policy']) ? self::policyText($op['x-ork-policy']) : 'undeclared'];
        $rows[] = ['Cost', (string) (int) ($op['x-ork-cost'] ?? 1)];
        if (isset($op['x-ork-cache'])) {
            $private = ($op['x-ork-policy']['name'] ?? '') === 'key';
            $rows[] = ['Cache', (int) $op['x-ork-cache'] . ' s without a login' . ($private ? ' (private cache only)' : '')];
        }
        $idem = $op['x-ork-idempotent'] ?? null;
        if ($idem === 'required' || $idem === 'optional') {
            $rows[] = ['`Idempotency-Key`', $idem];
        }
        if (($op['x-ork-if-match'] ?? false) === true) {
            $rows[] = ['`If-Match`', 'required'];
        }
        if (isset($op['x-ork-max-body'])) {
            $rows[] = ['Body', 'at most ' . self::bytes((int) $op['x-ork-max-body'])];
        }
        if (($op['deprecated'] ?? false) === true) {
            $rows[] = ['Status', 'deprecated' . (isset($op['x-ork-sunset']) ? ', sunset ' . $op['x-ork-sunset'] : '')];
        }
        $lines = ['| Access | |', '|---|---|'];
        foreach ($rows as [$k, $v]) {
            $lines[] = '| ' . $k . ' | ' . str_replace(['|', "\n"], ['\\|', ' '], $v) . ' |';
        }
        return implode("\n", $lines);
    }

    private static function bytes(int $n): string
    {
        if ($n >= 1048576 && $n % 1048576 === 0) {
            return ($n / 1048576) . ' MiB';
        }
        if ($n >= 1024 && $n % 1024 === 0) {
            return ($n / 1024) . ' KiB';
        }
        return $n . ' bytes';
    }

    /** Wording per policy name (plan 3.6), from the catalog section 0 semantics; `{role}` is the role argument. */
    private const POLICY_TEXT = [
        'public' => 'public, no credentials needed',
        'key' => 'any valid application key, no signed-in user needed',
        'authenticated' => 'any signed-in user',
        'self' => 'the player themself',
        'self_or_officer' => "the player themself, an officer with edit authority over the player's home park or kingdom, or an ORK admin",
        'player.officer' => "officer with {role} authority over the player's home park or its kingdom, or an ORK admin",
        'park' => '{role} authority over the park',
        'kingdom' => '{role} authority over the kingdom',
        'event' => '{role} authority over the event',
        'unit' => '{role} authority over the unit',
        'org' => '{role} authority over the organisation named by type and id',
        'unit.officer' => 'an officer of the unit',
        'event.cap' => 'an event planning capability on the event or occurrence',
        'attendance.scope' => 'authority over the park, kingdom or event named in the body',
        'court.manage' => 'a manager of the court',
        'court.scope' => 'a court manager for the kingdom or park',
        'calendar_item.manage' => "create authority on the calendar item's park or kingdom",
        'calendar_item.view' => 'a viewer allowed to see the calendar item',
        'survey.manage' => 'a manager of the survey',
        'survey.create' => 'a user allowed to create surveys in the scope',
        'survey.results' => "a user allowed to see the survey's results",
        'qualtest.manage' => 'a qualification test manager of the kingdom',
        'qualtest.attempt' => 'the owner of the attempt or a qualification test manager',
        'domain' => 'a signed-in user; the domain method enforces its own rule',
        'link_token' => 'holder of the link token in the path',
        'admin' => 'an ORK admin',
    ];

    private static function scopeText(mixed $scope): string
    {
        if (RouteCases::is($scope)) {
            return self::casesText($scope, self::scopeText(...));
        }
        return $scope === 'public' || $scope === null ? 'none (public)' : '`' . $scope . '`';
    }

    /** A rule chosen by a path parameter, types with the same text together: `park` or `kingdom`: X. `event`: Y. */
    private static function casesText(array $rule, callable $text): string
    {
        $types = [];
        foreach ($rule['when'] as $type => $case) {
            $types[$text($case)][] = "`$type`";
        }
        $parts = [];
        foreach ($types as $t => $names) {
            $parts[] = implode(' or ', $names) . ': ' . $t;
        }
        return 'by `' . RouteCases::parameter($rule) . '`. ' . implode('. ', $parts);
    }

    /** Readable rendering of an x-ork-policy value (names from plan 3.6, semantics from catalog section 0). */
    public static function policyText(array $policy): string
    {
        if (RouteCases::is($policy)) {
            return self::casesText($policy, self::policyText(...));
        }
        foreach (['any' => ' or ', 'all' => ' and '] as $combinator => $glue) {
            if (isset($policy[$combinator]) && is_array($policy[$combinator])) {
                $items = array_map(static fn ($p): string => is_array($p) ? self::policyText($p) : '?', $policy[$combinator]);
                return ($combinator === 'any' ? 'any of: ' : 'all of: ') . implode(';' . $glue, $items);
            }
        }
        $name = (string) ($policy['name'] ?? '');
        $role = isset($policy['role']) && is_string($policy['role']) ? $policy['role'] : null;
        $phrase = self::POLICY_TEXT[$name] ?? null;
        if (in_array($name, ['player.officer', 'park', 'kingdom', 'event', 'unit', 'org'], true)) {
            $phrase = str_replace('{role}', $role ?? 'edit', (string) $phrase);
        }
        $args = [];
        foreach ($policy as $k => $v) {
            if ($k === 'name' || ($k === 'role' && $phrase !== null && str_contains((string) self::POLICY_TEXT[$name], '{role}'))) {
                continue;
            }
            $args[] = $k . ' ' . self::argText($v);
        }
        $text = $phrase ?? ('`' . $name . '`');
        return $text . ($args === [] ? '' : ' (' . implode(', ', $args) . ')');
    }

    private static function argText(mixed $v): string
    {
        if (is_array($v) && isset($v['fact'])) {
            $t = (string) $v['fact'] . '.' . (string) ($v['field'] ?? '?') . ' of ' . self::argText($v['id'] ?? null);
            return isset($v['parent']) ? $t . ', which must match ' . self::argText($v['parent']) : $t;
        }
        if (is_string($v)) {
            return preg_match('/^(path|query|body)\.[A-Za-z0-9_.]+$/', $v) === 1 ? '`' . $v . '`' : $v;
        }
        if (is_scalar($v)) {
            return var_export($v, true);
        }
        return $v === null ? '?' : (string) json_encode($v);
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

    private static function order(\stdClass $doc, ?NavManifest $nav = null): \stdClass
    {
        $doc = self::orderKeys($doc, self::TOP_ORDER);
        if (isset($doc->paths) && $doc->paths instanceof \stdClass) {
            $paths = $nav === null ? self::sortKeys($doc->paths) : self::navOrder($doc->paths, $nav);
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

    /** Paths in the manifest's display order (NavManifest::pathRank); a path with no operation goes last, by name. */
    private static function navOrder(\stdClass $paths, NavManifest $nav): \stdClass
    {
        $rank = $nav->pathRank(NavManifest::operations(['paths' => self::toArray($paths)]));
        $keys = array_map('strval', array_keys(get_object_vars($paths)));
        usort($keys, static fn (string $a, string $b): int => [$rank[$a] ?? PHP_INT_MAX, $a] <=> [$rank[$b] ?? PHP_INT_MAX, $b]);
        $out = new \stdClass();
        foreach ($keys as $k) {
            $out->{$k} = $paths->{$k};
        }
        return $out;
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
        if (is_float($v) || is_int($v) || is_string($v)) {
            return var_export($v, true);
        }
        throw new BuildError('cannot export a ' . get_debug_type($v));
    }
}

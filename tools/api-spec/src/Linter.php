<?php

declare(strict_types=1);

namespace Ork\ApiSpec;

use Ork\Api\Auth\Scopes;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\Middleware\Idempotency;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\Kernel\RouteCases;
use Ork\Api\Kernel\Tier;
use Ork\Api\Kernel\Validation\PatternSubset;
use Ork\Api\Kernel\Validation\SchemaValidator;
use Ork\Api\Kernel\Visibility\RuleRegistry;
use Ork\Api\Policy\PolicyRegistry;

/**
 * The ORK lint rules of docs/api-v2/plan/04-standards.md section 3, over the
 * composed document (what `spec/openapi.v2.json` holds, decoded to arrays).
 * Every rule is an error; a rule id prefixes each message.
 *
 * Nothing is duplicated from the runtime: policy names come from
 * PolicyRegistry::NAMES, scopes from Scopes::ALL, request-schema keywords,
 * types and formats from SchemaValidator, patterns from PatternSubset, named
 * visibility rules from RuleRegistry, the nullable-reference shape from the
 * compiler (SchemaCompiler::nullableRef) and the never-store list from
 * Idempotency::NEVER_STORE.
 */
final class Linter
{
    public const MAX_UPLOAD_BODY = 6291456; // 6 MiB
    public const COSTS = [1, 5, 25];
    public const PATH_VERB_DENY = ['get', 'list', 'create', 'update', 'delete', 'set', 'do'];

    /** PA-03 deny list, compared case- and separator-insensitively. */
    public const PARAM_DENY = [
        'token', 'key', 'api_key', 'session', 'password_salt', 'requested_by', 'caller_user_id', 'caller_id',
        'viewer_id', 'actor_id', 'user_id', 'by_whom_id', 'created_by', 'entered_by', 'suspended_by_id',
        'owner_player_id', 'is_admin', 'admin', 'include_drafts', 'include_hidden', 'as_user', 'impersonate', 'mundane_id',
    ];

    /**
     * PA-03 reviewed exceptions: `<Schema>.<property>` (a body property reached through that component)
     * or `<operationId>.<parameter>` => reason.
     *
     * @var array<string, string>
     */
    public const PARAM_EXCEPTIONS = [];

    /** RS-02: policies that decide for themselves, so a route made only of them declares no 401/403. */
    public const SELF_DECIDING = ['public', 'link_token', 'calendar_item.view'];

    /** SC-03 deny list (exact names). */
    public const RESPONSE_DENY = [
        'username', 'password', 'password_salt', 'password_expires', 'token', 'xtoken', 'secret_hash',
        'access_token', 'refresh_token', 'appauthkey', 'code_hash', 'edit_key', 'waiver_url',
    ];

    /** SC-03 reviewed exceptions: schema => [property => reason]. */
    public const RESPONSE_EXCEPTIONS = [
        'Session' => ['token' => 'the session token is the point of POST /v2/sessions and is returned exactly once'],
        'PlayerCreated' => ['username' => 'POST /v2/players returns the final (possibly suffixed) login name once, officer tier, to the creating officer (W-01, P3-23d); no read returns it'],
        'SelfRegistration' => ['username' => 'POST /v2/self-registration-links/{link_token}/registrations returns the final (possibly suffixed) login name once, to the newcomer who registered (W-23, P3-46a); no read returns it'],
    ];

    /** SC-05: rendered by ErrorBoundary, not by the Presenter, so tier-driven `required` does not apply. */
    public const SC05_EXEMPT = ['Problem', 'ProblemFieldError'];

    /**
     * DOC-03: names in Idempotency::NEVER_STORE that need not be compiled operation ids. The key operations
     * are not v2 REST operations (their pages are not part of the API) and are reserved so a later operation
     * with that id fails closed; the session names are the catalog operations created by the Sessions task
     * (`rotateSession` is the alternative spelling). A session operation is held to the list by path instead
     * (SESSION_PATHS), so a rename cannot slip through.
     */
    public const RESERVED_NEVER_STORE = [
        'createApiKey', 'rotateApiKey', 'confirmApiKey', 'revealApiKey',
        'createSession', 'rotateCurrentSession', 'rotateSession',
    ];

    /** DOC-03: operations that return a credential, by method and path. */
    public const SESSION_PATHS = ['POST /v2/sessions', 'POST /v2/me/sessions/current/rotate'];

    private const DOC_KEYWORDS = [
        'description', 'title', 'summary', 'example', 'examples', 'deprecated', 'readOnly', 'writeOnly', 'externalDocs', '$comment', '$ref',
    ];

    private const STREAM_FAILS = 'x-ork-stream operations declare a non-JSON media type with a string schema';

    /** @var array<string, mixed> */
    private array $doc;
    /** @var array<string, array{0: string, 1: string}> */
    private array $handlers;
    /** @var list<array{rule: string, where: string, message: string}> */
    private array $violations = [];
    private SchemaCompiler $compiler;
    private RuleRegistry $rules;
    /** @var list<array{0: string, 1: string, 2: array, 3: array}> */
    private array $ops;

    /**
     * @param array $doc composed document, decoded with assoc = true
     * @param array<string, array{0: string, 1: string}> $handlers operationId => [class, method]
     * @param string|null $resourcesDir directory of the resource classes (DOC-01); null skips DOC-01
     * @param string $resourcesNamespace namespace that directory maps to
     * @return list<array{rule: string, where: string, message: string}>
     */
    public static function lint(array $doc, array $handlers = [], ?string $resourcesDir = null, string $resourcesNamespace = 'Ork\\Api\\V2\\Resources'): array
    {
        $linter = new self($doc, $handlers);
        $linter->run($resourcesDir, $resourcesNamespace);
        return $linter->violations;
    }

    /**
     * OP-17, over the scanned document before the navigation manifest is applied: tags come only from the manifest
     * (tools/api-spec/nav), so no operation attribute declares `tags` and no `#[OA\Tag]` is declared in the sources.
     *
     * @param array $scanned the scanned document, decoded with assoc = true
     * @return list<array{rule: string, where: string, message: string}>
     */
    public static function sourceTags(array $scanned): array
    {
        $out = [];
        foreach ((array) ($scanned['tags'] ?? []) as $tag) {
            $name = is_array($tag) ? (string) ($tag['name'] ?? '?') : '?';
            $out[] = ['rule' => 'OP-17', 'where' => "tag '$name'", 'message' => 'tags are declared only in the navigation manifest (tools/api-spec/nav/<tag>.php), never with #[OA\\Tag]'];
        }
        foreach ((array) ($scanned['paths'] ?? []) as $path => $item) {
            foreach (Scanner::METHODS as $m) {
                $op = $item[$m] ?? null;
                if (is_array($op) && array_key_exists('tags', $op)) {
                    $id = is_string($op['operationId'] ?? null) ? $op['operationId'] : 'no operationId';
                    $out[] = ['rule' => 'OP-17', 'where' => strtoupper($m) . " $path ($id)", 'message' => 'remove `tags` from the attribute: the navigation manifest (tools/api-spec/nav) places the operation'];
                }
            }
        }
        return $out;
    }

    /** @param list<array{rule: string, where: string, message: string}> $violations */
    public static function format(array $violations): string
    {
        $lines = array_map(static fn (array $v): string => sprintf('%s %s: %s', $v['rule'], $v['where'], $v['message']), $violations);
        return implode("\n", $lines) . ($lines === [] ? '' : "\n");
    }

    private function __construct(array $doc, array $handlers)
    {
        $this->doc = $doc;
        $this->handlers = $handlers;
        $this->compiler = new SchemaCompiler([]);
        $this->rules = new RuleRegistry();
        $this->ops = (new RouteCompiler($this->compiler, ''))->operations($doc);
    }

    private function run(?string $resourcesDir, string $resourcesNamespace): void
    {
        $this->docRules();
        $this->operationIds();
        [$responseSchemas, $requestSchemas] = $this->reachable();
        foreach ($this->ops as [$path, $method, $op, $item]) {
            $where = $method . ' ' . $path . ' (' . (is_string($op['operationId'] ?? null) ? $op['operationId'] : 'no operationId') . ')';
            $this->operation($where, $path, $method, $op, $item);
        }
        $this->sharedParameters();
        $this->schemas($responseSchemas, $requestSchemas);
        $this->composition();
        $this->neverStore();
        if ($resourcesDir !== null) {
            $this->resourceMethods($resourcesDir, $resourcesNamespace);
        }
    }

    private function add(string $rule, string $where, string $message): void
    {
        $v = ['rule' => $rule, 'where' => $where, 'message' => $message];
        if (!in_array($v, $this->violations, true)) {
            $this->violations[] = $v;
        }
    }

    // ------------------------------------------------------------------- document

    private function docRules(): void
    {
        $version = $this->doc['info']['version'] ?? null;
        if (!is_string($version) || preg_match('/^2\.\d+\.\d+$/', $version) !== 1) {
            $this->add('DOC-02', 'info.version', 'must match ^2\\.\\d+\\.\\d+$, got ' . json_encode($version));
        }
    }

    private function operationIds(): void
    {
        $seen = [];
        foreach ($this->ops as [$path, $method, $op]) {
            $id = $op['operationId'] ?? null;
            $where = "$method $path";
            if (!is_string($id) || preg_match('/^[a-z][A-Za-z0-9]+$/', $id) !== 1) {
                $this->add('OP-01', $where, 'operationId is required and must match ^[a-z][A-Za-z0-9]+$, got ' . json_encode($id));
                continue;
            }
            if (isset($seen[$id])) {
                $this->add('OP-01', $where, "operationId $id duplicates {$seen[$id]}");
            }
            $seen[$id] = $where;
        }
    }

    // ------------------------------------------------------------------ operation

    private function operation(string $where, string $path, string $method, array $op, array $item): void
    {
        $this->opId = is_string($op['operationId'] ?? null) ? $op['operationId'] : '';
        $this->opBasics($where, $op, $method);
        $this->handler($where, $op);
        $this->opPath($where, $path);
        $params = $this->parameters($where, $op, $item);
        $policy = $op['x-ork-policy'] ?? null;
        $scope = $op['x-ork-scope'] ?? null;
        $top = is_array($policy) ? ($policy['name'] ?? null) : null;
        $leaves = [];
        foreach ($this->routeCases($where, $policy, $scope, $params) as $type => ['policy' => $p, 'scope' => $s]) {
            $at = $type === '' ? $where : "$where for $type";
            $own = $this->policyLeaves($at, $p);
            $this->opAccess($at, $method, $op, $own, is_array($p) ? ($p['name'] ?? null) : null, $s);
            array_push($leaves, ...$own);
        }
        $this->opPersonLevel($where, $op, $leaves);
        $this->opSuccessor($where, $path, $op);

        $this->opParameters($where, $params);
        $body = $this->requestBody($where, $method, $op);
        $this->opAudit($where, $op, $scope);
        $this->opRedact($where, $op, $body);
        $this->opPolicyRefs($where, $policy, $params, $body);
        $this->opResponses($where, $path, $method, $op, $params, $body, $leaves, $top);
        $this->opRequest($where, $method, $op, $params, $body);

        $codes = array_map('strval', array_keys((array) ($op['responses'] ?? [])));
        if (($op['x-ork-idempotent'] ?? null) === 'required') {
            if (!$this->hasHeader($params, 'Idempotency-Key')) {
                $this->add('RS-03', $where, 'x-ork-idempotent: required operations declare the Idempotency-Key header parameter');
            }
            if (!in_array('409', $codes, true)) {
                $this->add('RS-03', $where, 'x-ork-idempotent: required operations declare a 409 response');
            }
        }
        if (($op['x-ork-if-match'] ?? false) === true) {
            if (!$this->hasHeader($params, 'If-Match')) {
                $this->add('RS-03', $where, 'x-ork-if-match operations declare the If-Match header parameter');
            }
            foreach (['412', '428'] as $code) {
                if (!in_array($code, $codes, true)) {
                    $this->add('RS-03', $where, "x-ork-if-match operations declare a $code response");
                }
            }
        }
        $replaces = $op['x-ork-replaces'] ?? [];
        if (!is_array($replaces)) {
            $this->add('MAP-01', $where, 'x-ork-replaces must be a list');
            return;
        }
        $seen = [];
        foreach ($replaces as $entry) {
            if (!is_string($entry) || preg_match('/^[A-Za-z]+\/[A-Za-z0-9]+$/', $entry) !== 1) {
                $this->add('MAP-01', $where, 'x-ork-replaces entry must match ^[A-Za-z]+/[A-Za-z0-9]+$, got ' . json_encode($entry));
            } elseif (isset($seen[$entry])) {
                $this->add('MAP-01', $where, "x-ork-replaces repeats $entry");
            }
            if (is_string($entry)) {
                $seen[$entry] = true;
            }
        }
    }

    private function opBasics(string $where, array $op, string $method): void
    {
        $summary = $op['summary'] ?? null;
        if (!is_string($summary) || trim($summary) === '' || mb_strlen($summary) > 80) {
            $this->add('OP-02', $where, 'summary is required, at most 80 characters');
        }
        $description = $this->descriptionWithoutAccessLine($op, strtolower($method));
        if (mb_strlen(trim($description)) < 40) {
            $this->add('OP-02', $where, 'description is required, at least 40 characters (not counting the generated Access line)');
        }
        $tags = $op['tags'] ?? null;
        $declared = array_map(static fn ($t): string => (string) ($t['name'] ?? ''), (array) ($this->doc['tags'] ?? []));
        if (!is_array($tags) || count($tags) !== 1 || !in_array($tags[0] ?? null, $declared, true)) {
            $this->add('OP-03', $where, 'exactly one tag, from the navigation manifest (tools/api-spec/nav); got ' . json_encode($tags));
        }
    }

    private function descriptionWithoutAccessLine(array $op, string $method): string
    {
        $description = is_string($op['description'] ?? null) ? $op['description'] : '';
        $line = SpecWriter::accessLine($op, $method);
        if ($description === $line) {
            return '';
        }
        $suffix = "\n\n" . $line;
        if (strlen($description) >= strlen($suffix) && substr($description, -strlen($suffix)) === $suffix) {
            return substr($description, 0, -strlen($suffix));
        }
        return $description;
    }

    private function opPath(string $where, string $path): void
    {
        // `/v2` itself is the API root; every other path is /v2/<something>, never with a trailing slash.
        if ($path !== '/v2' && (preg_match('#^/v2/[a-z0-9{}_./-]+$#', $path) !== 1 || substr($path, -1) === '/')) {
            $this->add('OP-11', $where, 'path must match ^/v2/[a-z0-9{}_./-]+$ and have no trailing slash');
        }
        foreach (explode('/', $path) as $segment) {
            if (preg_match('/^\{(.*)\}/', $segment, $m) === 1) {
                if (preg_match('/^[a-z][a-z0-9_]*$/', $m[1]) !== 1) {
                    $this->add('OP-11', $where, "path parameter {$m[1]} must be snake_case");
                }
            } elseif (in_array($segment, self::PATH_VERB_DENY, true)) {
                $this->add('OP-11', $where, "path segment '$segment' is a verb; name the resource instead");
            }
        }
    }

    /**
     * The policy and scope of every type the path serves: one entry ('' as its key) for a plain route, or one per
     * type when either is chosen by a path parameter (RouteCases). OP-20: `by` names a path parameter with an enum,
     * and `when` has a rule for exactly the values of that enum, so no type is left without a rule or silently dead.
     *
     * @return array<string,array{policy:mixed,scope:mixed}>
     */
    private function routeCases(string $where, mixed $policy, mixed $scope, array $params): array
    {
        $rules = array_filter(['x-ork-policy' => $policy, 'x-ork-scope' => $scope], RouteCases::is(...));
        if ($rules === []) {
            return ['' => ['policy' => $policy, 'scope' => $scope]];
        }
        $names = [];
        $types = [];
        foreach ($rules as $key => $rule) {
            $name = RouteCases::parameter($rule);
            $names[$name] = true;
            foreach ($params as ['p' => $p]) {
                if (($p['in'] ?? '') === 'path' && ($p['name'] ?? '') === $name) {
                    $types = array_map('strval', (array) ($p['schema']['enum'] ?? []));
                }
            }
            $when = is_array($rule['when'] ?? null) ? array_map('strval', array_keys($rule['when'])) : [];
            if ($types === [] || count($rule) !== 2 || count($names) !== 1 || array_diff($types, $when) !== [] || array_diff($when, $types) !== []) {
                $this->add('OP-20', $where, "$key chosen by type is {by: path.<parameter>, when: {<type>: <rule>}} with one rule for each value of that path parameter's enum");
                return [];
            }
        }
        $cases = [];
        foreach ($types as $type) {
            $cases[$type] = [
                'policy' => RouteCases::is($policy) ? $policy['when'][$type] : $policy,
                'scope' => RouteCases::is($scope) ? $scope['when'][$type] : $scope,
            ];
        }
        return $cases;
    }

    /** @return list<string> every policy name used, leaves of any/all included */
    private function policyLeaves(string $where, mixed $policy): array
    {
        if (!is_array($policy) || $policy === []) {
            $this->add('OP-06', $where, 'x-ork-policy is required');
            return [];
        }
        foreach (['any', 'all'] as $combinator) {
            if (array_key_exists($combinator, $policy)) {
                if (!is_array($policy[$combinator]) || $policy[$combinator] === [] || !array_is_list($policy[$combinator]) || count($policy) !== 1) {
                    $this->add('OP-06', $where, "x-ork-policy $combinator must be the only key and a non-empty list of policies");
                    return [];
                }
                $out = [];
                foreach ($policy[$combinator] as $child) {
                    $out = array_merge($out, $this->policyLeaves($where, $child));
                }
                return $out;
            }
        }
        $name = $policy['name'] ?? null;
        if (!is_string($name) || !in_array($name, PolicyRegistry::NAMES, true)) {
            $this->add('OP-06', $where, 'unknown policy ' . json_encode($name) . '; known: ' . implode(', ', PolicyRegistry::NAMES));
            return [];
        }
        $this->policyArguments($where, $name, $policy);
        return [$name];
    }

    /**
     * OP-14: the leaf's arguments against the policy's declared ARGS (required, optional, enum literals),
     * the same test PolicyEngine::checkArgs runs at request time. Strings holding a path/query/body reference
     * and fact nodes (arrays) are not literals, so enums apply to literals only.
     */
    private function policyArguments(string $where, string $name, array $leaf): void
    {
        $spec = self::policyArgs($name);
        $given = array_values(array_diff(array_map('strval', array_keys($leaf)), ['name']));
        $unknown = array_diff($given, $spec['required'], $spec['optional']);
        if ($unknown !== []) {
            $this->add('OP-14', $where, "policy $name has unknown argument(s) " . implode(', ', $unknown)
                . '; declared: ' . (implode(', ', array_merge($spec['required'], $spec['optional'])) ?: 'none'));
        }
        $missing = array_diff($spec['required'], $given);
        if ($missing !== []) {
            $this->add('OP-14', $where, "policy $name is missing required argument(s) " . implode(', ', $missing));
        }
        foreach ($leaf as $arg => $v) {
            if (is_array($v) && array_key_exists('fact', $v)) {
                $this->factReference($where, $name, (string) $arg, $v);
            }
        }
        foreach ($spec['enum'] as $arg => $allowed) {
            $v = $leaf[$arg] ?? null;
            $literal = $v !== null && !is_array($v) && !(is_string($v) && preg_match('/^(path|query|body)\.[A-Za-z0-9_.]+$/', $v) === 1);
            if ($literal && !in_array($v, $allowed, true)) {
                $this->add('OP-14', $where, "policy $name argument $arg must be one of " . implode('|', $allowed) . ', got ' . json_encode($v));
            }
        }
    }

    /**
     * OP-14: the inside of a fact reference. Keys are limited to fact, id, field and parent (a misspelt `parent`
     * would silently drop the parent-ownership check at request time); fact, id and field are required strings;
     * id and parent are references (checked by OP-06 with every other reference) and may nest a fact reference.
     * The kind of fact is not checked here: the engine owns that list.
     */
    private function factReference(string $where, string $policy, string $arg, array $fact, int $depth = 0): void
    {
        $at = "policy $policy argument $arg fact reference";
        $unknown = array_diff(array_map('strval', array_keys($fact)), ['fact', 'id', 'field', 'parent']);
        if ($unknown !== []) {
            $this->add('OP-14', $where, "$at has unknown key(s) " . implode(', ', $unknown) . '; allowed: fact, id, field, parent');
        }
        foreach (['fact', 'id', 'field'] as $key) {
            if (!isset($fact[$key]) || !is_string($fact[$key]) || $fact[$key] === '') {
                if (!(($key === 'id') && isset($fact[$key]) && is_array($fact[$key]) && array_key_exists('fact', $fact[$key]))) {
                    $this->add('OP-14', $where, "$at needs a string $key");
                }
            }
        }
        if (isset($fact['parent']) && is_array($fact['parent'])) {
            $this->add('OP-14', $where, "$at parent must be a path./query./body. reference, not a fact reference");
        }
        if ($depth < 8 && isset($fact['id']) && is_array($fact['id']) && array_key_exists('fact', $fact['id'])) {
            $this->factReference($where, $policy, $arg, $fact['id'], $depth + 1);
        }
    }

    /**
     * The declared ARGS of a registered policy, DB-free: the class file only holds constants. The registry's
     * name => class map is private, so it is read by reflection rather than copied.
     *
     * @return array{required: list<string>, optional: list<string>, enum: array<string, list<string>>}
     */
    private static function policyArgs(string $name): array
    {
        $classes = (new \ReflectionClass(PolicyRegistry::class))->getConstant('CLASSES');
        $class = 'Ork\\Api\\Policy\\Policies\\' . ($classes[$name] ?? '');
        $args = defined($class . '::ARGS') ? constant($class . '::ARGS') : ['required' => [], 'optional' => []];
        return ['required' => $args['required'], 'optional' => $args['optional'], 'enum' => $args['enum'] ?? []];
    }

    private function opAccess(string $where, string $method, array $op, array $leaves, mixed $top, mixed $scope): void
    {
        $security = $op['security'] ?? null;
        $hasEmpty = false;
        if (!is_array($security) || $security === []) {
            $this->add('OP-04', $where, 'security must be declared explicitly');
            $security = [];
        } else {
            foreach ($security as $req) {
                $hasEmpty = $hasEmpty || $req === [];
            }
        }
        $isPublic = $top === 'public';
        // Calendar_item.view decides for itself (it answers a key-less caller), like link_token.
        $viewDecides = $top === 'calendar_item.view';
        $two = [[], ['orkKey' => []]];
        $three = [[], ['orkKey' => []], ['orkKey' => [], 'bearer' => []]];
        if ($hasEmpty && $security !== $two && $security !== $three) {
            $this->add('OP-04', $where, "an empty requirement is only allowed as exactly [[], ['orkKey' => []]] or [[], ['orkKey' => []], ['orkKey' => [], 'bearer' => []]]");
        }
        if ($hasEmpty && !$isPublic && !$viewDecides) {
            $this->add('OP-04', $where, 'an empty security requirement is allowed only with policy public or calendar_item.view');
        }
        // M1: the three-element form declares what an actor adds in x-ork-actor-adds (the build appends it to the
        // description); the annotation exists only with that form.
        $adds = $op['x-ork-actor-adds'] ?? null;
        if ($security === $three) {
            if (!is_string($adds) || trim($adds) === '' || strlen($adds) > 300) {
                $this->add('OP-04', $where, 'the three-element security form needs x-ork-actor-adds: a non-empty text (at most 300 characters) saying what a Bearer adds');
            }
        } elseif (array_key_exists('x-ork-actor-adds', $op)) {
            $this->add('OP-04', $where, 'x-ork-actor-adds is only for the three-element security form');
        }

        if (!is_string($scope) || ($scope !== 'public' && !in_array($scope, Scopes::ALL, true))) {
            $this->add('OP-05', $where, 'x-ork-scope must be one of Scopes::ALL or public, got ' . json_encode($scope));
        }

        // OP-07. `public` scope is also held by link_token routes (OP-10), so the equivalence is: policy public
        // <=> security has the empty requirement, and scope public <=> policy public or link_token.
        if ($isPublic !== $hasEmpty && !$viewDecides) {
            $this->add('OP-07', $where, 'policy public and the empty security requirement go together');
        }
        if ($viewDecides && $scope === 'public' && !$hasEmpty) {
            $this->add('OP-07', $where, 'scope public on calendar_item.view needs the empty security requirement (a key-less caller is accepted)');
        }
        if ($viewDecides && $hasEmpty && $scope !== 'public') {
            $this->add('OP-07', $where, 'the empty security requirement on calendar_item.view needs scope public (a key-less caller must pass the scope check)');
        }
        if ($isPublic && $scope !== 'public') {
            $this->add('OP-07', $where, 'policy public requires scope public');
        }
        if ($scope === 'public' && $top !== 'public' && $top !== 'link_token' && !$viewDecides) {
            $this->add('OP-07', $where, 'scope public requires policy public, link_token or calendar_item.view');
        }
        if ($isPublic === false && in_array('public', $leaves, true)) {
            $this->add('OP-07', $where, 'policy public cannot be combined inside any/all');
        }
        $needsBearer = array_diff($leaves, ['public', 'key', 'link_token', 'calendar_item.view']) !== [];
        $hasBearer = false;
        foreach ($security as $req) {
            $hasBearer = $hasBearer || (is_array($req) && array_key_exists('bearer', $req));
        }
        if ($needsBearer && !$hasBearer) {
            $this->add('OP-07', $where, 'policies other than public, key, link_token and calendar_item.view require the bearer security requirement');
        }

        $cost = $op['x-ork-cost'] ?? null;
        if (!in_array($cost, self::COSTS, true) || !is_int($cost)) {
            $this->add('OP-08', $where, 'x-ork-cost must be 1, 5 or 25, got ' . json_encode($cost));
        }

        if (array_key_exists('x-ork-cache', $op)) {
            if ($method !== 'GET') {
                $this->add('OP-09', $where, 'x-ork-cache is only for GET');
                $this->add('OP-10', $where, 'non-GET operations declare no x-ork-cache');
            }
            if ($top !== 'public' && $top !== 'key') {
                $this->add('OP-09', $where, 'x-ork-cache is only for policy public or key');
            }
        }
        if ($method !== 'GET' && $scope === 'public' && $top !== 'link_token') {
            $this->add('OP-10', $where, 'a non-GET operation cannot have scope public unless its policy is link_token');
        }
    }

    /**
     * OP-13: every operation whose policy tree includes `key` declares x-ork-person-level (boolean), and no other
     * operation declares it (the flag only prices anonymous `key` calls).
     */
    private function opPersonLevel(string $where, array $op, array $leaves): void
    {
        $declared = array_key_exists('x-ork-person-level', $op);
        if ($declared && !is_bool($op['x-ork-person-level'])) {
            $this->add('OP-13', $where, 'x-ork-person-level must be true or false');
        } elseif ($declared && !in_array('key', $leaves, true)) {
            $this->add('OP-16', $where, 'x-ork-person-level is only for operations whose policy includes key (omit it elsewhere)');
        } elseif (!$declared && in_array('key', $leaves, true)) {
            $this->add('OP-13', $where, 'operations whose policy includes key declare x-ork-person-level: true|false (anonymous cost 5 on person-level routes)');
        }
    }

    /**
     * OP-18: `x-ork-audit` is `respondent` or absent, and it is declared exactly on the
     * `surveys:respond` operations. Every such route, a write or a read, would otherwise leave an audit, idempotency or usage
     * row that dates a player's answering; on any other route the flag would drop that route's own audit trail.
     */
    private function opAudit(string $where, array $op, mixed $scope): void
    {
        $declared = array_key_exists('x-ork-audit', $op);
        if ($declared && $op['x-ork-audit'] !== 'respondent') {
            $this->add('OP-18', $where, 'x-ork-audit must be respondent, got ' . json_encode($op['x-ork-audit']));
        } elseif ($scope === 'surveys:respond' && !$declared) {
            $this->add('OP-18', $where, 'surveys:respond operations declare x-ork-audit: respondent (no trail dates a player\'s answering)');
        } elseif ($declared && $scope !== 'surveys:respond') {
            $this->add('OP-18', $where, 'x-ork-audit: respondent is only for surveys:respond operations (it drops the route\'s own audit rows)');
        }
    }

    /**
     * OP-19: `x-ork-redact` is a non-empty list of top-level JSON request body property names (each one the body
     * schema declares). The idempotency request hash replaces their values with a keyed digest, as it does for
     * credential-named fields (SensitiveName), for one-time secrets whose names no rule recognises (`code`, `send_nonce`).
     */
    private function opRedact(string $where, array $op, array $body): void
    {
        if (!array_key_exists('x-ork-redact', $op)) {
            return;
        }
        $names = $op['x-ork-redact'];
        if (!is_array($names) || $names === [] || !array_is_list($names)) {
            $this->add('OP-19', $where, 'x-ork-redact must be a non-empty list of request body property names');
            return;
        }
        $props = is_array($body['schema']['properties'] ?? null) ? $body['schema']['properties'] : [];
        foreach ($names as $name) {
            if (!is_string($name) || !array_key_exists($name, $props)) {
                $this->add('OP-19', $where, 'x-ork-redact names ' . json_encode($name) . ', which the JSON request body does not declare');
            }
        }
    }

    /**
     * OP-15: `deprecated: true` operations declare `x-ork-successor` (an operationId or a path of this document),
     * and `x-ork-successor` appears only on deprecated operations. The kernel sends it as Link rel="successor-version".
     */
    private function opSuccessor(string $where, string $path, array $op): void
    {
        $deprecated = ($op['deprecated'] ?? false) === true;
        $declared = array_key_exists('x-ork-successor', $op);
        if ($deprecated && !$declared) {
            $this->add('OP-15', $where, 'deprecated operations declare x-ork-successor (an operationId or a path)');
        } elseif ($declared && !$deprecated) {
            $this->add('OP-15', $where, 'x-ork-successor is only for operations with deprecated: true');
        }
        if (!$declared) {
            return;
        }
        $target = $op['x-ork-successor'];
        if (!is_string($target) || $this->successorOps($target) === []) {
            $this->add('OP-15', $where, 'x-ork-successor must be the operationId or the path of another operation in this document, got ' . json_encode($target));
            return;
        }
        if ($target === $path || $target === ($op['operationId'] ?? null)) {
            $this->add('OP-15', $where, 'x-ork-successor cannot name the operation itself');
            return;
        }
        $live = array_filter($this->successorOps($target), static fn (array $o): bool => ($o['deprecated'] ?? false) !== true);
        if ($live === []) {
            $this->add('OP-15', $where, "x-ork-successor $target is itself deprecated; name the live replacement");
        }
    }

    /** @return list<array> the operations an operationId (one) or a path (every method) names in this document */
    private function successorOps(string $target): array
    {
        $out = [];
        foreach ($this->ops as [$path, , $other]) {
            if ($path === $target || ($other['operationId'] ?? null) === $target) {
                $out[] = $other;
            }
        }
        return $out;
    }

    // ----------------------------------------------------------------- parameters

    /** @return list<array{raw: array, p: array, ref: ?string}> operation-level overrides path-level, as in the compiler */
    private function parameters(string $where, array $op, array $item): array
    {
        $by = [];
        foreach ([(array) ($item['parameters'] ?? []), (array) ($op['parameters'] ?? [])] as $list) {
            foreach ($list as $raw) {
                if (!is_array($raw)) {
                    continue;
                }
                $ref = isset($raw['$ref']) && is_string($raw['$ref']) ? $raw['$ref'] : null;
                $p = $ref !== null ? $this->resolve($ref) : $raw;
                if (!is_array($p)) {
                    $this->add('PA-01', $where, 'parameter reference ' . json_encode($ref) . ' does not resolve');
                    continue;
                }
                $by[($p['in'] ?? '') . ':' . ($p['name'] ?? '')] = ['raw' => $raw, 'p' => $p, 'ref' => $ref];
            }
        }
        return array_values($by);
    }

    private function opParameters(string $where, array $params): void
    {
        foreach ($params as ['raw' => $raw, 'p' => $p, 'ref' => $ref]) {
            $name = (string) ($p['name'] ?? '');
            $in = (string) ($p['in'] ?? '');
            $at = "$where parameter $in:$name";
            if (trim((string) ($p['description'] ?? '')) === '') {
                $this->add('PA-01', $where, "parameter $in:$name needs a description");
            }
            $schema = $p['schema'] ?? null;
            if (!is_array($schema)) {
                $this->add('PA-01', $where, "parameter $in:$name needs a schema");
                continue;
            }
            if ($in === 'path') {
                if (($p['required'] ?? false) !== true) {
                    $this->add('PA-01', $where, "path parameter $name must be required");
                }
                $type = $schema['type'] ?? null;
                $bound = isset($schema['pattern']) || isset($schema['enum']);
                if ($type !== 'integer' && !($type === 'string' && $bound)) {
                    $this->add('PA-01', $where, "path parameter $name must be an integer or a pattern-bound (pattern or enum) string");
                }
                if ($ref === null || strpos($ref, '#/components/parameters/') !== 0) {
                    $this->add('PA-04', $where, "path parameter $name must be a \$ref to a shared parameter in #/components/parameters");
                }
            }
            if ($in === 'query') {
                $this->queryBounds($where, $name, $schema);
            }
            if ($in !== 'header' && $this->denied($name, $this->opId)) {
                $this->add('PA-03', $where, "parameter name '$name' is on the deny list (caller identity and privilege never come from the client)");
            }
            if (($in === 'path' || $in === 'query') && preg_match('/^[a-z][a-z0-9_]*$/', $name) !== 1) {
                $this->add('OP-11', $where, "parameter $name must be snake_case");
            }
            $this->schemaKeywords($at, $schema, $at);
        }
        // PA-04: one name, one shared parameter, document-wide.
        foreach ($params as ['p' => $p, 'ref' => $ref]) {
            if (($p['in'] ?? '') !== 'path' || $ref === null) {
                continue;
            }
            $name = (string) $p['name'];
            if (isset($this->pathRefs[$name]) && $this->pathRefs[$name] !== $ref) {
                $this->add('PA-04', $where, "path parameter $name maps to both {$this->pathRefs[$name]} and $ref");
            }
            $this->pathRefs[$name] ??= $ref;
        }
    }

    private string $opId = '';

    /** @var array<string, string> path parameter name => shared parameter ref (PA-04) */
    private array $pathRefs = [];

    private function queryBounds(string $where, string $name, array $schema): void
    {
        $type = $schema['type'] ?? null;
        if ($type === 'integer' || $type === 'number') {
            if (!isset($schema['minimum']) || !isset($schema['maximum'])) {
                $this->add('PA-02', $where, "numeric query parameter $name needs minimum and maximum");
            }
            if ($name === 'limit' && (!isset($schema['maximum']) || $schema['maximum'] > 200)) {
                $this->add('PA-02', $where, 'limit parameters cap at 200');
            }
        } elseif ($type === 'string' && !isset($schema['maxLength']) && !isset($schema['enum'])) {
            $this->add('PA-02', $where, "string query parameter $name needs maxLength or enum");
        } elseif ($type === 'array') {
            if (($schema['maxItems'] ?? null) === null) {
                $this->add('PA-05', $where, "array query parameter $name needs maxItems");
            }
        }
    }

    /** PA-05 needs the parameter object, not its schema; run over resolved parameters. */
    private function arrayStyle(string $where, array $params): void
    {
        foreach ($params as ['p' => $p]) {
            if (($p['in'] ?? '') === 'query' && ($p['schema']['type'] ?? null) === 'array'
                && (($p['style'] ?? null) !== 'form' || ($p['explode'] ?? null) !== false)) {
                $this->add('PA-05', $where, "array query parameter {$p['name']} must declare style: form and explode: false");
            }
        }
    }

    private function denied(string $name, string $context): bool
    {
        $norm = static fn (string $s): string => strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', $s));
        foreach (self::PARAM_DENY as $bad) {
            if ($norm($bad) === $norm($name)) {
                return !isset(self::PARAM_EXCEPTIONS[$context . '.' . $name]);
            }
        }
        return false;
    }

    private function hasHeader(array $params, string $name): bool
    {
        foreach ($params as ['p' => $p]) {
            if (($p['in'] ?? '') === 'header' && strcasecmp((string) ($p['name'] ?? ''), $name) === 0) {
                return true;
            }
        }
        return false;
    }

    private function sharedParameters(): void
    {
        foreach ((array) ($this->doc['components']['parameters'] ?? []) as $name => $p) {
            if (is_array($p) && ($p['in'] ?? '') === 'path' && preg_match('/^[a-z][a-z0-9_]*$/', (string) ($p['name'] ?? '')) !== 1) {
                $this->add('OP-11', "components.parameters.$name", 'shared path parameter must be snake_case');
            }
        }
    }

    // ------------------------------------------------------------------ request

    /** @return array{media: array<string, array>, json: ?array, schema: ?array} resolved requestBody */
    private function requestBody(string $where, string $method, array $op): array
    {
        $none = ['media' => [], 'json' => null, 'schema' => null];
        if (!isset($op['requestBody'])) {
            return $none;
        }
        $rb = is_array($op['requestBody']) ? $this->deref($op['requestBody']) : null;
        if (!is_array($rb)) {
            $this->add('RB-01', $where, 'requestBody does not resolve');
            return $none;
        }
        $media = (array) ($rb['content'] ?? []);
        $json = $media['application/json'] ?? null;
        $schema = is_array($json) && is_array($json['schema'] ?? null) ? $this->deref($json['schema']) : null;
        return ['media' => $media, 'json' => is_array($json) ? $json : null, 'schema' => $schema];
    }

    private function opRequest(string $where, string $method, array $op, array $params, array $body): void
    {
        $this->arrayStyle($where, $params);
        if ($body['media'] === []) {
            return;
        }
        if (in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
            foreach ($body['media'] as $type => $m) {
                $schema = is_array($m['schema'] ?? null) ? $this->deref($m['schema']) : null;
                if (!is_array($schema) || ($schema['additionalProperties'] ?? null) !== false) {
                    $this->add('RB-01', $where, "$type request body schema must declare additionalProperties: false");
                }
            }
            $json = $body['json'];
            if ($json !== null) {
                $schema = $body['schema'] ?? [];
                $hasExample = isset($json['example']) || isset($json['examples']) || isset($schema['example']) || isset($schema['examples']);
                if (!$hasExample) {
                    $this->add('RB-01', $where, 'the JSON request body needs at least one example');
                }
            }
        }
        if ($body['schema'] !== null) {
            $this->schemaKeywords($where . ' request body', $body['schema'], $where . ' request body');
            $name = (string) ($op['operationId'] ?? '');
            $this->eachProperty($body['schema'], $name, function (string $owner, string $prop) use ($where): void {
                if ($this->denied($prop, $owner)) {
                    $this->add('PA-03', $where, "request body property '$prop' is on the deny list");
                }
            });
        }
        $upload = false;
        foreach ($body['media'] as $type => $m) {
            if ($type !== 'application/json') {
                $upload = true;
            }
        }
        if ($upload) {
            if (!isset($body['media']['multipart/form-data'])) {
                $this->add('RB-03', $where, 'upload routes declare multipart/form-data');
            }
            $max = $op['x-ork-max-body'] ?? null;
            if (!is_int($max) || $max < 1 || $max > self::MAX_UPLOAD_BODY) {
                $this->add('RB-03', $where, 'upload routes declare x-ork-max-body of at most ' . self::MAX_UPLOAD_BODY . ' bytes (6 MiB), got ' . json_encode($max));
            }
        }
        if (isset($op['x-ork-max-body']) && (!is_int($op['x-ork-max-body']) || $op['x-ork-max-body'] > self::MAX_UPLOAD_BODY)) {
            $this->add('RB-03', $where, 'x-ork-max-body must be an integer of at most ' . self::MAX_UPLOAD_BODY . ' bytes (6 MiB)');
        }
    }

    /** RB-02: keywords, types, formats and patterns of a schema the kernel validator will run. */
    private function schemaKeywords(string $where, array $schema, string $at, array $stack = []): void
    {
        if (isset($schema['$ref']) && is_string($schema['$ref'])) {
            if (in_array($schema['$ref'], $stack, true)) {
                return;
            }
            $target = $this->resolve($schema['$ref']);
            if (is_array($target)) {
                $this->schemaKeywords($where, $target, $at, array_merge($stack, [$schema['$ref']]));
            }
            return;
        }
        $nullable = $this->compiler->nullableRef($schema);
        if ($nullable !== null) {
            $this->schemaKeywords($where, $nullable, $at, $stack);
            return;
        }
        $allowed = array_merge(SchemaValidator::SUPPORTED_KEYWORDS, self::DOC_KEYWORDS);
        foreach ($schema as $key => $value) {
            $key = (string) $key;
            if (!in_array($key, $allowed, true) && strncmp($key, 'x-', 2) !== 0) {
                $this->add('RB-02', $where, "keyword '$key' is not supported by the request validator (at $at)");
            }
        }
        $types = (array) ($schema['type'] ?? []);
        foreach ($types as $t) {
            if ($t !== 'null' && !in_array($t, SchemaValidator::TYPES, true)) {
                $this->add('RB-02', $where, 'type ' . json_encode($t) . " is not supported (at $at)");
            }
        }
        if (isset($schema['format']) && !in_array($schema['format'], SchemaValidator::FORMATS, true)) {
            $this->add('RB-02', $where, 'format ' . json_encode($schema['format']) . " is not supported (at $at)");
        }
        if (isset($schema['pattern']) && is_string($schema['pattern'])) {
            $reason = PatternSubset::violation($schema['pattern']);
            if ($reason !== null) {
                $this->add('RB-02', $where, "pattern {$schema['pattern']} $reason (at $at)");
            }
        }
        foreach ((array) ($schema['properties'] ?? []) as $name => $prop) {
            if (is_array($prop)) {
                $this->schemaKeywords($where, $prop, "$at.$name", $stack);
            }
        }
        if (is_array($schema['items'] ?? null)) {
            $this->schemaKeywords($where, $schema['items'], "$at.items", $stack);
        }
    }

    /** Calls $cb($owner, $propertyName, $property) for every property, following $refs ($owner is the component or $root). */
    private function eachProperty(array $schema, string $root, callable $cb, string $owner = '', array $stack = []): void
    {
        $owner = $owner === '' ? $root : $owner;
        if (isset($schema['$ref']) && is_string($schema['$ref'])) {
            if (in_array($schema['$ref'], $stack, true) || !is_array($target = $this->resolve($schema['$ref']))) {
                return;
            }
            $name = (string) substr($schema['$ref'], (int) strrpos($schema['$ref'], '/') + 1);
            $this->eachProperty($target, $root, $cb, $name, array_merge($stack, [$schema['$ref']]));
            return;
        }
        if (($nullable = $this->compiler->nullableRef($schema)) !== null) {
            $this->eachProperty($nullable, $root, $cb, $owner, $stack);
            return;
        }
        foreach ((array) ($schema['properties'] ?? []) as $name => $prop) {
            $cb($owner, (string) $name, $prop);
            if (is_array($prop)) {
                $this->eachProperty($prop, $root, $cb, $owner, $stack);
            }
        }
        if (is_array($schema['items'] ?? null)) {
            $this->eachProperty($schema['items'], $root, $cb, $owner, $stack);
        }
    }

    // ------------------------------------------------------------ policy references

    private function opPolicyRefs(string $where, mixed $policy, array $params, array $body): void
    {
        $refs = [];
        $this->policyRefs($policy, $refs);
        foreach ($refs as $ref) {
            [$loc, $rest] = explode('.', $ref, 2);
            $ok = false;
            if ($loc === 'path' || $loc === 'query') {
                foreach ($params as ['p' => $p]) {
                    $ok = $ok || (($p['in'] ?? '') === $loc && ($p['name'] ?? '') === $rest);
                }
            } elseif ($body['schema'] !== null) {
                $ok = $this->bodyHas($body['schema'], explode('.', $rest));
            }
            if (!$ok) {
                $this->add('OP-06', $where, "policy reference $ref does not resolve to a declared " . ($loc === 'body' ? 'request body property' : "$loc parameter"));
            }
        }
    }

    /** @param list<string> $out */
    private function policyRefs(mixed $node, array &$out): void
    {
        if (is_string($node) && preg_match('/^(path|query|body)\.[A-Za-z0-9_.]+$/', $node) === 1) {
            $out[] = $node;
        } elseif (is_array($node)) {
            foreach ($node as $v) {
                $this->policyRefs($v, $out);
            }
        }
    }

    private function bodyHas(array $schema, array $segments, int $guard = 0): bool
    {
        if ($segments === []) {
            return true;
        }
        $schema = $this->deref($schema);
        if (!is_array($schema) || $guard > 16) {
            return false;
        }
        if (($nullable = $this->compiler->nullableRef($schema)) !== null) {
            return $this->bodyHas($nullable, $segments, $guard + 1);
        }
        if (($schema['type'] ?? null) === 'array' && is_array($schema['items'] ?? null)) {
            return $this->bodyHas($schema['items'], $segments, $guard + 1);
        }
        $next = $schema['properties'][$segments[0]] ?? null;
        return is_array($next) && $this->bodyHas($next, array_slice($segments, 1), $guard + 1);
    }

    // ------------------------------------------------------------------ responses

    private function opResponses(string $where, string $path, string $method, array $op, array $params, array $body, array $leaves, mixed $top): void
    {
        $responses = (array) ($op['responses'] ?? []);
        $codes = array_map('strval', array_keys($responses));
        $success = array_values(array_filter($codes, static fn (string $c): bool => preg_match('/^2\d\d$/', $c) === 1));
        if ($success === []) {
            $this->add('RS-01', $where, 'at least one 2xx response is required');
        }
        $stream = ($op['x-ork-stream'] ?? false) === true;
        if (array_key_exists('x-ork-list-meta', $op)) {
            $this->listMeta($where, $op['x-ork-list-meta']);
        }
        foreach ($success as $code) {
            $response = $this->deref(is_array($responses[$code]) ? $responses[$code] : []);
            $content = (array) ($response['content'] ?? []);
            if ($stream) {
                $okStream = false;
                foreach ($content as $type => $m) {
                    $okStream = $okStream || ($type !== 'application/json' && ($m['schema']['type'] ?? null) === 'string');
                }
                if (!$okStream) {
                    $this->add('RS-01', $where, "$code: " . self::STREAM_FAILS);
                }
            } elseif ($content !== [] && ($code === '200' || $code === '201' || isset($content['application/json']))) {
                $schema = $content['application/json']['schema'] ?? [];
                $wrapped = isset($schema['allOf']);
                $ref = $schema['$ref'] ?? ($schema['allOf'][0]['$ref'] ?? null);
                if (count($content) !== 1 || !is_string($ref)
                    || preg_match('#^\#/components/schemas/([A-Za-z0-9]+)$#', $ref, $m) !== 1 || !SchemaCompiler::isEnvelope($m[1])) {
                    $this->add('RS-01', $where, "$code JSON response must be one application/json content that references a <Name>Envelope or <Name>ListEnvelope schema");
                } elseif ($wrapped !== array_key_exists('x-ork-list-meta', $op) || ($wrapped && !str_ends_with($m[1], 'ListEnvelope'))) {
                    $this->add('RS-01', $where, "$code: extra list meta is declared with x-ork-list-meta on a <Name>ListEnvelope response (the build publishes it as allOf); a hand-written allOf, or a declaration the response does not carry, is an error");
                }
            } elseif ($content === [] && ($code === '200' || $code === '201')) {
                $this->add('RS-01', $where, "$code must declare its envelope content");
            }
            if ($code === '201' && !isset($response['headers']['Location'])) {
                $this->add('RS-01', $where, '201 documents the Location header');
            }
        }
        foreach ($codes as $code) {
            if (preg_match('/^[45]\d\d$/', $code) !== 1 && $code !== 'default') {
                continue;
            }
            $ref = is_array($responses[$code]) ? ($responses[$code]['$ref'] ?? null) : null;
            if ($code === 'default' || $ref !== '#/components/responses/Problem' . $code || $this->resolve((string) $ref) === null) {
                $this->add('RS-02', $where, "error response $code must be a \$ref to #/components/responses/Problem$code");
            }
        }
        $need = [];
        // A route whose every policy leaf decides for itself (public, link_token, calendar_item.view) answers a
        // key-less or actor-less caller, so it has no 401 or 403 to declare.
        if (array_diff($leaves, self::SELF_DECIDING) !== []) {
            array_push($need, '401', '403');
        }
        foreach ($params as ['p' => $p]) {
            if (($p['in'] ?? '') === 'path') {
                $need[] = '404';
            }
        }
        if ($body['media'] !== []) {
            $need[] = '422';
        }
        foreach (array_unique($need) as $code) {
            if (!in_array($code, $codes, true)) {
                $this->add('RS-02', $where, "declare a $code response" . ($code === '401' || $code === '403' ? ' (non-public policy)' : ($code === '404' ? ' (path parameter)' : ' (request body)')));
            }
        }
    }

    /**
     * RS-01: `x-ork-list-meta` is `key => property schema`. A key is snake_case and not one the list envelope
     * already carries; a property declares a type, a description and an example (null is a valid example only for a
     * nullable type), like every response property.
     */
    private function listMeta(string $where, mixed $declared): void
    {
        if (!is_array($declared) || $declared === [] || array_is_list($declared)) {
            $this->add('RS-01', $where, 'x-ork-list-meta must be a non-empty object of meta key => property schema');
            return;
        }
        $types = ['string', 'integer', 'number', 'boolean', 'object', 'array', 'null'];
        foreach ($declared as $key => $prop) {
            $key = (string) $key;
            if (preg_match('/^[a-z][a-z0-9_]*$/', $key) !== 1 || in_array($key, Result::BASE_LIST_META, true)) {
                $this->add('RS-01', $where, "x-ork-list-meta key '$key' must be snake_case and not one of " . implode(', ', Result::BASE_LIST_META));
                continue;
            }
            $type = is_array($prop) ? ($prop['type'] ?? null) : null;
            $typeList = is_array($type) ? $type : [$type];
            if (!is_array($prop) || $typeList === [] || array_diff($typeList, $types) !== [] || in_array(null, $typeList, true)) {
                $this->add('RS-01', $where, "x-ork-list-meta.$key declares a type (one of " . implode(', ', $types) . ')');
                continue;
            }
            if (!is_string($prop['description'] ?? null) || mb_strlen(trim($prop['description'])) < 10) {
                $this->add('RS-01', $where, "x-ork-list-meta.$key declares a description of at least 10 characters");
            }
            if (!array_key_exists('example', $prop) || ($prop['example'] === null && !in_array('null', $typeList, true))) {
                $this->add('RS-01', $where, "x-ork-list-meta.$key declares an example");
            }
        }
    }

    // -------------------------------------------------------------------- schemas

    /** @return array{0: array<string, true>, 1: array<string, true>} component schemas reachable from responses and from request bodies */
    private function reachable(): array
    {
        $resp = [];
        $req = [];
        foreach ($this->ops as [, , $op]) {
            foreach ((array) ($op['responses'] ?? []) as $r) {
                $r = is_array($r) ? $this->deref($r) : null;
                foreach ((array) ($r['content'] ?? []) as $m) {
                    if (is_array($m['schema'] ?? null)) {
                        $this->collect($m['schema'], $resp);
                    }
                }
            }
            $rb = is_array($op['requestBody'] ?? null) ? $this->deref($op['requestBody']) : null;
            foreach ((array) ($rb['content'] ?? []) as $m) {
                if (is_array($m['schema'] ?? null)) {
                    $this->collect($m['schema'], $req);
                }
            }
        }
        return [$resp, $req];
    }

    /** @param array<string, true> $set */
    private function collect(array $schema, array &$set): void
    {
        if (isset($schema['$ref']) && is_string($schema['$ref'])) {
            if (preg_match('#^\#/components/schemas/([A-Za-z0-9_.-]+)$#', $schema['$ref'], $m) !== 1 || isset($set[$m[1]])) {
                return;
            }
            $set[$m[1]] = true;
            $target = $this->resolve($schema['$ref']);
            if (is_array($target)) {
                $this->collect($target, $set);
            }
            return;
        }
        foreach (['properties'] as $k) {
            foreach ((array) ($schema[$k] ?? []) as $prop) {
                if (is_array($prop)) {
                    $this->collect($prop, $set);
                }
            }
        }
        foreach (['items', 'additionalProperties', 'not'] as $k) {
            if (is_array($schema[$k] ?? null)) {
                $this->collect($schema[$k], $set);
            }
        }
        foreach (['oneOf', 'anyOf', 'allOf'] as $k) {
            foreach ((array) ($schema[$k] ?? []) as $sub) {
                if (is_array($sub)) {
                    $this->collect($sub, $set);
                }
            }
        }
    }

    private function schemas(array $response, array $request): void
    {
        $names = array_map('strval', array_keys((array) ($this->doc['components']['schemas'] ?? [])));
        sort($names, SORT_STRING);
        $folded = [];
        foreach ($names as $name) {
            $where = "components.schemas.$name";
            if (preg_match('/^[A-Z][A-Za-z0-9]*$/', $name) !== 1) {
                $this->add('SC-04', $where, 'schema names are PascalCase');
            }
            if (isset($folded[strtolower($name)])) {
                $this->add('SC-04', $where, "schema name collides with {$folded[strtolower($name)]} when case is ignored");
            }
            $folded[strtolower($name)] = $name;
            $schema = $this->doc['components']['schemas'][$name];
            if (!is_array($schema)) {
                continue;
            }
            if (!SchemaCompiler::isSynthesised($name)) {
                $this->propertyRules($name, $where, $schema, isset($response[$name]), $schema);
            }
        }
    }

    /**
     * SC-01, SC-02, SC-03, SC-04 (inline objects), SC-05 over one schema and its inline nested properties.
     */
    private function propertyRules(string $component, string $where, array $schema, bool $inResponse, array $root): void
    {
        $props = (array) ($schema['properties'] ?? []);
        $required = (array) ($schema['required'] ?? []);
        foreach ($props as $name => $prop) {
            $name = (string) $name;
            $at = "$where.$name";
            if (!is_array($prop)) {
                continue;
            }
            $isRef = isset($prop['$ref']) || $this->compiler->nullableRef($prop) !== null;
            if (trim((string) ($prop['description'] ?? '')) === '') {
                $this->add('SC-01', $at, 'property needs a description');
            }
            if (!$isRef && !isset($prop['type'])) {
                $this->add('SC-01', $at, 'property needs a type');
            }
            if (!$isRef && !$this->exampleCovered($name, $prop, $root)) {
                $this->add('SC-01', $at, 'property needs an example (or an object-level example covering it)');
            }
            if (!$inResponse) {
                $this->recurse($component, $at, $prop, $inResponse, $root);
                continue;
            }
            $vis = $this->visibilityOf($prop);
            $known = [Tier::PUBLIC, Tier::AUTHENTICATED, Tier::SELF, Tier::OFFICER, Tier::ADMIN];
            if (!is_string($vis) || (!in_array($vis, $known, true) && !$this->rules->has($vis))) {
                $this->add('SC-02', $at, 'x-ork-visibility must be a tier or a named rule, got ' . json_encode($vis));
            } elseif (!in_array($component, self::SC05_EXEMPT, true)) {
                $isRequired = in_array($name, $required, true);
                if ($vis === Tier::PUBLIC && !$isRequired) {
                    $this->add('SC-05', $at, 'a public property must be listed in required');
                } elseif ($vis !== Tier::PUBLIC && $isRequired) {
                    $this->add('SC-05', $at, "a property above public ($vis) must not be in required");
                }
            }
            if (in_array($name, self::RESPONSE_DENY, true) && !isset(self::RESPONSE_EXCEPTIONS[$component][$name])) {
                $this->add('SC-03', $at, "response property '$name' is on the deny list (credentials and secrets are never returned)");
            }
            $types = (array) ($prop['type'] ?? []);
            $inlineObject = !$isRef && in_array('object', $types, true);
            $inlineArrayObject = !$isRef && in_array('array', $types, true) && is_array($prop['items'] ?? null)
                && !isset($prop['items']['$ref']) && in_array('object', (array) ($prop['items']['type'] ?? []), true);
            if ($inlineObject || $inlineArrayObject) {
                $this->add('SC-04', $at, 'no inline anonymous object schemas in responses: name the schema and reference it');
            }
            $this->recurse($component, $at, $prop, $inResponse, $root);
        }
    }

    private function recurse(string $component, string $at, array $prop, bool $inResponse, array $root): void
    {
        if (isset($prop['properties'])) {
            $this->propertyRules($component, $at, $prop, $inResponse, $root);
        }
        if (is_array($prop['items'] ?? null) && isset($prop['items']['properties'])) {
            $this->propertyRules($component, "$at.items", $prop['items'], $inResponse, $root);
        }
    }

    private function exampleCovered(string $name, array $prop, array $root): bool
    {
        if (array_key_exists('example', $prop) || array_key_exists('examples', $prop)) {
            return true;
        }
        if (isset($prop['properties'])) {
            return true; // its own properties carry the examples
        }
        if (is_array($prop['items'] ?? null) && (isset($prop['items']['$ref']) || isset($prop['items']['properties']))) {
            return true;
        }
        return is_array($root['example'] ?? null) && array_key_exists($name, $root['example']);
    }

    /** A property's visibility; a bare $ref falls back to the component's own, as the compiler does. */
    private function visibilityOf(array $prop): mixed
    {
        if (array_key_exists('x-ork-visibility', $prop)) {
            return $prop['x-ork-visibility'];
        }
        $ref = $prop['$ref'] ?? ($this->compiler->nullableRef($prop)['$ref'] ?? null);
        $target = is_string($ref) ? $this->resolve($ref) : null;
        return is_array($target) ? ($target['x-ork-visibility'] ?? null) : null;
    }

    /** SC-06 over every schema in the document, plus the enum value shape. */
    private function composition(): void
    {
        foreach ($this->allSchemas() as [$where, $schema]) {
            $this->walk($where, $schema);
        }
    }

    /** @return iterable<array{0: string, 1: array}> */
    private function allSchemas(): iterable
    {
        $c = (array) ($this->doc['components'] ?? []);
        foreach ((array) ($c['schemas'] ?? []) as $n => $s) {
            yield ["components.schemas.$n", $s];
        }
        $media = function (string $where, mixed $holder): iterable {
            foreach ((array) (is_array($holder) ? ($holder['content'] ?? []) : []) as $type => $m) {
                if (is_array($m['schema'] ?? null)) {
                    yield ["$where $type", $m['schema']];
                }
            }
            foreach ((array) (is_array($holder) ? ($holder['headers'] ?? []) : []) as $h => $header) {
                if (is_array($header['schema'] ?? null)) {
                    yield ["$where header $h", $header['schema']];
                }
            }
        };
        foreach ((array) ($c['parameters'] ?? []) as $n => $p) {
            if (is_array($p['schema'] ?? null)) {
                yield ["components.parameters.$n", $p['schema']];
            }
        }
        foreach ((array) ($c['responses'] ?? []) as $n => $r) {
            yield from $media("components.responses.$n", $r);
        }
        foreach ((array) ($c['requestBodies'] ?? []) as $n => $r) {
            yield from $media("components.requestBodies.$n", $r);
        }
        foreach ($this->ops as [$path, $method, $op, $item]) {
            $where = "$method $path";
            foreach (array_merge((array) ($item['parameters'] ?? []), (array) ($op['parameters'] ?? [])) as $p) {
                if (is_array($p['schema'] ?? null)) {
                    yield ["$where parameter {$p['name']}", $p['schema']];
                }
            }
            yield from $media("$where request", $op['requestBody'] ?? null);
            foreach ((array) ($op['responses'] ?? []) as $code => $r) {
                // The published list-meta wrapper is the one sanctioned allOf; its declared properties are
                // checked by RS-01, and the envelope it wraps is walked as the bare reference.
                if (array_key_exists('x-ork-list-meta', $op) && isset($r['content']['application/json']['schema']['allOf'][0]['$ref'])) {
                    $r['content']['application/json']['schema'] = ['$ref' => $r['content']['application/json']['schema']['allOf'][0]['$ref']];
                }
                yield from $media("$where $code", $r);
            }
        }
    }

    private function walk(string $where, array $schema): void
    {
        foreach (['oneOf', 'anyOf', 'allOf', 'not'] as $k) {
            if (array_key_exists($k, $schema) && !($k === 'oneOf' && $this->compiler->nullableRef($schema) !== null)) {
                $this->add('SC-06', $where, "'$k' is not allowed; the only composition is the nullable reference oneOf: [{\$ref: X}, {type: 'null'}]");
            }
        }
        foreach ((array) ($schema['enum'] ?? []) as $value) {
            if (is_string($value) && preg_match('/^[a-z0-9_]+$/', $value) !== 1) {
                $this->add('SC-06', $where, "enum value '$value' must match ^[a-z0-9_]+$");
            }
        }
        foreach ((array) ($schema['properties'] ?? []) as $n => $prop) {
            if (is_array($prop)) {
                $this->walk("$where.$n", $prop);
            }
        }
        foreach (['items', 'additionalProperties', 'not'] as $k) {
            if (is_array($schema[$k] ?? null)) {
                $this->walk("$where.$k", $schema[$k]);
            }
        }
        foreach (['oneOf', 'anyOf', 'allOf'] as $k) {
            foreach ((array) ($schema[$k] ?? []) as $i => $sub) {
                if (is_array($sub)) {
                    $this->walk("$where.$k.$i", $sub);
                }
            }
        }
    }

    // ----------------------------------------------------------- never-store, DOC-01

    private function neverStore(): void
    {
        $ids = [];
        foreach ($this->ops as [$path, $method, $op]) {
            if (is_string($op['operationId'] ?? null)) {
                $ids[$op['operationId']] = true;
            }
            if (in_array("$method $path", self::SESSION_PATHS, true) && !in_array($op['operationId'] ?? null, Idempotency::NEVER_STORE, true)) {
                $this->add('DOC-03', "$method $path", 'this operation returns a credential, so its operationId must be listed in Idempotency::NEVER_STORE (renaming it would start storing credentials)');
            }
        }
        foreach (Idempotency::NEVER_STORE as $name) {
            if (!isset($ids[$name]) && !in_array($name, self::RESERVED_NEVER_STORE, true)) {
                $this->add('DOC-03', 'Idempotency::NEVER_STORE', "'$name' is neither a compiled operationId nor a reserved credential operation name (a rename would silently re-enable storing credentials)");
            }
        }
    }

    private function resourceMethods(string $dir, string $namespace): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $handled = [];
        foreach ($this->handlers as [$class, $method]) {
            $handled[ltrim($class, '\\') . '::' . $method] = true;
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        $files = [];
        foreach ($it as $file) {
            if ($file->isFile() && substr($file->getFilename(), -4) === '.php') {
                $files[] = $file->getPathname();
            }
        }
        sort($files);
        foreach ($files as $file) {
            $relative = substr($file, strlen(rtrim($dir, '/')) + 1, -4);
            $class = $namespace . '\\' . str_replace('/', '\\', $relative);
            if (!class_exists($class)) {
                $this->add('DOC-01', $file, "class $class is not loadable");
                continue;
            }
            $ref = new \ReflectionClass($class);
            foreach ($ref->getMethods(\ReflectionMethod::IS_PUBLIC) as $m) {
                if ($m->getDeclaringClass()->getName() !== $ref->getName() || strncmp($m->getName(), '__', 2) === 0) {
                    continue;
                }
                if (!isset($handled[$ref->getName() . '::' . $m->getName()])) {
                    $this->add('DOC-01', $class . '::' . $m->getName(), 'public method has no operation attribute (make it private/protected, or declare the operation)');
                }
            }
        }
    }

    private function handler(string $where, array $op): void
    {
        $id = $op['operationId'] ?? null;
        if (!is_string($id) || !isset($this->handlers[$id])) {
            $this->add('OP-12', $where, 'operation has no handler method');
            return;
        }
        [$class, $method] = $this->handlers[$id];
        try {
            $m = new \ReflectionMethod($class, $method);
        } catch (\ReflectionException $e) {
            $this->add('OP-12', $where, "handler $class::$method does not exist");
            return;
        }
        $types = array_map(static fn (\ReflectionParameter $p): string => $p->getType() instanceof \ReflectionNamedType ? $p->getType()->getName() : '?', $m->getParameters());
        $return = $m->getReturnType() instanceof \ReflectionNamedType ? $m->getReturnType()->getName() : '?';
        if (!$m->isPublic() || $m->isStatic() || $types !== [Request::class, Context::class] || $return !== Result::class) {
            $this->add('OP-12', $where, "handler $class::$method must be public with the signature (Request, Context): Result");
        }
    }

    // -------------------------------------------------------------------- helpers

    /** @return array|null the component a `#/components/<section>/<name>` reference points at */
    private function resolve(string $ref): ?array
    {
        if (preg_match('#^\#/components/([A-Za-z]+)/([A-Za-z0-9_.-]+)$#', $ref, $m) !== 1) {
            return null;
        }
        $target = $this->doc['components'][$m[1]][$m[2]] ?? null;
        return is_array($target) ? $target : null;
    }

    /** Follows a chain of $refs (cycle-safe). */
    private function deref(array $node): ?array
    {
        $seen = [];
        while (isset($node['$ref']) && is_string($node['$ref'])) {
            if (isset($seen[$node['$ref']])) {
                return null;
            }
            $seen[$node['$ref']] = true;
            $node = $this->resolve($node['$ref']);
            if ($node === null) {
                return null;
            }
        }
        return $node;
    }
}

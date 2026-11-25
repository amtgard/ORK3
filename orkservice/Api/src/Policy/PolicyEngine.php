<?php

declare(strict_types=1);

namespace Ork\Api\Policy;

use Ork\Api\Auth\Principal;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;

/**
 * Evaluates a route's x-ork-policy (a policy, or an `all`/`any` tree of them) before
 * the handler. Every fact reference that carries a `parent` is resolved first, in every
 * leaf of the tree (including leaves that will be skipped for a missing or restricted
 * actor), so a child id that does not belong to its path parent is a 404 whatever any
 * branch would decide (BOLA defence). Leaves' remaining arguments are checked against the
 * policy's declared ARGS and resolved only for leaves that will be evaluated.
 */
final class PolicyEngine
{
    private const REF = '/^(path|query|body)\.([A-Za-z0-9_]+(?:\.[A-Za-z0-9_]+)*)$/';

    /** @var callable|null fn(Decision, Principal, Request): void, called for every denial of an authenticated actor */
    private $denialSink = null;

    public function __construct(private readonly PolicyRegistry $registry)
    {
    }

    /** Replaces the default `authz.denied_burst` audit write (tests). */
    public function onDenied(callable $sink): self
    {
        $this->denialSink = $sink;
        return $this;
    }

    /** Throws Problem. */
    public function enforce(array $routePolicy, Principal $p, Request $r): void
    {
        try {
            $plan = $this->plan($routePolicy, $p, $r);
        } catch (FactMiss $e) {
            $this->refuse(Decision::notFound(), $p, $r);
            return;
        }
        $decision = $this->evaluate($plan, $p, $r);
        if (!$decision->isAllowed()) {
            $this->refuse($decision, $p, $r);
        }
    }

    /**
     * @return array{op:string,nodes:array}|array{op:'leaf',policy:Policy,args:array,skip:?Decision}
     */
    private function plan(array $node, Principal $p, Request $r): array
    {
        if (isset($node['all']) || isset($node['any'])) {
            $op = isset($node['all']) ? 'all' : 'any';
            $children = $node[$op];
            if (count($node) !== 1 || !is_array($children) || $children === []) {
                throw new \InvalidArgumentException('Malformed policy combinator');
            }
            return ['op' => $op, 'nodes' => array_map(fn ($c) => $this->plan($c, $p, $r), array_values($children))];
        }
        $name = $node['name'] ?? null;
        if (!is_string($name)) {
            throw new \InvalidArgumentException('A policy entry needs a name');
        }
        $policy = $this->registry->get($name);
        $bad = $this->checkArgs($policy, $node);
        // A caller who could not pass the leaf anyway learns nothing from a 404 on its plain facts
        // (parent-bearing facts are still verified below).
        $skip = $bad;
        if ($skip === null && $policy instanceof ActorPolicy) {
            if (!$p->hasActor()) {
                $skip = Decision::unauthenticated();
            } else {
                $restricted = PolicySupport::restricted($p->actorId);
                if ($restricted === null) {
                    $skip = Decision::unauthenticated();
                } elseif ($restricted) {
                    $skip = Decision::deny('account_restricted');
                }
            }
        }
        $args = [];
        $fromFact = [];
        foreach ($node as $k => $v) {
            if ($k === 'name') {
                continue;
            }
            $isFact = is_array($v) && array_key_exists('fact', $v);
            if ($skip === null || ($isFact && array_key_exists('parent', $v))) {
                $args[$k] = $this->resolve($v, $r);
                if ($isFact) {
                    $fromFact[] = (string)$k;
                }
            }
        }
        if ($fromFact !== []) {
            $args['_facts'] = $fromFact;
        }
        return ['op' => 'leaf', 'policy' => $policy, 'args' => $args, 'skip' => $skip];
    }

    /**
     * Checks a leaf against the policy's declared ARGS (required, optional, enum). An unknown or
     * missing argument, or a literal outside an enum, is a route-configuration error: LogicException
     * in DEV/TEST, a denial in production. Values that come from the request are not checked here;
     * the policy denies a value outside its enum.
     */
    private function checkArgs(Policy $policy, array $node): ?Decision
    {
        $spec = defined($policy::class . '::ARGS') ? $policy::ARGS : ['required' => [], 'optional' => []];
        $given = array_diff(array_keys($node), ['name']);
        $problem = null;
        $unknown = array_diff($given, $spec['required'], $spec['optional']);
        $missing = array_diff($spec['required'], $given);
        if ($unknown !== []) {
            $problem = 'unknown argument(s) ' . implode(', ', $unknown);
        } elseif ($missing !== []) {
            $problem = 'missing argument(s) ' . implode(', ', $missing);
        } else {
            foreach ($spec['enum'] ?? [] as $arg => $allowed) {
                $v = $node[$arg] ?? null;
                $literal = $v !== null && !is_array($v) && !(is_string($v) && preg_match(self::REF, $v) === 1);
                if ($literal && !in_array($v, $allowed, true)) {
                    $problem = "argument {$arg} must be one of " . implode('|', $allowed);
                }
            }
        }
        if ($problem === null) {
            return null;
        }
        $env = getenv('ENVIRONMENT');
        if ($env === 'DEV' || $env === 'TEST') {
            throw new \LogicException('Policy ' . $policy::NAME . ': ' . $problem);
        }
        return Decision::deny();
    }

    private function evaluate(array $n, Principal $p, Request $r): Decision
    {
        if ($n['op'] === 'leaf') {
            return $n['skip'] ?? $n['policy']->decide($p, $n['args'], $r);
        }
        if ($n['op'] === 'all') {
            foreach ($n['nodes'] as $c) {
                $d = $this->evaluate($c, $p, $r);
                if (!$d->isAllowed()) {
                    return $d;
                }
            }
            return Decision::allow();
        }
        $denials = [];
        foreach ($n['nodes'] as $c) {
            $d = $this->evaluate($c, $p, $r);
            if ($d->isAllowed()) {
                return $d;
            }
            $denials[] = $d;
        }
        foreach (['not_found', 'unauthenticated'] as $outcome) {
            foreach ($denials as $d) {
                if ($d->outcome === $outcome) {
                    return $d;
                }
            }
        }
        return $denials[0];
    }

    /** A literal, a path./query./body. reference, or a fact reference. */
    private function resolve(mixed $v, Request $r): mixed
    {
        if (is_array($v) && array_key_exists('fact', $v)) {
            return $this->fact($v, $r);
        }
        if (is_string($v) && preg_match(self::REF, $v, $m) === 1) {
            return $this->reference($m[1], $m[2], $r);
        }
        return $v;
    }

    private function reference(string $source, string $path, Request $r): mixed
    {
        $cur = match ($source) {
            'path' => $r->params,
            'query' => $r->input['query'] ?? [],
            default => $r->input['body'] ?? [],
        };
        foreach (explode('.', $path) as $seg) {
            if (!is_array($cur) || !array_key_exists($seg, $cur)) {
                return null;
            }
            $cur = $cur[$seg];
        }
        return $cur;
    }

    /** {fact, id, field, parent?}: the row's field, or FactMiss (404) when the row is unknown or not under the parent. */
    private function fact(array $f, Request $r): mixed
    {
        $kind = $f['fact'];
        $field = $f['field'] ?? null;
        if (!is_string($kind) || !is_string($field) || !array_key_exists('id', $f)) {
            throw new \InvalidArgumentException('A fact reference needs fact, id and field');
        }
        $id = $this->resolve($f['id'], $r);
        if (is_string($id) && ctype_digit($id) && strlen($id) <= 10) {
            $id = (int)$id;
        }
        if (!is_int($id) || $id <= 0) {
            throw new FactMiss();
        }
        $row = $this->lookup($kind, $id);
        if ($row === null) {
            throw new FactMiss();
        }
        if (!array_key_exists($field, $row)) {
            throw new \LogicException("Fact {$kind} has no field {$field}");
        }
        $value = $row[$field];
        if (array_key_exists('parent', $f)) {
            $parent = $this->resolve($f['parent'], $r);
            if (is_string($parent) && ctype_digit($parent)) {
                $parent = (int)$parent;
            }
            if ($parent === null || !self::same($value, $parent)) {
                throw new FactMiss();
            }
        }
        return $value;
    }

    private static function same(mixed $a, mixed $b): bool
    {
        if (is_int($a) || is_int($b)) {
            return is_numeric($a) && is_numeric($b) && (int)$a === (int)$b;
        }
        return is_string($a) && is_string($b) && $a === $b;
    }

    private function lookup(string $kind, int $id): ?array
    {
        $facts = PolicySupport::facts();
        $direct = [
            'player' => 'player_scope', 'park' => 'park_scope', 'kingdom' => 'kingdom_scope', 'unit' => 'unit_scope',
            'event' => 'event_scope', 'occurrence' => 'occurrence_scope', 'attendance' => 'attendance_scope',
            'award_row' => 'award_row_scope', 'note' => 'note_scope', 'dues' => 'dues_scope', 'court' => 'court_scope',
            'recommendation' => 'recommendation_scope', 'calendar_item' => 'calendar_item_scope',
            'bonus_credit' => 'bonus_credit_scope',
        ];
        if (isset($direct[$kind])) {
            return $facts->{$direct[$kind]}($id);
        }
        if (in_array($kind, ['court_line', 'court_note', 'court_artisan'], true)) {
            return $facts->court_child_scope(substr($kind, 6), $id);
        }
        if (in_array($kind, ['qual_question', 'qual_set', 'qual_attempt'], true)) {
            return $facts->qual_scope(substr($kind, 5), $id);
        }
        if (in_array($kind, [
            'milestone', 'park_day', 'unit_member', 'grant', 'schedule_item', 'event_staff', 'rec_second', 'attendance_link',
            'survey_page', 'survey_question', 'survey_image', 'kingdom_award', 'bonus_category', 'notification',
        ], true)) {
            return $facts->child_scope($kind, $id);
        }
        throw new \LogicException('Unknown fact kind: ' . $kind);
    }

    /** @return never */
    private function refuse(Decision $d, Principal $p, Request $r): void
    {
        if ($p->hasActor() && ($d->outcome === 'deny' || $d->outcome === 'not_found')) {
            $this->recordDenial($d, $p, $r);
        }
        $code = $d->errorCode;
        $status = match ($d->outcome) {
            'unauthenticated' => 401,
            'not_found' => 404,
            default => 403,
        };
        throw new Problem($status, $code, ErrorCodes::TITLES[$code] ?? $code);
    }

    private function recordDenial(Decision $d, Principal $p, Request $r): void
    {
        try {
            if ($this->denialSink !== null) {
                ($this->denialSink)($d, $p, $r);
                return;
            }
            if (class_exists(\ApiAudit::class, false)) {
                (new \ApiAudit())->write_event('authz.denied_burst', [
                    'api_key_id' => $p->keyId(),
                    'actor_mundane_id' => $p->actorId,
                    'operation' => (string)($r->route['id'] ?? ''),
                    'target' => $r->method . ' ' . $r->path,
                    'status' => $d->outcome === 'not_found' ? 404 : 403,
                    'request_id' => $r->requestId,
                    'ip' => $r->clientIp,
                    'bucket' => 'actor:' . $p->actorId,
                    'detail' => ['code' => $d->errorCode],
                ]);
            }
        } catch (\Throwable $e) {
            // A failed audit write never changes the decision.
        }
    }
}

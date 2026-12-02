<?php

declare(strict_types=1);

namespace Ork\Api\Policy;

use Ork\Api\Auth\Principal;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;

/**
 * Evaluates a route's x-ork-policy (a policy, or an `all`/`any` tree of them) before
 * the handler, in steps that keep a refused caller from learning which rows exist or
 * belong together (F-30 G-05, plan 3.6):
 *
 * 1. Every leaf is checked against its policy's declared ARGS and, for an actor policy,
 *    against the caller's actor (missing, gone or restricted). When no branch of the tree
 *    could allow such a caller, the caller is answered there (401 or 403), before anything
 *    from the request is resolved.
 * 2. The evaluated leaves' arguments are resolved. A fact reference WITH a `parent` is not
 *    read: a row that belongs to its parent has exactly the parent's value, so the leaf is
 *    authorised against the parent value, and the child row is read only in step 4. A fact
 *    reference WITHOUT a parent is read here (an unknown row is 404).
 * 3. The tree is evaluated. A refusal answers the leaf's own status; but once any parentless
 *    fact has been read, a denial becomes 404, so neither that leaf nor a sibling's 403 tells
 *    an existing row from a missing one (a timing channel on that lookup remains).
 * 4. Only when the tree allows are the parent-bound facts of EVERY leaf (skipped leaves
 *    included) read and checked against their parents; a missing row or a mismatch is 404,
 *    even under `any` with an allowing sibling (BOLA defence: nothing is allowed before the
 *    parents are verified). A refused caller never causes a child-row lookup.
 *
 * Admin-only authority on writes (W-00.2, P3-22, U-P3-2): before step 1, PolicySupport::beginRequest
 * masks the global-admin grant for a write whose key lacks `admin:write`, for the policies and for every
 * domain check of the request (see PolicySupport). When the masked tree refuses (403 or 404) and the same
 * tree with the grant visible would allow, the parent-bound facts are still verified (404 for a child
 * under the wrong parent), then the answer is 403 `insufficient_scope`: the admin is told why, and an
 * existence answer is no secret from someone who may read every row.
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
        PolicySupport::beginRequest($p, $r);
        $tree = $this->prepare($routePolicy, $p);
        if (!self::canAllow($tree)) {
            // No branch could allow this caller: answer before any fact is resolved.
            $this->refuse(self::firstSkip($tree), $p, $r);
            return;
        }
        $deferred = [];
        $readFact = false;
        try {
            $plan = $this->plan($tree, $r, $deferred, $readFact);
        } catch (FactMiss $e) {
            $this->refuse(Decision::notFound(), $p, $r);
            return;
        }
        $decision = $this->evaluate($plan, $p, $r);
        if (!$decision->isAllowed() && $decision->outcome !== 'unauthenticated' && PolicySupport::adminMasked()
            && PolicySupport::unmasked(fn (): Decision => $this->evaluate($plan, $p, $r))->isAllowed()) {
            // Refused only because the global-admin grant is masked on this write (U-P3-2).
            try {
                foreach ($deferred as $f) {
                    $this->fact($f, $r);
                }
            } catch (FactMiss $e) {
                $this->refuse(Decision::notFound(), $p, $r);
                return;
            }
            $this->refuse(Decision::deny(ErrorCodes::INSUFFICIENT_SCOPE), $p, $r);
            return;
        }
        if (!$decision->isAllowed()) {
            // A parentless fact was read: its row exists, which a 403 would reveal (a missing row is 404).
            $this->refuse($readFact && $decision->outcome === 'deny' ? Decision::notFound() : $decision, $p, $r);
            return;
        }
        try {
            foreach ($deferred as $f) {
                $this->fact($f, $r);
            }
        } catch (FactMiss $e) {
            $this->refuse(Decision::notFound(), $p, $r);
        }
    }

    /**
     * Step 1: the tree with each leaf's policy and its skip decision (a route-configuration
     * denial, or the actor refusal of an actor policy). Nothing from the request is resolved.
     *
     * @return array{op:string,nodes:array}|array{op:'leaf',policy:Policy,node:array,skip:?Decision}
     */
    private function prepare(array $node, Principal $p): array
    {
        if (isset($node['all']) || isset($node['any'])) {
            $op = isset($node['all']) ? 'all' : 'any';
            $children = $node[$op];
            if (count($node) !== 1 || !is_array($children) || $children === []) {
                throw new \InvalidArgumentException('Malformed policy combinator');
            }
            return ['op' => $op, 'nodes' => array_map(fn ($c) => $this->prepare($c, $p), array_values($children))];
        }
        $name = $node['name'] ?? null;
        if (!is_string($name)) {
            throw new \InvalidArgumentException('A policy entry needs a name');
        }
        $policy = $this->registry->get($name);
        $skip = $this->checkArgs($policy, $node);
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
        return ['op' => 'leaf', 'policy' => $policy, 'node' => $node, 'skip' => $skip];
    }

    /** Whether some branch could still allow: every leaf of an `all`, or one child of an `any`, is not skipped. */
    private static function canAllow(array $n): bool
    {
        if ($n['op'] === 'leaf') {
            return $n['skip'] === null;
        }
        $able = array_map(self::canAllow(...), $n['nodes']);
        return $n['op'] === 'all' ? !in_array(false, $able, true) : in_array(true, $able, true);
    }

    /** The answer for a tree that cannot allow: the first skipped leaf's refusal, preferring 401 over 403. */
    private static function firstSkip(array $n): Decision
    {
        $skips = [];
        $walk = static function (array $n) use (&$walk, &$skips): void {
            if ($n['op'] === 'leaf') {
                if ($n['skip'] !== null) {
                    $skips[] = $n['skip'];
                }
                return;
            }
            foreach ($n['nodes'] as $c) {
                $walk($c);
            }
        };
        $walk($n);
        foreach ($skips as $d) {
            if ($d->outcome === 'unauthenticated') {
                return $d;
            }
        }
        return $skips[0];
    }

    /**
     * Step 2: resolves the arguments of the leaves that will be evaluated. A parent-bound fact
     * is collected in $deferred (from every leaf) and stands for its parent's value; a
     * parentless fact is read now and sets $readFact.
     *
     * @param list<array> $deferred
     * @return array{op:string,nodes:array}|array{op:'leaf',policy:Policy,args:array,skip:?Decision}
     */
    private function plan(array $n, Request $r, array &$deferred, bool &$readFact): array
    {
        if ($n['op'] !== 'leaf') {
            $nodes = [];
            foreach ($n['nodes'] as $c) {
                $nodes[] = $this->plan($c, $r, $deferred, $readFact);
            }
            return ['op' => $n['op'], 'nodes' => $nodes];
        }
        $skip = $n['skip'];
        $args = [];
        foreach ($n['node'] as $k => $v) {
            if ($k === 'name') {
                continue;
            }
            $isFact = is_array($v) && array_key_exists('fact', $v);
            if ($isFact && array_key_exists('parent', $v)) {
                $deferred[] = $v;
                if ($skip === null) {
                    $args[$k] = $this->resolve($v['parent'], $r);
                }
                continue;
            }
            if ($skip === null) {
                $args[$k] = $this->resolve($v, $r);
                $readFact = $readFact || $isFact;
            }
        }
        return ['op' => 'leaf', 'policy' => $n['policy'], 'args' => $args, 'skip' => $skip];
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
        foreach ($node as $k => $v) {
            if ($k !== 'name' && is_array($v) && array_key_exists('fact', $v) && isset($v['parent']) && is_array($v['parent'])) {
                $problem = "argument {$k} uses a fact reference as its parent; a parent must be a path/query/body reference";
            }
        }
        $unknown = array_diff($given, $spec['required'], $spec['optional']);
        $missing = array_diff($spec['required'], $given);
        if ($problem !== null) {
            // route-config error already found
        } elseif ($unknown !== []) {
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
        if (\Ork\Api\Kernel\Env::isDevOrTest()) {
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
        if (in_array($kind, ['qual_question', 'qual_set', 'qual_attempt', 'qual_open_attempt'], true)) {
            return $facts->qual_scope(substr($kind, 5), $id);
        }
        if (in_array($kind, [
            'milestone', 'park_day', 'unit_member', 'grant', 'schedule_item', 'event_staff', 'rec_second', 'attendance_link',
            'survey_page', 'survey_question', 'survey_image', 'kingdom_award', 'bonus_category', 'notification',
            'bonus_granter',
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
        $detail = $code === ErrorCodes::INSUFFICIENT_SCOPE
            ? 'On a write, authority that rests only on the global-admin grant needs a secret key with the admin:write scope.'
            : null;
        throw new Problem($status, $code, ErrorCodes::TITLES[$code] ?? $code, $detail);
    }

    /** @internal the `authz.denied_burst` audit fields; the path is redacted (capability tokens never reach the log). */
    public static function denialAuditRow(Decision $d, Principal $p, Request $r): array
    {
        return [
            'api_key_id' => $p->keyId(),
            'actor_mundane_id' => $p->actorId,
            'operation' => (string)($r->route['id'] ?? ''),
            'target' => $r->method . ' ' . $r->redactedPath(),
            'status' => $d->outcome === 'not_found' ? 404 : 403,
            'request_id' => $r->requestId,
            'ip' => $r->clientIp,
            'bucket' => 'actor:' . $p->actorId,
            'detail' => ['code' => $d->errorCode],
        ];
    }

    private function recordDenial(Decision $d, Principal $p, Request $r): void
    {
        try {
            if ($this->denialSink !== null) {
                ($this->denialSink)($d, $p, $r);
                return;
            }
            if (class_exists(\ApiAudit::class, false)) {
                (new \ApiAudit())->write_event('authz.denied_burst', self::denialAuditRow($d, $p, $r));
            }
        } catch (\Throwable $e) {
            // A failed audit write never changes the decision.
        }
    }
}

<?php

declare(strict_types=1);

namespace Ork\Api\V2\Support;

use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\RateLimit\Limits;

/**
 * Shared plumbing of the explorer routes (catalog section 13, R-20, rulings P2-14, P2-24, P2-01d).
 *
 * - `tree()` rebuilds the domain filter tree (`{op, children}` groups, `{c, o, v, p}` leaves) from the flat `criteria`
 *   node list of a request (P2-24: the compiler rejects a recursive schema), checking the depth (6) and rule (40) limits
 *   of `PopulationExplorer` and `AwardExplorer` itself so a bad tree is a 422 that names the node.
 * - `charge()` spends one unit of the per-caller daily explorer allowance (query and export share it).
 * - `guard()` runs the domain under the site-wide explorer semaphore (4 slots, 503 `busy` when none is free).
 * - `failure()` maps a domain refusal: the per-caller single-flight lock (`Busy`) is 429 with `Retry-After`, the
 *   10 s statement timeout is 503 `timeout`, a rule the domain rejects is 422 on that node, anything else 500 with a
 *   generic detail (never the domain's text).
 */
final class ExplorerSupport
{
    public const MAX_DEPTH = 6;
    public const MAX_LEAVES = 40;
    /** `criteria` maxItems: MAX_LEAVES rules plus as many groups. */
    public const MAX_NODES = 80;
    /** Most values one rule takes (the domain's MAX_LIST). */
    public const MAX_VALUES = 100;
    /** Seconds a caller whose previous run is still going waits (the website's PE_BUSY_RETRY_AFTER). */
    public const BUSY_RETRY_AFTER = 5;
    /** `ServiceErrorIds::InvalidParameter` (orkservice/Common.definitions.php), held here so this class loads without the legacy runtime. */
    private const INVALID_PARAMETER = 4;

    public const OPERATORS = ['eq', 'ne', 'gt', 'gte', 'lt', 'lte', 'between', 'is', 'is_not', 'in', 'not_in', 'has_any', 'has_all', 'has_none'];
    /** Operators whose value is a list; `between` takes exactly two values; every other operator takes one. */
    private const LIST_OPERATORS = ['in', 'not_in', 'has_any', 'has_all', 'has_none'];

    /** Population Explorer criteria and columns only a scope officer may use (P2-14; `suspended`, `banned` per the domain). */
    public const OFFICER_CRITERIA = ['dues_paid', 'dues_through', 'waivered', 'suspended', 'banned'];
    public const OFFICER_COLUMNS = ['dues_paid', 'dues_through', 'waivered'];

    /** A 422 on one body field (`$field` without the `body.` prefix). */
    public static function invalid(string $field, string $message, string $code = 'invalid'): Problem
    {
        return new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Validation failed', null, [
            ['field' => 'body.' . $field, 'code' => $code, 'message' => $message],
        ]);
    }

    /**
     * The domain tree of a validated `criteria` list, and the node index of every tree path (for mapping a domain
     * rejection back to its node). Nodes whose `parent_id` is null are the top level: one top-level group is the root;
     * several top-level nodes, or a lone rule, are combined with AND in an implicit root group (which counts as one
     * level of depth). Children keep the order they have in the list.
     *
     * @param list<array<string,mixed>> $nodes
     * @return array{tree: array<string,mixed>, paths: array<string,int>}
     */
    public static function tree(array $nodes): array
    {
        if ($nodes === []) {
            return ['tree' => ['op' => 'AND', 'children' => []], 'paths' => []];
        }
        $index = [];
        foreach ($nodes as $i => $n) {
            $id = (int) $n['node_id'];
            if (isset($index[$id])) {
                throw self::invalid("criteria[$i].node_id", 'Each node_id must be unique.', 'duplicate');
            }
            $index[$id] = $i;
        }
        $children = [];
        $roots = [];
        $leaves = 0;
        foreach ($nodes as $i => $n) {
            self::checkShape($n, $i);
            if ($n['kind'] === 'leaf' && ++$leaves > self::MAX_LEAVES) {
                throw self::invalid("criteria[$i]", 'A filter has at most ' . self::MAX_LEAVES . ' rules.', 'too_many_rules');
            }
            $parent = $n['parent_id'] ?? null;
            if ($parent === null) {
                $roots[] = $i;
                continue;
            }
            $p = $index[(int) $parent] ?? null;
            if ($p === null) {
                throw self::invalid("criteria[$i].parent_id", 'parent_id names no node of this list.', 'unknown_parent');
            }
            if ($nodes[$p]['kind'] !== 'group' || $p === $i) {
                throw self::invalid("criteria[$i].parent_id", 'A parent must be another node of kind `group`.', 'invalid_parent');
            }
            $children[$p][] = $i;
        }
        if ($roots === []) {
            throw self::invalid('criteria', 'At least one node must have a null parent_id (the nodes form a cycle).', 'cycle');
        }

        $paths = [];
        $seen = [];
        if (count($roots) === 1 && $nodes[$roots[0]]['kind'] === 'group') {
            $tree = self::build($nodes, $children, $roots[0], 1, [], $paths, $seen);
        } else {
            $kids = [];
            foreach ($roots as $pos => $r) {
                $kids[] = self::build($nodes, $children, $r, 2, [$pos], $paths, $seen);
            }
            $tree = ['op' => 'AND', 'children' => $kids];
        }
        foreach ($nodes as $i => $_) {
            if (!isset($seen[$i])) {
                throw self::invalid("criteria[$i].parent_id", 'This node is part of a parent_id cycle.', 'cycle');
            }
        }

        return ['tree' => $tree, 'paths' => $paths];
    }

    /** Leaf `field` values of a criteria list. @param list<array<string,mixed>> $nodes @return array<int,string> node index => field */
    public static function fields(array $nodes): array
    {
        $out = [];
        foreach ($nodes as $i => $n) {
            if (($n['kind'] ?? null) === 'leaf' && isset($n['field'])) {
                $out[$i] = (string) $n['field'];
            }
        }

        return $out;
    }

    /** One unit of the per-caller daily explorer allowance (P2-01d), or 429 with `Retry-After` when it is spent. */
    public static function charge(Context $ctx): void
    {
        $day = $ctx->limiter()->hitDay('explorer', (string) $ctx->actorId(), Limits::EXPLORER_PER_ACTOR_DAY);
        if (!$day['allowed']) {
            throw new Problem(429, ErrorCodes::RATE_LIMITED, 'Daily explorer allowance spent', 'You have used today\'s allowance of explorer runs; try again tomorrow.', [], [
                'Retry-After' => (string) max(1, (int) $day['reset']),
            ]);
        }
    }

    /** Runs $work holding one of the site-wide explorer slots (503 `busy` when none is free). @param callable():array<string,mixed> $work @return array<string,mixed> */
    public static function guard(Context $ctx, callable $work): array
    {
        return (array) $ctx->semaphore()->guard('explorer', Limits::EXPLORER_CONCURRENCY, $work, Limits::EXPLORER_LEASE);
    }

    /** True when a domain run answered success. @param array<string,mixed> $r */
    public static function ok(array $r): bool
    {
        return (int) ($r['Status']['Status'] ?? -1) === 0;
    }

    /**
     * The Problem for a domain run that did not succeed. $paths maps a tree path to its node index (from `tree()`).
     *
     * @param array<string,mixed> $r
     * @param array<string,int> $paths
     */
    public static function failure(array $r, array $paths): Problem
    {
        if (!empty($r['Busy'])) {
            return new Problem(429, ErrorCodes::RATE_LIMITED, 'Explorer run in progress', 'Another explorer run of yours is still in progress; retry when it has finished.', [], [
                'Retry-After' => (string) self::BUSY_RETRY_AFTER,
            ]);
        }
        if (!empty($r['TimedOut']) || !empty($r['Timeout'])) {
            return new Problem(503, ErrorCodes::TIMEOUT, 'Explorer query timed out', 'A database statement of the run took longer than 10 seconds; narrow the filter or the scope.', [], ['Retry-After' => '30']);
        }
        $path = $r['RulePath'] ?? ($r['Path'] ?? null);
        if ((int) ($r['Status']['Status'] ?? 0) === self::INVALID_PARAMETER && is_array($path)) {
            $key = implode('.', array_map('intval', $path));
            $field = isset($paths[$key]) ? 'criteria[' . $paths[$key] . ']' : 'criteria';
            // The explorers' rule messages are written for the person building the filter (no SQL, no request echo).
            $message = trim((string) ($r['Status']['Detail'] ?? '')) ?: trim((string) ($r['Status']['Error'] ?? ''));

            return self::invalid($field, $message !== '' ? mb_substr($message, 0, 200) : 'This rule is not valid.', 'invalid_rule');
        }
        if ((int) ($r['Status']['Status'] ?? 0) === self::INVALID_PARAMETER) {
            return self::invalid('criteria', 'The filter could not be compiled for this scope.', 'invalid_filter');
        }
        error_log('ORK API explorer: a domain run answered a non-success status');

        return new Problem(500, ErrorCodes::INTERNAL_ERROR, 'Internal error');
    }

    /**
     * A result cell as a string, by column type: numbers as digits, flags as `true`/`false`, dates as `YYYY-MM-DD`
     * (zero dates and empty values are null), text as is. A date column may hold `Lifetime` (lifetime dues).
     */
    public static function cell(mixed $v, string $type): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        switch ($type) {
            case 'number':
                return (string) (int) $v;
            case 'bool':
                return (int) $v === 1 ? 'true' : 'false';
            case 'date':
                $s = (string) $v;
                if (preg_match('/^\d{4}-\d{2}-\d{2}/', $s) === 1) {
                    return Values::date($s);
                }

                return $s;
        }

        return (string) $v;
    }

    /**
     * One registry criterion from a domain definition (either explorer).
     *
     * @param array<string,mixed> $d
     * @return array<string,mixed>
     */
    public static function criterion(string $key, array $d, bool $officerOnly): array
    {
        $set = $d['set'] ?? null;
        if ($set === null && ($d['type'] ?? '') === 'peerage_set') {
            $set = isset($d['values']) ? 'peerage' : 'award';
        }

        return [
            'key' => $key,
            'label' => (string) $d['label'],
            'group' => (string) $d['group'],
            'type' => (string) $d['type'],
            'operators' => array_values(array_map('strval', (array) ($d['operands'] ?? []))),
            'takes_months' => !empty($d['param']),
            'nullable' => !empty($d['nullable']),
            'uses_signins' => !empty($d['signins']),
            'officer_only' => $officerOnly || !empty($d['restricted']),
            'hidden' => !empty($d['hidden']),
            'option_set' => is_string($set) ? $set : null,
            'peerages' => array_values(array_map('strval', (array) ($d['peerage'] ?? []))),
            'min' => isset($d['min']) ? (int) $d['min'] : null,
            'max' => isset($d['max']) ? (int) $d['max'] : null,
            'note' => isset($d['note']) ? (string) $d['note'] : null,
            'negated_note' => isset($d['neg_note']) ? (string) $d['neg_note'] : null,
        ];
    }

    /** @return array<string,mixed> */
    public static function option(string $set, string $value, string $name, ?string $peerage, ?string $group = null, ?bool $ladder = null): array
    {
        return ['set' => $set, 'value' => $value, 'name' => stripslashes($name), 'peerage' => $peerage === '' ? null : $peerage, 'group' => $group, 'is_ladder' => $ladder];
    }

    /** @param array<string,mixed> $n */
    private static function checkShape(array $n, int $i): void
    {
        if ($n['kind'] === 'group') {
            if (!isset($n['op'])) {
                throw self::invalid("criteria[$i].op", 'A group needs `op` (and or or).', 'required');
            }
            foreach (['field', 'operator', 'values', 'months'] as $k) {
                if (array_key_exists($k, $n)) {
                    throw self::invalid("criteria[$i].$k", "A group takes no `$k`.", 'not_allowed');
                }
            }

            return;
        }
        foreach (['field', 'operator'] as $k) {
            if (!isset($n[$k])) {
                throw self::invalid("criteria[$i].$k", "A rule needs `$k`.", 'required');
            }
        }
        if (array_key_exists('op', $n)) {
            throw self::invalid("criteria[$i].op", 'A rule takes no `op`; put it in a group.', 'not_allowed');
        }
    }

    /**
     * @param list<array<string,mixed>> $nodes
     * @param array<int,list<int>> $children
     * @param list<int> $path
     * @param array<string,int> $paths
     * @param array<int,bool> $seen
     * @return array<string,mixed>
     */
    private static function build(array $nodes, array $children, int $i, int $depth, array $path, array &$paths, array &$seen): array
    {
        $seen[$i] = true;
        $paths[implode('.', $path)] = $i;
        $n = $nodes[$i];
        if ($n['kind'] === 'group') {
            if ($depth > self::MAX_DEPTH) {
                throw self::invalid("criteria[$i]", 'Groups nest at most ' . self::MAX_DEPTH . ' deep.', 'too_deep');
            }
            $kids = [];
            foreach ($children[$i] ?? [] as $pos => $c) {
                $kids[] = self::build($nodes, $children, $c, $depth + 1, [...$path, $pos], $paths, $seen);
            }

            return ['op' => strtoupper((string) $n['op']), 'children' => $kids];
        }
        $values = array_values(array_map('strval', (array) ($n['values'] ?? [])));
        $op = (string) $n['operator'];
        $v = in_array($op, self::LIST_OPERATORS, true) || $op === 'between' || count($values) !== 1 ? $values : $values[0];
        $leaf = ['c' => (string) $n['field'], 'o' => $op, 'v' => $v];
        if (isset($n['months'])) {
            $leaf['p'] = (int) $n['months'];
        }

        return $leaf;
    }
}

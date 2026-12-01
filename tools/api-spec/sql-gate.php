<?php

declare(strict_types=1);

/**
 * Gate 5 (docs/api-v2/plan/04-standards.md section 3): a tokenizer check that fails when the SQL string passed
 * to DataSet, Execute, query or prepare is built from anything other than
 *
 *   - string literals without interpolation,
 *   - the constant DB_PREFIX,
 *   - an (int) cast,
 *   - intval(...),
 *   - a class constant (Foo::BAR, self::BAR, static::BAR),
 *   - parentheses around any of the above joined by `.`
 *
 * A variable is followed to its earlier assignments in the same function (`$sql = ...; $sql .= ...;
 * $parts[] = ...`) and is accepted only when every assignment passes the same rule. Also accepted, because they
 * cannot carry caller text:
 *   - a parameter typed int, float or bool, and max/min/abs/round/floor/ceil/intdiv over provable operands,
 *     count() and strlen();
 *   - a ternary, when both branches pass (the condition is not part of the string);
 *   - implode(<literal>, $array) when every element assigned to $array passes;
 *   - a call to a method of the same file, when every `return` in it passes (or it returns int/float/bool);
 *   - a parameter of a PRIVATE method, when every call of that method in the same file passes a provable
 *     argument in that position (so `rows($sql)` is proven by its callers).
 * A variable with no assignment that none of those covers (a public method's string parameter, a foreach
 * value) cannot be proven and fails. Identifiers that must vary (sort columns) come from a `match` over an
 * enum assigned to a class constant, not from a request value.
 *
 * The gate fails CLOSED. Every write to a variable that flows into SQL must be provable, wherever it sits in the
 * function (earlier, later, inside a loop): a variable that is also taken by reference (`&$x`, an out-parameter,
 * a call to anything but a known read-only function or an in-file method with a by-value parameter), appended with
 * array_push() and friends, modified in place (`+=`, `++`), destructured (`[$x] = ...`, `list()`), iterated by
 * reference, declared global or static, or shadowed by a closure or arrow-function parameter, is a violation.
 *
 * Escape (last resort, reported by every run): the exact comment
 *     // sql-gate: ok - <reason of at least 10 characters>      (an ASCII `-`, `--` or a dash)
 * on its own line directly above the statement, or trailing it. Only `//` and `#` comments count; mentions in
 * docblocks or block comments do not. A malformed or reasonless escape is itself a violation (SQL-04). Every honoured
 * escape is printed as `escape <file>:<line>: <reason>` so CI and the hook list them.
 *
 *   php tools/api-spec/sql-gate.php system/lib/ork3/class.Api*.php
 *
 * Rules: SQL-01 operand not allowed; SQL-02 interpolated string or heredoc; SQL-03 variable cannot be proven;
 * SQL-04 malformed or reasonless escape.
 * Exit 0 clean, 1 findings, 2 usage or unreadable file.
 */

if (PHP_SAPI !== 'cli') {
    exit(2);
}

const SQL_GATE_CALLS = ['dataset', 'execute', 'query', 'prepare'];

/** @return list<array{0: int|null, 1: string, 2: int}> significant tokens: [id|null, text, line] */
function sql_gate_tokens(string $code): array
{
    $out = [];
    $line = 1;
    foreach (token_get_all($code) as $tok) {
        if (is_array($tok)) {
            [$id, $text, $tokLine] = $tok;
            $line = $tokLine + substr_count($text, "\n");
            if ($id === T_WHITESPACE || $id === T_COMMENT || $id === T_DOC_COMMENT || $id === T_OPEN_TAG || $id === T_INLINE_HTML) {
                continue;
            }
            $out[] = [$id, $text, $tokLine];
        } else {
            $out[] = [null, $tok, $line];
        }
    }
    return $out;
}

/** True when token $i opens a bracket of any kind. */
function sql_gate_opens(array $t): bool
{
    return in_array($t[1], ['(', '[', '{'], true) || $t[0] === T_CURLY_OPEN || $t[0] === T_DOLLAR_OPEN_CURLY_BRACES;
}

/** Index of the token that closes the bracket opened at $i (or count($tokens) when unbalanced). */
function sql_gate_close(array $tokens, int $i): int
{
    $depth = 0;
    for ($n = count($tokens); $i < $n; $i++) {
        if (sql_gate_opens($tokens[$i])) {
            $depth++;
        } elseif ($tokens[$i][0] === null && in_array($tokens[$i][1], [')', ']', '}'], true)) {
            $depth--;
            if ($depth === 0) {
                return $i;
            }
        }
    }
    return $n;
}

/**
 * Splits $tokens[$from, $to) on depth-0 tokens equal to $sep.
 *
 * @return list<array{0: int, 1: int}> [start, end) pairs
 */
function sql_gate_split(array $tokens, int $from, int $to, string $sep): array
{
    $parts = [];
    $start = $from;
    $depth = 0;
    for ($i = $from; $i < $to; $i++) {
        $t = $tokens[$i];
        if (sql_gate_opens($t)) {
            $depth++;
        } elseif ($t[0] === null && in_array($t[1], [')', ']', '}'], true)) {
            $depth--;
        } elseif ($t[0] === null && $t[1] === '"') {
            // an interpolated string is one operand: skip to its closing quote
            for ($j = $i + 1; $j < $to && !($tokens[$j][0] === null && $tokens[$j][1] === '"'); $j++) {
            }
            $i = $j;
        } elseif ($t[0] === T_START_HEREDOC) {
            for ($j = $i + 1; $j < $to && $tokens[$j][0] !== T_END_HEREDOC; $j++) {
            }
            $i = $j;
        } elseif ($depth === 0 && ($t[0] === null || $t[0] === T_DOUBLE_ARROW) && $t[1] === $sep) {
            $parts[] = [$start, $i];
            $start = $i + 1;
        }
    }
    $parts[] = [$start, $to];
    return $parts;
}

/**
 * Functions of the file: name, visibility, parameters [name => type text], return type text, token range
 * [start, bodyEnd] (start at the `function` keyword) and the index of the body's `{`.
 *
 * @return list<array{name: string, private: bool, params: array<string, string>, order: list<string>, ret: string, start: int, end: int, open: int}>
 */
function sql_gate_functions(array $tokens): array
{
    $out = [];
    for ($i = 0, $n = count($tokens); $i < $n; $i++) {
        if ($tokens[$i][0] !== T_FUNCTION) {
            continue;
        }
        $name = '';
        $j = $i + 1;
        if ($j < $n && $tokens[$j][1] === '&') {
            $j++;
        }
        if ($j < $n && $tokens[$j][0] === T_STRING) {
            $name = $tokens[$j][1];
            $j++;
        }
        if ($j >= $n || $tokens[$j][1] !== '(') {
            continue;
        }
        $pClose = sql_gate_close($tokens, $j);
        $params = [];
        $order = [];
        foreach (sql_gate_split($tokens, $j + 1, $pClose, ',') as [$ps, $pe]) {
            $type = '';
            for ($k = $ps; $k < $pe; $k++) {
                if ($tokens[$k][0] === T_VARIABLE) {
                    $params[$tokens[$k][1]] = strtolower($type);
                    $order[] = $tokens[$k][1];
                    break;
                }
                $type .= $tokens[$k][1];
            }
        }
        $ret = '';
        $k = $pClose + 1;
        if ($k < $n && $tokens[$k][0] === T_USE) {
            $k = sql_gate_close($tokens, $k + 1) + 1;
        }
        if ($k < $n && $tokens[$k][0] === null && $tokens[$k][1] === ':') {
            for ($k++; $k < $n && !($tokens[$k][0] === null && in_array($tokens[$k][1], ['{', ';'], true)); $k++) {
                $ret .= $tokens[$k][1];
            }
        }
        if ($k >= $n || $tokens[$k][1] !== '{') {
            continue; // abstract or interface method
        }
        $private = false;
        for ($m = $i - 1; $m >= 0 && in_array($tokens[$m][0], [T_PUBLIC, T_PROTECTED, T_PRIVATE, T_STATIC, T_FINAL, T_ABSTRACT], true); $m--) {
            $private = $private || $tokens[$m][0] === T_PRIVATE;
        }
        $out[] = ['name' => $name, 'private' => $private, 'params' => $params, 'order' => $order, 'ret' => strtolower($ret), 'start' => $i, 'end' => sql_gate_close($tokens, $k), 'open' => $k];
    }
    return $out;
}

final class SqlGate
{
    private const NUMERIC_TYPES = ['int', '?int', 'float', '?float', 'bool', '?bool'];
    private const NUMERIC_CALLS = ['max', 'min', 'abs', 'round', 'floor', 'ceil', 'intdiv'];
    private const ALWAYS_NUMBER_CALLS = ['count', 'strlen'];

    /** @var list<array{0: int|null, 1: string, 2: int}> */
    private array $tokens;
    /** @var list<array<string, mixed>> */
    private array $functions;
    /** @var array<int, array{0: int, 1: string, 2: bool}> target code line => [comment line, reason, own-line] of a valid escape */
    private array $escapeTargets = [];
    /** @var array<int, int> code line => index of its first token */
    private array $firstTokenOfLine = [];
    /** @var array<string, true> variables whose writes were audited (scope start + name) */
    private array $audited = [];
    /** @var array<string, true> things being resolved (cycle guard) */
    private array $resolving = [];
    /** @var list<array{int, string, string}> line, rule, message */
    public array $findings = [];
    /** @var list<array{int, string}> line, reason of every valid escape */
    public array $escapes = [];

    /** Callees that cannot modify a variable passed to them (no by-reference parameter). */
    private const READ_ONLY_CALLS = [
        'implode', 'count', 'strlen', 'intval', 'in_array', 'array_key_exists', 'is_array', 'is_string', 'is_int', 'is_null',
        'trim', 'rtrim', 'ltrim', 'strtolower', 'strtoupper', 'substr', 'sprintf', 'json_encode', 'array_keys', 'array_values',
        'array_map', 'array_filter', 'max', 'min', 'abs', 'round', 'floor', 'ceil', 'intdiv', 'explode', 'str_replace',
        'dataset', 'execute', 'query', 'prepare',
    ];
    private const MODIFY_OPS = [
        T_PLUS_EQUAL, T_MINUS_EQUAL, T_MUL_EQUAL, T_DIV_EQUAL, T_MOD_EQUAL, T_POW_EQUAL, T_COALESCE_EQUAL,
        T_AND_EQUAL, T_OR_EQUAL, T_XOR_EQUAL, T_SL_EQUAL, T_SR_EQUAL, T_INC, T_DEC,
    ];

    public function __construct(string $code)
    {
        $this->tokens = sql_gate_tokens($code);
        $this->functions = sql_gate_functions($this->tokens);
        $codeLines = [];
        foreach ($this->tokens as $index => $tok) {
            $codeLines[$tok[2]] = true;
            $this->firstTokenOfLine[$tok[2]] ??= $index;
        }
        foreach (token_get_all($code) as $tok) {
            if (!is_array($tok) || $tok[0] !== T_COMMENT || (strncmp($tok[1], '//', 2) !== 0 && $tok[1][0] !== '#') || strpos($tok[1], 'sql-gate:') === false) {
                continue;
            }
            $text = rtrim($tok[1]);
            if (preg_match('~^(?://|#)\s*sql-gate:\s*ok\s*(?:\x{2014}|\x{2013}|--|-)\s*(\S.*)$~u', $text, $m) && mb_strlen(trim($m[1])) >= 10) {
                $target = isset($codeLines[$tok[2]]) ? $tok[2] : $tok[2] + 1;
                $this->escapeTargets[$target] = [$tok[2], trim($m[1]), !isset($codeLines[$tok[2]])];
                $this->escapes[] = [$tok[2], trim($m[1])];
            } else {
                $this->findings[] = [$tok[2], 'SQL-04', 'malformed sql-gate escape: write `// sql-gate: ok - <reason of at least 10 characters>`'];
            }
        }
    }

    /** True when the statement holding token $i is covered by a valid escape (own line directly above, or trailing). */
    private function escaped(int $i): bool
    {
        $t = $this->tokens;
        $start = $i;
        while ($start > 0 && !($t[$start - 1][0] === null && in_array($t[$start - 1][1], [';', '{', '}'], true))) {
            $start--;
        }
        for ($line = $t[$start][2]; $line <= $t[$i][2]; $line++) {
            if (!isset($this->escapeTargets[$line])) {
                continue;
            }
            // a trailing escape covers its line; an own-line escape only the statement that starts the next line
            if (!$this->escapeTargets[$line][2] || $this->firstTokenOfLine[$line] === $start) {
                return true;
            }
        }
        return false;
    }

    public function run(): void
    {
        $t = $this->tokens;
        for ($i = 1, $n = count($t); $i < $n - 1; $i++) {
            if ($t[$i][0] !== T_STRING || !in_array(strtolower($t[$i][1]), SQL_GATE_CALLS, true) || $t[$i + 1][1] !== '(') {
                continue;
            }
            if (!in_array($t[$i - 1][0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON], true)) {
                continue;
            }
            if ($this->escaped($i)) {
                continue;
            }
            $close = sql_gate_close($t, $i + 1);
            $args = sql_gate_split($t, $i + 2, $close, ',');
            [$s, $e] = $args[0];
            if ($e <= $s) {
                continue; // no argument (the Yapo DataSet() / Execute() form with the SQL set earlier)
            }
            $this->resolving = [];
            $this->checkExpr($s, $e);
        }
    }

    private function add(int $tokenIndex, string $rule, string $message): void
    {
        $this->findings[] = [$this->tokens[min($tokenIndex, count($this->tokens) - 1)][2], $rule, $message];
    }

    /** The innermost function whose range holds token $i, or null at file level. */
    private function functionAt(int $i): ?array
    {
        $best = null;
        foreach ($this->functions as $f) {
            if ($f['start'] < $i && $i <= $f['end'] && ($best === null || $f['start'] > $best['start'])) {
                $best = $f;
            }
        }
        return $best;
    }

    /** Checks the expression tokens[$s, $e): a ternary (both branches) or a `.` chain of operands. */
    private function checkExpr(int $s, int $e): void
    {
        $q = sql_gate_split($this->tokens, $s, $e, '?');
        if (count($q) > 1) {
            $rest = [$q[1][0], $e];
            $c = sql_gate_split($this->tokens, $rest[0], $rest[1], ':');
            if (count($c) > 1) {
                $this->checkExpr($c[0][0], $c[0][1]);
                $this->checkExpr($c[1][0], $c[1][1]);
                return;
            }
            $this->add($s, 'SQL-01', 'unparseable ternary in the SQL string');
            return;
        }
        foreach (sql_gate_split($this->tokens, $s, $e, '.') as [$os, $oe]) {
            $this->checkOperand($os, $oe);
        }
    }

    private function checkOperand(int $s, int $e): void
    {
        $t = $this->tokens;
        if ($e <= $s) {
            $this->add($s, 'SQL-01', 'empty operand in the SQL string');
            return;
        }
        $first = $t[$s];
        $len = $e - $s;

        if ($first[0] === T_THROW) {
            return; // a match arm that throws yields no string
        }
        // interpolated string or heredoc: every interpolated variable must itself be a provable fragment
        if (($first[0] === null && $first[1] === '"') || $first[0] === T_START_HEREDOC) {
            $before = count($this->findings);
            for ($j = $s; $j < $e; $j++) {
                if ($t[$j][0] === T_VARIABLE) {
                    $this->checkVariable($t[$j][1], $j);
                } elseif (in_array($t[$j][0], [T_DOLLAR_OPEN_CURLY_BRACES, T_STRING_VARNAME], true)) {
                    $this->add($j, 'SQL-02', 'interpolation in the SQL string: use bound parameters, (int) or a class constant');
                }
            }
            for ($k = $before, $c = count($this->findings); $k < $c; $k++) {
                $this->findings[$k][1] = 'SQL-02';
                $this->findings[$k][2] = 'interpolation in the SQL string: ' . $this->findings[$k][2];
            }
            return;
        }
        if ($len === 1 && in_array($first[0], [T_CONSTANT_ENCAPSED_STRING, T_LNUMBER, T_DNUMBER], true)) {
            return;
        }
        if ($len === 1 && $first[0] === T_STRING && $first[1] === 'DB_PREFIX') {
            return;
        }
        // (int)<operand>
        if ($first[0] === T_INT_CAST) {
            if ($len < 2) {
                $this->add($s, 'SQL-01', '(int) cast without an operand');
                return;
            }
            $depth = 0;
            for ($j = $s + 1; $j < $e; $j++) {
                if (sql_gate_opens($t[$j])) {
                    $depth++;
                } elseif ($t[$j][0] === null && in_array($t[$j][1], [')', ']', '}'], true)) {
                    $depth--;
                } elseif ($depth === 0 && ($t[$j][0] === T_COALESCE || ($t[$j][0] === null && in_array($t[$j][1], ['+', '-', '*', '/', '%', '?', ':'], true)))) {
                    // a cast covers one unary operand: `(int)$a + $b` would hide $b
                    $this->add($s, 'SQL-01', 'expression after (int) is not a single operand: wrap the whole expression in (int)(...)');
                    return;
                }
            }
            return;
        }
        // match (...) { 'a' => expr, default => expr }: every arm passes
        if ($first[0] === T_MATCH && $len >= 4 && $t[$s + 1][1] === '(') {
            $open = sql_gate_close($t, $s + 1) + 1;
            if (isset($t[$open]) && $t[$open][1] === '{' && sql_gate_close($t, $open) === $e - 1) {
                foreach (sql_gate_split($t, $open + 1, $e - 1, ',') as [$as, $ae]) {
                    if ($ae <= $as) {
                        continue;
                    }
                    $arrow = sql_gate_split($t, $as, $ae, '=>');
                    $last = $arrow[count($arrow) - 1];
                    $this->checkExpr($last[0], $last[1]);
                }
                return;
            }
        }
        // a call: name(...) spanning the operand
        if ($first[0] === T_STRING && $len >= 3 && $t[$s + 1][1] === '(' && sql_gate_close($t, $s + 1) === $e - 1) {
            $name = strtolower($first[1]);
            if ($name === 'intval' || in_array($name, self::ALWAYS_NUMBER_CALLS, true)) {
                return;
            }
            if (in_array($name, self::NUMERIC_CALLS, true)) {
                foreach (sql_gate_split($t, $s + 2, $e - 1, ',') as [$as, $ae]) {
                    $this->checkExpr($as, $ae);
                }
                return;
            }
            if ($name === 'implode') {
                $args = sql_gate_split($t, $s + 2, $e - 1, ',');
                if (count($args) === 2 && $args[0][1] - $args[0][0] === 1 && $t[$args[0][0]][0] === T_CONSTANT_ENCAPSED_STRING) {
                    $this->checkExpr($args[1][0], $args[1][1]);
                    return;
                }
            }
        }
        // $this->name(...) / self::name(...) / static::name(...): the method's returns must pass
        if ($len >= 5 && (($first[0] === T_VARIABLE && $first[1] === '$this' && $t[$s + 1][0] === T_OBJECT_OPERATOR)
            || (in_array($first[0], [T_STRING, T_STATIC], true) && in_array(strtolower($first[1]), ['self', 'static'], true) && $t[$s + 1][0] === T_DOUBLE_COLON))
            && $t[$s + 2][0] === T_STRING && $t[$s + 3][1] === '(' && sql_gate_close($t, $s + 3) === $e - 1) {
            $this->checkMethodReturns($t[$s + 2][1], $s);
            return;
        }
        // class constant: Foo::BAR, self::BAR, static::BAR (three tokens, not a call)
        if ($len === 3 && in_array($first[0], [T_STRING, T_STATIC, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)
            && $t[$s + 1][0] === T_DOUBLE_COLON && $t[$s + 2][0] === T_STRING) {
            return;
        }
        // ( ... ) grouping
        if ($first[1] === '(' && $first[0] === null && sql_gate_close($t, $s) === $e - 1) {
            $this->checkExpr($s + 1, $e - 1);
            return;
        }
        // a plain variable: follow its assignments
        if ($len === 1 && $first[0] === T_VARIABLE) {
            $this->checkVariable($first[1], $s);
            return;
        }
        $this->add($s, 'SQL-01', 'operand not allowed in the SQL string (only literals, DB_PREFIX, (int), intval(), class constants)');
    }

    private function checkMethodReturns(string $method, int $at): void
    {
        $key = 'm:' . strtolower($method);
        if (isset($this->resolving[$key])) {
            return;
        }
        $matches = array_values(array_filter($this->functions, static fn (array $f): bool => strtolower($f['name']) === strtolower($method)));
        if ($matches === []) {
            $this->add($at, 'SQL-03', "cannot prove $method() returns a safe SQL fragment: it is not defined in this file");
            return;
        }
        $this->resolving[$key] = true;
        foreach ($matches as $f) {
            if (in_array($f['ret'], self::NUMERIC_TYPES, true)) {
                continue;
            }
            $found = false;
            for ($i = $f['open'] + 1; $i < $f['end']; $i++) {
                if ($this->tokens[$i][0] !== T_RETURN) {
                    continue;
                }
                $found = true;
                if ($this->escaped($i)) {
                    continue;
                }
                $end = $this->statementEnd($i + 1);
                if ($end > $i + 1) {
                    $this->checkExpr($i + 1, $end);
                }
            }
            if (!$found) {
                $this->add($at, 'SQL-03', "cannot prove $method() returns a safe SQL fragment: it has no return statement");
            }
        }
        unset($this->resolving[$key]);
    }

    /** Index of the `;` that ends the statement starting at $from (depth 0), or the token count. */
    private function statementEnd(int $from): int
    {
        $t = $this->tokens;
        $depth = 0;
        for ($i = $from, $n = count($t); $i < $n; $i++) {
            if (sql_gate_opens($t[$i])) {
                $depth++;
            } elseif ($t[$i][0] === null && in_array($t[$i][1], [')', ']', '}'], true)) {
                $depth--;
            } elseif ($depth === 0 && $t[$i][0] === null && $t[$i][1] === ';') {
                return $i;
            } elseif ($t[$i][0] === null && $t[$i][1] === '"') {
                for ($i++; $i < $n && !($t[$i][0] === null && $t[$i][1] === '"'); $i++) {
                }
            } elseif ($t[$i][0] === T_START_HEREDOC) {
                for ($i++; $i < $n && $t[$i][0] !== T_END_HEREDOC; $i++) {
                }
            }
        }
        return $n;
    }

    /** Index of the bracket that encloses token $i (searching back to $floor), or null. */
    private function enclosingOpener(int $i, int $floor): ?int
    {
        $depth = 0;
        for ($k = $i - 1; $k >= $floor; $k--) {
            $tok = $this->tokens[$k];
            if ($tok[0] === null && in_array($tok[1], [')', ']', '}'], true)) {
                $depth++;
            } elseif (sql_gate_opens($tok)) {
                if ($depth === 0) {
                    return $k;
                }
                $depth--;
            }
        }
        return null;
    }

    /** Fail closed: reports every use of $name in the scope that writes it in a way the gate cannot follow. */
    private function auditWrites(string $name, int $scopeStart, int $scopeEnd): void
    {
        $key = $scopeStart . $name;
        if (isset($this->audited[$key])) {
            return;
        }
        $this->audited[$key] = true;
        $t = $this->tokens;
        for ($i = $scopeStart; $i <= $scopeEnd && $i < count($t); $i++) {
            if ($t[$i][0] !== T_VARIABLE || $t[$i][1] !== $name) {
                continue;
            }
            $prev = $i > 0 ? $t[$i - 1] : [null, '', 0];
            if (in_array($prev[0], [T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_NULLSAFE_OBJECT_OPERATOR], true)) {
                continue;
            }
            $why = null;
            if ($prev[1] === '&') { // text, not id: since PHP 8.1 `&` before a variable is T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG
                $why = 'it is taken by reference (&)';
            } elseif (in_array($prev[0], [T_INC, T_DEC], true)) {
                $why = 'it is modified in place (++/--)';
            } elseif (in_array($prev[0], [T_GLOBAL, T_STATIC], true)) {
                $why = 'it is declared global or static';
            } else {
                $j = $i + 1;
                while (isset($t[$j]) && $t[$j][0] === null && $t[$j][1] === '[') {
                    $j = sql_gate_close($t, $j) + 1;
                }
                $next = $t[$j] ?? [null, '', 0];
                if (in_array($next[0], self::MODIFY_OPS, true)) {
                    $why = 'it is modified in place (' . $next[1] . ')';
                } elseif ($next[0] === T_AS && ($t[$j + 1][1] ?? '') === '&') {
                    $why = 'it is iterated by reference';
                } else {
                    $why = $this->enclosingUseProblem($i, $j, $scopeStart);
                }
            }
            if ($why !== null) {
                $this->add($i, 'SQL-03', "cannot prove $name is a safe SQL fragment: $why");
            }
        }
    }

    /** Walks outward through nested array literals / list(): a target of `... = ...` or a foreach destructuring at any depth. */
    private function destructuringProblem(int $o, int $floor): ?string
    {
        $t = $this->tokens;
        for ($cur = $o; $cur !== null; $cur = $this->enclosingOpener($cur, $floor)) {
            $tok = $t[$cur];
            $before = $cur > 0 ? $t[$cur - 1] : [null, '', 0];
            $isLiteral = $tok[1] === '[' && !($before[0] === T_VARIABLE || $before[0] === T_STRING || ($before[0] === null && in_array($before[1], [']', ')', '}'], true)));
            $isList = $tok[1] === '(' && $before[0] === T_LIST;
            if (!$isLiteral && !$isList) {
                return null;
            }
            $after = $t[sql_gate_close($t, $cur) + 1] ?? [null, '', 0];
            if ($after[0] === null && $after[1] === '=') {
                return 'it is a destructuring target (nested [...] = or list())';
            }
            if ($isLiteral && ($before[0] === T_AS || $before[0] === T_DOUBLE_ARROW)) {
                return 'it is a foreach destructuring target';
            }
        }
        return null;
    }

    /** Problems that come from the bracket around a variable use: destructuring, closure parameters, call arguments. */
    private function enclosingUseProblem(int $i, int $afterIndex, int $scopeStart): ?string
    {
        $t = $this->tokens;
        $o = $this->enclosingOpener($i, $scopeStart);
        if ($o === null) {
            return null;
        }
        $open = $t[$o];
        $before = $o > 0 ? $t[$o - 1] : [null, '', 0];
        $destructuring = $this->destructuringProblem($o, $scopeStart);
        if ($destructuring !== null) {
            return $destructuring;
        }
        if ($open[1] === '[') {
            return null; // an index ($a[$x]) or an array literal that is only read
        }
        if ($open[0] !== null || $open[1] !== '(') {
            return null;
        }
        $close = sql_gate_close($t, $o);
        if ($before[0] === T_FN || ($before[0] === T_FUNCTION && $o - 1 !== $scopeStart)) {
            return 'a closure or arrow-function parameter shadows it';
        }
        if ($before[0] === T_USE) {
            return null; // `use ($x)` copies by value; `use (&$x)` was caught by the & rule
        }
        // A call whose callee is not a plain identifier ($f($x), $this->$m($x), $a['k']($x), (fn)($x)) is unknown:
        // a tracked variable passed to it may be taken by reference.
        $unknownCallee = $before[0] === T_VARIABLE || ($before[0] === null && in_array($before[1], [')', ']'], true));
        if ($before[0] !== T_STRING && !$unknownCallee) {
            return null;
        }
        $beforeBefore = $t[$o - 2] ?? [null, '', 0];
        if (!$unknownCallee && ($beforeBefore[0] === T_FUNCTION || ($beforeBefore[1] === '&' && ($t[$o - 3][0] ?? 0) === T_FUNCTION))) {
            return null; // the enclosing function's own parameter list
        }
        // a bare argument of a call: the callee must be unable to modify it
        $args = sql_gate_split($t, $o + 1, $close, ',');
        $index = null;
        foreach ($args as $n => [$as, $ae]) {
            if ($as <= $i && $i < $ae) {
                $index = $n;
                if ($ae - $as !== $afterIndex - $i + 0 && $afterIndex !== $ae) {
                    return null; // not the whole argument: `foo($x . 'a')`, `foo($x + 1)`
                }
            }
        }
        if ($index === null) {
            return null;
        }
        if ($unknownCallee) {
            return 'it is passed to a call whose callee is not a plain identifier (variable callable), which may take it by reference';
        }
        $name = strtolower($before[1]);
        if (in_array($name, self::READ_ONLY_CALLS, true)) {
            return null;
        }
        foreach ($this->functions as $f) {
            if (strtolower($f['name']) === $name) {
                $param = $f['order'][$index] ?? null;
                if ($param !== null && strpos($f['params'][$param], '&') === false) {
                    return null;
                }
                return 'it is passed to ' . $before[1] . '(), which takes that argument by reference';
            }
        }
        return 'it is passed to ' . $before[1] . '(), which may modify it by reference (only read-only functions and in-file methods with by-value parameters are followed)';
    }

    private function checkVariable(string $name, int $useIndex): void
    {
        $fn = $this->functionAt($useIndex);
        $scopeStart = $fn['start'] ?? 0;
        $key = 'v:' . $scopeStart . $name;
        if ($name === '$this') {
            $this->add($useIndex, 'SQL-03', 'cannot prove $this is a safe SQL fragment');
            return;
        }
        if (isset($this->resolving[$key])) {
            return;
        }
        $t = $this->tokens;
        $scopeEnd = $fn['end'] ?? count($t) - 1;
        $this->auditWrites($name, $scopeStart, $scopeEnd);
        $assignments = [];
        // every assignment in the scope counts, before or after the use (a loop carries a later write back to the use)
        for ($i = $scopeStart; $i <= $scopeEnd; $i++) {
            if ($t[$i][0] !== T_VARIABLE || $t[$i][1] !== $name || !isset($t[$i + 1])) {
                continue;
            }
            if ($i > 0 && in_array($t[$i - 1][0], [T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_NULLSAFE_OBJECT_OPERATOR], true)) {
                continue;
            }
            $op = $i + 1;
            if ($t[$op][0] === null && $t[$op][1] === '[') { // $name[] = ... / $name['k'] = ...
                $op = sql_gate_close($t, $op) + 1;
                if (!isset($t[$op])) {
                    continue;
                }
            }
            if (!($t[$op][0] === T_CONCAT_EQUAL || ($t[$op][0] === null && $t[$op][1] === '='))) {
                continue;
            }
            $assignments[] = [$op + 1, $this->statementEnd($op + 1)];
        }
        $isParam = $fn !== null && isset($fn['params'][$name]);
        $numericParam = $isParam && in_array($fn['params'][$name], self::NUMERIC_TYPES, true);
        $foreachBound = $this->checkForeach($name, $scopeStart, $useIndex);
        if ($isParam && !$numericParam && $this->overwrittenAtTopLevel($fn, $name, $useIndex)) {
            $isParam = false; // the caller's value is dead before the use; the assignments decide
        }

        $this->resolving[$key] = true;
        foreach ($assignments as [$s, $e]) {
            $this->checkArrayLiteralOrExpr($s, $e);
        }
        if ($isParam && !$numericParam) {
            $this->checkParamViaCallers($fn, $name, $useIndex);
        } elseif (!$isParam && $assignments === [] && !$foreachBound) {
            $this->add($useIndex, 'SQL-03', "cannot prove $name is a safe SQL fragment: it has no assignment in this function (a loop variable or global); build the SQL from literals, DB_PREFIX, (int), intval() and class constants");
        }
        unset($this->resolving[$key]);
    }

    /** True when `$name = ...;` stands directly in the function body (not in a branch) before $useIndex. */
    private function overwrittenAtTopLevel(array $fn, string $name, int $useIndex): bool
    {
        $t = $this->tokens;
        $depth = 0;
        for ($i = $fn['open'] + 1; $i < $useIndex; $i++) {
            if (sql_gate_opens($t[$i])) {
                $depth++;
            } elseif ($t[$i][0] === null && in_array($t[$i][1], [')', ']', '}'], true)) {
                $depth--;
            } elseif ($depth === 0 && $t[$i][0] === T_VARIABLE && $t[$i][1] === $name && ($t[$i - 1][1] === ';' || $t[$i - 1][1] === '{')
                && isset($t[$i + 1]) && $t[$i + 1][0] === null && $t[$i + 1][1] === '=') {
                return true;
            }
        }
        return false;
    }

    /**
     * `foreach (<literal array or array variable> as [$k =>] $name)` before $useIndex: the value (and, over a literal
     * array, the key) is provable when the elements are. Returns true when this variable is bound by such a loop.
     */
    private function checkForeach(string $name, int $scopeStart, int $useIndex): bool
    {
        $t = $this->tokens;
        $bound = false;
        for ($i = $scopeStart; $i < $useIndex; $i++) {
            if ($t[$i][0] !== T_FOREACH || $t[$i + 1][1] !== '(') {
                continue;
            }
            $close = sql_gate_close($t, $i + 1);
            $as = null;
            for ($j = $i + 2; $j < $close; $j++) {
                if (sql_gate_opens($t[$j])) {
                    $j = sql_gate_close($t, $j);
                } elseif ($t[$j][0] === T_AS) {
                    $as = $j;
                    break;
                }
            }
            if ($as === null) {
                continue;
            }
            $keyVar = null;
            $valVar = null;
            $pair = sql_gate_split($t, $as + 1, $close, '=>');
            if (count($pair) === 2 && $pair[0][1] - $pair[0][0] === 1 && $pair[1][1] - $pair[1][0] === 1) {
                $keyVar = $t[$pair[0][0]][1];
                $valVar = $t[$pair[1][0]][1];
            } elseif ($close - $as === 2) {
                $valVar = $t[$as + 1][1];
            }
            if ($name !== $keyVar && $name !== $valVar) {
                continue;
            }
            $bound = true;
            $itS = $i + 2;
            $itE = $as;
            if ($t[$itS][0] === null && $t[$itS][1] === '[' && sql_gate_close($t, $itS) === $itE - 1) {
                foreach (sql_gate_split($t, $itS + 1, $itE - 1, ',') as [$es, $ee]) {
                    if ($ee <= $es) {
                        continue;
                    }
                    $arrow = sql_gate_split($t, $es, $ee, '=>');
                    if ($name === $keyVar && count($arrow) === 2) {
                        $this->checkExpr($arrow[0][0], $arrow[0][1]);
                    } elseif ($name === $keyVar) {
                        $this->add($es, 'SQL-03', "cannot prove the key $name: the literal array has no explicit keys");
                    } else {
                        $last = $arrow[count($arrow) - 1];
                        $this->checkExpr($last[0], $last[1]);
                    }
                }
            } elseif ($name === $valVar && $itE - $itS === 1 && $t[$itS][0] === T_VARIABLE) {
                $this->checkVariable($t[$itS][1], $itS);
            } else {
                $this->add($i, 'SQL-03', "cannot prove $name: it is bound by a foreach over something other than a literal array or an array variable");
            }
        }
        return $bound;
    }

    /** `[a, b, 'k' => c]` is checked element by element; anything else as an expression. */
    private function checkArrayLiteralOrExpr(int $s, int $e): void
    {
        $t = $this->tokens;
        if ($e - $s >= 2 && $t[$s][0] === null && $t[$s][1] === '[' && sql_gate_close($t, $s) === $e - 1) {
            foreach (sql_gate_split($t, $s + 1, $e - 1, ',') as [$es, $ee]) {
                if ($ee <= $es) {
                    continue;
                }
                $arrow = sql_gate_split($t, $es, $ee, '=>');
                $last = $arrow[count($arrow) - 1];
                $this->checkExpr($last[0], $last[1]);
            }
            return;
        }
        $this->checkExpr($s, $e);
    }

    /** A string parameter is provable only for a private method, from the arguments of every call in this file. */
    private function checkParamViaCallers(array $fn, string $param, int $at): void
    {
        $index = array_search($param, $fn['order'], true);
        if (!$fn['private'] || $fn['name'] === '' || $index === false) {
            $this->add($at, 'SQL-03', "cannot prove $param is a safe SQL fragment: it is a parameter of " . ($fn['name'] ?: 'a closure') . '(), which is not private, so callers outside this file can pass anything');
            return;
        }
        $t = $this->tokens;
        $calls = 0;
        for ($i = 1, $n = count($t) - 1; $i < $n; $i++) {
            if ($t[$i][0] !== T_STRING || strtolower($t[$i][1]) !== strtolower($fn['name']) || $t[$i + 1][1] !== '('
                || !in_array($t[$i - 1][0], [T_OBJECT_OPERATOR, T_DOUBLE_COLON], true)) {
                continue;
            }
            $calls++;
            $args = sql_gate_split($t, $i + 2, sql_gate_close($t, $i + 1), ',');
            if (!isset($args[$index]) || $args[$index][1] <= $args[$index][0]) {
                $this->add($i, 'SQL-03', "cannot prove $param: " . $fn['name'] . '() is called here without that argument in a form this gate can read');
                continue;
            }
            $this->checkExpr($args[$index][0], $args[$index][1]);
        }
        if ($calls === 0) {
            $this->add($at, 'SQL-03', "cannot prove $param is a safe SQL fragment: " . $fn['name'] . '() has no call in this file');
        }
    }
}

$files = array_slice($argv, 1);
if ($files === []) {
    fwrite(STDERR, "usage: php tools/api-spec/sql-gate.php <file.php>...\n");
    exit(2);
}
$failed = 0;
foreach ($files as $file) {
    $code = is_file($file) ? file_get_contents($file) : false;
    if ($code === false) {
        fwrite(STDERR, "sql-gate: cannot read $file\n");
        exit(2);
    }
    $gate = new SqlGate($code);
    $gate->run();
    foreach ($gate->escapes as [$line, $reason]) {
        fwrite(STDOUT, "escape $file:$line: $reason\n");
    }
    $findings = $gate->findings;
    usort($findings, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
    foreach ($findings as [$line, $rule, $message]) {
        fwrite(STDOUT, "$file:$line: $rule $message\n");
        $failed++;
    }
}
if ($failed > 0) {
    fwrite(STDOUT, "sql-gate: $failed finding(s)\n");
    exit(1);
}
exit(0);

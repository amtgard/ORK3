<?php

declare(strict_types=1);

use Ork\Api\Kernel\Validation\SchemaValidator;

/**
 * H-04 support: the fixed fuzz corpus, a schema-driven baseline request builder (distinct from the H-01 RouteSampler),
 * a JSON encoder that can carry raw bytes, and the database query-error tap.
 *
 * The baseline builder fills only the REQUIRED query and body members of a route with a value its compiled schema accepts,
 * so one member at a time can then be replaced by a corpus value and the request still reaches the domain.
 */
final class InjectionFuzz
{
    /** Marks a value that is spliced into the JSON body or query string as it is (a big number, an invalid byte sequence). */
    public static function raw(string $text): InjectionRaw
    {
        return new InjectionRaw($text);
    }

    /**
     * Corpus for string and date members: quote characters, comment markers, UNION fragments, backslashes, LIKE
     * wildcards, null bytes, a 10 kB string, invalid UTF-8, look-alikes, combining marks, 4-byte characters.
     *
     * @return array<string,mixed> label => value
     */
    public static function strings(): array
    {
        return [
            'single quote' => "'",
            'double quote' => '"',
            'or tautology' => "' OR '1'='1",
            'comment dash' => "x' -- ",
            'comment hash' => "x'#",
            'comment block' => "x'/**/OR/**/1=1/**/",
            'union' => "1' UNION SELECT 1,2,3,username,password FROM nowhere -- ",
            'stacked' => "x'; DROP TABLE nowhere; --",
            'backslash' => '\\',
            'backslash quote' => "\\'",
            'percent underscore' => '%_%',
            'null byte' => "a\0b",
            'long 10k' => str_repeat('A', 10240),
            'invalid utf8' => self::raw("\xC3\x28\xFF\xFE"),
            'cyrillic lookalike' => "\u{0430}dmin \u{0440}ersona",
            'combining' => "e\u{0301}\u{0301}\u{0301} n\u{0303}",
            'fullwidth rtl zerowidth' => "\u{FF21}dmin\u{202E}x\u{200B}y",
            'four byte' => "\u{1F600}\u{1D11E} x",
            'newline' => "a\r\nb: c",
            'template' => '${7*7}{{7*7}}<script>alert(1)</script>',
            'traversal' => '../../etc/passwd',
            'percent encoded' => '%27%00%2e%2e',
            'array for scalar' => ['x'],
            'object for scalar' => ['a' => ['b' => 1]],
        ];
    }

    /** Corpus for integer members (path ids included). @return array<string,mixed> */
    public static function integers(): array
    {
        return [
            'zero' => 0,
            'negative' => -1,
            'past uint32' => 4294967296,
            'past int64' => self::raw('9223372036854775808'),
            'huge' => self::raw('99999999999999999999999999'),
            'float' => 1.5,
            'tautology' => '1 OR 1=1',
            'quote' => "1'",
            'array for scalar' => ['1'],
        ];
    }

    /** Corpus for number, boolean and array members. @return array<string,mixed> */
    public static function others(): array
    {
        return [
            'string' => "x' OR 1=1 -- ",
            'array' => ['x'],
            'object' => ['a' => 1],
            'big' => self::raw('1e999'),
            'scalar for array' => 'scalar',
        ];
    }

    /** JSON text of any value; strings that are not valid UTF-8, and InjectionRaw, pass through as bytes. */
    public static function encode(mixed $v): string
    {
        if ($v instanceof InjectionRaw) {
            return $v->text;
        }
        if (is_string($v)) {
            $j = json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($j !== false) {
                return $j;
            }
            return '"' . preg_replace_callback('/["\\\\\x00-\x1f]/', static fn (array $m): string => sprintf('\\u%04x', ord($m[0])), $v) . '"';
        }
        if (is_array($v)) {
            if ($v === []) {
                return '[]';
            }
            if (array_is_list($v)) {
                return '[' . implode(',', array_map(self::encode(...), $v)) . ']';
            }
            $parts = [];
            foreach ($v as $k => $x) {
                $parts[] = self::encode((string) $k) . ':' . self::encode($x);
            }
            return '{' . implode(',', $parts) . '}';
        }
        return (string) json_encode($v);
    }

    /** A value as a query-string member: raw text becomes a string, a number or bool its text form. */
    public static function queryValue(mixed $v): mixed
    {
        if ($v instanceof InjectionRaw) {
            return $v->text;
        }
        if (is_bool($v)) {
            return $v ? 'true' : 'false';
        }
        if (is_array($v)) {
            return array_map(self::queryValue(...), $v);
        }
        return is_int($v) || is_float($v) ? (string) $v : $v;
    }

    /**
     * A value the schema accepts, or null when none of the candidates passes (the caller then skips the member).
     *
     * @param array<string,int> $ids entity name (`player`, `park`, ...) => fixture id; any other `*_id` member is a non-existent id
     */
    public static function baseline(array $node, string $name, array $ids, SchemaValidator $v, string $day): mixed
    {
        $type = (string) ($node['type'] ?? 'string');
        if (isset($node['enum'])) {
            return $node['enum'][0];
        }
        switch ($type) {
            case 'integer':
                $min = (int) ($node['minimum'] ?? 0);
                $max = (int) ($node['maximum'] ?? 4294967295);
                if (preg_match('/^(?:(.*)_)?(kingdom|park|player|unit|event|survey)_id$/', $name, $m) === 1) {
                    $pick = $m[1] === '' ? ($ids[$m[2]] ?? 1) : ($ids[$m[2] . '2'] ?? $ids[$m[2]] ?? 1);
                    return max($min, min($max, (int) $pick));
                }
                if ($name === 'mundane_id') {
                    return max($min, min($max, (int) ($ids['player2'] ?? 1)));
                }
                if (str_ends_with($name, '_id') || $name === 'id') {
                    return max($min, min($max, 2000000000));
                }
                return (int) ($node['default'] ?? max($min, min($max, 1)));
            case 'number':
                return $node['default'] ?? ($node['minimum'] ?? 1);
            case 'boolean':
                return $node['default'] ?? true;
            case 'array':
                $item = self::baseline($node['items'] ?? ['type' => 'string'], $name, $ids, $v, $day);
                return $item === null ? [] : array_fill(0, max(1, (int) ($node['minItems'] ?? 1)), $item);
            case 'object':
                $out = [];
                foreach ($node['required'] ?? [] as $req) {
                    $val = self::baseline($node['properties'][$req] ?? ['type' => 'string'], (string) $req, $ids, $v, $day);
                    if ($val !== null) {
                        $out[$req] = $val;
                    }
                }
                return $out === [] ? self::raw('{}') : $out;
        }
        $fmt = (string) ($node['format'] ?? '');
        $candidates = match ($fmt) {
            'date' => [$day],
            'local-date-time' => [$day . 'T10:00:00'],
            'uri' => ['https://example.invalid/fz'],
            'email' => ['fz@example.invalid'],
            default => ['fzbase', 'fz-base', 'abc', 'a', '1', 'player', 'Fz Base', 'fzbase@example.invalid', 'https://example.invalid/fz', $day, 'en', 'US', 'A1B2C3'],
        };
        if (isset($node['minLength'])) {
            $candidates[] = str_pad('fz', (int) $node['minLength'], 'z');
        }
        foreach ($candidates as $c) {
            if (isset($node['maxLength']) && strlen($c) > (int) $node['maxLength']) {
                continue;
            }
            [, $errors] = $v->validateValue($c, $node + ['nullable' => false], 'x');
            if ($errors === []) {
                return $c;
            }
        }
        return null;
    }

    /**
     * Every scalar member of a compiled object schema, as [path of keys, node]. Arrays of scalars are one member (the
     * array itself); arrays of objects yield their item members under the key `0`.
     *
     * @return list<array{0:list<string|int>,1:array}>
     */
    public static function members(array $node, array $prefix = []): array
    {
        $out = [];
        foreach ($node['properties'] ?? [] as $k => $p) {
            $path = [...$prefix, (string) $k];
            $t = $p['type'] ?? 'string';
            if ($t === 'object') {
                if (!empty($p['properties'])) {
                    array_push($out, ...self::members($p, $path));
                }
                $out[] = [$path, $p];
            } elseif ($t === 'array' && ($p['items']['type'] ?? '') === 'object') {
                array_push($out, ...self::members($p['items'], [...$path, 0]));
                $out[] = [$path, $p];
            } else {
                $out[] = [$path, $p];
            }
        }
        return $out;
    }

    /** Sets $value at $path inside $doc (creating the objects on the way, with each missing array item as the baseline's first). */
    public static function setPath(array $doc, array $path, mixed $value): array
    {
        $k = array_shift($path);
        if ($path === []) {
            $doc[$k] = $value;
            return $doc;
        }
        $child = $doc[$k] ?? [];
        if (!is_array($child)) {
            $child = [];
        }
        $doc[$k] = self::setPath($child, $path, $value);
        return $doc;
    }

    /** A JSON document nested $depth levels deep. */
    public static function nested(int $depth): string
    {
        return str_repeat('{"a":', $depth) . '1' . str_repeat('}', $depth);
    }

    /**
     * Response text that must never reach a client: database error wording, table names, file paths, traces.
     * Echoes of the request (the corpus holds none of these words) cannot trigger it.
     */
    public static function leak(string $body): ?string
    {
        if (preg_match('/SQLSTATE|\bSQL\b|syntax|mysqli|PDOException|Stack trace|MariaDB|You have an error|\bork_[a-z0-9_]{3,}|\/var\/www|\.php\b|Undefined (?:index|variable|array key)/i', $body, $m) === 1) {
            return $m[0];
        }
        return null;
    }
}

/** Text that is spliced into a body or query string unchanged. */
final class InjectionRaw
{
    public function __construct(public readonly string $text)
    {
    }
}

/**
 * The query error collector: every database statement error PDO reports while the tap is on. The data layer runs PDO in
 * warning mode (a failed statement is a PHP warning "SQLSTATE[...]" and an empty result, never an exception), so the tap
 * wraps the error handler, records those warnings and passes everything else through.
 */
final class InjectionQueryErrorTap
{
    /** @var list<string> */
    private array $errors = [];
    /** @var callable|null */
    private $previous = null;
    private bool $on = false;

    public function start(): void
    {
        if ($this->on) {
            return;
        }
        $this->on = true;
        $this->previous = set_error_handler(function (int $no, string $str, string $file = '', int $line = 0): bool {
            if (str_contains($str, 'SQLSTATE[') || str_contains($str, 'PDO::') || str_contains($str, 'PDOStatement::')) {
                $this->errors[] = $str . ' @ ' . basename($file) . ':' . $line;
                return true;
            }
            if (is_callable($this->previous)) {
                return (bool) ($this->previous)($no, $str, $file, $line);
            }
            return false;
        });
    }

    public function stop(): void
    {
        if ($this->on) {
            restore_error_handler();
            $this->on = false;
        }
    }

    /** Returns the errors recorded since the last call, and clears them. @return list<string> */
    public function drain(): array
    {
        $e = $this->errors;
        $this->errors = [];
        return $e;
    }
}

/** A rate-limit store the fuzz run empties before every request (so no limit or lockout ever answers 429 in place of the route). */
final class InjectionResettableStore implements \Ork\Api\RateLimit\Store
{
    private \Ork\Api\RateLimit\ArrayStore $inner;

    public function __construct()
    {
        $this->inner = new \Ork\Api\RateLimit\ArrayStore();
    }

    public function reset(): void
    {
        $this->inner = new \Ork\Api\RateLimit\ArrayStore();
    }

    public function increment(string $key, int $by, int $ttl): int
    {
        return $this->inner->increment($key, $by, $ttl);
    }

    public function decrement(string $key, int $by): void
    {
        $this->inner->decrement($key, $by);
    }

    public function add(string $key, int|string $value, int $ttl): bool
    {
        return $this->inner->add($key, $value, $ttl);
    }

    public function set(string $key, int|string $value, int $ttl): void
    {
        $this->inner->set($key, $value, $ttl);
    }

    public function get(string $key): int|string|null
    {
        return $this->inner->get($key);
    }

    public function delete(string $key): void
    {
        $this->inner->delete($key);
    }
}

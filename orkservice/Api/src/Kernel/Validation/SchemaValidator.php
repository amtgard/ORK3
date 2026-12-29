<?php

declare(strict_types=1);

namespace Ork\Api\Kernel\Validation;

/**
 * Validates request input against compiled nodes (plan 3.13). No I/O.
 *
 * Path params are validated as already-typed values; query strings are coerced
 * to the declared type; body values are never coerced. Every failure becomes
 * one entry ['field' => 'body.items[2].name', 'code' => ..., 'message' => ...].
 */
final class SchemaValidator
{
    /** The only keywords request schemas may use (F-19 lints against this). */
    public const SUPPORTED_KEYWORDS = [
        'type', 'enum', 'const', 'format', 'pattern', 'minimum', 'maximum',
        'minLength', 'maxLength', 'minItems', 'maxItems', 'uniqueItems',
        'items', 'properties', 'required', 'additionalProperties', 'default',
    ];

    public const TYPES = ['string', 'integer', 'number', 'boolean', 'array', 'object'];

    public const FORMATS = ['date', 'date-time', 'local-date-time', 'time', 'email', 'uri', 'int32', 'int64'];

    /** @return list<array{field:string,code:string,message:string}> */
    public function validateParams(array $params, array $node): array
    {
        $errors = [];
        $this->checkObject($params, $node, 'path', $errors, false);
        return $errors;
    }

    /**
     * Coerces and validates raw query values. Unknown parameters are ignored and
     * dropped from the result.
     *
     * @return array{0: array, 1: list<array{field:string,code:string,message:string}>}
     */
    public function validateQuery(array $raw, array $node): array
    {
        $errors = [];
        $coerced = [];
        $props = $node['properties'] ?? [];
        foreach ($props as $name => $sub) {
            if (array_key_exists($name, $raw)) {
                $coerced[$name] = $this->coerce($raw[$name], $sub);
            }
        }
        $out = $this->checkObject($coerced, $node, 'query', $errors, true);
        return [is_array($out) ? $out : [], $errors];
    }

    /**
     * Validates a parsed JSON body (never coerced). A null body counts as an
     * empty object so that missing required properties are each reported.
     *
     * @return array{0: mixed, 1: list<array{field:string,code:string,message:string}>}
     */
    public function validateBody(mixed $body, array $node): array
    {
        $errors = [];
        $out = $this->check($body ?? [], $node, 'body', $errors);
        return [$out, $errors];
    }

    /**
     * Validates one typed value (no coercion).
     *
     * @return array{0: mixed, 1: list<array{field:string,code:string,message:string}>} value with defaults applied
     */
    public function validateValue(mixed $value, array $node, string $field): array
    {
        $errors = [];
        $out = $this->check($value, $node, $field, $errors);
        return [$out, $errors];
    }

    // ------------------------------------------------------------------ coercion

    private function coerce(mixed $raw, array $node): mixed
    {
        $type = $node['type'] ?? null;
        if ($type === 'array') {
            $items = $node['items'] ?? null;
            if (is_string($raw)) {
                if ($items === null) {
                    return $raw;
                }
                $raw = $raw === '' ? [] : explode(',', $raw);
            }
            if (is_array($raw) && $items !== null) {
                $out = [];
                foreach ($raw as $k => $v) {
                    $out[$k] = $this->coerce($v, $items);
                }
                return $out;
            }
            return $raw;
        }
        if (!is_string($raw)) {
            return $raw;
        }
        switch ($type) {
            case 'integer':
                $i = filter_var($raw, FILTER_VALIDATE_INT);
                return $i === false ? $raw : $i;
            case 'number':
                if (preg_match('/^-?(\d+(\.\d+)?|\.\d+)([eE][+-]?\d+)?$/', $raw) !== 1) {
                    return $raw;
                }
                $i = filter_var($raw, FILTER_VALIDATE_INT);
                $f = $i !== false ? $i : (float) $raw;
                return is_float($f) && !is_finite($f) ? $raw : $f;
            case 'boolean':
                if ($raw === 'true' || $raw === '1') {
                    return true;
                }
                if ($raw === 'false' || $raw === '0') {
                    return false;
                }
                return $raw;
        }
        return $raw;
    }

    // ---------------------------------------------------------------- validation

    private function fail(array &$errors, string $field, string $code, string $message): void
    {
        $errors[] = ['field' => $field, 'code' => $code, 'message' => $message];
    }

    /** @return mixed the value with defaults applied */
    private function check(mixed $v, array $n, string $f, array &$errors): mixed
    {
        $type = $n['type'] ?? null;
        if ($v === null) {
            if (!empty($n['nullable'])) {
                return null;
            }
            $this->fail($errors, $f, 'type', 'Must not be null; expected ' . ($type ?? 'a value') . '.');
            return $v;
        }
        if ($type !== null && !$this->typeOk($v, $type)) {
            $this->fail($errors, $f, 'type', 'Expected ' . $type . ', got ' . $this->describe($v) . '.');
            return $v;
        }
        if (array_key_exists('const', $n) && $v !== $n['const']) {
            $this->fail($errors, $f, 'const', 'Must equal ' . $this->show($n['const']) . '.');
        }
        if (isset($n['enum']) && !in_array($v, $n['enum'], true)) {
            $this->fail($errors, $f, 'enum', 'Must be one of: ' . implode(', ', array_map([$this, 'show'], $n['enum'])) . '.');
        }
        if (is_string($v)) {
            $this->checkString($v, $n, $f, $errors);
        } elseif (is_int($v) || is_float($v)) {
            $this->checkNumber($v, $n, $f, $errors);
        } elseif (is_array($v)) {
            if ($type === 'array') {
                return $this->checkArray($v, $n, $f, $errors);
            }
            if ($type === 'object') {
                return $this->checkObject($v, $n, $f, $errors, false);
            }
        }
        return $v;
    }

    private function typeOk(mixed $v, string $type): bool
    {
        switch ($type) {
            case 'string':
                return is_string($v);
            case 'integer':
                return is_int($v);
            case 'number':
                return is_int($v) || (is_float($v) && is_finite($v));
            case 'boolean':
                return is_bool($v);
            case 'array':
                return is_array($v) && array_is_list($v);
            case 'object':
                return is_array($v) && ($v === [] || !array_is_list($v));
        }
        return true;
    }

    private function checkString(string $v, array $n, string $f, array &$errors): void
    {
        $lengthFailed = false;
        if (isset($n['minLength']) || isset($n['maxLength'])) {
            $len = function_exists('mb_strlen') ? mb_strlen($v, 'UTF-8') : strlen($v);
            if (isset($n['minLength']) && $len < $n['minLength']) {
                $lengthFailed = true;
                $this->fail($errors, $f, 'min_length', 'Must be at least ' . $n['minLength'] . ' characters.');
            }
            if (isset($n['maxLength']) && $len > $n['maxLength']) {
                $lengthFailed = true;
                $this->fail($errors, $f, 'max_length', 'Must be at most ' . $n['maxLength'] . ' characters.');
            }
        }
        if (isset($n['format']) && !$this->formatOk($v, $n['format'])) {
            $this->fail($errors, $f, 'format', 'Must be a valid ' . $n['format'] . '.');
        }
        if (!$lengthFailed && isset($n['pattern']) && !PatternSubset::matches($n['pattern'], $v)) {
            $this->fail($errors, $f, 'pattern', 'Does not match the required pattern.');
        }
    }

    private function checkNumber(int|float $v, array $n, string $f, array &$errors): void
    {
        if (isset($n['minimum']) && $v < $n['minimum']) {
            $this->fail($errors, $f, 'minimum', 'Must be at least ' . $n['minimum'] . '.');
        }
        if (isset($n['maximum']) && $v > $n['maximum']) {
            $this->fail($errors, $f, 'maximum', 'Must be at most ' . $n['maximum'] . '.');
        }
        if (is_int($v) && ($n['format'] ?? null) === 'int32' && ($v < -2147483648 || $v > 2147483647)) {
            $this->fail($errors, $f, 'format', 'Must fit in a signed 32-bit integer.');
        }
    }

    private function checkArray(array $v, array $n, string $f, array &$errors): array
    {
        $count = count($v);
        if (isset($n['minItems']) && $count < $n['minItems']) {
            $this->fail($errors, $f, 'min_items', 'Must contain at least ' . $n['minItems'] . ' items.');
        }
        if (isset($n['maxItems']) && $count > $n['maxItems']) {
            $this->fail($errors, $f, 'max_items', 'Must contain at most ' . $n['maxItems'] . ' items.');
        }
        $out = $v;
        if (isset($n['items'])) {
            foreach ($v as $i => $item) {
                $out[$i] = $this->check($item, $n['items'], $f . '[' . $i . ']', $errors);
            }
        }
        if (!empty($n['uniqueItems']) && $count > 1) {
            $seen = [];
            foreach ($v as $i => $item) {
                $key = $this->canonical($item);
                if (isset($seen[$key])) {
                    $this->fail($errors, $f . '[' . $i . ']', 'unique_items', 'Duplicates item ' . $seen[$key] . '.');
                    break;
                }
                $seen[$key] = $i;
            }
        }
        return $out;
    }

    /**
     * @param bool $dropUnknown query mode: unknown keys are ignored (and not returned)
     */
    private function checkObject(array $v, array $n, string $f, array &$errors, bool $dropUnknown): array
    {
        $props = $n['properties'] ?? [];
        $out = [];
        foreach ($props as $name => $sub) {
            $name = (string) $name;
            $field = $f . '.' . $name;
            if (array_key_exists($name, $v)) {
                $out[$name] = $this->check($v[$name], $sub, $field, $errors);
            } elseif (array_key_exists('default', $sub)) {
                $out[$name] = $sub['default'];
            }
        }
        foreach ($n['required'] ?? [] as $name) {
            if (!array_key_exists($name, $v)) {
                $this->fail($errors, $f . '.' . $name, 'required', 'This field is required.');
            }
        }
        $closed = ($n['additionalProperties'] ?? null) === false || $props !== [];
        foreach ($v as $k => $val) {
            if (array_key_exists((string) $k, $props)) {
                continue;
            }
            if ($dropUnknown) {
                continue;
            }
            if ($closed) {
                $this->fail($errors, $f . '.' . $k, 'unknown_property', 'Unknown property.');
            } else {
                $out[$k] = $val;
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------- formats

    private function formatOk(string $v, string $format): bool
    {
        switch ($format) {
            case 'date':
                return $this->dateOk($v);
            case 'time':
                return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v) === 1;
            case 'local-date-time':
                return preg_match('/^(\d{4}-\d{2}-\d{2})T([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $v, $m) === 1
                    && $this->dateOk($m[1]);
            case 'date-time':
                return preg_match('/^(\d{4}-\d{2}-\d{2})[Tt]([01]\d|2[0-3]):[0-5]\d:[0-5]\d(\.\d+)?([Zz]|[+-]([01]\d|2[0-3]):[0-5]\d)$/', $v, $m) === 1
                    && $this->dateOk($m[1]);
            case 'email':
                return strlen($v) <= 254 && filter_var($v, FILTER_VALIDATE_EMAIL) !== false;
            case 'uri':
                return $this->uriOk($v);
        }
        return true; // int32 / int64 apply to integers; others unknown to this validator
    }

    private function dateOk(string $v): bool
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    private function uriOk(string $v): bool
    {
        if ($v === '' || preg_match('/[\x00-\x20\x7f]/', $v) === 1) {
            return false;
        }
        $parts = parse_url($v);
        if ($parts === false || !isset($parts['scheme'])) {
            return false;
        }
        $scheme = strtolower($parts['scheme']);
        if ($scheme === 'mailto') {
            return isset($parts['path']) && $parts['path'] !== '' && !isset($parts['host']);
        }
        return ($scheme === 'http' || $scheme === 'https') && isset($parts['host']) && $parts['host'] !== '';
    }

    // ------------------------------------------------------------------- helpers

    private function describe(mixed $v): string
    {
        if (is_array($v)) {
            return array_is_list($v) ? 'array' : 'object';
        }
        if (is_int($v)) {
            return 'integer';
        }
        if (is_float($v)) {
            return 'number';
        }
        return is_bool($v) ? 'boolean' : (is_string($v) ? 'string' : gettype($v));
    }

    private function show(mixed $v): string
    {
        return is_string($v) ? '"' . $v . '"' : (string) json_encode($v);
    }

    private function canonical(mixed $v): string
    {
        if (is_array($v)) {
            if (!array_is_list($v)) {
                ksort($v);
            }
            $parts = [];
            foreach ($v as $k => $x) {
                $parts[] = json_encode((string) $k) . ':' . $this->canonical($x);
            }
            return (array_is_list($v) ? '[' : '{') . implode(',', $parts) . '}';
        }
        return gettype($v) . ':' . json_encode($v);
    }
}

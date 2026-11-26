<?php

declare(strict_types=1);

namespace Ork\Api\Kernel;

use Ork\Api\Kernel\Visibility\RuleRegistry;

final class Presenter
{
    private const SKIP = "\0skip";

    /** @var array<string,array> */
    private array $schemas;
    private RuleRegistry $rules;

    /** @param array $schemas compiled schemas, shape in plan 3.13 */
    public function __construct(array $schemas)
    {
        $this->schemas = $schemas;
        $this->rules = new RuleRegistry();
    }

    /** Emits only declared properties, cast to the declared type, filtered by the viewer's tier set. */
    public function present(array $data, string $schema, array $viewerTiers, array $ruleFacts = []): array
    {
        if (!isset($this->schemas[$schema])) {
            $this->bug("unknown schema '$schema'");
            return [];
        }
        $out = $this->node($this->schemas[$schema], $data, $schema, array_values($viewerTiers), $ruleFacts);
        return is_array($out) ? $out : [];
    }

    private function visible(array $node, array $tiers, array $facts): bool
    {
        $vis = $node['visibility'] ?? null;
        if (!is_string($vis)) {
            // Every response property must declare visibility (lint SC-02); never default to visible.
            $this->bug('a property has no visibility');
            return false;
        }
        if (str_contains($vis, '.')) {
            return $this->rules->allows($vis, $tiers, $facts);
        }
        // Tiers are a set: self and officer are independent, and the set already holds lower tiers.
        return in_array($vis, $tiers, true);
    }

    /** @return mixed value, or self::SKIP when the contract is broken in production */
    private function node(array $node, mixed $value, string $path, array $tiers, array $facts): mixed
    {
        if ($value === null) {
            return !empty($node['nullable']) ? null : $this->nullBug("$path is null but not nullable");
        }
        $type = $node['type'] ?? 'string';
        switch ($type) {
            case 'object':
                if (!is_array($value)) {
                    return $this->bug("$path must be an object");
                }
                if (!isset($node['properties'])) {
                    return $this->bug("$path is an object without declared properties");
                }
                $out = [];
                foreach ($node['properties'] as $name => $prop) {
                    if (!$this->visible($prop, $tiers, $facts)) {
                        continue;
                    }
                    if (!array_key_exists($name, $value)) {
                        if (!empty($prop['nullable'])) {
                            $out[$name] = null;
                        } else {
                            $this->bug("$path.$name is declared and visible but missing from the data");
                        }
                        continue;
                    }
                    $v = $this->node($prop, $value[$name], "$path.$name", $tiers, $facts);
                    if ($v !== self::SKIP) {
                        $out[$name] = $v;
                    }
                }
                return $out;
            case 'array':
                if (!is_array($value)) {
                    return $this->bug("$path must be an array");
                }
                if (!isset($node['items'])) {
                    return $this->bug("$path is an array without declared items");
                }
                $out = [];
                foreach (array_values($value) as $i => $item) {
                    $v = $this->node($node['items'], $item, "$path.$i", $tiers, $facts);
                    if ($v !== self::SKIP) {
                        $out[] = $v;
                    }
                }
                return $out;
            case 'integer':
                if (is_int($value) || (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) || is_bool($value)
                    || (is_float($value) && floor($value) === $value)) {
                    return (int) $value;
                }
                return $this->bug("$path is not an integer");
            case 'number':
                return is_numeric($value) ? $value + 0 : $this->bug("$path is not a number");
            case 'boolean':
                if (is_bool($value)) {
                    return $value;
                }
                $b = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                return $b ?? $this->bug("$path is not a boolean");
            default: // string
                if (!is_scalar($value) && !($value instanceof \Stringable) && !($value instanceof \DateTimeInterface)) {
                    return $this->bug("$path is not a string");
                }
                return $this->string($node, $value, $path);
        }
    }

    private function string(array $node, mixed $value, string $path): mixed
    {
        $format = $node['format'] ?? null;
        if ($format === 'date-time' || $format === 'date') {
            $str = $value instanceof \DateTimeInterface ? '1' : trim((string) $value);
            if ($str === '' || preg_match('/^0000-00-00/', $str) === 1) {
                // legacy empty and zero dates mean "no value": the property must be declared nullable
                return !empty($node['nullable']) ? null : $this->nullBug("$path is an empty or zero date but not nullable");
            }
        }
        if ($format === 'date-time') {
            try {
                $dt = $value instanceof \DateTimeInterface
                    ? \DateTimeImmutable::createFromInterface($value)
                    : new \DateTimeImmutable((string) $value, new \DateTimeZone(date_default_timezone_get()));
            } catch (\Throwable $e) {
                return $this->bug("$path is not a parsable date-time");
            }
            return $dt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        return (string) $value; // local-date-time, date and time pass through unchanged
    }

    /** A contract bug: throw in DEV/TEST, log and omit in production. */
    private function bug(string $message): string
    {
        $this->report($message);
        return self::SKIP;
    }

    /**
     * A null value on a property declared non-nullable (a null input, or a legacy empty/zero date): throw in
     * DEV/TEST so the schema gets fixed, log and emit null in production (the value really is absent; omitting
     * a required property would break clients more than a null does).
     */
    private function nullBug(string $message): ?string
    {
        $this->report($message);
        return null;
    }

    private function report(string $message): void
    {
        $env = getenv('ENVIRONMENT');
        if ($env === false || $env === '') {
            $env = $_SERVER['ENVIRONMENT'] ?? $_ENV['ENVIRONMENT'] ?? '';
        }
        if ($env === 'DEV' || $env === 'TEST') {
            throw new \LogicException('Presenter contract bug: ' . $message);
        }
        error_log('Presenter contract bug: ' . $message);
    }
}

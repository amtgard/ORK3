<?php

declare(strict_types=1);

namespace Ork\Api\Kernel;

/**
 * Matches a method and path against the compiled route table (plan 3.9).
 *
 * Order: static lookup, then the per-method regex list. HEAD falls back to GET.
 * Trailing slashes are not equivalent. The Router is the only place that casts
 * or range-checks path params: an integer param (route params node type
 * "integer") is cast to int only when it is 1 to 10 digits within 1..4294967295,
 * otherwise that route does not match (404). A route whose scope or policy depends
 * on a type in the path is returned with that type's own rules (RouteCases).
 */
final class Router
{
    public const MAX_PATH_BYTES = 2000;
    private const INT_MAX = 4294967295;

    private array $static;
    private array $dynamic;
    private array $ops;

    public function __construct(array $routes)
    {
        $this->static = $routes['static'] ?? [];
        $this->dynamic = $routes['dynamic'] ?? [];
        $this->ops = $routes['ops'] ?? [];
    }

    /**
     * @return array{0: array, 1: array} [op entry, typed path params]
     * @throws Problem 404 not_found, or 405 method_not_allowed with an Allow header
     */
    public function match(string $method, string $path): array
    {
        $method = strtoupper($method);
        if (strlen($path) > self::MAX_PATH_BYTES) {
            throw $this->notFound();
        }
        $hit = $this->find($method, $path);
        if ($hit === null && $method === 'HEAD') {
            $hit = $this->find('GET', $path);
        }
        if ($hit !== null) {
            return $hit;
        }
        $allow = [];
        foreach ($this->knownMethods() as $m) {
            if ($this->find($m, $path) !== null) {
                $allow[] = $m;
                if ($m === 'GET') {
                    $allow[] = 'HEAD';
                }
            }
        }
        if ($allow === []) {
            throw $this->notFound();
        }
        $allow = array_values(array_unique($allow));
        sort($allow);
        throw new Problem(
            405,
            ErrorCodes::METHOD_NOT_ALLOWED,
            'Method not allowed',
            null,
            [],
            ['Allow' => implode(', ', $allow)]
        );
    }

    private function notFound(): Problem
    {
        return new Problem(404, ErrorCodes::NOT_FOUND, 'Not found');
    }

    /** @return string[] */
    private function knownMethods(): array
    {
        $methods = array_keys($this->dynamic);
        foreach (array_keys($this->static) as $key) {
            $methods[] = (string) strstr((string) $key, ' ', true);
        }
        return array_values(array_unique($methods));
    }

    private function find(string $method, string $path): ?array
    {
        $static = $this->static[$method . ' ' . $path] ?? null;
        if ($static !== null && isset($this->ops[$static])) {
            return [$this->ops[$static], []];
        }
        foreach ($this->dynamic[$method] ?? [] as [$regex, $names, $opIndex]) {
            if (preg_match($regex, $path, $m) !== 1 || !isset($this->ops[$opIndex])) {
                continue;
            }
            $op = $this->ops[$opIndex];
            $params = $this->typed($op, $names, $m);
            $op = $params === null ? null : RouteCases::resolve($op, $params);
            if ($op !== null) {
                return [$op, $params];
            }
        }
        return null;
    }

    private function typed(array $op, array $names, array $matches): ?array
    {
        $params = [];
        foreach ($names as $i => $name) {
            $raw = (string) ($matches[$i + 1] ?? '');
            $type = $op['params']['properties'][$name]['type'] ?? 'string';
            if ($type !== 'integer') {
                $params[$name] = $raw;
                continue;
            }
            if (preg_match('/^[0-9]{1,10}$/D', $raw) !== 1) {
                return null;
            }
            $n = (int) $raw;
            if ($n < 1 || $n > self::INT_MAX) {
                return null;
            }
            $params[$name] = $n;
        }
        return $params;
    }
}

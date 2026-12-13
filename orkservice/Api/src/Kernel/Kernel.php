<?php

declare(strict_types=1);

namespace Ork\Api\Kernel;

use Ork\Api\Auth\PrincipalFactory;
use Ork\Api\Kernel\Middleware\SecurityHeaders;

final class Kernel
{
    private const FALLBACK_VERSION = '2.0.0';

    /** @var Middleware[] */
    private array $middleware;
    /** @var callable fn(array $handler): callable(Request, Context): Result|Response */
    private $handlerFactory;
    private string $apiVersion;

    /** @param Middleware[] $middleware outer to inner (plan 3.10) */
    public function __construct(array $routes, array $schemas, array $middleware, callable $handlerFactory)
    {
        $this->middleware = array_values($middleware);
        $this->handlerFactory = $handlerFactory;
        $this->apiVersion = isset($routes['api_version']) && is_string($routes['api_version'])
            ? $routes['api_version'] : self::FALLBACK_VERSION;
    }

    /** Never throws. */
    public function handle(Request $request): Response
    {
        try {
            try {
                DomainResult::setRequestId($request->requestId);
            } catch (\Throwable $e) {
                // the id is for log lines only
            }
            if (!KillSwitch::enabled()) {
                $response = $this->problem($request, 503, ErrorCodes::UNAVAILABLE, ['Retry-After' => '60']);
                $response->headers['Access-Control-Allow-Origin'] = '*';
            } else {
                $response = $this->run($request);
            }
        } catch (\Throwable $e) {
            $this->log($request, $e);
            $response = $this->problem($request, 500, ErrorCodes::INTERNAL_ERROR);
            $response->headers['Access-Control-Allow-Origin'] = '*';
        }
        try {
            return $this->finalize($request, $response);
        } catch (\Throwable $e) {
            return new Response(500, ['Content-Type' => 'application/problem+json', 'Cache-Control' => 'no-store'], '{"status":500,"code":"internal_error"}');
        }
    }

    private function run(Request $request): Response
    {
        $chain = function (Request $r): Response {
            return $this->invokeHandler($r);
        };
        foreach (array_reverse($this->middleware) as $mw) {
            $next = $chain;
            $chain = static fn (Request $r): Response => $mw->handle($r, $next);
        }
        return $chain($request);
    }

    /** The terminal: runs the matched route's handler; Present turns its Result into the response. */
    private function invokeHandler(Request $request): Response
    {
        $route = $request->route;
        if ($route === null || !isset($route['handler'])) {
            throw new \LogicException('no matched route reached the handler');
        }
        $ctx = new Context($request, $request->principal ?? PrincipalFactory::anonymous());
        $callable = ($this->handlerFactory)($route['handler']);
        $out = $callable($request, $ctx);
        if ($out instanceof Response) {
            return $out;
        }
        if (!$out instanceof Result) {
            throw new \LogicException('handler returned neither a Result nor a Response');
        }
        $carrier = new Response(200);
        $carrier->internal['result'] = $out;
        return $carrier;
    }

    /** Headers every response carries whatever layer produced it. */
    private function finalize(Request $request, Response $response): Response
    {
        $response->headers['Ork-Api-Version'] = $this->apiVersion;
        $response->headers['X-Request-Id'] = $request->requestId;
        SecurityHeaders::decorate($response);

        $cc = null;
        foreach ($response->headers as $name => $value) {
            if (strcasecmp((string) $name, 'Cache-Control') === 0) {
                $cc = (string) $name;
            }
        }
        $auth = $request->headers['authorization'] ?? '';
        $bearer = preg_match('/^\s*Bearer\s/i', $auth) === 1;
        if ($bearer && ($cc === null || stripos((string) $response->headers[$cc], 'no-store') === false)) {
            if ($cc !== null) {
                unset($response->headers[$cc]);
            }
            $response->headers['Cache-Control'] = 'private, no-store';
        } elseif ($cc === null) {
            $response->headers['Cache-Control'] = 'no-store';
        }

        if ($request->method === 'HEAD' && $response->body !== null) {
            $response->headers['Content-Length'] = (string) strlen($response->body);
            $response->body = null;
        }
        $response->internal = [];
        return $response;
    }

    private function problem(Request $request, int $status, string $code, array $headers = []): Response
    {
        $p = new Problem($status, $code, 'Error');
        $r = Response::json($p->toArray($request->requestId), $status, $headers + ['Cache-Control' => 'no-store']);
        return $r->withHeader('Content-Type', 'application/problem+json');
    }

    private function log(Request $request, \Throwable $e): void
    {
        try {
            error_log(sprintf('[api-v2] kernel request_id=%s %s: %s in %s:%d', $request->requestId, get_class($e), $e->getMessage(), $e->getFile(), $e->getLine()));
        } catch (\Throwable $ignored) {
            // never throw
        }
    }
}

<?php

declare(strict_types=1);

namespace Ork\Api\Kernel\Middleware;

use Ork\Api\Kernel\Middleware;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Response;

/**
 * 3.10 layer 2: `request.write` after every successful non-GET on a matched route, and
 * `request.read_sensitive` (overview 6.6) after a successful read of a route with scope players:sensitive or
 * admin:read, an export or explorer route, or a person-level response (subject kind player) whose presented
 * tier set held officer or admin (Present records that on the response). Detail carries method, operation
 * and reason only: never a body, query, header, token or path string. A replayed response is not audited again.
 */
final class WriteAudit implements Middleware
{
    public const SENSITIVE_SCOPES = ['players:sensitive', 'admin:read'];

    /** @var object|null ApiAudit or a fake with write_event() */
    private ?object $audit;

    public function __construct(?object $audit = null)
    {
        $this->audit = $audit;
    }

    public function handle(Request $request, callable $next): Response
    {
        $response = $next($request);
        try {
            $this->maybeAudit($request, $response);
        } catch (\Throwable $e) {
            // auditing never fails a request
        }
        return $response;
    }

    private function maybeAudit(Request $request, Response $response): void
    {
        $route = $request->route;
        if ($route === null || $response->status < 200 || $response->status > 299) {
            return;
        }
        foreach ($response->headers as $name => $_) {
            if (strcasecmp((string) $name, 'Idempotent-Replayed') === 0) {
                return;
            }
        }
        $read = $request->method === 'GET' || $request->method === 'HEAD';
        $reason = null;
        if (!$read) {
            $event = 'request.write';
        } else {
            $event = 'request.read_sensitive';
            $reason = $this->sensitiveReason($route, $response);
            if ($reason === null) {
                return;
            }
        }
        $p = $request->principal;
        $target = [];
        foreach ($request->params as $name => $value) {
            if (is_int($value)) {
                $target[] = $name . '=' . $value;
            }
        }
        $detail = ['method' => $request->method];
        if ($reason !== null) {
            $detail['reason'] = $reason;
        }
        $this->audit ??= new \ApiAudit();
        $this->audit->write_event($event, [
            'api_key_id' => $p !== null ? $p->keyId() : 0,
            'actor_mundane_id' => $p !== null ? $p->actorId : 0,
            'operation' => (string) ($route['id'] ?? ''),
            'target' => implode(',', $target),
            'status' => $response->status,
            'request_id' => $request->requestId,
            'ip' => $request->clientIp,
            'detail' => $detail,
        ]);
    }

    private function sensitiveReason(array $route, Response $response): ?string
    {
        if (in_array((string) ($route['scope'] ?? ''), self::SENSITIVE_SCOPES, true)) {
            return 'scope';
        }
        $id = (string) ($route['id'] ?? '');
        if (preg_match('/^(export|explore|explorer)/i', $id) === 1 || preg_match('/(Export|Explorer)/', $id) === 1) {
            return 'export_or_explorer';
        }
        if (!empty($response->internal['person']) && !empty($response->internal['privileged'])) {
            return 'officer_person_data';
        }
        return null;
    }
}

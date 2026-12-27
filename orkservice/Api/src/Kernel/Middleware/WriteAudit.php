<?php

declare(strict_types=1);

namespace Ork\Api\Kernel\Middleware;

use Ork\Api\Kernel\Middleware;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Response;

/**
 * 3.10 layer 2 (overview 6.6). `request.write`: one row per mutating request that reached PolicyCheck with a verified key,
 * with its final status, whatever the outcome (2xx, 4xx, 5xx, an exception), so a write that partly applied and then failed
 * still leaves a trail. `request.read_sensitive`: after a successful read (2xx, or 304 on a revalidation) of a
 * route with scope players:sensitive or admin:read, an export or explorer route, or a person-level response
 * (subject kind player) whose presented tier set held officer or admin (Present records that on the response).
 * Detail carries method and reason only: never a body, query, header, token or path string. A replayed response
 * is not audited again. A route compiled with `audit => respondent` (survey respondent writes)
 * writes a `request.write` row only for a 403 or a 5xx, and neither names the survey (no `target`); a 5xx row, which may
 * follow a stored answer, names no player, key or address either. Never throws.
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
        try {
            $response = $next($request);
        } catch (\Throwable $e) {
            $this->safely($request, $e instanceof Problem ? $e->status : 500, null);
            throw $e;
        }
        $this->safely($request, $response->status, $response);
        return $response;
    }

    private function safely(Request $request, int $status, ?Response $response): void
    {
        try {
            $this->maybeAudit($request, $status, $response);
        } catch (\Throwable $e) {
            // auditing never fails a request
        }
    }

    private function maybeAudit(Request $request, int $status, ?Response $response): void
    {
        $route = $request->route;
        if ($route === null) {
            return;
        }
        if ($response !== null) {
            foreach ($response->headers as $name => $_) {
                if (strcasecmp((string) $name, 'Idempotent-Replayed') === 0) {
                    return;
                }
            }
        }
        $read = $request->method === 'GET' || $request->method === 'HEAD';
        // A survey respondent write (route `audit => respondent`) leaves no row unless it
        // was refused with 403 or failed with a 5xx. An exact, actor-named row per submission would order and date answers
        // the survey stores anonymously or by day only (`ork_survey_participation` already says who answered, deliberately
        // without a time), and so would a refused first attempt (409, 422, 404) followed seconds later by a successful
        // retry. 403 rows stay (the acting-key and scope-abuse trail), and so do server errors.
        if (!$read && ($route['audit'] ?? null) === 'respondent' && $status < 500 && $status !== 403) {
            return;
        }
        $reason = null;
        if (!$read) {
            if ($request->method === 'OPTIONS') {
                return;
            }
            // Pre-auth refusals (401, 429, 400 from outer layers) are counted by usage rows and
            // auth.denied_burst; a per-request row is for requests that reached PolicyCheck with a verified key.
            if (!$request->policyReached || $request->principal === null || !$request->principal->hasKey()) {
                return;
            }
            $event = 'request.write';
        } else {
            $event = 'request.read_sensitive';
            if ($response === null || !(($status >= 200 && $status <= 299) || $status === 304)) {
                return;
            }
            $reason = $this->sensitiveReason($route, $response);
            if ($reason === null) {
                return;
            }
        }
        $p = $request->principal;
        $target = [];
        foreach ($request->params as $name => $value) {
            // Ids, and the type an id belongs to. Other text is left out: it may be a capability token.
            if (is_int($value) || isset($route['params']['properties'][$name]['enum'])) {
                $target[] = $name . '=' . $value;
            }
        }
        $detail = ['method' => $request->method];
        if ($reason !== null) {
            $detail['reason'] = $reason;
        }
        $row = [
            'api_key_id' => $p !== null ? $p->keyId() : 0,
            'actor_mundane_id' => $p !== null ? $p->actorId : 0,
            'operation' => (string) ($route['id'] ?? ''),
            'target' => implode(',', $target),
            'status' => $status,
            'request_id' => $request->requestId,
            'ip' => $request->clientIp,
            'detail' => $detail,
        ];
        if (!$read && ($route['audit'] ?? null) === 'respondent') {
            // The row's exact time beside the survey id would date an attempt at that survey.
            // A 403 is refused before anything is stored, so it keeps who and which key (the abuse trail) but not the survey.
            // A 5xx may come after the answer was stored: it keeps only the operation, status and request id (which ties it to
            // the error log), and names no player, key, address or survey.
            $row['target'] = '';
            if ($status >= 500) {
                $row['api_key_id'] = 0;
                $row['actor_mundane_id'] = 0;
                $row['ip'] = '';
            }
        }
        $this->audit ??= new \ApiAudit();
        $this->audit->write_event($event, $row);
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

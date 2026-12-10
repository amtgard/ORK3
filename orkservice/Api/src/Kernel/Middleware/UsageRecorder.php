<?php

declare(strict_types=1);

namespace Ork\Api\Kernel\Middleware;

use Ork\Api\Kernel\Middleware;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Response;

/**
 * 3.10 layer 2: one ork_api_usage upsert per call (UTC day, like the rate limiter), in a `finally`, so a
 * 401 from KeyAuth, a 429 and the 500 ErrorBoundary renders are all counted. A 429 is counted in
 * limited_429 only (never also in errors_4xx): error-rate maths adds the columns. Never throws.
 *
 * A route flagged `x-ork-audit: respondent` (survey answering, and since CL-P3D the respondent reads: every `surveys:respond`
 * route, lint OP-18) is counted in the no-key bucket, api_key_id 0, with no client
 * label (CL-P3C, W-19 follow-up): a personal key's rows are per key and UTC day, and a small app's own `X-Ork-Client` label
 * names it as well as its key does, so either would date its user's anonymous answer to the day. The call is still counted
 * once, so endpoint and day totals are unchanged; it no longer counts toward that key's daily quota (`ApiUsage::calls_today`),
 * which the minute limits still cover.
 *
 * The `X-Ork-Client` label is recorded only once RateLimit has charged the request (H-13 F-2); anything refused or
 * unmatched before that is counted under the empty label, so no unthrottled request can create a new usage row.
 */
final class UsageRecorder implements Middleware
{
    public const API_VERSION = 2;

    /** @var object|null ApiUsage or a fake with record_call() */
    private ?object $usage;
    /** @var callable fn(): float */
    private $clock;

    public function __construct(?object $usage = null, ?callable $clock = null)
    {
        $this->usage = $usage;
        $this->clock = $clock ?? static fn (): float => microtime(true);
    }

    public function handle(Request $request, callable $next): Response
    {
        $start = ($this->clock)();
        $status = 500;
        try {
            $response = $next($request);
            $status = $response->status;
            return $response;
        } catch (\Throwable $e) {
            $status = $e instanceof Problem ? $e->status : 500;
            throw $e;
        } finally {
            $this->record($request, $status, (int) round((($this->clock)() - $start) * 1000));
        }
    }

    private function record(Request $request, int $status, int $ms): void
    {
        try {
            $this->usage ??= new \ApiUsage();
            $endpoint = is_array($request->route) && isset($request->route['id']) ? (string) $request->route['id'] : 'unmatched';
            $respondent = is_array($request->route) && ($request->route['audit'] ?? null) === 'respondent';
            // H-13 F-2: the label is part of the row's key, so it is kept only for a request the rate limiter charged; an
            // unmatched path, a refusal before the limiter (401, 413, ...) or a 429 would otherwise add a row per request.
            $labelled = !$respondent && $request->rateCharged;
            $this->usage->record_call(
                self::API_VERSION,
                $request->principal !== null && !$respondent ? $request->principal->keyId() : 0,
                $labelled ? (string) ($request->header('x-ork-client') ?? '') : '',
                $endpoint,
                $status,
                $ms
            );
        } catch (\Throwable $e) {
            // usage accounting never fails a request
        }
    }
}

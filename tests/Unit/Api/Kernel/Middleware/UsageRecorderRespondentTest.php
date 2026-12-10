<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Kernel\Middleware;

use Ork\Api\Auth\Principal;
use Ork\Api\Kernel\Middleware\UsageRecorder;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Response;
use PHPUnit\Framework\TestCase;

/** Records every record_call() the middleware makes. */
final class RecordingUsageCalls
{
    /** @var list<array{key:int,client:string,endpoint:string,status:int}> */
    public array $calls = [];

    public function record_call(int $api_version, int $key_id, string $client, string $endpoint, int $status, int $ms): void
    {
        $this->calls[] = ['key' => $key_id, 'client' => $client, 'endpoint' => $endpoint, 'status' => $status];
    }
}

/**
 * CL-P3C item 5 (W-19 follow-up): a route flagged `x-ork-audit: respondent` is counted in the no-key bucket (key 0) with no
 * client label, so neither a personal key's rows nor a small app's own label dates its user's survey answer to a day. Every call is still counted once (totals hold);
 * every other route keeps its key.
 */
final class UsageRecorderRespondentTest extends TestCase
{
    private function request(array $route, bool $charged = true): Request
    {
        $r = new Request('POST', '/v2/x', [], ['x-ork-client' => 'jsork'], '{}', [], '127.0.0.1', '01HZZZZZZZZZZZZZZZZZZZZZZZ');
        $r->route = $route;
        $r->rateCharged = $charged; // RateLimit sets it; the label is kept only then (H-13 F-2)
        $r->principal = new Principal(['api_key_id' => 41], 9, 'session', null, []);
        return $r;
    }

    public function testARespondentRouteIsCountedUnderNoKey(): void
    {
        $usage = new RecordingUsageCalls();
        $mw = new UsageRecorder($usage);
        $mw->handle($this->request(['id' => 'createSurveyResponse', 'audit' => 'respondent']), static fn (): Response => new Response(201, [], '{}'));
        try {
            $mw->handle($this->request(['id' => 'createSurveyResponse', 'audit' => 'respondent']), static function (): Response {
                throw new Problem(409, 'conflict', 'Conflict');
            });
        } catch (Problem $e) {
        }
        $mw->handle($this->request(['id' => 'getSurvey']), static fn (): Response => new Response(200, [], '{}'));
        $mw->handle($this->request(['id' => 'updateSurvey', 'audit' => 'other']), static fn (): Response => new Response(200, [], '{}'));

        $this->assertSame([
            ['key' => 0, 'client' => '', 'endpoint' => 'createSurveyResponse', 'status' => 201],
            ['key' => 0, 'client' => '', 'endpoint' => 'createSurveyResponse', 'status' => 409],
            ['key' => 41, 'client' => 'jsork', 'endpoint' => 'getSurvey', 'status' => 200],
            ['key' => 41, 'client' => 'jsork', 'endpoint' => 'updateSurvey', 'status' => 200],
        ], $usage->calls);
    }

    /** H-13 F-2: a request the rate limiter did not charge (refused before it, or a 429) keeps its key but not its label. */
    public function testAnUnchargedRequestIsCountedWithoutItsLabel(): void
    {
        $usage = new RecordingUsageCalls();
        $mw = new UsageRecorder($usage);
        try {
            $mw->handle($this->request(['id' => 'getSurvey'], false), static function (): Response {
                throw new Problem(429, 'rate_limited', 'Too many requests');
            });
        } catch (Problem $e) {
        }
        $this->assertSame([['key' => 41, 'client' => '', 'endpoint' => 'getSurvey', 'status' => 429]], $usage->calls);
    }
}

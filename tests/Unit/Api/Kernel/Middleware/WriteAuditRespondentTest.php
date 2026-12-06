<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Kernel\Middleware;

use Ork\Api\Auth\Principal;
use Ork\Api\Kernel\Middleware\WriteAudit;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Response;
use PHPUnit\Framework\TestCase;

/** Records every write_event() the middleware makes. */
final class RecordingAuditEvents
{
    /** @var list<array{event:string,fields:array}> */
    public array $rows = [];

    public function write_event(string $event, array $fields): void
    {
        $this->rows[] = ['event' => $event, 'fields' => $fields];
    }
}

/**
 * CL-P3D item 1 (wave 3C review Minor 8): a respondent route (`x-ork-audit: respondent`) still writes a `request.write` row
 * for a 403 (the acting-key and scope-abuse trail) and a 5xx, but neither names the survey; a 5xx row (which may follow a
 * stored answer) names no player, key or address either. Every other route keeps its full row.
 */
final class WriteAuditRespondentTest extends TestCase
{
    private function request(array $route): Request
    {
        $r = new Request('POST', '/v2/surveys/77/responses', [], [], '{}', [], '203.0.113.9', '01HZZZZZZZZZZZZZZZZZZZZZZZ');
        $r->route = $route;
        $r->params = ['survey_id' => 77];
        $r->principal = new Principal(['api_key_id' => 41], 9, 'session', null, []);
        $r->policyReached = true;
        return $r;
    }

    private function drive(WriteAudit $mw, array $route, int|\Throwable $outcome): void
    {
        try {
            $mw->handle($this->request($route), static function () use ($outcome): Response {
                if ($outcome instanceof \Throwable) {
                    throw $outcome;
                }
                return new Response($outcome, [], null);
            });
        } catch (\Throwable $e) {
        }
    }

    public function testRespondentRowsNameNoSurveyAndAServerErrorNamesNobody(): void
    {
        $audit = new RecordingAuditEvents();
        $mw = new WriteAudit($audit);
        $respondent = ['id' => 'createSurveyResponse', 'audit' => 'respondent'];

        $this->drive($mw, $respondent, 201);
        $this->drive($mw, $respondent, new Problem(409, 'conflict', 'Conflict'));
        $this->drive($mw, $respondent, new Problem(403, 'forbidden', 'Forbidden'));
        $this->drive($mw, $respondent, new \RuntimeException('boom'));
        $this->drive($mw, $respondent, 503);
        $this->drive($mw, ['id' => 'updateSurvey'], 200);

        $this->assertCount(4, $audit->rows, '201 and 409 leave no row; 403, the exception, 503 and the other route do');
        [$forbidden, $crash, $unavailable, $other] = array_column($audit->rows, 'fields');

        $this->assertSame(403, $forbidden['status']);
        $this->assertSame(41, $forbidden['api_key_id'], 'a 403 keeps the key: the abuse trail');
        $this->assertSame(9, $forbidden['actor_mundane_id']);
        $this->assertSame('', $forbidden['target'], 'but not the survey');

        foreach ([$crash, $unavailable] as $row) {
            $this->assertContains($row['status'], [500, 503]);
            $this->assertSame([0, 0, '', ''], [$row['api_key_id'], $row['actor_mundane_id'], $row['target'], $row['ip']], 'a server error may follow a stored answer: it names nobody');
            $this->assertSame('createSurveyResponse', $row['operation']);
            $this->assertSame('01HZZZZZZZZZZZZZZZZZZZZZZZ', $row['request_id'], 'the request id still ties it to the error log');
        }

        $this->assertSame([41, 9, 'survey_id=77', '203.0.113.9'], [$other['api_key_id'], $other['actor_mundane_id'], $other['target'], $other['ip']]);
    }
}

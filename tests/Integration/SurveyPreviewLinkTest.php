<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The shareable preview link (Survey/preview/{token}): anyone logged in who
 * holds it sees the survey as a respondent would, drafts included, and leaves
 * no trace. It opens nothing else, and stops working when turned off.
 */
final class SurveyPreviewLinkTest extends TestCase
{
    use SurveyOrgFixture;

    private int $k = 0;
    private int $owner = 0;
    private int $outsider = 0;

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->k = $this->kingdom('prev');
        $park = $this->park($this->k, 'prev');
        $this->owner = $this->player('prevowner', $park, $this->k);
        $this->officer($this->owner, AUTH_KINGDOM, $this->k);
        // Another kingdom's player: not even in the survey's audience.
        $k2 = $this->kingdom('prev2');
        $this->outsider = $this->player('prevoutsider', $this->park($k2, 'prev2'), $k2);
    }

    protected function tearDown(): void
    {
        $this->tearDownFixture();
    }

    public function testLinkIsOffUntilTurnedOnAndOnIsIdempotent(): void
    {
        $sid = $this->openSurvey($this->owner, 'kingdom', $this->k);
        $this->assertNull($this->row($sid)['preview_token']);
        $this->assertSame(3, $this->preview($sid, '')['Status'], 'an empty token never matches a link that is off');

        $token = $this->link($sid, 'on');
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $token);
        $this->assertSame($token, $this->link($sid, 'on'), 'a second manager gets the same link');
        $this->assertSame($sid, (int) $this->survey()->getByPreviewToken($token)['survey_id']);
        $this->assertSame(1, $this->survey()->setPreviewLink($sid, 'sideways')['Status']);
    }

    public function testHolderSeesADraftAndNothingIsRecorded(): void
    {
        $sid = $this->openSurvey($this->owner, 'kingdom', $this->k);
        $this->assertSame(0, $this->survey()->setStatus($sid, 'draft')['Status']);
        $token = $this->link($sid, 'on');

        $def = $this->preview($sid, $token);
        $this->assertSame(0, $def['Status']);
        $this->assertTrue($def['Eligible']);
        $this->assertSame('preview', $def['Reason']);
        $this->assertNotEmpty($def['Pages']);
        $this->assertNull($def['Draft']);
        $this->assertStringNotContainsString($token, (string) json_encode($def));
        foreach (['survey_start', 'survey_draft', 'survey_response', 'survey_participation'] as $t) {
            $this->assertSame('0', (string) $this->scalar('SELECT COUNT(*) FROM ' . DB_PREFIX . $t . ' WHERE survey_id = ' . $sid), $t);
        }
    }

    public function testHolderGetsNoOtherAccess(): void
    {
        $sid = $this->openSurvey($this->owner, 'kingdom', $this->k);
        $token = $this->link($sid, 'on');
        $r = new SurveyResponse();

        $this->assertFalse($this->survey()->canManage($this->outsider, $this->row($sid)));
        $this->assertFalse($r->definitionForRespondent($sid, $this->outsider, false, $token)['Eligible'], 'the token opens the preview only');
        foreach ([true, false] as $test) {
            $this->assertNotSame(0, $r->submit($sid, $this->outsider, [], 'anonymous', 5, $test)['Status']);
        }
        $this->assertSame('0', (string) $this->scalar('SELECT COUNT(*) FROM ' . DB_PREFIX . 'survey_response WHERE survey_id = ' . $sid));
    }

    public function testReplacedAndTurnedOffLinksStopWorking(): void
    {
        $sid = $this->openSurvey($this->owner, 'kingdom', $this->k);
        $old = $this->link($sid, 'on');
        $new = $this->link($sid, 'replace');
        $this->assertNotSame($old, $new);
        $this->assertNull($this->survey()->getByPreviewToken($old));
        $this->assertSame(3, $this->preview($sid, $old)['Status']);
        $this->assertSame(0, $this->preview($sid, $new)['Status']);

        $this->assertSame('', $this->link($sid, 'off'));
        $this->assertNull($this->survey()->getByPreviewToken($new));
        $this->assertSame(3, $this->preview($sid, $new)['Status']);

        $log = (string) $this->scalar('SELECT GROUP_CONCAT(detail ORDER BY activity_id) FROM ' . DB_PREFIX . 'survey_activity
                                       WHERE action = \'preview_link\' AND survey_id = ' . $sid);
        $this->assertSame('{"action":"on"},{"action":"replace"},{"action":"off"}', $log);
    }

    public function testOneSurveysLinkOpensNoOtherAndIsNotClonedOrGuessable(): void
    {
        $a = $this->openSurvey($this->owner, 'kingdom', $this->k);
        $b = $this->openSurvey($this->owner, 'kingdom', $this->k);
        $token = $this->link($a, 'on');
        $this->link($b, 'on');
        $this->assertSame(3, $this->preview($b, $token)['Status']);

        $clone = $this->survey()->cloneSurvey($a, $this->owner);
        $this->assertSame(0, $clone['Status']);
        $this->assertNull($this->row((int) $clone['SurveyId'])['preview_token']);

        $slug = (string) $this->row($a)['slug'];
        foreach (['', $slug, strtoupper($token), $token . "\n", "' OR 1=1 -- "] as $bad) {
            $this->assertNull($this->survey()->getByPreviewToken($bad));
        }
    }

    private function survey(): Survey
    {
        $s = new Survey();
        $s->setActor($this->owner);
        return $s;
    }

    private function link(int $sid, string $action): string
    {
        $r = $this->survey()->setPreviewLink($sid, $action);
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        return (string) $r['Survey']['preview_token'];
    }

    private function preview(int $sid, string $token): array
    {
        return (new SurveyResponse())->definitionForRespondent($sid, $this->outsider, true, $token);
    }
}

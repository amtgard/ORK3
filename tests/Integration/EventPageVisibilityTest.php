<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * What the event pages put in front of a visitor: a draft gives nothing away, and a
 * cancelled occurrence says so.
 */
final class EventPageVisibilityTest extends TestCase
{
    private EventPlanningFixture $fixture;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->fixture = EventPlanningFixture::create();
    }

    protected function tearDown(): void
    {
        if (isset($this->fixture)) {
            $this->fixture->cleanup();
        }
    }

    public function testADraftPageGivesNothingAwayToAVisitor(): void
    {
        $ctx = $this->fixture->createPublishedEvent('page-draft', 'draft');
        $stranger = $this->fixture->createGrantorWithoutAuth('page-stranger');

        foreach ([
            'signed out' => [['mundane_id' => 0, 'token' => ''], 'detail', "{$ctx['event_id']}/{$ctx['detail_id']}"],
            'signed in' => [$stranger, 'detail', "{$ctx['event_id']}/{$ctx['detail_id']}"],
            'letters in the id' => [$stranger, 'detail', "x{$ctx['event_id']}/{$ctx['detail_id']}"],
            'template page' => [$stranger, 'template', (string) $ctx['event_id']],
        ] as $case => [$viewer, $call, $path]) {
            $html = $this->render($viewer, $call, $path);
            $this->assertStringNotContainsString('page-draft', $html, $case);
            $this->assertStringContainsString("This event isn", $html, $case);
        }
    }

    public function testAManagerSeesTheirDraft(): void
    {
        $ctx = $this->fixture->createPublishedEvent('page-own-draft', 'draft');
        $manager = $this->fixture->createGrantorWithAuth(AUTH_EVENT, $ctx['event_id'], AUTH_EDIT, 'page-own');

        $html = $this->render($manager, 'detail', "{$ctx['event_id']}/{$ctx['detail_id']}");

        $this->assertStringContainsString('page-own-draft', $html);
        $this->assertStringContainsString('ev-draft-banner', $html);
    }

    public function testACancelledPageShowsTheBannerAndNoRsvpButtons(): void
    {
        $ctx = $this->fixture->createPublishedEvent('page-off');
        $manager = $this->fixture->createGrantorWithAuth(AUTH_EVENT, $ctx['event_id'], AUTH_EDIT, 'page-off-mgr');
        $going = $this->fixture->createGrantorWithoutAuth('page-off-going');
        $other = $this->fixture->createGrantorWithoutAuth('page-off-other');
        $this->fixture->insertRsvp($ctx['detail_id'], $going['mundane_id'], 'going');
        $r = (new EventPlanning())->SetOccurrenceStatus([
            'Token' => $manager['token'],
            'EventId' => $ctx['event_id'],
            'EventCalendarDetailId' => $ctx['detail_id'],
            'OccurrenceStatus' => 'cancelled',
            'Note' => 'Site <b>flooded</b>',
        ]);
        $this->assertSame(0, (int) $r['Status']['Status']);
        $path = "{$ctx['event_id']}/{$ctx['detail_id']}";

        $html = $this->render($other, 'detail', $path);
        $this->assertStringContainsString('ev-off-banner ev-off-cancelled', $html);
        $this->assertStringContainsString('Site &lt;b&gt;flooded&lt;/b&gt;', $html);
        $this->assertStringContainsString('content="CANCELLED · ', $html);
        $this->assertStringNotContainsString('name="status" value="going"', $html);
        $this->assertStringNotContainsString('Put back on', $html);

        $this->assertStringContainsString('Remove my RSVP', $this->render($going, 'detail', $path));
        $this->assertStringContainsString('Put back on', $this->render($manager, 'detail', $path));
    }

    /** @param array{mundane_id: int, token: string} $viewer */
    private function render(array $viewer, string $call, string $path): string
    {
        $arg = json_encode([
            'call' => $call,
            'path' => $path,
            'uid' => $viewer['mundane_id'],
            'token' => $viewer['token'],
        ], JSON_THROW_ON_ERROR);
        $driver = dirname(__DIR__) . '/Support/event_page_driver.php';
        exec(PHP_BINARY . ' ' . escapeshellarg($driver) . ' ' . escapeshellarg($arg) . ' 2>/dev/null', $out, $exit);
        $html = implode("\n", $out);
        $this->assertSame(0, $exit, 'the page did not render');
        $this->assertStringContainsString('</html>', $html);

        return $html;
    }
}

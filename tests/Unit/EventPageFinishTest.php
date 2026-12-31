<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Wording and small display rules on the event page, the sign-in card and the profile's RSVP table. */
final class EventPageFinishTest extends TestCase
{
    private const EVENT = 'orkui/template/revised-frontend/Eventnew_index.tpl';

    private function src(string $rel): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/' . $rel);
    }

    /** The template between two markers. */
    private function part(string $rel, string $from, string $to): string
    {
        $src = $this->src($rel);
        $start = strpos($src, $from);
        $this->assertNotFalse($start, $from);
        $end = strpos($src, $to, $start);
        $this->assertNotFalse($end, $to);
        return substr($src, $start, $end - $start);
    }

    private function render(string $php, array $vars): string
    {
        extract($vars);
        ob_start();
        eval('?>' . $php);
        return (string) ob_get_clean();
    }

    public function testDraftBannerOffersPublishOnlyToThoseWhoCan(): void
    {
        $banner = $this->part(self::EVENT, '<?php // ---- DRAFT BANNER', '<?php // ---- STATS ROW');
        foreach ([true, false] as $can) {
            $html = $this->render($banner, ['evtIsDraft' => true, 'evtCanEditStat' => $can, 'eventId' => 1]);
            $this->assertStringContainsString('hidden from members', $html);
            $this->assertSame($can, str_contains($html, 'Publish to make it visible'));
            $this->assertSame($can, str_contains($html, 'evSetEventStatus'));
        }
    }

    public function testBlockedPageNamesEventStaff(): void
    {
        $html = $this->render($this->part(self::EVENT, '<?php // ---- DRAFT BLOCKED', '<?php else: ?>') . '<?php endif; ?>', ['DraftBlocked' => true]);
        $this->assertStringContainsString('event staff', $html);
    }

    private function signIn(string $scope): string
    {
        $vars = [
            'link' => ['Credits' => 1], 'scope_type' => $scope, 'scope_name' => 'Somewhere', 'link_token' => 'abc',
            'classes' => [['ClassId' => 1, 'Name' => 'Warrior']],
            'existing' => ['AttendanceId' => 1, 'ClassId' => 1, 'ClassName' => 'Warrior'],
        ];
        return $this->render($this->src('orkui/template/default/SignIn_index.tpl'), $vars);
    }

    public function testAlreadySignedInNamesTheEventNotTheDay(): void
    {
        $event = $this->signIn('event');
        $this->assertStringContainsString('already signed in to this event as', $event);
        $this->assertStringNotContainsString('signed in today', $event);
        $this->assertStringContainsString('already signed in today as', $this->signIn('park'));
    }

    public function testAlreadySignedInNoticeFollowsTheTheme(): void
    {
        $html = $this->signIn('event');
        $this->assertSame(1, preg_match('/<div class="([^"]*si-already[^"]*)"([^>]*)>/', $html, $m));
        $this->assertStringNotContainsString('style=', $m[2]);
        $this->assertStringContainsString('html[data-theme="dark"] .si-already {', $html);
        $this->assertStringContainsString('html:not([data-theme="light"]) .si-already {', $html);
    }

    public function testProfileRsvpDatesAreReadable(): void
    {
        $row = $this->part('orkui/template/revised-frontend/Playernew_index.tpl', '<?php foreach ($UpcomingRsvps as $rsvp): ?>', '<?php endforeach; ?>') . '<?php endforeach; ?>';
        $html = $this->render($row, ['UpcomingRsvps' => [
            ['EventId' => 1, 'EventCalendarDetailId' => 2, 'EventName' => 'Test', 'EventStart' => '2027-01-09 10:00:00'],
        ]]);
        $this->assertStringContainsString('>Jan 9, 2027<', $html);
    }

    public function testStatusButtonsHaveABorderInDarkMode(): void
    {
        $css = $this->src('orkui/template/revised-frontend/style/revised.css');
        $this->assertMatchesRegularExpression('/html\[data-theme="dark"\] \.ev-status-bar \.ev-modal-btn-cancel \{[^}]*border: 1px solid/', $css);
    }

    /** Every way the server refuses an oversized site map picture says the same thing. */
    public function testOversizedPictureMessageIsTheSameEverywhere(): void
    {
        $src = $this->src('orkui/controller/controller.EventAjax.php');
        $this->assertStringNotContainsString('too large to upload', $src);
        $this->assertSame(2, substr_count($src, "'That image is too large (max 2 MB).'"));
        $this->assertStringContainsString("'That image is too large (max 2 MB).'", $this->src('system/lib/ork3/class.EventSiteMap.php'));
    }
}

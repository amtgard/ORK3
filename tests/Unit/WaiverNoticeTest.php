<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** WaiverNotice: the pure classification behind the MyAmtgard alert and the bell. No database. */
final class WaiverNoticeTest extends TestCase
{
    private const TODAY = '2026-12-21';

    public function testActiveWithoutDateIsSilent(): void
    {
        $this->assertNull(WaiverNotice::classify('active', null, 'smartwaiver', 30, self::TODAY));
        $this->assertNull(WaiverNotice::classify('active', '', 'smartwaiver', 30, self::TODAY));
    }

    public function testActiveBoundaries(): void
    {
        $n = WaiverNotice::classify('active', '2026-12-21', 'link', 30, self::TODAY);
        $this->assertSame(['State' => 'expiring', 'Days' => 0, 'Until' => '2026-12-21', 'Level' => 'warning', 'Mode' => 'link'], $n);
        $this->assertSame(1, WaiverNotice::classify('active', '2026-12-22', 'link', 30, self::TODAY)['Days']);
        $this->assertSame(30, WaiverNotice::classify('active', '2027-01-20', 'link', 30, self::TODAY)['Days']);
        $this->assertNull(WaiverNotice::classify('active', '2027-01-21', 'link', 30, self::TODAY));
        $this->assertSame('expiring', WaiverNotice::classify('active', '2026-12-21', 'link', 0, self::TODAY)['State']);
        $this->assertNull(WaiverNotice::classify('active', '2026-12-22', 'link', 0, self::TODAY));
    }

    public function testActivePastDateIsExpired(): void
    {
        $n = WaiverNotice::classify('active', '2026-12-20', 'link', 30, self::TODAY);
        $this->assertSame('expired', $n['State']);
        $this->assertSame(1, $n['Days']);
        $this->assertSame('danger', $n['Level']);
    }

    public function testExpiredStates(): void
    {
        $this->assertSame(1, WaiverNotice::classify('expired', '2026-12-20', 'link', 30, self::TODAY)['Days']);
        $this->assertSame(9, WaiverNotice::classify('expired', '2026-12-12', 'link', 30, self::TODAY)['Days']);
        $this->assertSame(0, WaiverNotice::classify('expired', null, 'link', 30, self::TODAY)['Days']);
        $this->assertSame(0, WaiverNotice::classify('expired', '2027-03-01', 'link', 30, self::TODAY)['Days']);
        $this->assertSame('expired', WaiverNotice::classify('expired', 'garbage', 'link', 30, self::TODAY)['State']);
        $this->assertSame('', WaiverNotice::classify('expired', '2026-02-31', 'link', 30, self::TODAY)['Until']);
    }

    public function testMalformedDateCountsAsNone(): void
    {
        $this->assertNull(WaiverNotice::classify('active', 'next week', 'link', 30, self::TODAY));
        $this->assertNull(WaiverNotice::classify('active', '2026-13-45', 'link', 30, self::TODAY));
    }

    public function testPendingAndNone(): void
    {
        $this->assertSame('info', WaiverNotice::classify('pending', null, 'link', 30, self::TODAY)['Level']);
        $this->assertSame('info', WaiverNotice::classify('none', null, 'none', 30, self::TODAY)['Level']);
        $this->assertSame('info', WaiverNotice::classify('none', null, 'manual', 30, self::TODAY)['Level']);
        $this->assertSame('warning', WaiverNotice::classify('none', null, 'link', 30, self::TODAY)['Level']);
        $this->assertSame('warning', WaiverNotice::classify('none', null, 'smartwaiver', 30, self::TODAY)['Level']);
        $this->assertNull(WaiverNotice::classify('bogus', null, 'link', 30, self::TODAY));
    }

    public function testMessages(): void
    {
        $c = static fn (string $s, ?string $d, string $m = 'link') => WaiverNotice::message(WaiverNotice::classify($s, $d, $m, 30, self::TODAY));
        $this->assertSame('No waiver on file at your park.', $c('none', null, 'none'));
        $this->assertSame('No waiver on file at your park.', $c('none', null, 'manual'));
        $this->assertSame('No waiver on file. Your kingdom asks every player to sign its waiver.', $c('none', null, 'smartwaiver'));
        $this->assertSame('Waiver submitted — awaiting officer verification.', $c('pending', null));
        $this->assertSame('Your waiver expires today.', $c('active', '2026-12-21'));
        $this->assertSame('Your waiver expires tomorrow (Dec 22).', $c('active', '2026-12-22'));
        $this->assertSame('Your waiver expires in 5 days (Dec 26).', $c('active', '2026-12-26'));
        $this->assertSame('Your waiver expired yesterday (Dec 20).', $c('expired', '2026-12-20'));
        $this->assertSame('Your waiver expired 9 days ago (Dec 12).', $c('expired', '2026-12-12'));
        $this->assertSame('Your waiver has expired.', $c('expired', null));
        $this->assertSame('Your waiver has expired.', $c('expired', '2027-03-01'));
    }

    public function testActionLabel(): void
    {
        $none = WaiverNotice::classify('none', null, 'link', 30, self::TODAY);
        $exp = WaiverNotice::classify('active', '2026-12-25', 'link', 30, self::TODAY);
        $old = WaiverNotice::classify('expired', null, 'link', 30, self::TODAY);
        $pend = WaiverNotice::classify('pending', null, 'link', 30, self::TODAY);
        $this->assertSame('Sign your waiver', WaiverNotice::actionLabel($none, true));
        $this->assertSame('Renew now', WaiverNotice::actionLabel($exp, true));
        $this->assertSame('Sign again', WaiverNotice::actionLabel($old, true));
        $this->assertNull(WaiverNotice::actionLabel($pend, true));
        foreach ([$none, $exp, $old, $pend] as $n) {
            $this->assertNull(WaiverNotice::actionLabel($n, false));
        }
    }

    public function testIconAndDismissKey(): void
    {
        $this->assertSame('fa-exclamation-circle', WaiverNotice::icon(WaiverNotice::classify('expired', null, 'link', 30, self::TODAY)));
        $this->assertSame('fa-file-signature', WaiverNotice::icon(WaiverNotice::classify('none', null, 'link', 30, self::TODAY)));
        $this->assertSame('fa-file-signature', WaiverNotice::icon(WaiverNotice::classify('active', '2026-12-25', 'link', 30, self::TODAY)));
        $this->assertSame('expiring:2026-12-25', WaiverNotice::dismissKey(WaiverNotice::classify('active', '2026-12-25', 'link', 30, self::TODAY)));
        $this->assertSame('none:', WaiverNotice::dismissKey(WaiverNotice::classify('none', null, 'link', 30, self::TODAY)));
    }

    public function testStagesAndBellMessage(): void
    {
        $this->assertSame(0, WaiverNotice::stageFor(null));
        $this->assertSame(0, WaiverNotice::stageFor(WaiverNotice::classify('none', null, 'link', 30, self::TODAY)));
        $this->assertSame(0, WaiverNotice::stageFor(WaiverNotice::classify('pending', null, 'link', 30, self::TODAY)));
        $this->assertSame(1, WaiverNotice::stageFor(WaiverNotice::classify('active', '2027-01-10', 'link', 30, self::TODAY)));
        $this->assertSame(1, WaiverNotice::stageFor(WaiverNotice::classify('active', '2026-12-29', 'link', 30, self::TODAY)));
        $this->assertSame(2, WaiverNotice::stageFor(WaiverNotice::classify('active', '2026-12-28', 'link', 30, self::TODAY)));
        $this->assertSame(2, WaiverNotice::stageFor(WaiverNotice::classify('active', '2026-12-21', 'link', 30, self::TODAY)));
        $this->assertSame(3, WaiverNotice::stageFor(WaiverNotice::classify('expired', null, 'link', 30, self::TODAY)));

        $b = static fn (string $d) => WaiverNotice::bellMessage(WaiverNotice::classify('active', $d, 'link', 30, self::TODAY));
        $this->assertSame('Your waiver expires today. Renew it from your profile.', $b('2026-12-21'));
        $this->assertSame('Your waiver expires tomorrow. Renew it from your profile.', $b('2026-12-22'));
        $this->assertSame('Your waiver expires in 12 days. Renew it from your profile.', $b('2027-01-02'));
        $this->assertSame('Your waiver has expired. Sign a new one from your profile.', WaiverNotice::bellMessage(WaiverNotice::classify('expired', null, 'link', 30, self::TODAY)));
        $this->assertNull(WaiverNotice::bellMessage(WaiverNotice::classify('none', null, 'link', 30, self::TODAY)));
    }
}

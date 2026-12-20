<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class BeltlineTextTest extends TestCase
{
    public function testCheckDate(): void
    {
        $this->assertSame('2020-02-29', Beltline::checkDate('2020-02-29'));
        $this->assertNull(Beltline::checkDate('2019-02-29'));
        $this->assertNull(Beltline::checkDate('1982-12-31'));
        $this->assertSame('1983-01-01', Beltline::checkDate('1983-01-01'));
        $tomorrow = date('Y-m-d', strtotime('+1 day'));
        $this->assertSame($tomorrow, Beltline::checkDate($tomorrow));
        $this->assertNull(Beltline::checkDate(date('Y-m-d', strtotime('+2 day'))));
        $this->assertNull(Beltline::checkDate('05/01/2020'));
        $this->assertNull(Beltline::checkDate(''));
    }

    public function testNoticeTextRequest(): void
    {
        $p = ['Sponsor' => 'Sir A', 'Associate' => 'Jay', 'Other' => 'Sir A', 'Title' => 'Squire', 'Since' => 'May 2019', 'AskedBy' => 'sponsor'];
        $this->assertSame(
            'Sir A has named you as their Squire (since May 2019). Confirm or decline on your My Beltline card.',
            Beltline::noticeText('beltline_request', $p)
        );
        $this->assertSame(
            'Jay has named you as the peer they serve as Squire (since May 2019). Confirm or decline on your My Beltline card.',
            Beltline::noticeText('beltline_request', ['AskedBy' => 'associate', 'Other' => 'Jay'] + $p)
        );
    }

    public function testNoticeTextOtherTypes(): void
    {
        $p = ['Sponsor' => 'Sir A', 'Associate' => 'Jay', 'Other' => 'Jay', 'Title' => 'Squire', 'Since' => 'May 2019', 'AskedBy' => 'sponsor'];
        $this->assertSame('Jay confirmed your beltline request. Jay is now recorded as Squire to Sir A.', Beltline::noticeText('beltline_confirmed', $p));
        $this->assertSame('Jay declined your beltline request (Squire).', Beltline::noticeText('beltline_declined', $p));
        $this->assertSame('Your beltline request to Jay (Squire) expired without an answer. You can send it again.', Beltline::noticeText('beltline_expired', $p));
        $this->assertSame(
            'Jay relinquished their Squire belt to you. It is recorded as a revocation; a park or kingdom officer can restore it.',
            Beltline::noticeText('beltline_relinquished', $p)
        );
        $this->assertSame(
            'Sir A released you as their Squire. It is recorded as a revocation; a park or kingdom officer can restore it.',
            Beltline::noticeText('beltline_released', $p)
        );
        $this->assertSame('', Beltline::noticeText('nonsense', $p));
    }

    public function testNoticeTextIsCapped(): void
    {
        $long = str_repeat('é', 500);
        $p = ['Sponsor' => $long, 'Associate' => $long, 'Other' => $long, 'Title' => $long, 'Since' => 'May 2019', 'AskedBy' => 'sponsor'];
        foreach (['beltline_request', 'beltline_confirmed', 'beltline_declined', 'beltline_expired', 'beltline_relinquished', 'beltline_released'] as $t) {
            $this->assertLessThanOrEqual(400, mb_strlen(Beltline::noticeText($t, $p)), $t);
        }
    }

    public function testConstants(): void
    {
        $this->assertSame('Relinquished by recipient', Beltline::RELINQUISHED_REASON);
        $this->assertSame('Released by sponsor', Beltline::RELEASED_REASON);
        $this->assertLessThanOrEqual(50, strlen(Beltline::RELINQUISHED_REASON));
        $this->assertLessThanOrEqual(50, strlen(Beltline::RELEASED_REASON));
        $this->assertSame(
            "Every kingdom has different traditions or guidelines on which associations are permissable. Your kingdom may not allow At-Arms to take Pages, for example. Ensure you are following your kingdom's standards for belted association.",
            Beltline::KINGDOM_GUIDANCE
        );
    }
}

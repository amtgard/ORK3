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

    /** @return array<string, array{0: string, 1: ?string}> */
    public static function customNames(): array
    {
        return [
            'plain'              => ['Valkyrie-at-Arms', 'Valkyrie-at-Arms'],
            'case kept'          => ['wIzArD at Arms', 'wIzArD at Arms'],
            'spaces collapsed'   => ["  Shield   Maiden \n of  Dawn ", 'Shield Maiden of Dawn'],
            'apostrophes'        => ["Knight's Ward", "Knight's Ward"],
            'curly apostrophe'   => ['Knight’s Ward', 'Knight’s Ward'],
            'punctuation'        => ['Bard, Jr. & Co.', 'Bard, Jr. & Co.'],
            'accents'            => ['Écuyer Müller', 'Écuyer Müller'],
            'cjk'                => ['見習い騎士', '見習い騎士'],
            'digits with letter' => ['Squire 2', 'Squire 2'],
            'min length'         => ['Abc', 'Abc'],
            'max length'         => [str_repeat('a', 60), str_repeat('a', 60)],
            'too short'          => ['Ab', null],
            'too long'           => [str_repeat('a', 61), null],
            'empty'              => ['   ', null],
            'script tag'         => ['<script>alert(1)</script>', null],
            'tag only stripped'  => ['<b>Bold</b> Page', 'Bold Page'],
            'emoji only'         => ['⚔️⚔️⚔️', null],
            'emoji mixed'        => ['Squire ⚔️', null],
            'digits only'        => ['12345', null],
            'punctuation only'   => ['-.,&-', null],
            'quote chars'        => ['The "Best"', null],
            'semicolon'          => ['Page; DROP', null],
            'bad utf8'           => ["Bad \xC3\x28 name", null],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('customNames')]
    public function testCleanCustomName(string $in, ?string $out): void
    {
        $this->assertSame($out, Beltline::cleanCustomName($in));
    }

    public function testCustomNameLimitsAreTheContract(): void
    {
        $this->assertSame(3, Beltline::CUSTOM_NAME_MIN);
        $this->assertSame(60, Beltline::CUSTOM_NAME_MAX);
    }
}

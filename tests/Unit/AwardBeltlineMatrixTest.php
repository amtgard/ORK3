<?php

declare(strict_types=1);
use PHPUnit\Framework\TestCase;

final class AwardBeltlineMatrixTest extends TestCase
{
    public function testMatrixIsExactlyTheSevenPathways(): void
    {
        $this->assertSame([
            'Squire'      => ['Knight'],
            'Man-At-Arms' => ['Knight', 'Squire'],
            'Page'        => ['Knight', 'Squire', 'Man-At-Arms'],
            'Apprentice'  => ['Paragon'],
        ], Award::BeltlineSponsorMatrix());
    }

    public function testSelfServiceRanksExcludeLordsPage(): void
    {
        $this->assertSame(['Squire', 'Man-At-Arms', 'Page', 'Apprentice'], Award::BeltlineSelfServiceRanks());
        $this->assertNotContains('Lords-Page', Award::BeltlineSelfServiceRanks());
    }

    /** @return array<string, array{0: list<string>, 1: list<string>}> */
    public static function holders(): array
    {
        return [
            'knight'          => [['Knight'], ['Squire', 'Man-At-Arms', 'Page']],
            'squire'          => [['Squire'], ['Man-At-Arms', 'Page']],
            'man-at-arms'     => [['Man-At-Arms'], ['Page']],
            'paragon'         => [['Paragon'], ['Apprentice']],
            'knighted squire' => [['Squire', 'Knight'], ['Squire', 'Man-At-Arms', 'Page']],
            'knight+paragon'  => [['Knight', 'Paragon'], ['Squire', 'Man-At-Arms', 'Page', 'Apprentice']],
            'master'          => [['Master'], []],
            'lords page'      => [['Lords-Page'], []],
            'page'            => [['Page'], []],
            'apprentice'      => [['Apprentice'], []],
            'nothing'         => [[], []],
        ];
    }

    /** @dataProvider holders */
    #[\PHPUnit\Framework\Attributes\DataProvider('holders')]
    public function testSponsorRanksFor(array $held, array $expected): void
    {
        $this->assertSame($expected, Award::BeltlineSponsorRanksFor($held));
    }

    public function testIneligibleCopy(): void
    {
        $this->assertSame('A Squire is taken by a Knight. No such award is on record for Jo, so they can\'t take one here. A kingdom officer can record it.', Award::BeltlineSponsorIneligibleText('Squire', 'Jo'));
        $this->assertStringStartsWith('A Person-at-Arms is taken by a Knight or Squire.', Award::BeltlineSponsorIneligibleText('Man-At-Arms', 'Jo'));
        $this->assertStringStartsWith('A Page is taken by a Knight, Squire or Person-at-Arms.', Award::BeltlineSponsorIneligibleText('Page', 'Jo'));
        $this->assertStringStartsWith('An Apprentice is taken by a Paragon.', Award::BeltlineSponsorIneligibleText('Apprentice', 'Jo'));
        $this->assertSame("That title can't be used for this association.", Award::BeltlineSponsorIneligibleText('Lords-Page', 'Jo'));
    }
}

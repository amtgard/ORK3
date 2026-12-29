<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Park and Kingdom rosters carry two real-name columns in their cached payload
 * (full and opted-in); these helpers pick the one the viewer may see.
 */
final class RosterNameVisibilityTest extends TestCase
{
    public function testAnonymousViewerGetsNone(): void
    {
        $this->assertSame('none', ork_roster_name_visibility(0, false));
        $this->assertSame('none', ork_roster_name_visibility(0, true), 'no session means no name, whatever the flag says');
        $this->assertSame('none', ork_roster_name_visibility(-4, false));
    }

    public function testMemberGetsOptInAndOfficerGetsFull(): void
    {
        $this->assertSame('optin', ork_roster_name_visibility(12, false));
        $this->assertSame('full', ork_roster_name_visibility(12, true));
    }

    private function roster(): array
    {
        return [
            ['MundaneId' => 1, 'MundaneName' => 'Opal Openly', 'MundaneNameOptIn' => 'Opal'],
            ['MundaneId' => 2, 'MundaneName' => 'Quinn Quietly', 'MundaneNameOptIn' => ''],
        ];
    }

    public function testNoneBlanksEveryNameAndDropsTheOptInColumn(): void
    {
        $out = ork_roster_apply_name_visibility($this->roster(), 'none', 'MundaneName', 'MundaneNameOptIn');
        $this->assertSame(['', ''], array_column($out, 'MundaneName'));
        $this->assertArrayNotHasKey('MundaneNameOptIn', $out[0]);
        $this->assertSame(1, $out[0]['MundaneId'], 'other columns untouched');
    }

    public function testOptInReplacesTheNameWithTheOptedInParts(): void
    {
        $out = ork_roster_apply_name_visibility($this->roster(), 'optin', 'MundaneName', 'MundaneNameOptIn');
        $this->assertSame(['Opal', ''], array_column($out, 'MundaneName'));
        $this->assertArrayNotHasKey('MundaneNameOptIn', $out[1]);
    }

    public function testFullKeepsTheWholeName(): void
    {
        $out = ork_roster_apply_name_visibility($this->roster(), 'full', 'MundaneName', 'MundaneNameOptIn');
        $this->assertSame(['Opal Openly', 'Quinn Quietly'], array_column($out, 'MundaneName'));
        $this->assertArrayNotHasKey('MundaneNameOptIn', $out[0]);
    }

    public function testPayloadCachedBeforeTheOptInColumnExistedShowsNothingToMembers(): void
    {
        // A roster cached by the old code has only the full name. Members must
        // not inherit it; the stale entry simply shows no name until it expires.
        $old = [['MundaneId' => 1, 'MundaneName' => 'Opal Openly']];
        $out = ork_roster_apply_name_visibility($old, 'optin', 'MundaneName', 'MundaneNameOptIn');
        $this->assertSame('', $out[0]['MundaneName']);
    }

    public function testUnknownLevelFailsClosed(): void
    {
        $out = ork_roster_apply_name_visibility($this->roster(), 'whatever', 'MundaneName', 'MundaneNameOptIn');
        $this->assertSame(['', ''], array_column($out, 'MundaneName'));
    }
}

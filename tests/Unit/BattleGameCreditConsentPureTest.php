<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Review gatekeeper-18: who sees a credit that names a player before that player confirms it (pure parts). */
final class BattleGameCreditConsentPureTest extends TestCase
{
    /** Three credits: free text (names nobody), player 5 confirmed, player 6 pending. */
    private function credits(): array
    {
        return [
            ['id' => 1, 'role' => 'original_author', 'person_name' => 'Amtgard', 'mundane_id' => null],
            ['id' => 2, 'role' => 'adapter', 'person_name' => 'Five', 'mundane_id' => 5],
            ['id' => 3, 'role' => 'editor', 'person_name' => 'Six', 'mundane_id' => 6],
        ];
    }

    private const CONSENT = [2 => true, 3 => false];

    public function testThePublicNeverSeesAPendingPlayerCredit(): void
    {
        $out = BattleGame::creditsForViewer($this->credits(), self::CONSENT, 0, false);
        $this->assertSame([1, 2], array_column($out, 'id'));
        $this->assertSame([false, false], array_column($out, 'pending'));
        $out = BattleGame::creditsForViewer($this->credits(), self::CONSENT, 99, false);
        $this->assertSame([1, 2], array_column($out, 'id'), 'another signed-in player neither');
    }

    public function testKeepersSeeEveryCreditWithItsPendingMark(): void
    {
        $out = BattleGame::creditsForViewer($this->credits(), self::CONSENT, 42, true);
        $this->assertSame([1, 2, 3], array_column($out, 'id'));
        $this->assertSame([false, false, true], array_column($out, 'pending'));
        $this->assertSame([false, false, false], array_column($out, 'is_me'));
    }

    public function testTheCreditedPlayerSeesTheirOwnPendingCredit(): void
    {
        $out = BattleGame::creditsForViewer($this->credits(), self::CONSENT, 6, false);
        $this->assertSame([1, 2, 3], array_column($out, 'id'));
        $this->assertSame([false, false, true], array_column($out, 'is_me'));
        $this->assertTrue($out[2]['pending']);
    }

    public function testACreditMissingFromTheConsentMapIsPending(): void
    {
        $out = BattleGame::creditsForViewer([['id' => 9, 'role' => 'editor', 'person_name' => 'X', 'mundane_id' => 7]], [], 0, false);
        $this->assertSame([], $out, 'unknown consent never shows a name');
    }
}

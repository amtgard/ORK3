<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The Special tab of Design My Profile: Paragon photo frame, name shimmer, the
 * coronet / phoenix / animation toggles, and the award-gated name fonts.
 */
final class ParagonProfileDesignTest extends TestCase
{
    private const PARAGON_ARCHER = 38;
    private const CLASS_ARCHER   = 2;
    private const CLASS_WIZARD   = 17;

    private LegendFixture $fixture;
    private int $player = 0;
    private string $token = '';

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        unset($_SESSION['is_authorized_mundane_id']);
        $this->fixture = LegendFixture::create();
        $this->player  = $this->fixture->addPlayer($this->fixture->firstParkId(), 'paragon')['mundane_id'];
        $this->token   = $this->fixture->addSession($this->player);
    }

    protected function tearDown(): void
    {
        if (isset($this->fixture)) {
            foreach (['awards', 'mundane_design'] as $t) {
                $this->fixture->pdo()->exec('DELETE FROM ' . DB_PREFIX . "$t WHERE mundane_id = " . $this->player);
            }
            $this->fixture->cleanup();
        }
    }

    private function award(int $awardId): void
    {
        $this->fixture->pdo()->exec('INSERT INTO ' . DB_PREFIX . "awards SET mundane_id = {$this->player}, award_id = $awardId, date = '2026-01-01', revoked = 0,
            kingdomaward_id = (SELECT MIN(kingdomaward_id) FROM " . DB_PREFIX . "kingdomaward WHERE award_id = $awardId)");
    }

    /** Save as the player's own browser would, then read the profile back. */
    private function save(array $set): array
    {
        $keys = ['GivenName', 'Surname', 'OtherName', 'UserName', 'Persona', 'PronounId', 'PronounCustom', 'Email', 'Password',
            'Restricted', 'BasicFonts', 'DyslexiaFonts', 'Active', 'ParkMemberSince', 'Heraldry', 'DuesDate', 'DuesSemesters',
            'ReeveQualified', 'ReeveQualifiedUntil', 'CorporaQualified', 'CorporaQualifiedUntil', 'Waivered', 'RemoveDues',
            'AboutPersona', 'AboutStory', 'ColorPrimary', 'ColorAccent', 'ColorSecondary', 'NamePrefix', 'NameSuffix',
            'SuffixComma', 'PhotoFocusX', 'PhotoFocusY', 'PhotoFocusSize', 'ShowBeltline', 'ShowFeastPrefs', 'PronunciationGuide',
            'ShowMundaneFirst', 'ShowMundaneLast', 'ShowEmail', 'MilestoneConfig', 'NameFont'];
        $r = Ork3::$Lib->player->UpdatePlayer($set + ['Token' => $this->token, 'MundaneId' => $this->player] + array_fill_keys($keys, null));
        $this->assertSame(0, $r['Status'], json_encode($r));

        return Ork3::$Lib->player->GetPlayer(['MundaneId' => $this->player, 'Token' => $this->token])['Player'];
    }

    public function testFirstSaveKeepsAccoladesOn(): void
    {
        $p = $this->save(['AboutStory' => 'Hello']);
        $this->assertSame([1, 1, 1, 0], [$p['DisplayCoronet'], $p['DisplayMasterPhoenix'], $p['DisplayParagonAnimation'], $p['NameShimmer']]);
        $this->assertNull($p['ParagonFrameClassId']);
    }

    public function testTogglesSaveAndSurviveAnUnrelatedSave(): void
    {
        $this->save(['DisplayCoronet' => 0, 'DisplayMasterPhoenix' => 0, 'DisplayParagonAnimation' => 0, 'NameShimmer' => 1]);
        $p = $this->save(['AboutStory' => 'Hello']);
        $this->assertSame([0, 0, 0, 1], [$p['DisplayCoronet'], $p['DisplayMasterPhoenix'], $p['DisplayParagonAnimation'], $p['NameShimmer']]);
        $this->assertSame(1, $this->save(['DisplayCoronet' => 1])['DisplayCoronet']);
    }

    public function testFrameChoiceCanGoBackToAuto(): void
    {
        $this->award(self::PARAGON_ARCHER);
        $this->assertSame(self::CLASS_ARCHER, $this->save(['ParagonFrameClassId' => (string) self::CLASS_ARCHER])['ParagonFrameClassId']);
        $this->assertSame(self::CLASS_ARCHER, $this->save(['AboutStory' => 'Hello'])['ParagonFrameClassId'], 'absent must mean leave alone');
        $this->assertSame(0, $this->save(['ParagonFrameClassId' => '0'])['ParagonFrameClassId']);
        $this->assertNull($this->save(['ParagonFrameClassId' => ''])['ParagonFrameClassId']);
        $this->assertNull($this->save(['ParagonFrameClassId' => (string) self::CLASS_WIZARD])['ParagonFrameClassId'], 'not a Paragon they hold');
    }

    public function testBonusFontNeedsItsAward(): void
    {
        $this->assertSame('', (string) $this->save(['NameFont' => 'Babylonica'])['NameFont']);
        $this->award(self::PARAGON_ARCHER);
        $this->assertSame('Babylonica', $this->save(['NameFont' => 'Babylonica'])['NameFont']);
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . 'awards SET revoked = 1 WHERE mundane_id = ' . $this->player);
        $this->assertSame('', (string) $this->save(['AboutStory' => 'Hello'])['NameFont'], 'a revoked award takes the font with it');
        $this->assertSame('Cinzel', $this->save(['NameFont' => 'Cinzel'])['NameFont']);
        $this->assertSame('', (string) $this->save(['NameFont' => 'Silkscreen'])['NameFont'], 'ORK admins only');
    }
}

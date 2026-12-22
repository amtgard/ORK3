<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Review gatekeeper-04, second half: a layout pinned to a field that is not public may not carry that field's name once the game
 * is shared. Sharing (visibility or link) is refused while it does; renaming or creating such a layout in a shared game is refused.
 */
final class BattleGameLayoutFieldNameTest extends TestCase
{
    use BattleGameFieldFixture;

    /** @var array<string, int> */
    private array $o;

    protected function setUp(): void
    {
        $this->setUpBattleGameFieldFixture();
        $this->o = $this->shareOrg();
    }

    protected function tearDown(): void
    {
        $this->tearDownBattleGameFieldFixture();
    }

    private function pinned(int $game, int $field, string $name): int
    {
        $r = (new BattleGameLayout())->create($game, $this->o['owner'], $name, 'site', $field, null, null);
        $this->assertSame(0, $r['Status'], json_encode($r));
        return (int) $r['Id'];
    }

    public function testSharingIsRefusedWhileALayoutCarriesAPrivateFieldsName(): void
    {
        $f  = $this->fieldRowInsert($this->o['owner'], ['name' => 'BGLTEST 12 Elm Street backyard']);
        $g  = $this->completeGame($this->o['owner']);
        $id = $this->pinned($g, $f, 'bgltest 12 elm  street backyard');   // case and spacing do not hide it
        $bg = new BattleGame();
        $r  = $bg->setVisibility($g, $this->o['owner'], 'public');
        $this->assertSame(1, $r['Status'], json_encode($r));
        $this->assertSame(BattleGameLayout::FIELD_NAME_MESSAGE, $r['Error']);
        $this->assertSame(['layouts.' . $id . '.name' => BattleGameLayout::FIELD_NAME_MESSAGE], $r['Errors']);
        $this->assertSame('private', $this->gameRow($g)['visibility']);
        $r = $bg->setShareLink($g, $this->o['owner'], 'on');
        $this->assertSame([1, BattleGameLayout::FIELD_NAME_MESSAGE], [$r['Status'], $r['Error']], json_encode($r));
        $this->assertNull($this->gameRow($g)['share_slug']);

        $this->assertSame(0, (new BattleGameLayout())->rename($id, $this->o['owner'], 'At my field')['Status']);
        $ok = $bg->setVisibility($g, $this->o['owner'], 'public');
        $this->assertSame(0, $ok['Status'], json_encode($ok));
    }

    public function testInASharedGameARenameOrANewLayoutCannotTakeAParkOnlyFieldsName(): void
    {
        $f  = $this->fieldRowInsert($this->o['owner'], ['name' => 'BGLTEST Rivermoor north lawn', 'visibility' => 'park', 'scope_park_id' => $this->o['A'], 'scope_kingdom_id' => $this->o['K']]);
        $g  = $this->completeGame($this->o['owner']);
        $id = $this->pinned($g, $f, 'BGLTEST north');
        $bg = new BattleGame();
        $this->assertSame(0, $bg->setVisibility($g, $this->o['owner'], 'public')['Status']);
        $r = (new BattleGameLayout())->rename($id, $this->o['owner'], 'BGLTEST Rivermoor north lawn');
        $this->assertSame([1, BattleGameLayout::FIELD_NAME_MESSAGE, ['name' => BattleGameLayout::FIELD_NAME_MESSAGE]], [$r['Status'], $r['Error'], $r['Errors']], json_encode($r));
        $this->assertSame('BGLTEST north', (string) $this->scalar('SELECT name FROM ork_battlegame_layout WHERE layout_id = ' . $id));
        $r = (new BattleGameLayout())->create($g, $this->o['owner'], 'BGLTEST Rivermoor north lawn', 'site', $f, null, null);
        $this->assertSame([1, BattleGameLayout::FIELD_NAME_MESSAGE], [$r['Status'], $r['Error']], json_encode($r));
        $this->assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM ork_battlegame_layout WHERE battlegame_id = ' . $g));
    }

    public function testAPublicFieldsNameMayTravelWithTheGame(): void
    {
        $f  = $this->fieldRowInsert($this->o['owner'], ['name' => 'BGLTEST Central Park meadow', 'visibility' => 'public']);
        $g  = $this->completeGame($this->o['owner']);
        $this->pinned($g, $f, 'BGLTEST Central Park meadow');
        $r = (new BattleGame())->setVisibility($g, $this->o['owner'], 'public');
        $this->assertSame(0, $r['Status'], json_encode($r));
    }

    public function testAnUnpinnedLayoutIsNeverRefusedForItsName(): void
    {
        $this->fieldRowInsert($this->o['owner'], ['name' => 'BGLTEST same words']);
        $g = $this->completeGame($this->o['owner']);
        $r = (new BattleGameLayout())->create($g, $this->o['owner'], 'BGLTEST same words', 'generic', null, ['w' => 12, 'h' => 8], null);
        $this->assertSame(0, $r['Status'], json_encode($r));
        $this->assertSame(0, (new BattleGame())->setVisibility($g, $this->o['owner'], 'public')['Status']);
    }
}

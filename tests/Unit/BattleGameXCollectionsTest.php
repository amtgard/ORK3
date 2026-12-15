<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** CA-06: the pure parts of collections (item list cleaning, field cleaning). */
final class BattleGameXCollectionsTest extends TestCase
{
    public function testItemsAreCleanedDedupedAndOrdered(): void
    {
        $r = BattleGameCollection::cleanItems([['game_id' => '7', 'note' => " hi \n"], ['game_id' => 7], ['game_id' => 9, 'note' => 'x']]);
        $this->assertSame([['game_id' => 7, 'note' => 'hi', 'sort' => 0], ['game_id' => 9, 'note' => 'x', 'sort' => 1]], $r);
    }

    public function testBadItemsAreRefused(): void
    {
        $this->assertIsString(BattleGameCollection::cleanItems([['game_id' => 0]]));
        $this->assertIsString(BattleGameCollection::cleanItems(['nope']));
        $this->assertIsString(BattleGameCollection::cleanItems([['game_id' => 3, 'note' => str_repeat('x', 201)]]));
        $this->assertIsString(BattleGameCollection::cleanItems(array_map(static fn($i) => ['game_id' => $i + 1], range(0, 100))), 'the 101st');
        $this->assertIsArray(BattleGameCollection::cleanItems(array_map(static fn($i) => ['game_id' => $i + 1], range(0, 99))));
    }

    public function testTitleAndDescriptionAreTrimmedAndBounded(): void
    {
        $this->assertSame(['title' => 'Park day', 'description' => 'Short'], BattleGameCollection::cleanFields("  Park \x07day ", " Short\n"));
        $this->assertIsString(BattleGameCollection::cleanFields('   ', ''));
        $this->assertIsString(BattleGameCollection::cleanFields(str_repeat('a', 121), ''));
        $this->assertIsString(BattleGameCollection::cleanFields('ok', str_repeat('a', 1001)));
    }

    public function testASlugIsSixteenLowercaseCharacters(): void
    {
        $this->assertMatchesRegularExpression('/^[a-z0-9]{16}$/', BattleGameCollection::newSlug());
    }
}

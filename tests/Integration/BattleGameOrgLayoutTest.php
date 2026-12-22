<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Phase 11, Task 7: layouts of a park-kept game are written by the park's officers, and adopting one onto an officer's field adds a layout instead of copying. */
final class BattleGameOrgLayoutTest extends TestCase
{
    use BattleGameFieldFixture;

    /** @var array<string, int> */
    private array $o;

    protected function setUp(): void
    {
        $this->setUpBattleGameFieldFixture();
        $this->o = $this->shareOrg();
        $this->o['OA'] = $this->player('oa2', $this->o['A'], $this->o['K']);
        $this->officer($this->o['OA'], 'park', $this->o['A']);
    }

    protected function tearDown(): void
    {
        $this->tearDownBattleGameFieldFixture();
    }

    private function num(string $sql): int
    {
        return (int) $this->pdo->query($sql)->fetchColumn();
    }

    public function testOfficersAdoptOntoTheParkGameAndOthersCopy(): void
    {
        $o = $this->o;
        $g = $this->completeOrgGame('park', $o['A'], $o['owner'], ['visibility' => 'public']);
        $f = $this->fieldRowInsert($o['owner']);
        $l = new BattleGameLayout();
        // The author is no longer a keeper, so the layout is written by an officer on the officer's own field.
        $of = $this->fieldRowInsert($o['OA']);
        $made = $l->create($g, $o['OA'], 'BGLTEST park layout', 'site', $of, null, null);
        $this->assertSame(0, $made['Status'], json_encode($made));
        $denied = $l->create($g, $o['owner'], 'BGLTEST author layout', 'site', $f, null, null);
        $this->assertSame(3, $denied['Status'], 'the author alone cannot add a layout to the park\'s game');

        $before = $this->num('SELECT COUNT(*) FROM ' . DB_PREFIX . 'battlegame WHERE battlegame_id = ' . $g);
        $field2 = $this->fieldRowInsert($o['OA'], ['grid_w' => 24, 'grid_h' => 16], 'field-valid-l-shape');
        $r = $l->adopt($g, $made['Id'], $o['OA'], $field2, ['rot' => 0, 'mirror' => false, 'dx' => 4, 'dy' => 4], [], null, []);
        $this->assertSame(0, $r['Status'], json_encode($r));
        $this->assertFalse($r['Copied'], 'an officer of the owning park adds a layout to the park\'s game');
        $this->assertSame($g, $r['GameId']);
        $this->assertSame($before, $this->num('SELECT COUNT(*) FROM ' . DB_PREFIX . 'battlegame WHERE battlegame_id = ' . $g));
        $this->assertSame(2, $this->num('SELECT COUNT(*) FROM ' . DB_PREFIX . 'battlegame_layout WHERE battlegame_id = ' . $g));

        // A member of the park is not a keeper: adopting copies the (public) game to them.
        $mf = $this->fieldRowInsert($o['aMate'], ['grid_w' => 24, 'grid_h' => 16], 'field-valid-l-shape');
        $m = $l->adopt($g, $made['Id'], $o['aMate'], $mf, ['rot' => 0, 'mirror' => false, 'dx' => 4, 'dy' => 4], [], null, []);
        if (($m['Status'] ?? 1) === 0 && !empty($m['Copied'])) {
            $this->trackGame((int) $m['GameId']);
        }
        $this->assertSame(0, $m['Status'], json_encode($m));
        $this->assertTrue($m['Copied']);
        $this->assertNotSame($g, $m['GameId']);
    }
}

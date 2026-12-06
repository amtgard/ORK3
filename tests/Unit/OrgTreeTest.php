<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class OrgTreeTest extends TestCase
{
    /** 1 root; 2,3 children of 1; 4 child of 2; 5 separate root. */
    private function map(): array
    {
        return [1 => 0, 2 => 1, 3 => 1, 4 => 2, 5 => 0];
    }

    public function testWouldCycleSelf(): void
    {
        $this->assertTrue(OrgTree::WouldCycle($this->map(), 2, 2));
    }

    public function testWouldCycleOntoDescendant(): void
    {
        $this->assertTrue(OrgTree::WouldCycle($this->map(), 1, 4));
        $this->assertTrue(OrgTree::WouldCycle($this->map(), 2, 4));
    }

    public function testValidMovesDoNotCycle(): void
    {
        $this->assertFalse(OrgTree::WouldCycle($this->map(), 4, 3));
        $this->assertFalse(OrgTree::WouldCycle($this->map(), 2, 5));
        $this->assertFalse(OrgTree::WouldCycle($this->map(), 2, 0));
    }

    public function testDescendantsExcludeSeat(): void
    {
        $d = OrgTree::Descendants($this->map(), 1);
        sort($d);
        $this->assertSame([2, 3, 4], $d);
        $this->assertSame([], OrgTree::Descendants($this->map(), 4));
    }

    public function testIsStrictDescendant(): void
    {
        $m = $this->map();
        $this->assertTrue(OrgTree::IsStrictDescendant($m, 1, 4));
        $this->assertFalse(OrgTree::IsStrictDescendant($m, 1, 1));
        $this->assertFalse(OrgTree::IsStrictDescendant($m, 2, 3));
        $this->assertFalse(OrgTree::IsStrictDescendant($m, 2, 1));
    }

    public function testBuildNestsAndOrders(): void
    {
        $seats = [
            ['id' => 1, 'parent_id' => 0, 'sort' => 0, 'title' => 'Zed'],
            ['id' => 2, 'parent_id' => 1, 'sort' => 2, 'title' => 'B'],
            ['id' => 3, 'parent_id' => 1, 'sort' => 1, 'title' => 'Z'],
            ['id' => 4, 'parent_id' => 1, 'sort' => 1, 'title' => 'A'],
            ['id' => 5, 'parent_id' => 99, 'sort' => 0, 'title' => 'Orphan'],
        ];
        $tree = OrgTree::Build($seats);
        $this->assertSame([5, 1], array_column($tree, 'id'));
        $one = $tree[1];
        $this->assertSame([4, 3, 2], array_column($one['children'], 'id'));
        $this->assertSame([], $one['children'][0]['children']);
    }
}

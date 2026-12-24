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

    /** @return list<int> every id in the forest, depth-first */
    private function allIds(array $forest): array
    {
        $out = [];
        foreach ($forest as $n) {
            $out[] = (int) $n['id'];
            $out = array_merge($out, $this->allIds($n['children']));
        }

        return $out;
    }

    /**
     * A pure cycle (2 -> 3 -> 2) has no root: every seat must still appear
     * exactly once, so the admin tool can show it and move it out.
     */
    public function testBuildKeepsSeatsInAPureCycle(): void
    {
        $seats = [
            ['id' => 1, 'parent_id' => 0, 'sort' => 0, 'title' => 'Root'],
            ['id' => 2, 'parent_id' => 3, 'sort' => 0, 'title' => 'Loop A'],
            ['id' => 3, 'parent_id' => 2, 'sort' => 0, 'title' => 'Loop B'],
            ['id' => 4, 'parent_id' => 3, 'sort' => 0, 'title' => 'Under the loop'],
        ];
        $tree = OrgTree::Build($seats);
        $ids = $this->allIds($tree);
        sort($ids);
        $this->assertSame([1, 2, 3, 4], $ids, 'no seat is lost, none duplicated');
        $this->assertContains(1, array_column($tree, 'id'));
        $roots = array_column($tree, 'id');
        $this->assertTrue(in_array(2, $roots, true) || in_array(3, $roots, true), 'one cycle member is promoted to a root');
        $this->assertSame(2, count($roots));
        $this->assertNotFalse(json_encode($tree), 'no recursive references');
    }

    public function testBuildKeepsSelfParentedSeat(): void
    {
        $tree = OrgTree::Build([['id' => 7, 'parent_id' => 7, 'sort' => 0, 'title' => 'Self']]);
        $this->assertSame([7], array_column($tree, 'id'));
    }
}

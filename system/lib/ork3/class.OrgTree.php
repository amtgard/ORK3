<?php

/**
 * Pure tree rules for org-structure seats. No DB access: callers pass a
 * seat_id => parent_seat_id map (0 = root) or a list of seat rows.
 */
class OrgTree
{
    /** Would reparenting $seatId under $newParentId create a cycle? */
    public static function WouldCycle(array $parentById, int $seatId, int $newParentId): bool
    {
        if ($newParentId === 0) {
            return false;
        }
        if ($newParentId === $seatId) {
            return true;
        }
        return self::IsStrictDescendant($parentById, $seatId, $newParentId);
    }

    /** Ids of every seat below $seatId (excludes the seat itself). */
    public static function Descendants(array $parentById, int $seatId): array
    {
        $children = [];
        foreach ($parentById as $id => $parent) {
            $children[(int)$parent][] = (int)$id;
        }
        $out = [];
        $seen = [$seatId => true];
        $queue = [$seatId];
        while ($queue) {
            $cur = array_shift($queue);
            foreach ($children[$cur] ?? [] as $child) {
                if (isset($seen[$child])) {
                    continue;
                }
                $seen[$child] = true;
                $out[] = $child;
                $queue[] = $child;
            }
        }
        return $out;
    }

    /** True when $seatId sits somewhere below $rootId (not equal to it). */
    public static function IsStrictDescendant(array $parentById, int $rootId, int $seatId): bool
    {
        if ($rootId === $seatId) {
            return false;
        }
        $cur = $seatId;
        $guard = count($parentById) + 1;
        while ($guard-- > 0 && isset($parentById[$cur])) {
            $cur = (int)$parentById[$cur];
            if ($cur === $rootId) {
                return true;
            }
            if ($cur === 0) {
                return false;
            }
        }
        return false;
    }

    /**
     * Nest rows ({id, parent_id, sort, title, ...}) into a forest keyed by id,
     * each node carrying `children`, ordered by sort then title. Rows whose
     * parent is missing become roots.
     */
    public static function Build(array $seats): array
    {
        $nodes = [];
        foreach ($seats as $s) {
            $s['children'] = [];
            $nodes[(int)$s['id']] = $s;
        }
        $roots = [];
        foreach ($nodes as $id => $_) {
            $p = (int)($nodes[$id]['parent_id'] ?? 0);
            if ($p !== 0 && $p !== $id && isset($nodes[$p])) {
                $nodes[$p]['children'][$id] = &$nodes[$id];
            } else {
                $roots[$id] = &$nodes[$id];
            }
        }
        $cmp = function ($a, $b) {
            return [(int)($a['sort'] ?? 0), (string)($a['title'] ?? '')]
                <=> [(int)($b['sort'] ?? 0), (string)($b['title'] ?? '')];
        };
        $sortRec = function (array &$list) use (&$sortRec, $cmp) {
            uasort($list, $cmp);
            foreach ($list as &$n) {
                $sortRec($n['children']);
                $n['children'] = array_values($n['children']);
            }
            unset($n);
        };
        $sortRec($roots);
        return array_values($roots);
    }
}

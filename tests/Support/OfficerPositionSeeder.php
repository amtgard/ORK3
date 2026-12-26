<?php

declare(strict_types=1);

/**
 * Seeds one ork_officer_position row for the officer suites. The caller owns the
 * cleanup, which goes by the marker at the start of $canonicalKey.
 */
final class OfficerPositionSeeder
{
    /**
     * @param array{classification?: string, has_auth_role?: int, sort_order?: int,
     *              parent_position_id?: ?int, retired?: bool} $overrides
     */
    public static function seed(PDO $pdo, int $kingdomId, string $canonicalKey, string $title, array $overrides = []): int
    {
        $row = $overrides + [
            'classification' => 'supporting',
            'has_auth_role' => 0,
            'sort_order' => 100,
            'parent_position_id' => null,
            'retired' => false,
        ];
        $pdo->prepare(
            'INSERT INTO ork_officer_position
                (kingdom_id, canonical_key, title, title_alias, classification,
                 is_pinned, is_system, rbac_role_id, has_auth_role, sort_order,
                 parent_position_id, hide_when_vacant, retired_at, created_by, created_at)
             VALUES (:kid, :key, :title, "", :cls, 0, 0, 0, :har, :sort, :parent, 0, '
            . ($row['retired'] ? 'NOW()' : 'NULL') . ', 0, NOW())'
        )->execute([
            ':kid' => $kingdomId,
            ':key' => $canonicalKey,
            ':title' => $title,
            ':cls' => $row['classification'],
            ':har' => $row['has_auth_role'],
            ':sort' => $row['sort_order'],
            ':parent' => $row['parent_position_id'],
        ]);

        return (int) $pdo->lastInsertId();
    }
}

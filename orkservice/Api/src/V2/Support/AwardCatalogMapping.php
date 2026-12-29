<?php

declare(strict_types=1);

namespace Ork\Api\V2\Support;

/** The one mapper of a global catalogue award row to the `Award` schema (the read list and the W-26 writes share it). */
final class AwardCatalogMapping
{
    /**
     * @param array<string,mixed> $a a row of `award`
     * @return array<string,mixed>
     */
    public static function award(array $a): array
    {
        return [
            'award_id' => (int) $a['award_id'],
            'name' => (string) $a['name'],
            'is_ladder' => (int) $a['is_ladder'] === 1,
            'is_title' => (int) $a['is_title'] === 1,
            'title_class' => (int) $a['title_class'],
            'peerage' => str_replace('-', '_', strtolower((string) $a['peerage'])),
            'officer_role' => str_replace('-', '_', strtolower((string) $a['officer_role'])),
            'deprecated' => (int) $a['deprecate'] === 1,
        ];
    }
}

<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use Ork\Api\V2\Support\Values;

/**
 * Value mapping shared by the bonus-credit read resources: BonusCredit domain arrays (PascalCase) to schema properties.
 * No handlers, no SQL. SourceType and SourceId are plain properties (P2-07); a 0 id means "none" and maps to null.
 */
abstract class BonusCreditsMapping
{
    /** @param array<string,mixed> $c */
    protected static function mapCategory(array $c): array
    {
        return [
            'bonus_credit_category_id' => (int) $c['CategoryId'],
            'scope_type' => (string) $c['ScopeType'],
            'scope_id' => Values::id($c['ScopeId'] ?? null),
            'scope_name' => (string) ($c['ScopeName'] ?? ''),
            'name' => (string) $c['Name'],
            'description' => (string) ($c['Description'] ?? ''),
            'default_credits' => (float) $c['DefaultCredits'],
            'repeatable' => (bool) $c['Repeatable'],
            'source_type' => (string) ($c['SourceType'] ?? ''),
            'source_id' => Values::id($c['SourceId'] ?? null),
            'granted_count' => (int) ($c['Granted'] ?? 0),
            'adoption_count' => (int) ($c['Adoptions'] ?? 0),
            'created_by' => Values::id($c['CreatedBy'] ?? null),
            'created_at' => Values::dateTime($c['CreatedAt'] ?? null),
            'archived_at' => Values::dateTime($c['ArchivedAt'] ?? null),
        ];
    }

    /** @param array<string,mixed> $c */
    protected static function mapCredit(array $c): array
    {
        return [
            'bonus_credit_id' => (int) $c['BonusCreditId'],
            'player_id' => (int) $c['MundaneId'],
            'persona' => Values::text($c['Persona'] ?? null),
            'player_kingdom_id' => Values::id($c['PlayerKingdomId'] ?? null),
            'player_kingdom_name' => Values::text($c['PlayerKingdomName'] ?? null),
            'player_kingdom_abbr' => Values::text($c['PlayerKingdomAbbr'] ?? null),
            'class_id' => (int) $c['ClassId'],
            'class_name' => Values::text($c['ClassName'] ?? null),
            'credits' => (float) $c['Credits'],
            'date' => Values::date($c['Date'] ?? null),
            'bonus_credit_category_id' => (int) $c['CategoryId'],
            'category_name' => (string) ($c['CategoryName'] ?? ''),
            'scope_type' => (string) $c['ScopeType'],
            'scope_id' => Values::id($c['ScopeId'] ?? null),
            'scope_name' => (string) ($c['ScopeName'] ?? ''),
            'source_type' => (string) ($c['SourceType'] ?? ''),
            'source_id' => Values::id($c['SourceId'] ?? null),
            'note' => Values::text($c['Note'] ?? null),
            'granted_by' => Values::id($c['GrantedBy'] ?? null),
            'granted_by_persona' => Values::text($c['GrantedByPersona'] ?? null),
            'granted_at' => Values::dateTime($c['GrantedAt'] ?? null),
            'revoked_by' => Values::id($c['RevokedBy'] ?? null),
            'revoked_by_persona' => Values::text($c['RevokedByPersona'] ?? null),
            'revoked_at' => Values::dateTime($c['RevokedAt'] ?? null),
            'revoke_note' => Values::text($c['RevokeNote'] ?? null),
        ];
    }

    /** @param array<string,mixed> $g */
    protected static function mapGranter(array $g): array
    {
        return [
            'granter_id' => (int) $g['GranterId'],
            'player_id' => (int) $g['MundaneId'],
            'persona' => Values::text($g['Persona'] ?? null),
            'park_name' => Values::text($g['Park'] ?? null),
            'all_credits' => (bool) $g['AllCredits'],
            'bonus_credit_category_id' => Values::id($g['CategoryId'] ?? null),
            'category_name' => Values::text($g['CategoryName'] ?? null),
            'category_archived' => (bool) $g['CategoryArchived'],
            'added_by' => Values::id($g['AddedBy'] ?? null),
            'added_by_persona' => Values::text($g['AddedByPersona'] ?? null),
            'added_at' => Values::dateTime($g['AddedAt'] ?? null),
        ];
    }

    /** @param array<string,mixed> $a */
    protected static function mapAdoption(array $a): array
    {
        return [
            'adoption_id' => (int) $a['AdoptionId'],
            'kingdom_id' => (int) $a['KingdomId'],
            'kingdom_name' => Values::text($a['KingdomName'] ?? null),
            'adopted_by' => Values::id($a['AdoptedBy'] ?? null),
            'adopted_by_persona' => Values::text($a['AdoptedByPersona'] ?? null),
            'adopted_at' => Values::dateTime($a['AdoptedAt'] ?? null),
        ];
    }

    /** @param array<string,mixed> $s */
    protected static function mapOutsideSetting(array $s): array
    {
        return [
            'effective' => (bool) $s['Effective'],
            'source' => (string) $s['Source'],
            'accepts_outside' => $s['AcceptsOutside'] === null ? null : (bool) $s['AcceptsOutside'],
            'inherited_from' => Values::text($s['InheritedFrom'] ?? null),
            'updated_by' => Values::id($s['UpdatedBy'] ?? null),
            'updated_by_persona' => Values::text($s['UpdatedByPersona'] ?? null),
            'updated_at' => Values::dateTime($s['UpdatedAt'] ?? null),
        ];
    }
}

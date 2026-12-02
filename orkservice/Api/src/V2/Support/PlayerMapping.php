<?php

declare(strict_types=1);

namespace Ork\Api\V2\Support;

/**
 * Player mappers shared by the Players read resource and the Players write resources (Phase 3 W-01, ruling P3-14):
 * the 200/201 bodies of a write reuse the GET mapper, so every tier sees exactly what the GET would show.
 *
 *   player()          the `Player` schema from Player::GetPlayer's `Player` payload (moved from
 *                     PlayersResource::mapPlayer; the legacy "none" values go through Values, rule J-7).
 *   customMilestone() the `PlayerMilestone` schema from one ApiDataPlayers::custom_milestone row (type `custom`),
 *                     the same five properties the milestones list emits for a custom entry.
 */
final class PlayerMapping
{
    /** Domain keys -> `Player` schema properties; values the schema calls nullable become null. */
    public static function player(array $p): array
    {
        $pronouns = Values::text($p['PronounCustomText'] ?? null) ?? Values::text($p['PronounText'] ?? null);

        return [
            'player_id' => (int) ($p['MundaneId'] ?? 0),
            'persona' => (string) ($p['Persona'] ?? ''),
            'park_id' => Values::id($p['ParkId'] ?? null),
            'kingdom_id' => Values::id($p['KingdomId'] ?? null),
            'active' => (int) ($p['Active'] ?? 0) === 1,
            'suspended' => (int) ($p['Suspended'] ?? 0) === 1,
            'is_legend' => (int) ($p['IsLegend'] ?? 0) === 1,
            'legend_year' => Values::id($p['LegendYear'] ?? null),
            'pronouns' => $pronouns,
            'park_member_since' => Values::text($p['ParkMemberSince'] ?? null), // the Presenter turns a zero date into null
            'about_persona' => Values::text($p['AboutPersona'] ?? null),
            'about_story' => Values::text($p['AboutStory'] ?? null),
            'heraldry_url' => (int) ($p['HasHeraldry'] ?? 0) === 1 ? Values::text($p['Heraldry'] ?? null) : null,
            'image_url' => (int) ($p['HasImage'] ?? 0) === 1 ? Values::text($p['Image'] ?? null) : null,
            'given_name' => Values::text($p['GivenName'] ?? null),
            'surname' => Values::text($p['Surname'] ?? null),
            'email' => Values::text($p['Email'] ?? null),
            'other_name' => Values::text($p['OtherName'] ?? null),
            'waivered' => (int) ($p['Waivered'] ?? 0) === 1,
            'restricted' => (int) ($p['Restricted'] ?? 0) === 1,
            'suspended_at' => Values::text($p['SuspendedAt'] ?? null),
            'suspended_until' => Values::text($p['SuspendedUntil'] ?? null),
            'suspension_reason' => Values::text($p['Suspension'] ?? null),
            // Deliberately absent: UserName, PasswordExpires, Waiver (the waiver image URL), WaiverExt.
        ];
    }

    /** One custom milestone row (milestone_id, icon, description, milestone_date) -> `PlayerMilestone`. */
    public static function customMilestone(array $m): array
    {
        return [
            'type' => 'custom',
            'date' => Values::date($m['milestone_date'] ?? null),
            'icon' => (string) ($m['icon'] ?? ''),
            'description' => (string) ($m['description'] ?? ''),
            'milestone_id' => Values::id($m['milestone_id'] ?? null),
        ];
    }
}

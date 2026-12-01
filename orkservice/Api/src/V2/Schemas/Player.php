<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * A player's profile (GET /v2/players/{player_id}). Attributes only.
 *
 * Visibility, the pattern every person-level schema copies:
 *   - `public` properties are what the website's profile page shows a logged-out visitor; they are all in
 *     `required` (lint SC-05) and nullable where the stored value can be empty.
 *   - the real names and the email use the named rules `player.given_name`, `player.surname` and `player.email`:
 *     self, an officer over the player's home park or kingdom, and an admin always see them; any other signed-in
 *     viewer sees each one only when the player opted in to it and is not restricted; a viewer without an actor
 *     never does (website parity, Playernew_index.tpl:140-143). A Legend's email is never shown to other viewers.
 *   - `player.self_or_officer` covers what the catalog keeps from strangers (other name, waiver flag, restriction,
 *     suspension detail).
 *   A property above `public` is never in `required`: the presenter omits it when the viewer's tiers hide it.
 *
 * Never here, for any tier (lint SC-03 and the catalog row): username, password metadata, a waiver image URL.
 */
#[OA\Schema(
    schema: 'Player',
    description: 'A player\'s profile. Properties above `public` are omitted, not nulled, when the viewer may not see them.',
    required: [
        'player_id', 'persona', 'park_id', 'kingdom_id', 'active', 'suspended', 'suspended_until', 'is_legend', 'legend_year', 'pronouns',
        'park_member_since', 'about_persona', 'about_story', 'heraldry_url', 'image_url',
    ],
    properties: [
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', description: 'Player id.', example: 12, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'persona', type: 'string', description: 'Persona (the name the player is known by in game).', example: 'Bob the Bold', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_id', type: ['integer', 'null'], format: 'int64', description: 'Home park id; null when the player has no home park.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_id', type: ['integer', 'null'], format: 'int64', description: 'Home kingdom id; null when the player has no home kingdom.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'active', type: 'boolean', description: 'False when the player is retired (inactive).', example: true, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'suspended', type: 'boolean', description: 'True while the player carries a suspension (the website shows the badge to everyone).', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'is_legend', type: 'boolean', description: 'True for a Legend (an In Memoriam profile).', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'legend_year', type: ['integer', 'null'], description: 'Year the player was recorded as a Legend; null when not a Legend or unknown.', example: null, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'pronouns', type: ['string', 'null'], description: 'Pronouns as the profile displays them, e.g. `he[him]`; null when none are set.', example: 'they[them]', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_member_since', type: ['string', 'null'], format: 'date', description: 'Date the player joined their home park; null when unknown.', example: '2015-04-11', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'about_persona', type: ['string', 'null'], description: 'The player\'s "about my persona" text (Markdown as entered); null when empty.', example: 'A wandering bard.', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'about_story', type: ['string', 'null'], description: 'The player\'s "my story" text (Markdown as entered); null when empty.', example: null, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'heraldry_url', type: ['string', 'null'], description: 'Absolute URL of the player\'s heraldry image; null when none was uploaded.', example: 'https://ork.amtgard.com/assets/heraldry/player/000012.png?v=1700000000', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'image_url', type: ['string', 'null'], description: 'Absolute URL of the player\'s profile photo; null when none was uploaded.', example: 'https://ork.amtgard.com/assets/players/000012.jpg?1700000000', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'given_name', type: ['string', 'null'], description: 'Real given name. Rule `player.given_name`: self, officer or admin; any other signed-in viewer only when the player opted in and is not restricted.', example: 'Robert', x: ['ork-visibility' => 'player.given_name']),
        new OA\Property(property: 'surname', type: ['string', 'null'], description: 'Real surname. Rule `player.surname`: as `given_name`, with its own opt-in.', example: 'Smith', x: ['ork-visibility' => 'player.surname']),
        new OA\Property(property: 'email', type: ['string', 'null'], description: 'Email address. Rule `player.email`: self, officer or admin; any other signed-in viewer only when the player opted in, is not restricted and is not a Legend.', example: 'bob@example.org', x: ['ork-visibility' => 'player.email']),
        new OA\Property(property: 'other_name', type: ['string', 'null'], description: 'Other (alternate) name on file. Self, officer or admin only.', example: null, x: ['ork-visibility' => 'player.self_or_officer']),
        new OA\Property(property: 'waivered', type: 'boolean', description: 'True when a waiver is on file. Self, officer or admin only; the waiver image itself is never exposed.', example: true, x: ['ork-visibility' => 'player.self_or_officer']),
        new OA\Property(property: 'restricted', type: 'boolean', description: 'True when the player restricted the visibility of their real name and email. Self, officer or admin only.', example: false, x: ['ork-visibility' => 'player.self_or_officer']),
        new OA\Property(property: 'suspended_at', type: ['string', 'null'], format: 'date', description: 'Start of the current suspension; null when none. Self, officer or admin only.', example: null, x: ['ork-visibility' => 'player.self_or_officer']),
        new OA\Property(property: 'suspended_until', type: ['string', 'null'], format: 'date', description: 'End of the current suspension; null when none or indefinite. Public (the website shows it to everyone; rule J-5).', example: null, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'suspension_reason', type: ['string', 'null'], description: 'Reason recorded for the suspension; null when none. Self, officer or admin only.', example: null, x: ['ork-visibility' => 'player.self_or_officer']),
    ]
)]
final class Player
{
}

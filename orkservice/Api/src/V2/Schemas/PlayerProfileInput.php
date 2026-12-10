<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Body of PATCH /v2/players/{player_id} (W-01, P3-23a). Attributes only. PATCH merge semantics (standard 2.6): an
 * absent property is left unchanged; `null` clears a property declared nullable. Each property declares who may
 * change it in `x-ork-writable`:
 *   - `self`: the player themself (an ORK admin also passes): persona, pronouns, the about texts, the profile design,
 *     the name display and `show_*` opt-ins, milestone visibility and the font preferences;
 *   - `officer`: an officer with edit authority over the player's home park or kingdom (or an admin): real names,
 *     email, park membership date and the Reeve and Corpora qualifications. On ANOTHER player these also need authority
 *     covering every grant and officer seat that player holds (403 otherwise). `active` is not here: retiring is
 *     PUT …/active only.
 * A property above the caller's tier is 403 naming it; nothing is silently ignored. Not here: username and password
 * (PUT …/credentials), restriction, waiver, image, heraldry and dues (their own routes).
 */
#[OA\Schema(
    schema: 'PlayerProfileInput',
    description: 'Changes to a player\'s profile; absent properties are left unchanged.',
    additionalProperties: false,
    example: ['persona' => 'Bob the Bold', 'about_persona' => 'A wandering bard.', 'show_mundane_first' => true],
    properties: [
        new OA\Property(property: 'persona', example: 'Bob the Bold', type: 'string', description: 'Persona.', minLength: 1, maxLength: 100, x: ['ork-writable' => 'self']),
        new OA\Property(property: 'pronoun_id', example: 3, type: 'integer', format: 'int64', description: 'A pronoun set from GET /v2/reference/pronouns.', minimum: 1, maximum: 4294967295, x: ['ork-writable' => 'self']),
        new OA\Property(property: 'pronoun_custom', example: 'xe/xem', type: 'string', description: 'Custom pronouns, shown instead of the set; an empty string clears them.', maxLength: 255, x: ['ork-writable' => 'self']),
        new OA\Property(property: 'about_persona', example: 'A wandering bard.', type: ['string', 'null'], description: '"About my persona" text (Markdown); null clears it.', maxLength: 20000, x: ['ork-writable' => 'self']),
        new OA\Property(property: 'about_story', example: 'Born in the hills.', type: ['string', 'null'], description: '"My story" text (Markdown); null clears it.', maxLength: 20000, x: ['ork-writable' => 'self']),
        new OA\Property(property: 'color_primary', example: '#7a1f1f', type: 'string', description: 'Profile primary colour, `#RRGGBB`.', pattern: '^#[0-9a-fA-F]{6}$', x: ['ork-writable' => 'self']),
        new OA\Property(property: 'color_accent', example: '#d4af37', type: 'string', description: 'Profile accent colour, `#RRGGBB`.', pattern: '^#[0-9a-fA-F]{6}$', x: ['ork-writable' => 'self']),
        new OA\Property(property: 'color_secondary', example: '#222222', type: ['string', 'null'], description: 'Profile secondary colour, `#RRGGBB`; null clears it.', pattern: '^#[0-9a-fA-F]{6}$', x: ['ork-writable' => 'self']),
        new OA\Property(property: 'hero_gradient', example: 'pride6', type: ['string', 'null'], description: 'A pride flag key from GET /v2/reference/pride-flags for the profile banner; null clears it. An unknown key is 422.', maxLength: 32, x: ['ork-writable' => 'self']),
        new OA\Property(property: 'hero_overlay', example: 'med', type: 'string', enum: ['low', 'med', 'high', 'vignette'], description: 'Banner overlay strength.', x: ['ork-writable' => 'self']),
        new OA\Property(property: 'name_prefix', example: 'Sir', type: ['string', 'null'], description: 'Text shown before the persona; null clears it.', maxLength: 100, x: ['ork-writable' => 'self']),
        new OA\Property(property: 'name_suffix', example: 'the Elder', type: ['string', 'null'], description: 'Text shown after the persona; null clears it.', maxLength: 100, x: ['ork-writable' => 'self']),
        new OA\Property(property: 'suffix_comma', example: false, type: 'boolean', description: 'Separate the suffix with a comma.', x: ['ork-writable' => 'self']),
        new OA\Property(property: 'name_font', example: 'cinzel', type: ['string', 'null'], enum: ['cinzel', 'cinzel_decorative', 'im_fell_english', 'unifraktur_maguntia', 'metamorphous', 'uncial_antiqua', 'pirata_one', 'almendra', 'pinyon_script', 'great_vibes', null], description: 'Display font of the persona; null for the default.', x: ['ork-writable' => 'self']),
        new OA\Property(property: 'name_shadow', example: false, type: 'boolean', description: 'Draw a shadow behind the persona.', x: ['ork-writable' => 'self']),
        new OA\Property(property: 'pronunciation_guide', example: 'BOB the BOLD', type: ['string', 'null'], description: 'How to say the persona; null clears it.', maxLength: 200, x: ['ork-writable' => 'self']),
        new OA\Property(property: 'photo_focus_x', example: 50, type: 'integer', description: 'Horizontal focus point of the profile photo, percent.', minimum: 0, maximum: 100, x: ['ork-writable' => 'self']),
        new OA\Property(property: 'photo_focus_y', example: 40, type: 'integer', description: 'Vertical focus point of the profile photo, percent.', minimum: 0, maximum: 100, x: ['ork-writable' => 'self']),
        new OA\Property(property: 'photo_focus_size', example: 100, type: 'integer', description: 'Zoom of the profile photo crop, percent.', minimum: 15, maximum: 255, x: ['ork-writable' => 'self']),
        new OA\Property(property: 'show_beltline', example: true, type: 'boolean', description: 'Show the beltline on the profile.', x: ['ork-writable' => 'self']),
        new OA\Property(property: 'show_feast_prefs', example: false, type: 'boolean', description: 'Let event organisers see the dietary preferences by name.', x: ['ork-writable' => 'self']),
        new OA\Property(property: 'belt_display', example: 'white', type: 'string', enum: ['white', 'own', 'none'], description: 'Which belt the profile shows.', x: ['ork-writable' => 'self']),
        new OA\Property(property: 'show_mundane_first', example: true, type: 'boolean', description: 'Show the real given name to signed-in players.', x: ['ork-writable' => 'self']),
        new OA\Property(property: 'show_mundane_last', example: false, type: 'boolean', description: 'Show the real surname to signed-in players.', x: ['ork-writable' => 'self']),
        new OA\Property(property: 'show_email', example: false, type: 'boolean', description: 'Show the email address to signed-in players.', x: ['ork-writable' => 'self']),
        new OA\Property(
            property: 'milestone_config',
            type: 'object',
            example: ['knight' => true, 'custom' => false],
            description: 'Which milestone types the profile timeline shows (false hides the type from every viewer). Replaced whole.',
            additionalProperties: false,
            properties: [
                new OA\Property(property: 'first_signin', type: 'boolean', example: true, description: 'First sign-in.'),
                new OA\Property(property: 'knight', type: 'boolean', example: true, description: 'Knighthoods.'),
                new OA\Property(property: 'master', type: 'boolean', example: true, description: 'Masterhoods.'),
                new OA\Property(property: 'paragon', type: 'boolean', example: true, description: 'Paragons.'),
                new OA\Property(property: 'title', type: 'boolean', example: true, description: 'Titles.'),
                new OA\Property(property: 'officer', type: 'boolean', example: true, description: 'Offices held.'),
                new OA\Property(property: 'became_associate', type: 'boolean', example: true, description: 'Becoming an associate.'),
                new OA\Property(property: 'took_associate', type: 'boolean', example: true, description: 'Taking an associate.'),
                new OA\Property(property: 'custom', type: 'boolean', example: true, description: 'Custom milestones.'),
            ],
            x: ['ork-writable' => 'self']
        ),
        new OA\Property(property: 'basic_fonts', example: false, type: 'boolean', description: 'Use plain fonts across the site.', x: ['ork-writable' => 'self']),
        new OA\Property(property: 'dyslexia_fonts', example: false, type: 'boolean', description: 'Use a dyslexia-friendly font across the site.', x: ['ork-writable' => 'self']),
        new OA\Property(property: 'given_name', example: 'Robert', type: 'string', description: 'Real given name; an empty string clears it.', maxLength: 50, x: ['ork-writable' => 'officer']),
        new OA\Property(property: 'surname', example: 'Smith', type: 'string', description: 'Real surname; an empty string clears it.', maxLength: 50, x: ['ork-writable' => 'officer']),
        new OA\Property(property: 'other_name', example: '', type: 'string', description: 'Other (alternate) name; an empty string clears it.', maxLength: 50, x: ['ork-writable' => 'officer']),
        new OA\Property(property: 'email', example: 'bob@example.org', type: 'string', format: 'email', description: 'Email address (the password-reset address). The player changes their own through PUT /v2/me/email.', maxLength: 165, x: ['ork-writable' => 'officer']),
        new OA\Property(property: 'park_member_since', example: '2015-04-11', type: 'string', format: 'date', description: 'Date the player joined their home park.', x: ['ork-writable' => 'officer']),
        new OA\Property(property: 'reeve_qualified', example: true, type: 'boolean', description: 'Holds a Reeve qualification.', x: ['ork-writable' => 'officer']),
        new OA\Property(property: 'reeve_qualified_until', example: '2027-06-30', type: 'string', format: 'date', description: 'End of the Reeve qualification.', x: ['ork-writable' => 'officer']),
        new OA\Property(property: 'corpora_qualified', example: false, type: 'boolean', description: 'Holds a Corpora qualification.', x: ['ork-writable' => 'officer']),
        new OA\Property(property: 'corpora_qualified_until', example: '2027-06-30', type: 'string', format: 'date', description: 'End of the Corpora qualification.', x: ['ork-writable' => 'officer']),
    ]
)]
final class PlayerProfileInput
{
}

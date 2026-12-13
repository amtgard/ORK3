<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\DomainResult;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\Kernel\Subject;
use Ork\Api\Kernel\Tier;
use Ork\Api\V2\Support\PlayerMapping;
use Ork\Api\V2\Support\PlayerWriteGuard;
use Ork\Api\V2\Support\WriteSupport;

/**
 * Players write I (W-01.1, catalog section 3): create a player and change a profile. Both build the domain request
 * key by key from the validated body (P3-12); the 200/201 bodies reuse the GET mapper with the GET's Subject (P3-14).
 *
 * Domain calls and status handling (P3-06):
 *   - Player::CreatePlayer: flat standard (Success(new id) | InvalidParameter 4 | NoAuthorization 5) -> orThrow.
 *   - Player::UpdatePlayer through ApiDataPlayers::update_profile: flat standard (0 | 4 | 5); 4 with `Field` (a
 *     profanity refusal, an unknown pride flag or pronoun set) -> 422 on that body field.
 *   - Player::GetPlayer (read-back, not cached): nested -> orThrow.
 */
final class PlayerWriteResource
{
    /**
     * x-ork-writable of PlayerProfileInput (P3-23a), in the order a refusal names the first field: body property =>
     * [tier, UpdatePlayer key]. The tiers are the Presenter's: `self` is held by the player and by an ORK admin whose
     * key carries admin rights for this write; `officer` by edit authority over the home park or kingdom, and admins.
     */
    private const PROFILE = [
        'persona' => [Tier::SELF, 'Persona'],
        'pronoun_id' => [Tier::SELF, 'PronounId'],
        'pronoun_custom' => [Tier::SELF, 'PronounCustom'],
        'about_persona' => [Tier::SELF, 'AboutPersona'],
        'about_story' => [Tier::SELF, 'AboutStory'],
        'color_primary' => [Tier::SELF, 'ColorPrimary'],
        'color_accent' => [Tier::SELF, 'ColorAccent'],
        'color_secondary' => [Tier::SELF, 'ColorSecondary'],
        'hero_gradient' => [Tier::SELF, 'HeroGradient'],
        'hero_overlay' => [Tier::SELF, 'HeroOverlay'],
        'name_prefix' => [Tier::SELF, 'NamePrefix'],
        'name_suffix' => [Tier::SELF, 'NameSuffix'],
        'suffix_comma' => [Tier::SELF, 'SuffixComma'],
        'name_font' => [Tier::SELF, 'NameFont'],
        'name_shadow' => [Tier::SELF, 'NameShadow'],
        'pronunciation_guide' => [Tier::SELF, 'PronunciationGuide'],
        'photo_focus_x' => [Tier::SELF, 'PhotoFocusX'],
        'photo_focus_y' => [Tier::SELF, 'PhotoFocusY'],
        'photo_focus_size' => [Tier::SELF, 'PhotoFocusSize'],
        'show_beltline' => [Tier::SELF, 'ShowBeltline'],
        'show_feast_prefs' => [Tier::SELF, 'ShowFeastPrefs'],
        'belt_display' => [Tier::SELF, 'BeltDisplay'],
        'show_mundane_first' => [Tier::SELF, 'ShowMundaneFirst'],
        'show_mundane_last' => [Tier::SELF, 'ShowMundaneLast'],
        'show_email' => [Tier::SELF, 'ShowEmail'],
        'milestone_config' => [Tier::SELF, 'MilestoneConfig'],
        'basic_fonts' => [Tier::SELF, 'BasicFonts'],
        'dyslexia_fonts' => [Tier::SELF, 'DyslexiaFonts'],
        'given_name' => [Tier::OFFICER, 'GivenName'],
        'surname' => [Tier::OFFICER, 'Surname'],
        'other_name' => [Tier::OFFICER, 'OtherName'],
        'email' => [Tier::OFFICER, 'Email'],
        'park_member_since' => [Tier::OFFICER, 'ParkMemberSince'],
        'reeve_qualified' => [Tier::OFFICER, 'ReeveQualified'],
        'reeve_qualified_until' => [Tier::OFFICER, 'ReeveQualifiedUntil'],
        'corpora_qualified' => [Tier::OFFICER, 'CorporaQualified'],
        'corpora_qualified_until' => [Tier::OFFICER, 'CorporaQualifiedUntil'],
    ];

    /** name_font enum (snake_case, lint SC-06) => the font name UpdatePlayer stores (the website's list). */
    private const FONTS = [
        'cinzel' => 'Cinzel', 'cinzel_decorative' => 'Cinzel Decorative', 'im_fell_english' => 'IM Fell English',
        'unifraktur_maguntia' => 'UnifrakturMaguntia', 'metamorphous' => 'Metamorphous', 'uncial_antiqua' => 'Uncial Antiqua',
        'pirata_one' => 'Pirata One', 'almendra' => 'Almendra', 'pinyon_script' => 'Pinyon Script', 'great_vibes' => 'Great Vibes',
    ];

    #[OA\Post(
        path: '/v2/players',
        operationId: 'createPlayer',
        summary: 'Create a player',
        description: 'Creates a player homed at `park_id` (their kingdom is the park\'s) and returns them as GET /v2/players/{player_id} would, with '
            . 'the final username: a taken username gets a short suffix. The password must have at least 10 characters; it is never echoed. '
            . 'Heraldry, photo and waiver are uploaded through their own routes afterwards. Needs create authority over the park (a park or kingdom '
            . 'officer, or an ORK admin with a secret key holding `admin:write`). Send an `Idempotency-Key`: a retry with the same key returns the '
            . 'first answer and creates no second player. The creation is recorded in the ORK audit trail without the password.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/IdempotencyKey')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/PlayerCreateInput')),
        responses: [
            new OA\Response(
                response: 201,
                description: 'The player was created.',
                headers: [
                    new OA\Header(header: 'Location', description: 'Path of the new player.', schema: new OA\Schema(type: 'string')),
                    new OA\Header(header: 'Idempotent-Replayed', description: 'The string `true`, present only when this response is a replay of an earlier request with the same Idempotency-Key.', schema: new OA\Schema(type: 'string', enum: ['true'])),
                ],
                content: new OA\JsonContent(ref: '#/components/schemas/PlayerCreatedEnvelope')
            ),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'players:write',
            'ork-policy' => ['name' => 'park', 'id' => 'body.park_id', 'role' => 'create'],
            'ork-cost' => 1,
            'ork-idempotent' => 'required',
            'ork-max-body' => 8192,
            'ork-replaces' => ['Player/CreatePlayer'],
        ]
    )]
    public function create(Request $request, Context $ctx): Result
    {
        $in = $request->input['body'];
        PlayerWriteGuard::requireVisibleUsername($ctx, (string) $in['username']);
        if (isset($in['pronoun_id']) && !$ctx->domain(\ApiDataPlayers::class)->pronoun_exists((int) $in['pronoun_id'])) {
            throw self::invalid('pronoun_id', 'invalid', 'Unknown pronoun set.');
        }
        $password = trim((string) $in['password']);
        if (strlen($password) < 10) {
            throw self::invalid('password', 'too_short', 'The password needs at least 10 characters, not counting surrounding spaces.');
        }
        // P3-12: every key named; Restricted, HasImage and every media and URL key are fixed here, never from the body.
        $created = DomainResult::flat($ctx->domain(\Player::class)->CreatePlayer([
            'Token' => $ctx->token(),
            'ParkId' => (int) $in['park_id'],
            'UserName' => (string) $in['username'],
            'Persona' => (string) $in['persona'],
            'Password' => $password,
            'GivenName' => (string) ($in['given_name'] ?? ''),
            'Surname' => (string) ($in['surname'] ?? ''),
            'OtherName' => (string) ($in['other_name'] ?? ''),
            'Email' => (string) ($in['email'] ?? ''),
            'PronounId' => (int) ($in['pronoun_id'] ?? 0),
            'PronounCustom' => (string) ($in['pronoun_custom'] ?? ''),
            'Waivered' => ($in['waivered'] ?? false) ? 1 : 0,
            'IsActive' => ($in['active'] ?? true) ? 1 : 0,
            'Restricted' => 0,
            'HasImage' => 0,
            'Image' => '', 'ImageMimeType' => '', 'ImageUrl' => '',
            'Waiver' => '', 'WaiverMimeType' => '', 'WaiverUrl' => '',
            'Heraldry' => '', 'HeraldryMimeType' => '', 'HeraldryUrl' => '',
        ]))->orThrow();
        $playerId = (int) $created->detail(); // Success($new_mundane_id)
        if ($playerId <= 0) {
            throw new Problem(500, ErrorCodes::INTERNAL_ERROR, 'player not created');
        }
        $data = [
            'player' => $this->profile($ctx, $playerId),
            'username' => (string) $ctx->domain(\ApiDataPlayers::class)->username_of($playerId),
        ];
        return Result::created($data, 'PlayerCreated', "/api/v2/players/$playerId", Subject::player($playerId));
    }

    #[OA\Patch(
        path: '/v2/players/{player_id}',
        operationId: 'updatePlayer',
        summary: 'Change a player\'s profile',
        description: 'Changes the profile properties sent and leaves the others as they are, then returns the profile as GET /v2/players/{player_id} '
            . 'shows it to the caller. Who may change what is declared per property (`x-ork-writable`): the player (or an ORK admin) changes persona, '
            . 'pronouns, about texts, profile design, name display, visibility opt-ins and fonts; an officer with edit authority over the player\'s home '
            . 'park or kingdom (or an admin) changes real names, email, park membership date and the Reeve and Corpora qualifications; on another '
            . 'player those officer fields also need authority covering every officer grant and seat that player holds (403 otherwise, nothing '
            . 'changes). Retiring a player is PUT …/active, not this route. Your own '
            . 'email changes only through PUT /v2/me/email (it asks for your password); another player\'s email needs authority covering every '
            . 'officer grant they hold, and a key that acts as its owner may not change it. Sending '
            . 'a property above your tier is 403 naming it, and nothing is changed. Only an ORK admin may change another ORK admin. An admin acting only '
            . 'through the admin grant needs a secret key with `admin:write`. Username and password are changed through PUT …/credentials. '
            . 'Free text is checked for offensive words (422 on the field). As on the website, an officer may move an ordinary player into their own park (`POST …/moves`) and then change that player\'s email.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/PlayerId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/PlayerProfileInput')),
        responses: [
            new OA\Response(response: 200, description: 'The changed profile.', content: new OA\JsonContent(ref: '#/components/schemas/PlayerEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'players:write',
            'ork-policy' => ['name' => 'self_or_officer', 'player' => 'path.player_id'],
            'ork-cost' => 1,
            'ork-max-body' => 65536,
            'ork-replaces' => ['Player/UpdatePlayer'],
        ]
    )]
    public function update(Request $request, Context $ctx): Result
    {
        $playerId = $request->params['player_id'];
        $in = (array) $request->input['body'];
        if (array_key_exists('email', $in)) {
            // C-1: the email is the password-reset address. Your own changes only through PUT /v2/me/email, which asks for
            // your current password (U-P3-3), whatever your tier. Another player's needs cover for their grants (I-2),
            // and never comes from automation (M-1).
            if ($ctx->actorId() === $playerId) {
                PlayerWriteGuard::forbidden('email', 'Change your own email through PUT /v2/me/email, which asks for your current password.');
            }
            PlayerWriteGuard::refuseActingKey($ctx, 'email');
        }
        $tiers = $ctx->tierFor(Subject::player($playerId));
        WriteSupport::fieldTiers($in, array_map(static fn (array $f): string => $f[0], self::PROFILE), static fn (string $t): bool => in_array($t, $tiers, true));
        PlayerWriteGuard::refuseAdminTarget($ctx, $playerId);
        // Wave 3A fix: officer-tier fields on ANOTHER player need the lenient cover moderation uses, so a park officer
        // cannot rename or requalify a Monarch (or a park create holder) homed in their park. Self PATCH is unchanged.
        if ($ctx->actorId() !== $playerId) {
            $officerFields = array_keys(array_filter(self::PROFILE, static fn (array $f): bool => $f[0] === Tier::OFFICER));
            $sent = array_values(array_intersect($officerFields, array_keys($in)));
            if ($sent !== [] && !$ctx->domain(\ApiDataPlayerModeration::class)->authority_covered($ctx->actorId(), $playerId)) {
                PlayerWriteGuard::forbidden($sent[0], 'This player holds officer authority you do not hold or cover, so only someone who does (or an ORK admin) may change their officer fields.');
            }
        }
        if (array_key_exists('email', $in)) {
            PlayerWriteGuard::refuseUncoveredGrants($ctx, $playerId, 'email');
        }

        $fields = [];
        foreach ($in as $prop => $value) {
            $fields[self::PROFILE[$prop][1]] = self::domainValue($prop, $value);
        }
        if ($fields !== []) {
            $r = $ctx->domain(\ApiDataPlayers::class)->update_profile($ctx->token(), $ctx->actorId(), $playerId, $fields);
            PlayerWriteGuard::throwFieldError($r, array_combine(array_column(self::PROFILE, 1), array_keys(self::PROFILE)));
            PlayerWriteGuard::throwForbiddenWithReason($r);
            DomainResult::flat($r)->orThrow();
        }
        return Result::ok($this->profile($ctx, $playerId), 'Player', Subject::player($playerId));
    }

    /** A validated body value as UpdatePlayer stores it: booleans 1/0, a cleared (null) text '', the milestone map as JSON. */
    private static function domainValue(string $prop, mixed $value): mixed
    {
        if ($prop === 'milestone_config') {
            return json_encode((object) array_map(static fn ($v): bool => (bool) $v, (array) $value));
        }
        if ($prop === 'name_font') {
            return $value === null ? '' : self::FONTS[$value];
        }
        if (is_bool($value)) {
            return $value ? 1 : 0;
        }
        return $value ?? '';
    }

    /** The player as GET /v2/players/{player_id} maps them (Player::GetPlayer is not cached, so the write is visible). */
    private function profile(Context $ctx, int $playerId): array
    {
        $result = DomainResult::nested($ctx->domain(\Player::class)->GetPlayer(['MundaneId' => $playerId, 'Token' => $ctx->token()]))->orThrow();
        return PlayerMapping::player((array) ($result->payload()['Player'] ?? []));
    }

    private static function invalid(string $field, string $code, string $message): Problem
    {
        return new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Validation failed', null, [
            ['field' => 'body.' . $field, 'code' => $code, 'message' => $message],
        ]);
    }
}

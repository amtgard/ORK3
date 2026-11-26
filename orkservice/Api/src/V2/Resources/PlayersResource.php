<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\Cursor;
use Ork\Api\Kernel\DomainResult;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\Kernel\Subject;

/**
 * Players family (catalog section 3): profile, attendance and officer notes. This is the reference resource
 * every fan-out task copies, so each pattern appears once:
 *
 *   - get()             public read with tiered fields and named visibility rules; a NESTED domain return.
 *   - listAttendance()  keyset pagination through a signed Cursor and an ApiData* query.
 *
 * A handler maps input, calls the domain, maps output. It never queries the database, never decides who may
 * call it (the route's x-ork-policy did that before the handler ran) and never filters fields by viewer (the
 * Presenter does that from each schema property's x-ork-visibility and the Subject the handler returns).
 * Identity comes from $ctx (actorId(), token()), never from the request.
 */
final class PlayersResource
{
    /** Page size when the client sends no `limit` (the shared Limit parameter's default). */
    private const DEFAULT_LIMIT = 50;

    #[OA\Get(
        path: '/v2/players/{player_id}',
        operationId: 'getPlayer',
        summary: 'Get a player\'s profile',
        description: 'Returns the profile of one player: persona, home park and kingdom, status flags, the about texts and '
            . 'the heraldry and photo URLs. Real names and email follow the player\'s own opt-ins and are only shown to signed-in '
            . 'viewers (always to the player, an officer over their home park or kingdom, and admins); other name, waiver flag, '
            . 'restriction and suspension detail are for the player, those officers and admins only. A restricted player is not '
            . 'hidden: only their names and email are. Awards, classes and attendance are separate operations. '
            . 'Any application key may call it; send a session token as well to see what that player may see.',
        tags: ['Players'],
        security: [['orkKey' => []], ['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/PlayerId')],
        responses: [
            new OA\Response(response: 200, description: 'The player.', content: new OA\JsonContent(ref: '#/components/schemas/PlayerEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'players:read',
            // `player` makes the policy answer 404 for an unknown id before the handler runs.
            'ork-policy' => ['name' => 'key', 'player' => 'path.player_id'],
            'ork-cost' => 1,
            // A person-level route: charged at least cost 5 while the caller sends no session token.
            'ork-person-level' => true,
            'ork-replaces' => ['Player/GetPlayer'],
        ]
    )]
    public function get(Request $request, Context $ctx): Result
    {
        $playerId = $request->params['player_id'];
        // GetPlayer returns ['Status' => Success(), 'Player' => [...]]: a NESTED status, so DomainResult::nested.
        // (Pick nested/flat/raw from what the method really returns; never guess. Misreading a flat status as
        // nested once caused double award grants.) The actor's token is passed so the domain applies the same
        // name/email exposure the website would; the Presenter then filters again by the viewer's tiers.
        $result = DomainResult::nested($ctx->domain(\Player::class)->GetPlayer([
            'MundaneId' => $playerId,
            'Token' => $ctx->token(),
        ]))->orThrow();
        $p = (array) ($result->payload()['Player'] ?? []);

        // Subject::player() is what lets the Presenter compute self/officer/admin for this player and read the
        // player's opt-ins for the named rules.
        return Result::ok(self::mapPlayer($p), 'Player', Subject::player($playerId));
    }

    #[OA\Get(
        path: '/v2/players/{player_id}/attendance',
        operationId: 'listPlayerAttendance',
        summary: 'List a player\'s attendance',
        description: 'Returns the player\'s sign-ins, newest first (by date, then by record id), one page at a time: where, '
            . 'when, the class played and the credits earned. The sign-in note and who entered it, and how, are shown only to an '
            . 'officer over the player\'s home park or kingdom and to admins. Pages are stable: records added while a client pages '
            . 'through never repeat or shift a row. Any application key may call it.',
        tags: ['Players'],
        security: [['orkKey' => []], ['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/PlayerId'),
            new OA\Parameter(ref: '#/components/parameters/Limit'),
            new OA\Parameter(ref: '#/components/parameters/Cursor'),
        ],
        responses: [
            new OA\Response(response: 200, description: 'One page of sign-ins.', content: new OA\JsonContent(ref: '#/components/schemas/PlayerAttendanceEntryListEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'attendance:read',
            'ork-policy' => ['name' => 'key', 'player' => 'path.player_id'],
            'ork-cost' => 1,
            'ork-person-level' => true,
            'ork-replaces' => ['Player/AttendanceForPlayer', 'Player/GetPlayerAttendanceList'],
        ]
    )]
    public function listAttendance(Request $request, Context $ctx): Result
    {
        $playerId = $request->params['player_id'];
        $query = $request->input['query'];
        $limit = (int) ($query['limit'] ?? self::DEFAULT_LIMIT);

        // Keyset pagination: the cursor is signed and bound to this operation and its filters (here the player),
        // so a cursor from another player's list or another operation is 400 invalid_cursor, never a data leak.
        // The position inside it is (date, attendance_id) of the last row of the previous page.
        $filters = ['player_id' => $playerId];
        $after = null;
        if (isset($query['cursor'])) {
            $pos = Cursor::decode((string) $query['cursor'], 'listPlayerAttendance', $filters);
            if (!is_string($pos['date'] ?? null) || !is_int($pos['id'] ?? null)) {
                throw new Problem(400, ErrorCodes::INVALID_CURSOR, 'Invalid cursor', 'Malformed cursor.');
            }
            $after = ['date' => $pos['date'], 'id' => $pos['id']];
        }

        // New SQL lives in system/lib/ork3/class.ApiData<Family>.php; it returns plain arrays.
        $page = $ctx->domain(\ApiDataPlayers::class)->attendance_page($playerId, $limit, $after);
        $next = $page['next'] === null ? null : Cursor::encode($page['next'], 'listPlayerAttendance', $filters);

        return Result::collection(
            array_map(self::mapAttendance(...), $page['rows']),
            'PlayerAttendanceEntry',
            $next,
            // Every item is about this player: the officer-tier fields are decided against their home park.
            static fn (): Subject => Subject::player($playerId)
        );
    }

    // ---- output mapping (domain keys -> schema properties; values the schema calls nullable become null) ----------

    private static function mapPlayer(array $p): array
    {
        $pronouns = self::text($p['PronounCustomText'] ?? null) ?? self::text($p['PronounText'] ?? null);

        return [
            'player_id' => (int) ($p['MundaneId'] ?? 0),
            'persona' => (string) ($p['Persona'] ?? ''),
            'park_id' => self::id($p['ParkId'] ?? null),
            'kingdom_id' => self::id($p['KingdomId'] ?? null),
            'active' => (int) ($p['Active'] ?? 0) === 1,
            'suspended' => (int) ($p['Suspended'] ?? 0) === 1,
            'is_legend' => (int) ($p['IsLegend'] ?? 0) === 1,
            'legend_year' => self::id($p['LegendYear'] ?? null),
            'pronouns' => $pronouns,
            'park_member_since' => self::text($p['ParkMemberSince'] ?? null), // the Presenter turns a zero date into null
            'about_persona' => self::text($p['AboutPersona'] ?? null),
            'about_story' => self::text($p['AboutStory'] ?? null),
            'heraldry_url' => (int) ($p['HasHeraldry'] ?? 0) === 1 ? self::text($p['Heraldry'] ?? null) : null,
            'image_url' => (int) ($p['HasImage'] ?? 0) === 1 ? self::text($p['Image'] ?? null) : null,
            'given_name' => self::text($p['GivenName'] ?? null),
            'surname' => self::text($p['Surname'] ?? null),
            'email' => self::text($p['Email'] ?? null),
            'other_name' => self::text($p['OtherName'] ?? null),
            'waivered' => (int) ($p['Waivered'] ?? 0) === 1,
            'restricted' => (int) ($p['Restricted'] ?? 0) === 1,
            'suspended_at' => self::text($p['SuspendedAt'] ?? null),
            'suspended_until' => self::text($p['SuspendedUntil'] ?? null),
            'suspension_reason' => self::text($p['Suspension'] ?? null),
            // Deliberately absent: UserName, PasswordExpires, Waiver (the waiver image URL), WaiverExt.
        ];
    }

    private static function mapAttendance(array $r): array
    {
        $method = (string) ($r['entry_method'] ?? '');
        return [
            'attendance_id' => (int) $r['attendance_id'],
            'date' => (string) $r['date'],
            'park_id' => self::id($r['park_id'] ?? null),
            'park_name' => self::text($r['park_name'] ?? null),
            'kingdom_id' => self::id($r['kingdom_id'] ?? null),
            'kingdom_name' => self::text($r['kingdom_name'] ?? null),
            'event_id' => self::id($r['event_id'] ?? null),
            'event_name' => self::text($r['event_name'] ?? null),
            'occurrence_id' => self::id($r['event_calendardetail_id'] ?? null),
            'class_id' => (int) ($r['class_id'] ?? 0),
            'class_name' => self::text($r['class_name'] ?? null),
            'flavor' => self::text($r['flavor'] ?? null),
            'credits' => (float) ($r['credits'] ?? 0),
            'online' => (int) ($r['online'] ?? 0) === 1,
            'note' => self::text($r['note'] ?? null),
            'entered_by_id' => self::id($r['by_whom_id'] ?? null),
            'entered_by' => self::text($r['entered_by'] ?? null),
            'entry_method' => $method !== '' ? $method : 'manual',
        ];
    }

    /** A legacy id column: 0 and empty mean "none". */
    private static function id(mixed $v): ?int
    {
        return is_numeric($v) && (int) $v > 0 ? (int) $v : null;
    }

    /** A legacy text column: '' means "none". */
    private static function text(mixed $v): ?string
    {
        if ($v === null) {
            return null;
        }
        $s = (string) $v;
        return trim($s) === '' ? null : $s;
    }
}

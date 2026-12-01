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
 *   - the notes routes  an officer-only sub-resource; a child id checked by the policy's fact reference with
 *                       `parent`; writes delegated to the domain and unwrapped with DomainResult::flat; a read of
 *                       a bare-list domain method with DomainResult::raw.
 *
 * A handler maps input, calls the domain, maps output. It never queries the database, never decides who may
 * call it (the route's x-ork-policy did that before the handler ran) and never filters fields by viewer (the
 * Presenter does that from each schema property's x-ork-visibility and the Subject the handler returns).
 * Identity comes from $ctx (actorId(), token()), never from the request.
 */
final class PlayersResource
{
    /** Fallback only: the validator already applies the shared Limit parameter's default (OpenApi.php) and its 1..200 bounds. */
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

    // ---- officer notes: an officer-only sub-resource with writes delegated to the domain ----------------------
    //
    // Policy on every notes route: player.officer(edit), i.e. edit authority over the player's home park (cascading
    // to its kingdom and to admins). Scope players:sensitive is checked first, so a key without it is 403
    // insufficient_scope whoever the actor is. Reading notes writes one request.read_sensitive audit row and every
    // write one request.write row (WriteAudit, automatic from the scope and the method).
    //
    // Routes under /notes/{note_id} pass the policy a FACT REFERENCE with `parent`: the note's owner is looked up
    // through ApiFacts::note_scope and must equal path.player_id, else 404 before the handler runs. The handler
    // therefore never checks that a note belongs to the player.
    //
    // The domain writes (Player::AddNote, EditNote, RemoveNote, ClearNotes) return a FLAT status:
    // Success()/NoAuthorization()/InvalidParameter() = ['Status' => int, 'Error', 'Detail'] (class.Player.php,
    // Common.definitions.php). They are unwrapped with DomainResult::flat(...)->orThrow(), which maps a domain
    // refusal to the plan 3.8 status (5 -> 403 forbidden, e.g. a park officer writing on a Legend; 4 -> 422).
    // The domain re-checks authority itself with the actor's token; the policy is not a substitute for it.

    private const NOTE_POLICY = ['name' => 'player.officer', 'player' => 'path.player_id', 'role' => 'edit'];
    private const NOTE_CHILD_POLICY = [
        'name' => 'player.officer',
        'player' => ['fact' => 'note', 'id' => 'path.note_id', 'field' => 'player_id', 'parent' => 'path.player_id'],
        'role' => 'edit',
    ];
    /** Hard cap on one notes response. Player::GetNotes has no LIMIT; the largest player today has 75 notes. */
    private const MAX_NOTES = 500;

    #[OA\Get(
        path: '/v2/players/{player_id}/notes',
        operationId: 'listPlayerNotes',
        summary: 'List officer notes on a player',
        description: 'Returns the notes officers have recorded about the player, newest first (at most 500). Only officers '
            . 'with edit authority over the player\'s home park (or its kingdom) and ORK admins may call this; the player '
            . 'themself may not. Notes are never public. Each call is recorded in the audit log.',
        tags: ['Players'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/PlayerId')],
        responses: [
            new OA\Response(response: 200, description: 'The notes, newest first.', content: new OA\JsonContent(ref: '#/components/schemas/PlayerNoteListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'players:sensitive', 'ork-policy' => self::NOTE_POLICY, 'ork-cost' => 1, 'ork-person-level' => true, 'ork-replaces' => ['Player/GetNotes']]
    )]
    public function listNotes(Request $request, Context $ctx): Result
    {
        $playerId = $request->params['player_id'];
        $notes = $this->notesOf($ctx, $playerId);
        return Result::collection(
            array_slice($notes, 0, self::MAX_NOTES),
            'PlayerNote',
            null,
            static fn (): Subject => Subject::player($playerId),
            ['count' => count($notes)]
        );
    }

    #[OA\Post(
        path: '/v2/players/{player_id}/notes',
        operationId: 'createPlayerNote',
        summary: 'Add an officer note to a player',
        description: 'Records a new note about the player and returns it. The note is attributed to the signed-in officer. '
            . 'Only officers with edit authority over the player\'s home park (or its kingdom) and ORK admins may call this; '
            . 'a Legend\'s notes can only be changed by kingdom officers and admins (403 otherwise).',
        tags: ['Players'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/PlayerId'),
            new OA\Parameter(
                name: 'Idempotency-Key',
                in: 'header',
                required: false,
                description: 'Optional client-chosen unique key (a UUID is ideal). A retry with the same key and body replays the stored response with `Idempotent-Replayed: true` and creates no second note; a different body under the same key is `422 idempotency_key_reuse`; a retry while the first request is still running is `409 idempotency_in_progress`.',
                schema: new OA\Schema(type: 'string', minLength: 8, maxLength: 128, example: '6f1c2a5e-4b7d-4c1e-9a3f-2d8e7b6c5a41')
            ),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/PlayerNoteInput')),
        responses: [
            new OA\Response(
                response: 201,
                description: 'The note was created.',
                headers: [
                    new OA\Header(header: 'Location', description: 'Path of the new note.', schema: new OA\Schema(type: 'string')),
                    new OA\Header(header: 'Idempotent-Replayed', description: 'The string `true`, present only when this response is a replay of an earlier request with the same Idempotency-Key.', schema: new OA\Schema(type: 'string', enum: ['true'])),
                ],
                content: new OA\JsonContent(ref: '#/components/schemas/PlayerNoteEnvelope')
            ),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'players:sensitive', 'ork-policy' => self::NOTE_POLICY, 'ork-cost' => 1, 'ork-person-level' => true, 'ork-idempotent' => 'optional', 'ork-replaces' => ['Player/AddNote']]
    )]
    public function createNote(Request $request, Context $ctx): Result
    {
        $playerId = $request->params['player_id'];
        $in = $request->input['body'];
        // Free text reaches the legacy method here; AddNote stores it through yapo's bound save(), never in SQL text.
        $created = DomainResult::flat($ctx->domain(\Player::class)->AddNote([
            'Token' => $ctx->token(),
            'MundaneId' => $playerId,
            'Note' => $in['title'],
            'Description' => $in['description'] ?? '',
            'Date' => $in['date'],
            'DateComplete' => $in['date_complete'] ?? '',
            // The author is the actor (website parity: PlayerAjax addnote stores the officer's player id).
            'GivenBy' => (string) $ctx->actorId(),
        ]))->orThrow();
        $noteId = (int) $created->detail(); // Success($note_id): the new id is the flat result's Detail

        return Result::created(
            $this->noteOf($ctx, $playerId, $noteId),
            'PlayerNote',
            "/api/v2/players/$playerId/notes/$noteId",
            Subject::player($playerId)
        );
    }

    #[OA\Patch(
        path: '/v2/players/{player_id}/notes/{note_id}',
        operationId: 'updatePlayerNote',
        summary: 'Change an officer note',
        description: 'Changes the properties sent and leaves the others as they are (`date_complete: null` clears it); '
            . 'returns the note. Only officers with edit authority over the player\'s home park (or its kingdom) and ORK admins '
            . 'may call this. A note id that does not belong to this player is 404.',
        tags: ['Players'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/PlayerId'), new OA\Parameter(ref: '#/components/parameters/NoteId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/PlayerNotePatch')),
        responses: [
            new OA\Response(response: 200, description: 'The changed note.', content: new OA\JsonContent(ref: '#/components/schemas/PlayerNoteEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'players:sensitive', 'ork-policy' => self::NOTE_CHILD_POLICY, 'ork-cost' => 1, 'ork-person-level' => true, 'ork-replaces' => ['Player/EditNote']]
    )]
    public function updateNote(Request $request, Context $ctx): Result
    {
        $playerId = $request->params['player_id'];
        $noteId = $request->params['note_id'];
        $in = $request->input['body'];
        // EditNote replaces every field, so PATCH merges the body over the stored note first.
        $current = $this->noteOf($ctx, $playerId, $noteId);
        $merged = [
            'title' => $in['title'] ?? $current['title'],
            'description' => $in['description'] ?? (string) $current['description'],
            'date' => $in['date'] ?? self::storedDate($current['date']),
            'date_complete' => array_key_exists('date_complete', $in) ? $in['date_complete'] : self::storedDate($current['date_complete']),
        ];
        DomainResult::flat($ctx->domain(\Player::class)->EditNote([
            'Token' => $ctx->token(),
            'NotesId' => $noteId,
            'MundaneId' => $playerId,
            'Note' => $merged['title'],
            'Description' => $merged['description'],
            'Date' => $merged['date'] ?? '',
            'DateComplete' => $merged['date_complete'] ?? '',
        ]))->orThrow();

        return Result::ok($this->noteOf($ctx, $playerId, $noteId), 'PlayerNote', Subject::player($playerId));
    }

    #[OA\Delete(
        path: '/v2/players/{player_id}/notes/{note_id}',
        operationId: 'deletePlayerNote',
        summary: 'Delete an officer note',
        description: 'Deletes one note (the deletion is recorded in the ORK audit trail with the note\'s content). Only '
            . 'officers with edit authority over the player\'s home park (or its kingdom) and ORK admins may call this. '
            . 'A note id that does not belong to this player is 404.',
        tags: ['Players'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/PlayerId'), new OA\Parameter(ref: '#/components/parameters/NoteId')],
        responses: [
            new OA\Response(response: 204, description: 'The note was deleted.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'players:sensitive', 'ork-policy' => self::NOTE_CHILD_POLICY, 'ork-cost' => 1, 'ork-person-level' => true, 'ork-replaces' => ['Player/RemoveNote']]
    )]
    public function deleteNote(Request $request, Context $ctx): Result
    {
        DomainResult::flat($ctx->domain(\Player::class)->RemoveNote([
            'Token' => $ctx->token(),
            'NotesId' => $request->params['note_id'],
            'MundaneId' => $request->params['player_id'],
        ]))->orThrow();
        return Result::noContent();
    }

    #[OA\Delete(
        path: '/v2/players/{player_id}/notes',
        operationId: 'deletePlayerNotes',
        summary: 'Delete all officer notes on a player',
        description: 'Deletes every note on the player (recorded in the ORK audit trail with their content). Only officers '
            . 'with edit authority over the player\'s home park (or its kingdom) and ORK admins may call this. Deleting when '
            . 'there are no notes succeeds.',
        tags: ['Players'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/PlayerId')],
        responses: [
            new OA\Response(response: 204, description: 'The notes were deleted.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'players:sensitive', 'ork-policy' => self::NOTE_POLICY, 'ork-cost' => 1, 'ork-person-level' => true, 'ork-replaces' => ['Player/ClearNotes']]
    )]
    public function deleteNotes(Request $request, Context $ctx): Result
    {
        DomainResult::flat($ctx->domain(\Player::class)->ClearNotes([
            'Token' => $ctx->token(),
            'MundaneId' => $request->params['player_id'],
        ]))->orThrow();
        return Result::noContent();
    }

    /** The player's notes, mapped, newest first. GetNotes returns a bare list (no Status): DomainResult::raw. */
    private function notesOf(Context $ctx, int $playerId): array
    {
        $rows = DomainResult::raw($ctx->domain(\Player::class)->GetNotes(['MundaneId' => $playerId]))->payload();
        $notes = array_map(self::mapNote(...), is_array($rows) ? $rows : []);
        usort($notes, static fn (array $a, array $b): int => [(string) $b['date'], $b['note_id']] <=> [(string) $a['date'], $a['note_id']]);
        return $notes;
    }

    /**
     * One note of the player; the policy has already proved it exists and belongs to them (404 otherwise).
     * Reading one row by listing them all is acceptable ONLY because a player's notes are few (75 at most today) and
     * Player::GetNotes is the domain read; for any larger table, read one row by id through an ApiData* method.
     */
    private function noteOf(Context $ctx, int $playerId, int $noteId): array
    {
        foreach ($this->notesOf($ctx, $playerId) as $note) {
            if ($note['note_id'] === $noteId) {
                return $note;
            }
        }
        throw new Problem(404, ErrorCodes::NOT_FOUND, 'Note not found');
    }

    private static function mapNote(array $n): array
    {
        return [
            'note_id' => (int) $n['NoteId'],
            'title' => (string) $n['Note'],
            'description' => self::text($n['Description'] ?? null),
            'given_by' => self::text($n['GivenBy'] ?? null),
            'date' => self::text($n['Date'] ?? null),             // the Presenter turns a zero date into null
            'date_complete' => self::text($n['DateComplete'] ?? null),
        ];
    }

    /** A stored date to send back to the domain unchanged: '' for none or a legacy zero date. */
    private static function storedDate(?string $d): ?string
    {
        return $d === null || str_starts_with($d, '0000-00-00') ? null : substr($d, 0, 10);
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

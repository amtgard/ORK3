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
use Ork\Api\V2\Support\CourtMapping;

/**
 * Court note writes (catalog section 11, task W-16.4; rulings P3-39, P3-10, P3-13): add, change and delete a note of a court's agenda.
 * Notes are the non-award entries (announcements, officer changeover) that share the running order with the lines and are never
 * part of the grant pipeline. A note has no version in the API: notes carry no `If-Match` (catalog, P3-16).
 *
 * Authorization (P3-10): `Court::*` checks NOTHING, so the route's static policy is the whole gate: `court.manage` on the path court
 * (`Court::canManage` on the court's own kingdom and park). A note id is proved to belong to the path court by a fact reference
 * (`court_note`, parent `path.court_id`): a note of another court is 404 whoever asks; a refused caller gets 403 for an existing
 * court and 404 for an unknown one (CO-4). `ApiDataCourts` checks the note against the court again.
 *
 * Per-call status map (P3-06), every call through `ApiDataCourts`, which returns the standard FLAT status (0, -1 -> 404, 3 -> 409,
 * 4 -> 422):
 *   add_note     Court::addNote (the note array, or false for a blank title): 0 -> 201 with the re-read note; 3 (complete court) -> 409; 4 -> 422.
 *   update_note  Court::updateNote (bool; it rewrites title AND details, so the wrapper overlays the sent keys on the stored note): 0 -> 200;
 *                -1 -> 404; 3 -> 409; 4 -> 422.
 *   delete_note  Court::removeNote (void): 0 -> 204; -1 -> 404; 3 -> 409.
 * Domain request keys sent (P3-12), built key by key from validated input, never the body: addNote `court_id`, `title`, `details`,
 * `position` (`top`|`bottom`), `created_by` (the ACTOR); updateNote `court_note_id`, `title`, `details`; removeNote `court_note_id`.
 * Every note write is refused on a complete court (the website refuses them too). Idempotency is optional on the add.
 */
final class CourtNotesWriteResource
{
    private const COURT_POLICY = ['name' => 'court.manage', 'court' => 'path.court_id'];
    /** The note's own court, proved to be the path court (a note of another court is 404). */
    private const NOTE_POLICY = [
        'name' => 'court.manage',
        'court' => ['fact' => 'court_note', 'id' => 'path.court_note_id', 'field' => 'court_id', 'parent' => 'path.court_id'],
    ];

    #[OA\Post(
        path: '/v2/courts/{court_id}/notes',
        operationId: 'createCourtNote',
        summary: 'Add a note to a court',
        description: 'Adds a note (an announcement or reminder, never an award) to the top or bottom of the court\'s running order and returns it. The title is '
            . 'required, at most 150 characters (422). The note is attributed to the caller. A complete court takes no new notes (409). Allowed for whoever '
            . 'manages courts there; anyone else gets 403 and an unknown court 404. An Idempotency-Key is optional: without one, a retried request adds a '
            . 'second note. The Location header names the new note.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/CourtId'), new OA\Parameter(ref: '#/components/parameters/IdempotencyKeyOptional')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/CourtNoteInput')),
        responses: [
            new OA\Response(
                response: 201,
                description: 'The note was added.',
                headers: [
                    new OA\Header(header: 'Location', description: 'Path of the new note.', schema: new OA\Schema(type: 'string')),
                    new OA\Header(header: 'Idempotent-Replayed', description: 'The string `true`, present only when this response replays an earlier request with the same Idempotency-Key.', schema: new OA\Schema(type: 'string', enum: ['true'])),
                ],
                content: new OA\JsonContent(ref: '#/components/schemas/CourtNoteEnvelope')
            ),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'courts:write', 'ork-policy' => self::COURT_POLICY, 'ork-cost' => 1, 'ork-idempotent' => 'optional', 'ork-replaces' => ['Court/AddNote']]
    )]
    public function createCourtNote(Request $request, Context $ctx): Result
    {
        $courtId = $request->params['court_id'];
        $in = $request->input['body'];
        $data = $ctx->domain(\ApiDataCourts::class);
        $id = (int) DomainResult::flat($data->add_note($ctx->actorId(), $courtId, (string) $in['title'], (string) ($in['details'] ?? ''), (string) ($in['position'] ?? 'bottom')))->orThrow()->detail();

        return Result::created(self::readBack($ctx, $courtId, $id), 'CourtNote', "/api/v2/courts/$courtId/notes/$id", Subject::none());
    }

    #[OA\Patch(
        path: '/v2/courts/{court_id}/notes/{court_note_id}',
        operationId: 'updateCourtNote',
        summary: 'Change a court note',
        description: 'Changes a note\'s title or details and returns it; only the properties you send change. The title cannot be emptied (422). A note\'s '
            . 'place in the running order changes through the reorder route. There is no If-Match: two simultaneous changes of one note, each changing '
            . 'other properties, can overwrite one another. A complete court cannot be changed (409). Allowed for whoever manages courts there; anyone else '
            . 'gets 403, and an unknown court, or a note that is not on this court, 404.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/CourtId'), new OA\Parameter(ref: '#/components/parameters/CourtNoteId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/CourtNotePatchInput')),
        responses: [
            new OA\Response(response: 200, description: 'The note as it now stands.', content: new OA\JsonContent(ref: '#/components/schemas/CourtNoteEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'courts:write', 'ork-policy' => self::NOTE_POLICY, 'ork-cost' => 1, 'ork-replaces' => ['Court/UpdateNote']]
    )]
    public function updateCourtNote(Request $request, Context $ctx): Result
    {
        $courtId = $request->params['court_id'];
        $noteId = $request->params['court_note_id'];
        $in = $request->input['body'];
        $changes = [];
        foreach (['title', 'details'] as $k) {
            if (array_key_exists($k, $in)) {
                $changes[$k] = $in[$k];
            }
        }
        if ($changes === []) {
            throw new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Validation failed', null, [
                ['field' => 'body', 'code' => 'required', 'message' => 'Send at least one property to change.'],
            ]);
        }
        DomainResult::flat($ctx->domain(\ApiDataCourts::class)->update_note($courtId, $noteId, $changes))->orThrow();

        return Result::ok(self::readBack($ctx, $courtId, $noteId), 'CourtNote', Subject::none());
    }

    #[OA\Delete(
        path: '/v2/courts/{court_id}/notes/{court_note_id}',
        operationId: 'deleteCourtNote',
        summary: 'Remove a note from a court',
        description: 'Removes a note from the court\'s agenda. A complete court cannot be changed (409). Allowed for whoever manages courts there; anyone else '
            . 'gets 403, and an unknown court, or a note that is not on this court (or already removed), 404.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/CourtId'), new OA\Parameter(ref: '#/components/parameters/CourtNoteId')],
        responses: [
            new OA\Response(response: 204, description: 'The note was removed.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'courts:write', 'ork-policy' => self::NOTE_POLICY, 'ork-cost' => 1, 'ork-replaces' => ['Court/RemoveNote']]
    )]
    public function deleteCourtNote(Request $request, Context $ctx): Result
    {
        DomainResult::flat($ctx->domain(\ApiDataCourts::class)->delete_note($request->params['court_id'], $request->params['court_note_id']))->orThrow();

        return Result::noContent();
    }

    /** The note as `GET /courts/{id}/notes` presents it, through the uncached domain getter (P3-14). @return array<string,mixed> */
    private static function readBack(Context $ctx, int $courtId, int $noteId): array
    {
        $n = $ctx->domain(\ApiDataCourts::class)->note_view($courtId, $noteId);
        if ($n === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Court note not found');
        }

        return CourtMapping::mapNote($n);
    }
}

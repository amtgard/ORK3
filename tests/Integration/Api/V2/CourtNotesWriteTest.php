<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/W16CourtsWriteFixture.php';

/**
 * W-16.4 (court note writes). Run `php tools/api-spec/build.php` first: assertBoundary reads the built spec.
 *
 * World: W16CourtsWriteFixture. Every count and snapshot is scoped to the fixture's own kingdoms.
 */
final class CourtNotesWriteTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['courts:write']];

    private ApiFactsFixture $fx;
    private W16CourtsWriteFixture $w;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx = new ApiFactsFixture($this->pdo);
        $this->w = new W16CourtsWriteFixture($this->fx, $this->pdo);
    }

    protected function tearDown(): void
    {
        if (isset($this->w)) {
            $this->w->cleanup();
            unset($this->w, $this->fx);
        }
        parent::tearDown();
    }

    private function send(string $method, string $path, ?int $actor, ?array $body = null, array $opts = []): \Ork\Api\Kernel\Response
    {
        return $this->call($method, $path, ['key' => $opts['key'] ?? self::KEY]
            + ($body !== null ? ['body' => $body] : []) + ($actor !== null ? ['actor' => $actor] : []) + ($opts['headers'] ?? []));
    }

    public function testBoundaryCases(): void
    {
        $w = $this->w;
        $this->assertBoundary('createCourtNote', ['court_id' => $w->court], ['title' => 'Hello']);
        $this->assertBoundary('updateCourtNote', ['court_id' => $w->court, 'court_note_id' => $w->note1], ['title' => 'x']);
        $this->assertBoundary('deleteCourtNote', ['court_id' => $w->court, 'court_note_id' => $w->note1]);
    }

    // ---- POST -------------------------------------------------------------------------------------------------------

    public function testCreateAtTheBottomAndTheTopAttributedToTheActor(): void
    {
        $w = $this->w;
        $r = $this->send('POST', "/v2/courts/{$w->court}/notes", $w->officer, ['title' => '  Closing words ', 'details' => 'Thank the hosts.']);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'CourtNote');
        $d = $this->json($r)['data'];
        $this->assertSame("/api/v2/courts/{$w->court}/notes/{$d['court_note_id']}", $this->header($r, 'Location'));
        $this->assertSame('Closing words', $d['title']);
        $this->assertSame('Thank the hosts.', $d['details']);
        $this->assertSame(30, $d['sort_order'], 'after the last line (20)');
        $this->assertSame((string) $w->officer, (string) $w->noteRow($d['court_note_id'])['created_by']);
        $top = $this->json($this->send('POST', "/v2/courts/{$w->court}/notes", $w->officer, ['title' => 'Welcome', 'position' => 'top']))['data'];
        $this->assertSame(-5, $top['sort_order'], 'before the first entry (the note at 5)');
        $this->assertNull($top['details']);
        // The same body as GET /notes.
        $list = $this->json($this->call('GET', "/v2/courts/{$w->court}/notes", ['key' => ['key_type' => 'secret', 'scopes' => ['courts:read']], 'actor' => $w->officer]))['data'];
        $this->assertContains($d, $list);
        $this->assertContains($top, $list);
    }

    public function testCreateValidationCrossTenantAndCompleteCourt(): void
    {
        $w = $this->w;
        $before = $w->snapshot();
        foreach ([['title' => ''], ['title' => '   '], ['title' => str_repeat('a', 151)], ['details' => 'x'], ['title' => 'T', 'position' => 'middle'], ['title' => 'T', 'sort_order' => 1], ['title' => 5]] as $body) {
            $this->assertProblem($this->send('POST', "/v2/courts/{$w->court}/notes", $w->officer, $body), 422, 'validation_failed');
        }
        $this->assertProblem($this->send('POST', "/v2/courts/{$w->done}/notes", $w->officer, ['title' => 'Late']), 409, 'conflict');
        $this->assertProblem($this->send('POST', "/v2/courts/{$w->court}/notes", $w->stranger, ['title' => 'x']), 403, 'forbidden');
        $this->assertProblem($this->send('POST', "/v2/courts/{$w->court}/notes", $w->farOfficer, ['title' => 'x']), 403, 'forbidden');
        $this->assertProblem($this->send('POST', "/v2/courts/{$w->far}/notes", $w->officer, ['title' => 'x']), 403, 'forbidden');
        $this->assertProblem($this->send('POST', "/v2/courts/{$w->court}/notes", $w->parkOfficer, ['title' => 'x']), 403, 'forbidden');
        $this->assertProblem($this->send('POST', '/v2/courts/2147000000/notes', $w->officer, ['title' => 'x']), 404, 'not_found');
        $this->assertSame($before, $w->snapshot());
    }

    public function testIdempotencyIsOptionalAndAReplayAddsOneNote(): void
    {
        $w = $this->w;
        $idem = 'w16-note-' . bin2hex(random_bytes(8));
        $opts = ['headers' => ['headers' => ['Idempotency-Key' => $idem]]];
        try {
            $first = $this->send('POST', "/v2/courts/{$w->court}/notes", $w->officer, ['title' => 'Replay me'], $opts);
            $second = $this->send('POST', "/v2/courts/{$w->court}/notes", $w->officer, ['title' => 'Replay me'], $opts);
            $this->assertSame(201, $first->status, (string) $first->body);
            $this->assertSame(201, $second->status);
            $this->assertSame('true', $this->header($second, 'Idempotent-Replayed'));
            $this->assertSame($this->json($first)['data']['court_note_id'], $this->json($second)['data']['court_note_id']);
            $this->assertCount(2, $w->notes($w->court));
            $this->assertProblem($this->send('POST', "/v2/courts/{$w->court}/notes", $w->officer, ['title' => 'Other'], $opts), 422, 'idempotency_key_reuse');
        } finally {
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'api_idempotency WHERE idem_key_hash = ?')->execute([hash('sha256', $idem)]);
        }
    }

    // ---- PATCH ------------------------------------------------------------------------------------------------------

    public function testPatchChangesOnlyTheSentKeys(): void
    {
        $w = $this->w;
        $path = "/v2/courts/{$w->court}/notes/{$w->note1}";
        $r = $this->send('PATCH', $path, $w->officer, ['details' => 'Welcome everyone']);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'CourtNote');
        $d = $this->json($r)['data'];
        $this->assertSame('Opening', $d['title'], 'an unsent key is left alone');
        $this->assertSame('Welcome everyone', $d['details']);
        $this->assertSame(5, $d['sort_order']);
        $d = $this->json($this->send('PATCH', $path, $w->officer, ['title' => 'Opening remarks', 'details' => '']))['data'];
        $this->assertSame('Opening remarks', $d['title']);
        $this->assertNull($d['details']);
        $this->assertSame(3, (int) $w->noteRow($w->note1)['row_version'], 'each change bumps the note version the heartbeat folds in');
    }

    public function testPatchRefusalsAndCrossTenantChangeNothing(): void
    {
        $w = $this->w;
        $before = $w->snapshot();
        $path = "/v2/courts/{$w->court}/notes/{$w->note1}";
        foreach ([[], ['title' => ''], ['title' => str_repeat('a', 151)], ['sort_order' => 1], ['created_by' => $w->officer]] as $body) {
            $this->assertProblem($this->send('PATCH', $path, $w->officer, $body), 422, 'validation_failed');
        }
        $this->assertProblem($this->send('PATCH', "/v2/courts/{$w->done}/notes/{$w->doneNote}", $w->officer, ['title' => 'Rewrite']), 409, 'conflict');
        $this->assertProblem($this->send('PATCH', "/v2/courts/{$w->court}/notes/{$w->farNote}", $w->officer, ['title' => 'x']), 404, 'not_found');
        $this->assertProblem($this->send('PATCH', "/v2/courts/{$w->court}/notes/{$w->doneNote}", $w->officer, ['title' => 'x']), 404, 'not_found');
        $this->assertProblem($this->send('PATCH', "/v2/courts/{$w->court}/notes/2147000000", $w->officer, ['title' => 'x']), 404, 'not_found');
        $this->assertProblem($this->send('PATCH', $path, $w->stranger, ['title' => 'x']), 403, 'forbidden');
        $this->assertProblem($this->send('PATCH', $path, $w->farOfficer, ['title' => 'x']), 403, 'forbidden');
        $this->assertProblem($this->send('PATCH', "/v2/courts/{$w->far}/notes/{$w->farNote}", $w->officer, ['title' => 'x']), 403, 'forbidden');
        $this->assertSame($before, $w->snapshot());
    }

    // ---- DELETE -----------------------------------------------------------------------------------------------------

    public function testDeleteRemovesTheNoteOnceAndRefusesTheRest(): void
    {
        $w = $this->w;
        $before = $w->snapshot();
        $this->assertProblem($this->send('DELETE', "/v2/courts/{$w->done}/notes/{$w->doneNote}", $w->officer), 409, 'conflict');
        $this->assertProblem($this->send('DELETE', "/v2/courts/{$w->court}/notes/{$w->farNote}", $w->officer), 404, 'not_found');
        $this->assertProblem($this->send('DELETE', "/v2/courts/{$w->court}/notes/{$w->note1}", $w->stranger), 403, 'forbidden');
        $this->assertProblem($this->send('DELETE', "/v2/courts/{$w->far}/notes/{$w->farNote}", $w->officer), 403, 'forbidden');
        $this->assertSame($before, $w->snapshot());
        $r = $this->send('DELETE', "/v2/courts/{$w->court}/notes/{$w->note1}", $w->officer);
        $this->assertSame(204, $r->status, (string) $r->body);
        $this->assertNull($w->noteRow($w->note1));
        $this->assertProblem($this->send('DELETE', "/v2/courts/{$w->court}/notes/{$w->note1}", $w->officer), 404, 'not_found');
    }

    // ---- keys -------------------------------------------------------------------------------------------------------

    public function testAnActingKeyWritesAsItsOwner(): void
    {
        $w = $this->w;
        $key = ['key_type' => 'secret', 'scopes' => ['courts:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $w->officer];
        $r = $this->send('POST', "/v2/courts/{$w->court}/notes", null, ['title' => 'Acting'], ['key' => $key]);
        $this->assertSame(201, $r->status, (string) $r->body);
        $id = $this->json($r)['data']['court_note_id'];
        $this->assertSame((string) $w->officer, (string) $w->noteRow($id)['created_by']);
        $audit = array_values(array_filter($this->auditRows((string) $this->lastRequest->requestId), static fn (array $a): bool => $a['event'] === 'request.write'));
        $this->assertCount(1, $audit);
        $this->assertSame((string) $w->officer, (string) $audit[0]['actor_mundane_id']);
        $this->assertSame('createCourtNote', $audit[0]['operation']);
        $far = ['key_type' => 'secret', 'scopes' => ['courts:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $w->farOfficer];
        $this->assertProblem($this->send('DELETE', "/v2/courts/{$w->court}/notes/$id", null, null, ['key' => $far]), 403, 'forbidden');
        $this->assertSame(204, $this->send('DELETE', "/v2/courts/{$w->court}/notes/$id", null, null, ['key' => $key])->status);
    }
}

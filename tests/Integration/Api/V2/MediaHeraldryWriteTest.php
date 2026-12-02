<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/W14MediaTestCase.php';

/**
 * W-14.1: PUT and DELETE /{players,parks,kingdoms,units,events}/{id}/heraldry (ten operations, two shared handlers).
 * Every upload test removes its files (fixture cleanup); counts are scoped to fixture ids.
 */
final class MediaHeraldryWriteTest extends W14MediaTestCase
{
    private const ENTITIES = ['player', 'park', 'kingdom', 'unit', 'event'];

    private function url(string $entity, int $id): string
    {
        return "/v2/{$entity}s/$id/heraldry";
    }

    private function put(string $entity, int $id, string $bytes, int $actor, array $opts = [], string $partType = 'image/png'): \Ork\Api\Kernel\Response
    {
        return $this->upload('PUT', $this->url($entity, $id), $bytes, $actor, [], $opts, $partType);
    }

    private function delete(string $entity, int $id, int $actor, array $opts = []): \Ork\Api\Kernel\Response
    {
        return $this->call('DELETE', $this->url($entity, $id), $opts + ['key' => $this->key(), 'actor' => $actor]);
    }

    /** Puts a heraldry file and flag on an entity directly, as an earlier upload would have. */
    private function seedHeraldry(string $entity, int $id, string $ext): void
    {
        file_put_contents($this->w->path('heraldry', $entity, $id, $ext), $ext === 'png' ? self::png() : self::jpeg());
        $this->w->setColumns($entity, $id, ['has_heraldry' => 1]);
    }

    public function testBoundaries(): void
    {
        foreach (self::ENTITIES as $e) {
            $t = [$e . '_id' => $this->w->id($e)];
            $this->assertBoundary('set' . ucfirst($e) . 'Heraldry', $t);
            $this->assertBoundary('delete' . ucfirst($e) . 'Heraldry', $t);
        }
    }

    public function testAnEditorUploadsHeraldryForEveryEntity(): void
    {
        foreach (self::ENTITIES as $e) {
            $id = $this->w->id($e);
            $r = $this->put($e, $id, self::png(), $this->w->editor($e));
            $this->assertSame(200, $r->status, "$e: " . $r->body);
            $this->assertMatchesSchema($r, 'HeraldryInfo');
            $data = $this->json($r)['data'];
            $this->assertTrue($data['has_heraldry'], $e);
            $this->assertMatchesRegularExpression('/\.png\?v=\d+$/', (string) $data['url'], $e);
            $this->assertSame(1, (int) $this->w->column($e, $id, 'has_heraldry'), $e);
            $this->assertSame(['png'], $this->w->files('heraldry', $e, $id), $e);
            $this->assertNotSame(false, getimagesizefromstring((string) file_get_contents($this->w->path('heraldry', $e, $id, 'png'))), "$e: a real image is stored");
        }
    }

    public function testAJpegStaysAJpegAndReplacesAnEarlierPng(): void
    {
        $id = $this->w->id('park');
        $this->seedHeraldry('park', $id, 'png');
        $r = $this->put('park', $id, self::jpeg(), $this->w->parkEdit, [], 'image/jpeg');
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame(['jpg'], $this->w->files('heraldry', 'park', $id), 'the old PNG is replaced, not left beside it');
    }

    public function testAPlayerUploadsTheirOwnHeraldryAndTheDomainAuditsIt(): void
    {
        $r = $this->put('player', $this->w->player, self::png(), $this->w->player);
        $this->assertSame(200, $r->status, (string) $r->body);
        $audit = $this->w->dangerAudit('player', $this->w->player, 'Player::SetHeraldry');
        $this->assertNotEmpty($audit, 'Player::SetHeraldry carries the media audit (P3-37a)');
        $this->assertSame($this->w->player, (int) $audit[0]['by_whom_id']);
    }

    public function testNoUrlIsAcceptedAnywhere(): void
    {
        $id = $this->w->id('park');
        // a JSON body naming an address is not a multipart upload: refused, nothing fetched or stored
        $r = $this->call('PUT', $this->url('park', $id), ['key' => $this->key(), 'actor' => $this->w->parkEdit, 'body' => ['heraldry_url' => 'http://127.0.0.1/x.png']]);
        $this->assertSame(415, $r->status, (string) $r->body);
        // and a part that is not `file` is refused
        $b = 'w14b';
        $body = "--$b\r\nContent-Disposition: form-data; name=\"heraldry_url\"\r\n\r\nhttp://127.0.0.1/x.png\r\n--$b--\r\n";
        $r = $this->call('PUT', $this->url('park', $id), ['key' => $this->key(), 'actor' => $this->w->parkEdit, 'body' => $body, 'headers' => ['Content-Type' => "multipart/form-data; boundary=$b"]]);
        $this->assertSame(422, $r->status, (string) $r->body);
        $this->assertSame(0, (int) $this->w->column('park', $id, 'has_heraldry'));
        $this->assertSame([], $this->w->files('heraldry', 'park', $id));
    }

    public function testAnUnknownPartIs422AndStoresNothing(): void
    {
        $id = $this->w->id('kingdom');
        $r = $this->upload('PUT', $this->url('kingdom', $id), self::png(), $this->w->kingdomEdit, ['zz_not_a_part' => '1']);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertContains('body.zz_not_a_part', array_column($this->json($r)['errors'], 'field'));
        $this->assertSame(0, (int) $this->w->column('kingdom', $id, 'has_heraldry'));
    }

    public function testOversizeIs413AndWrongTypesAre415(): void
    {
        $id = $this->w->id('unit');
        $a = $this->w->unitOwner;
        $this->assertProblem($this->put('unit', $id, str_repeat('x', 400000), $a), 413, 'payload_too_large');
        $this->assertProblem($this->put('unit', $id, "just some text\n", $a, [], 'image/png'), 415, 'unsupported_media_type');
        $this->assertProblem($this->put('unit', $id, self::svg(), $a, [], 'image/svg+xml'), 415, 'unsupported_media_type');
        $this->assertProblem($this->put('unit', $id, "%PDF-1.4\n1 0 obj << >> endobj\n%%EOF\n", $a, [], 'application/pdf'), 415, 'unsupported_media_type');
        $this->assertSame(0, (int) $this->w->column('unit', $id, 'has_heraldry'));
        $this->assertSame([], $this->w->files('heraldry', 'unit', $id));
    }

    /** A noisy JPEG saved at a low quality: well under the input cap, but the server's re-encode is larger than the cap. */
    private static function noisyLowQualityJpeg(int $side, int $quality): string
    {
        $im = imagecreatetruecolor($side, $side);
        for ($y = 0; $y < $side; $y++) {
            for ($x = 0; $x < $side; $x++) {
                imagesetpixel($im, $x, $y, imagecolorallocate($im, random_int(0, 255), random_int(0, 255), random_int(0, 255)));
            }
        }
        ob_start();
        imagejpeg($im, null, $quality);
        return (string) ob_get_clean();
    }

    public function testTheCapAppliesToTheReencodedOutputNotOnlyTheUpload(): void
    {
        $jpeg = self::noisyLowQualityJpeg(1100, 10);
        $this->assertLessThan(348000, strlen($jpeg), 'the upload itself is under the cap');
        $r = $this->put('event', $this->w->event, $jpeg, $this->w->eventEdit, [], 'image/jpeg');
        $this->assertProblem($r, 413, 'payload_too_large');
        $this->assertStringContainsString('too large after re-encoding', (string) $this->json($r)['detail']);
        $this->assertSame([], $this->w->files('heraldry', 'event', $this->w->event));
        $this->assertSame(0, (int) $this->w->column('event', $this->w->event, 'has_heraldry'));
    }

    public function testAPolyglotKeepsNoPayloadAndExifIsDropped(): void
    {
        $id = $this->w->id('kingdom');
        $r = $this->put('kingdom', $id, self::polyglot(), $this->w->kingdomEdit);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertFalse($this->filesContain('heraldry', 'kingdom', $id, 'w14polyglot'), 'the trailing payload is not in the stored copy');
        $this->assertFalse($this->filesContain('heraldry', 'kingdom', $id, '<?php'));

        $r = $this->put('park', $this->w->parkA, self::jpegWithExif(), $this->w->parkEdit, [], 'image/jpeg');
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertFalse($this->filesContain('heraldry', 'park', $this->w->parkA, 'W14MARKER'), 'no GPS or EXIF in the stored copy');
        $this->assertFalse($this->filesContain('heraldry', 'park', $this->w->parkA, 'Exif'));
    }

    public function testAnOtherTenantsOfficerChangesNothing(): void
    {
        foreach (self::ENTITIES as $e) {
            $id = $this->w->id($e);
            $before = $this->w->mediaRow($e, $id);
            $actor = $e === 'player' ? $this->w->foreign : $this->w->foreign;
            $this->assertProblem($this->put($e, $id, self::png(), $actor), 403, 'forbidden');
            $this->assertSame([], $this->w->files('heraldry', $e, $id), $e);
            $this->assertSame($before, $this->w->mediaRow($e, $id), "$e unchanged");

            $this->seedHeraldry($e, $id, 'png');
            $before = $this->w->mediaRow($e, $id);
            $this->assertProblem($this->delete($e, $id, $actor), 403, 'forbidden');
            $this->assertSame(['png'], $this->w->files('heraldry', $e, $id), "$e keeps its file");
            $this->assertSame($before, $this->w->mediaRow($e, $id), "$e unchanged by a refused delete");
        }
    }

    public function testANoGrantPlayerOnlyEditsTheirOwnPlayerHeraldry(): void
    {
        $this->assertProblem($this->put('player', $this->w->player, self::png(), $this->w->stranger), 403, 'forbidden');
        $this->assertProblem($this->put('park', $this->w->parkA, self::png(), $this->w->stranger), 403, 'forbidden');
        $this->assertSame([], $this->w->files('heraldry', 'player', $this->w->player));
    }

    public function testAnEventStaffManagerMayNotUploadHeraldryButTheCatalogsEventEditGrantMay(): void
    {
        // heraldry follows the catalog's event(edit); the staff-manage widening belongs to banners (P3-37d)
        $this->assertProblem($this->put('event', $this->w->event, self::png(), $this->w->eventStaff), 403, 'forbidden');
        $this->assertSame(200, $this->put('event', $this->w->event, self::png(), $this->w->eventEdit)->status);
    }

    public function testAHiddenDraftEventAnswers404ToARefusedCaller(): void
    {
        foreach ([$this->w->stranger, $this->w->foreign] as $actor) {
            $this->assertProblem($this->put('event', $this->w->draft, self::png(), $actor), 404, 'not_found');
            $this->assertProblem($this->delete('event', $this->w->draft, $actor), 404, 'not_found');
        }
        $this->assertSame([], $this->w->files('heraldry', 'event', $this->w->draft));
        // the creator sees the draft and may edit it
        $this->assertSame(200, $this->put('event', $this->w->draft, self::png(), $this->w->draftOwner)->status);
    }

    public function testUnknownIdsAre404(): void
    {
        foreach (self::ENTITIES as $e) {
            $this->assertProblem($this->put($e, 2147000000, self::png(), $this->w->admin, ['key' => $this->key(['scopes' => ['media:write', 'admin:write']])]), 404, 'not_found');
        }
    }

    public function testALegendsRecordCannotBeEdited(): void
    {
        $this->assertProblem($this->put('player', $this->w->legend, self::png(), $this->w->parkEdit), 403, 'forbidden');
        $this->assertSame(0, (int) $this->w->column('player', $this->w->legend, 'has_heraldry'));
    }

    public function testAnAdminNeedsTheAdminWriteScope(): void
    {
        $this->assertProblem($this->put('park', $this->w->parkA, self::png(), $this->w->admin), 403, 'insufficient_scope');
        $this->assertSame([], $this->w->files('heraldry', 'park', $this->w->parkA));
        $r = $this->put('park', $this->w->parkA, self::png(), $this->w->admin, ['key' => $this->key(['scopes' => ['media:write', 'admin:write']])]);
        $this->assertSame(200, $r->status, (string) $r->body);
    }

    public function testDeleteRemovesTheFileAndTheFlagForEveryEntity(): void
    {
        foreach (self::ENTITIES as $e) {
            $id = $this->w->id($e);
            $this->seedHeraldry($e, $id, 'jpg');
            $r = $this->delete($e, $id, $this->w->editor($e));
            $this->assertSame(204, $r->status, "$e: " . $r->body);
            $this->assertSame('', (string) $r->body);
            $this->assertSame(0, (int) $this->w->column($e, $id, 'has_heraldry'), $e);
            $this->assertSame([], $this->w->files('heraldry', $e, $id), $e);
            // removing again is a success, not an error
            $this->assertSame(204, $this->delete($e, $id, $this->w->editor($e))->status, "$e again");
        }
    }

    public function testRemovingAPlayersPngHeraldryDeletesTheFileTheLegacyRemoverLeaves(): void
    {
        $id = $this->w->player;
        $this->seedHeraldry('player', $id, 'png');
        $this->seedHeraldry('player', $id, 'jpg');
        $this->assertSame(204, $this->delete('player', $id, $this->w->parkEdit)->status);
        $this->assertSame([], $this->w->files('heraldry', 'player', $id), 'both formats are gone (P3-37c)');
        $this->assertSame(0, (int) $this->w->column('player', $id, 'has_heraldry'));
        $this->assertNotEmpty($this->w->dangerAudit('player', $id, 'Player::RemoveHeraldry'), 'Player::RemoveHeraldry carries the media audit');
    }

    public function testTheReadAfterAWriteAgrees(): void
    {
        $id = $this->w->kA;
        $this->assertSame(200, $this->put('kingdom', $id, self::png(), $this->w->kingdomEdit)->status);
        $read = $this->call('GET', $this->url('kingdom', $id), ['key' => ['key_type' => 'secret', 'scopes' => ['players:read']]]);
        $this->assertTrue($this->json($read)['data']['has_heraldry']);
        $this->assertSame(204, $this->delete('kingdom', $id, $this->w->kingdomEdit)->status);
        $read = $this->call('GET', $this->url('kingdom', $id), ['key' => ['key_type' => 'secret', 'scopes' => ['players:read']]]);
        $this->assertFalse($this->json($read)['data']['has_heraldry']);
    }

    public function testAnActingKeyUploadsAsItsOwner(): void
    {
        $id = $this->w->player;
        $r = $this->upload('PUT', $this->url('player', $id), self::png(), 0, [], ['key' => $this->actingKey($this->w->parkEdit)]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $rows = $this->auditRows($this->lastRequest->requestId);
        $this->assertSame(['request.write'], array_column($rows, 'event'));
        $this->assertSame($this->w->parkEdit, (int) $rows[0]['actor_mundane_id'], 'the request.write audit names the owner');
        $audit = $this->w->dangerAudit('player', $id, 'Player::SetHeraldry');
        $this->assertSame($this->w->parkEdit, (int) $audit[0]['by_whom_id'], 'the domain attributes the owner');
        $this->assertSame(['png'], $this->w->files('heraldry', 'player', $id));
    }
}

<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/W14MediaTestCase.php';

/** W-14.4: PUT and DELETE /players/{player_id}/image. Uploaded files are removed by the fixture; counts are scoped to fixture ids. */
final class MediaPlayerImageWriteTest extends W14MediaTestCase
{
    private function url(int $id): string
    {
        return "/v2/players/$id/image";
    }

    private function put(int $id, string $bytes, int $actor, array $fields = [], array $opts = [], string $partType = 'image/png'): \Ork\Api\Kernel\Response
    {
        return $this->upload('PUT', $this->url($id), $bytes, $actor, $fields, $opts, $partType);
    }

    private function delete(int $id, int $actor, array $opts = []): \Ork\Api\Kernel\Response
    {
        return $this->call('DELETE', $this->url($id), $opts + ['key' => $this->key(), 'actor' => $actor]);
    }

    private function seedImage(int $id, string $ext): void
    {
        file_put_contents($this->w->path('image', 'player', $id, $ext), $ext === 'png' ? self::png() : self::jpeg());
        $this->w->setColumns('player', $id, ['has_image' => 1]);
    }

    public function testBoundaries(): void
    {
        $this->assertBoundary('setPlayerImage', ['player_id' => $this->w->player]);
        $this->assertBoundary('deletePlayerImage', ['player_id' => $this->w->player]);
    }

    public function testAnOfficerAndThePlayerThemselvesUploadAPhoto(): void
    {
        foreach ([[$this->w->player, $this->w->parkEdit], [$this->w->player2, $this->w->player2], [$this->w->playerB, $this->w->foreign]] as [$id, $actor]) {
            $r = $this->put($id, self::jpeg(), $actor, [], [], 'image/jpeg');
            $this->assertSame(200, $r->status, (string) $r->body);
            $this->assertMatchesSchema($r, 'PlayerImage');
            $this->assertSame(['has_image' => true], $this->json($r)['data']);
            $this->assertSame(1, (int) $this->w->column('player', $id, 'has_image'));
            $this->assertSame(['jpg'], $this->w->files('image', 'player', $id));
            $this->assertNotSame(false, getimagesizefromstring((string) file_get_contents($this->w->path('image', 'player', $id, 'jpg'))));
        }
        $this->assertNotEmpty($this->w->dangerAudit('player', $this->w->player, 'Player::SetImage'), 'the domain audits the upload');
    }

    public function testNoUrlAndNoOtherPartIsAccepted(): void
    {
        $id = $this->w->player;
        $r = $this->put($id, self::png(), $this->w->parkEdit, ['image_url' => 'http://127.0.0.1/x.png']);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertContains('body.image_url', array_column($this->json($r)['errors'], 'field'));
        $this->assertSame(415, $this->call('PUT', $this->url($id), ['key' => $this->key(), 'actor' => $this->w->parkEdit, 'body' => ['image_url' => 'http://127.0.0.1/x.png']])->status);
        $this->assertSame(0, (int) $this->w->column('player', $id, 'has_image'));
        $this->assertSame([], $this->w->files('image', 'player', $id));
    }

    public function testOversizeIs413AndWrongTypesAre415(): void
    {
        $id = $this->w->player;
        $a = $this->w->parkEdit;
        $this->assertProblem($this->put($id, str_repeat('x', 1100000), $a), 413, 'payload_too_large');
        $this->assertProblem($this->put($id, "just some text\n", $a), 415, 'unsupported_media_type');
        $this->assertProblem($this->put($id, self::svg(), $a, [], [], 'image/svg+xml'), 415, 'unsupported_media_type');
        $this->assertProblem($this->put($id, "%PDF-1.4\n1 0 obj << >> endobj\n%%EOF\n", $a, [], [], 'application/pdf'), 415, 'unsupported_media_type');
        $this->assertSame(0, (int) $this->w->column('player', $id, 'has_image'));
        $this->assertSame([], $this->w->files('image', 'player', $id));
    }

    public function testAnImageOverTheCapIsRefusedWhateverItsDimensions(): void
    {
        $im = imagecreatetruecolor(600, 600);
        for ($y = 0; $y < 600; $y++) {
            for ($x = 0; $x < 600; $x++) {
                imagesetpixel($im, $x, $y, imagecolorallocate($im, random_int(0, 255), random_int(0, 255), random_int(0, 255)));
            }
        }
        ob_start();
        imagepng($im, null, 9);
        $png = (string) ob_get_clean();
        $this->assertGreaterThan(1000000, strlen($png));
        $this->assertProblem($this->put($this->w->player, $png, $this->w->parkEdit), 413, 'payload_too_large');
        $this->assertSame([], $this->w->files('image', 'player', $this->w->player));
    }

    public function testTheCapAppliesToTheReencodedOutputNotOnlyTheUpload(): void
    {
        $side = 2000;
        $im = imagecreatetruecolor($side, $side);
        for ($y = 0; $y < $side; $y++) {
            for ($x = 0; $x < $side; $x++) {
                imagesetpixel($im, $x, $y, imagecolorallocate($im, random_int(0, 255), random_int(0, 255), random_int(0, 255)));
            }
        }
        ob_start();
        imagejpeg($im, null, 8);
        $jpeg = (string) ob_get_clean();
        $this->assertLessThan(1000000, strlen($jpeg));
        $r = $this->put($this->w->player, $jpeg, $this->w->parkEdit, [], [], 'image/jpeg');
        $this->assertProblem($r, 413, 'payload_too_large');
        $this->assertStringContainsString('too large after re-encoding', (string) $this->json($r)['detail']);
        $this->assertSame([], $this->w->files('image', 'player', $this->w->player));
        $this->assertSame(0, (int) $this->w->column('player', $this->w->player, 'has_image'));
    }

    public function testThePolyglotIsDefeatedAndExifAndGpsAreDroppedFromTheStoredCopy(): void
    {
        $id = $this->w->player;
        $this->assertSame(200, $this->put($id, self::polyglot(), $this->w->parkEdit)->status);
        $this->assertFalse($this->filesContain('image', 'player', $id, 'w14polyglot'));
        $this->assertFalse($this->filesContain('image', 'player', $id, '<?php'));

        $id = $this->w->player2;
        $this->assertSame(200, $this->put($id, self::jpegWithExif(), $this->w->parkEdit, [], [], 'image/jpeg')->status);
        $this->assertSame(['jpg'], $this->w->files('image', 'player', $id));
        $this->assertFalse($this->filesContain('image', 'player', $id, 'W14MARKER'), 'no GPS in the stored photo');
        $this->assertFalse($this->filesContain('image', 'player', $id, 'Exif'), 'no EXIF segment in the stored photo');
    }

    public function testAnOtherTenantsOfficerAndAStrangerChangeNothing(): void
    {
        $id = $this->w->player;
        $this->seedImage($id, 'jpg');
        $before = $this->w->mediaRow('player', $id);
        foreach ([$this->w->foreign, $this->w->stranger] as $actor) {
            $this->assertProblem($this->put($id, self::png(), $actor), 403, 'forbidden');
            $this->assertProblem($this->delete($id, $actor), 403, 'forbidden');
        }
        $this->assertSame(['jpg'], $this->w->files('image', 'player', $id));
        $this->assertSame($before, $this->w->mediaRow('player', $id));
    }

    public function testALegendsRecordCannotBeEditedAndUnknownIdsAre404(): void
    {
        $this->seedImage($this->w->legend, 'jpg');
        $before = $this->w->mediaRow('player', $this->w->legend);
        $this->assertProblem($this->put($this->w->legend, self::png(), $this->w->parkEdit), 403, 'forbidden');
        $this->assertProblem($this->delete($this->w->legend, $this->w->parkEdit), 403, 'forbidden');
        $this->assertSame($before, $this->w->mediaRow('player', $this->w->legend));
        $this->assertSame(['jpg'], $this->w->files('image', 'player', $this->w->legend));
        $admin = ['key' => $this->key(['scopes' => ['media:write', 'admin:write']])];
        $this->assertProblem($this->put(2147000000, self::png(), $this->w->admin, [], $admin), 404, 'not_found');
        $this->assertProblem($this->delete(2147000000, $this->w->admin, $admin), 404, 'not_found');
    }

    public function testDeleteRemovesBothFormatsAndTheFlag(): void
    {
        $id = $this->w->player;
        $this->seedImage($id, 'jpg');
        $this->seedImage($id, 'png');
        $r = $this->delete($id, $this->w->parkEdit);
        $this->assertSame(204, $r->status, (string) $r->body);
        $this->assertSame('', (string) $r->body);
        $this->assertSame([], $this->w->files('image', 'player', $id), 'the legacy remover deletes only the .jpg (P3-37c)');
        $this->assertSame(0, (int) $this->w->column('player', $id, 'has_image'));
        $this->assertNotEmpty($this->w->dangerAudit('player', $id, 'Player::RemoveImage'));
        $this->assertSame(204, $this->delete($id, $this->w->player)->status, 'removing nothing succeeds, and a player removes their own');
    }

    public function testAnActingKeyUploadsAndRemovesAsItsOwner(): void
    {
        $owner = $this->w->parkEdit;
        $acting = $this->actingKey($owner);
        $id = $this->w->player;
        $r = $this->upload('PUT', $this->url($id), self::png(), 0, [], ['key' => $acting]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $rows = $this->auditRows($this->lastRequest->requestId);
        $this->assertSame(['request.write'], array_column($rows, 'event'));
        $this->assertSame($owner, (int) $rows[0]['actor_mundane_id'], 'the request.write audit names the owner');
        $audit = $this->w->dangerAudit('player', $id, 'Player::SetImage');
        $this->assertSame($owner, (int) $audit[0]['by_whom_id'], 'the domain attributes the owner');
        $this->assertSame(204, $this->call('DELETE', $this->url($id), ['key' => $acting])->status);
        $this->assertSame([], $this->w->files('image', 'player', $id));
    }
}

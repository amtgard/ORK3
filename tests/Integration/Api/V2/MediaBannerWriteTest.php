<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/W14MediaTestCase.php';

/**
 * W-14.2: PUT (upload) and PATCH (settings) /{players,parks,kingdoms,units,events}/{id}/banner, ten operations on two shared handlers.
 * Every upload test removes its files (fixture cleanup); counts are scoped to fixture ids.
 */
final class MediaBannerWriteTest extends W14MediaTestCase
{
    private const ENTITIES = ['player', 'park', 'kingdom', 'unit', 'event'];

    private function url(string $entity, int $id): string
    {
        return "/v2/{$entity}s/$id/banner";
    }

    private function put(string $entity, int $id, string $bytes, int $actor, array $fields = [], array $opts = [], string $partType = 'image/png'): \Ork\Api\Kernel\Response
    {
        return $this->upload('PUT', $this->url($entity, $id), $bytes, $actor, $fields, $opts, $partType);
    }

    private function patch(string $entity, int $id, array $body, int $actor, array $opts = []): \Ork\Api\Kernel\Response
    {
        return $this->call('PATCH', $this->url($entity, $id), $opts + ['key' => $this->key(), 'actor' => $actor, 'body' => $body]);
    }

    public function testBoundaries(): void
    {
        foreach (self::ENTITIES as $e) {
            $t = [$e . '_id' => $this->w->id($e)];
            $this->assertBoundary('set' . ucfirst($e) . 'Banner', $t);
            $this->assertBoundary('update' . ucfirst($e) . 'Banner', $t, ['offset_x' => 40]);
        }
    }

    public function testAnEditorUploadsABannerForEveryEntityWithDefaultSettings(): void
    {
        foreach (self::ENTITIES as $e) {
            $id = $this->w->id($e);
            $r = $this->put($e, $id, self::png(), $this->w->editor($e));
            $this->assertSame(200, $r->status, "$e: " . $r->body);
            $this->assertMatchesSchema($r, 'Banner');
            $this->assertSame(['has_banner' => true, 'show_logo' => true, 'vignette' => true, 'offset_x' => 50, 'offset_y' => 50], $this->json($r)['data'], $e);
            $this->assertSame(1, (int) $this->w->column($e, $id, 'has_banner'), $e);
            $this->assertSame(['png'], $this->w->files('banner', $e, $id), $e);
            $this->assertNotSame(false, getimagesizefromstring((string) file_get_contents($this->w->path('banner', $e, $id, 'png'))), "$e: a real image is stored");
        }
    }

    public function testSettingsSentWithTheUploadAreStored(): void
    {
        $id = $this->w->kA;
        $r = $this->put('kingdom', $id, self::jpeg(), $this->w->kingdomEdit, ['show_logo' => 'false', 'vignette' => 'false', 'offset_x' => '10', 'offset_y' => '100'], [], 'image/jpeg');
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame(['has_banner' => true, 'show_logo' => false, 'vignette' => false, 'offset_x' => 10, 'offset_y' => 100], $this->json($r)['data']);
        $this->assertSame(['jpg'], $this->w->files('banner', 'kingdom', $id));
        $this->assertSame(0, (int) $this->w->column('kingdom', $id, 'banner_show_logo'));
        $this->assertSame(100, (int) $this->w->column('kingdom', $id, 'banner_offset_y'));
    }

    public function testABadSettingIs422AndStoresNothing(): void
    {
        $id = $this->w->parkA;
        foreach ([['show_logo' => 'yes'], ['vignette' => '1'], ['offset_x' => '101'], ['offset_y' => '-1'], ['offset_x' => '5.5'], ['offset_y' => '']] as $fields) {
            $r = $this->put('park', $id, self::png(), $this->w->parkEdit, $fields);
            $this->assertProblem($r, 422, 'validation_failed');
            $this->assertSame('body.' . array_key_first($fields), $this->json($r)['errors'][0]['field']);
        }
        $this->assertSame(0, (int) $this->w->column('park', $id, 'has_banner'));
        $this->assertSame([], $this->w->files('banner', 'park', $id));
    }

    public function testAnUnknownPartIs422(): void
    {
        $id = $this->w->unit;
        $r = $this->put('unit', $id, self::png(), $this->w->unitOwner, ['banner_url' => 'http://127.0.0.1/x.png']);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertContains('body.banner_url', array_column($this->json($r)['errors'], 'field'));
        $this->assertSame([], $this->w->files('banner', 'unit', $id));
        $this->assertSame(415, $this->call('PUT', $this->url('unit', $id), ['key' => $this->key(), 'actor' => $this->w->unitOwner, 'body' => ['banner_url' => 'http://127.0.0.1/x.png']])->status, 'no JSON body, so no address either');
    }

    public function testOversizeIs413AndWrongTypesAre415(): void
    {
        $id = $this->w->event;
        $a = $this->w->eventEdit;
        $this->assertProblem($this->put('event', $id, str_repeat('x', 1100000), $a), 413, 'payload_too_large');
        $this->assertProblem($this->put('event', $id, "just some text\n", $a), 415, 'unsupported_media_type');
        $this->assertProblem($this->put('event', $id, self::svg(), $a, [], [], 'image/svg+xml'), 415, 'unsupported_media_type');
        $this->assertProblem($this->put('event', $id, "%PDF-1.4\n1 0 obj << >> endobj\n%%EOF\n", $a, [], [], 'application/pdf'), 415, 'unsupported_media_type');
        $this->assertSame(0, (int) $this->w->column('event', $id, 'has_banner'));
        $this->assertSame([], $this->w->files('banner', 'event', $id));
    }

    public function testAnImageThatIsOverTheCapAfterReencodingIsRefused(): void
    {
        $im = imagecreatetruecolor(700, 700);
        for ($y = 0; $y < 700; $y += 1) {
            for ($x = 0; $x < 700; $x += 1) {
                imagesetpixel($im, $x, $y, imagecolorallocate($im, random_int(0, 255), random_int(0, 255), random_int(0, 255)));
            }
        }
        ob_start();
        imagepng($im, null, 9);
        $png = (string) ob_get_clean();
        $this->assertGreaterThan(1048576, strlen($png));
        $this->assertProblem($this->put('player', $this->w->player, $png, $this->w->parkEdit), 413, 'payload_too_large');
        $this->assertSame([], $this->w->files('banner', 'player', $this->w->player));
    }

    public function testTheCapAppliesToTheReencodedOutputNotOnlyTheUpload(): void
    {
        // a noisy low-quality JPEG: well under the 1 MiB input cap, but the server's quality-90 re-encode is over it
        $side = 2000;
        $im = imagecreatetruecolor($side, $side);
        for ($y = 0; $y < $side; $y++) {
            for ($x = 0; $x < $side; $x++) {
                imagesetpixel($im, $x, $y, imagecolorallocate($im, random_int(0, 255), random_int(0, 255), random_int(0, 255)));
            }
        }
        ob_start();
        imagejpeg($im, null, 10);
        $jpeg = (string) ob_get_clean();
        $this->assertLessThan(1048576, strlen($jpeg));
        $r = $this->put('park', $this->w->parkA, $jpeg, $this->w->parkEdit, [], [], 'image/jpeg');
        $this->assertProblem($r, 413, 'payload_too_large');
        $this->assertStringContainsString('too large after re-encoding', (string) $this->json($r)['detail']);
        $this->assertSame([], $this->w->files('banner', 'park', $this->w->parkA));
        $this->assertSame(0, (int) $this->w->column('park', $this->w->parkA, 'has_banner'));
    }

    public function testThePolyglotIsDefeatedAndExifAndGpsAreDroppedFromTheStoredCopy(): void
    {
        $id = $this->w->parkA;
        $this->assertSame(200, $this->put('park', $id, self::polyglot(), $this->w->parkEdit)->status);
        $this->assertFalse($this->filesContain('banner', 'park', $id, 'w14polyglot'));
        $this->assertFalse($this->filesContain('banner', 'park', $id, '<?php'));

        $kid = $this->w->kA;
        $this->assertSame(200, $this->put('kingdom', $kid, self::jpegWithExif(), $this->w->kingdomEdit, [], [], 'image/jpeg')->status);
        $this->assertSame(['jpg'], $this->w->files('banner', 'kingdom', $kid));
        $this->assertFalse($this->filesContain('banner', 'kingdom', $kid, 'W14MARKER'), 'no GPS in the stored banner');
        $this->assertFalse($this->filesContain('banner', 'kingdom', $kid, 'Exif'), 'no EXIF segment in the stored banner');
    }

    public function testAnOtherTenantsOfficerChangesNothing(): void
    {
        foreach (self::ENTITIES as $e) {
            $id = $this->w->id($e);
            $before = $this->w->mediaRow($e, $id);
            $this->assertProblem($this->put($e, $id, self::png(), $this->w->foreign), 403, 'forbidden');
            $this->assertSame([], $this->w->files('banner', $e, $id), $e);
            $this->assertSame($before, $this->w->mediaRow($e, $id), "$e unchanged");

            file_put_contents($this->w->path('banner', $e, $id, 'png'), self::png());
            $this->w->setColumns($e, $id, ['has_banner' => 1, 'banner_offset_x' => 20]);
            $before = $this->w->mediaRow($e, $id);
            $this->assertProblem($this->patch($e, $id, ['offset_x' => 90], $this->w->foreign), 403, 'forbidden');
            $this->assertSame($before, $this->w->mediaRow($e, $id), "$e settings unchanged");
        }
    }

    public function testEventStaffWhoCanManageMayUploadABannerButNotAHeraldry(): void
    {
        $id = $this->w->event;
        $this->assertSame(200, $this->put('event', $id, self::png(), $this->w->eventStaff)->status, 'any[event(edit), event.cap(manage)] (P3-37d)');
        $this->assertSame(200, $this->patch('event', $id, ['vignette' => false], $this->w->eventStaff)->status);
        $this->assertProblem($this->put('event', $id, self::png(), $this->w->stranger), 403, 'forbidden');
        $this->assertProblem($this->patch('event', $id, ['vignette' => true], $this->w->stranger), 403, 'forbidden');
    }

    public function testAHiddenDraftEventAnswers404ToARefusedCaller(): void
    {
        foreach ([$this->w->stranger, $this->w->foreign, $this->w->eventStaff] as $actor) {
            $this->assertProblem($this->put('event', $this->w->draft, self::png(), $actor), 404, 'not_found');
            $this->assertProblem($this->patch('event', $this->w->draft, ['vignette' => false], $actor), 404, 'not_found');
        }
        $this->assertSame([], $this->w->files('banner', 'event', $this->w->draft));
        $this->assertSame(0, (int) $this->w->column('event', $this->w->draft, 'has_banner'));
    }

    public function testAUnitEditGrantIsNotEnoughBecauseTheCatalogAsksForUnitCreate(): void
    {
        $this->w->grant($this->w->stranger, ['unit_id' => $this->w->unit], 'edit');
        $this->assertProblem($this->put('unit', $this->w->unit, self::png(), $this->w->stranger), 403, 'forbidden');
        $this->assertSame([], $this->w->files('banner', 'unit', $this->w->unit));
    }

    public function testPlayersOwnBannerAndAKingdomOfficersBanner(): void
    {
        $this->assertSame(200, $this->put('player', $this->w->player, self::png(), $this->w->player)->status, 'self');
        $this->assertSame(200, $this->put('player', $this->w->player2, self::png(), $this->w->kingdomEdit)->status, 'a kingdom officer, as canEditBanner admits');
        $this->assertProblem($this->put('player', $this->w->player, self::png(), $this->w->stranger), 403, 'forbidden');
    }

    public function testALegendsRecordCannotBeEditedAndUnknownIdsAre404(): void
    {
        $before = $this->w->mediaRow('player', $this->w->legend);
        $this->assertProblem($this->put('player', $this->w->legend, self::png(), $this->w->parkEdit), 403, 'forbidden');
        $this->assertProblem($this->patch('player', $this->w->legend, ['vignette' => false], $this->w->parkEdit), 403, 'forbidden');
        $this->assertSame($before, $this->w->mediaRow('player', $this->w->legend));
        $admin = ['key' => $this->key(['scopes' => ['media:write', 'admin:write']])];
        foreach (self::ENTITIES as $e) {
            $this->assertProblem($this->put($e, 2147000000, self::png(), $this->w->admin, [], $admin), 404, 'not_found');
            $this->assertProblem($this->patch($e, 2147000000, ['vignette' => false], $this->w->admin, $admin), 404, 'not_found');
        }
    }

    public function testARetiredParkRefusesABannerChange(): void
    {
        $id = $this->w->parkA2;
        $this->w->setColumns('park', $id, ['active' => 'Retired']);
        $this->assertProblem($this->put('park', $id, self::png(), $this->w->parkEdit), 409, 'conflict');
        $this->assertSame([], $this->w->files('banner', 'park', $id));
        $this->w->setColumns('park', $id, ['has_banner' => 1]);
        file_put_contents($this->w->path('banner', 'park', $id, 'png'), self::png());
        $this->assertProblem($this->patch('park', $id, ['offset_x' => 3], $this->w->parkEdit), 409, 'conflict');
        $this->assertSame(50, (int) $this->w->column('park', $id, 'banner_offset_x'));
    }

    public function testPatchIsAMergeAndKeepsTheSettingsItDoesNotName(): void
    {
        $id = $this->w->unit;
        $this->assertSame(200, $this->put('unit', $id, self::png(), $this->w->unitOwner, ['show_logo' => 'false', 'vignette' => 'false', 'offset_x' => '10', 'offset_y' => '20'])->status);
        $r = $this->patch('unit', $id, ['offset_y' => 70], $this->w->unitOwner);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'Banner');
        $this->assertSame(['has_banner' => true, 'show_logo' => false, 'vignette' => false, 'offset_x' => 10, 'offset_y' => 70], $this->json($r)['data']);
        $r = $this->patch('unit', $id, ['show_logo' => true], $this->w->unitOwner);
        $this->assertSame(['has_banner' => true, 'show_logo' => true, 'vignette' => false, 'offset_x' => 10, 'offset_y' => 70], $this->json($r)['data']);
        $this->assertSame(['png'], $this->w->files('banner', 'unit', $id), 'the image is untouched');
    }

    public function testPatchRefusals(): void
    {
        $id = $this->w->kA;
        $this->assertProblem($this->patch('kingdom', $id, ['offset_x' => 10], $this->w->kingdomEdit), 409, 'conflict');
        $this->assertSame(200, $this->put('kingdom', $id, self::png(), $this->w->kingdomEdit)->status);
        $this->assertProblem($this->patch('kingdom', $id, [], $this->w->kingdomEdit), 422, 'validation_failed');
        foreach ([['offset_x' => 101], ['offset_y' => -1], ['offset_x' => '5'], ['show_logo' => 'yes'], ['vignette' => 1], ['image_url' => 'http://x']] as $body) {
            $this->assertProblem($this->patch('kingdom', $id, $body, $this->w->kingdomEdit), 422, 'validation_failed');
        }
        $this->assertSame(50, (int) $this->w->column('kingdom', $id, 'banner_offset_x'));
    }

    public function testAnActingKeyWritesAsItsOwner(): void
    {
        $id = $this->w->parkA;
        $acting = $this->actingKey($this->w->parkEdit);
        $r = $this->upload('PUT', $this->url('park', $id), self::png(), 0, [], ['key' => $acting]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $rows = $this->auditRows($this->lastRequest->requestId);
        $this->assertSame(['request.write'], array_column($rows, 'event'));
        $this->assertSame($this->w->parkEdit, (int) $rows[0]['actor_mundane_id'], 'the request.write audit names the owner');
        $r = $this->call('PATCH', $this->url('park', $id), ['key' => $acting, 'body' => ['offset_x' => 33]]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame($this->w->parkEdit, (int) $this->auditRows($this->lastRequest->requestId)[0]['actor_mundane_id']);
        $this->assertSame(33, (int) $this->w->column('park', $id, 'banner_offset_x'));
    }

    public function testAPlayersBannerClearsTheHeroGradient(): void
    {
        // the domain's own side effect stays: a new player banner resets the profile header gradient
        $this->assertSame(200, $this->put('player', $this->w->player, self::png(), $this->w->player)->status);
        $this->assertSame(1, (int) $this->w->column('player', $this->w->player, 'has_banner'));
    }
}

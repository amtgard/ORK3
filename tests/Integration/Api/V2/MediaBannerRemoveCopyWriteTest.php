<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/W14MediaTestCase.php';

/**
 * W-14.3: DELETE /{entity}/{id}/banner and POST /{entity}/{id}/banner/copies for players, parks, kingdoms, units and events
 * (ten operations, two shared handlers). Every file a test makes is removed by the fixture; counts are scoped to fixture ids.
 */
final class MediaBannerRemoveCopyWriteTest extends W14MediaTestCase
{
    private const ENTITIES = ['player', 'park', 'kingdom', 'unit', 'event'];

    private function url(string $entity, int $id, string $tail = ''): string
    {
        return "/v2/{$entity}s/$id/banner$tail";
    }

    private function delete(string $entity, int $id, int $actor, array $opts = []): \Ork\Api\Kernel\Response
    {
        return $this->call('DELETE', $this->url($entity, $id), $opts + ['key' => $this->key(), 'actor' => $actor]);
    }

    private function copy(string $entity, int $targetId, int $sourceId, int $actor, array $opts = []): \Ork\Api\Kernel\Response
    {
        return $this->call('POST', $this->url($entity, $targetId, '/copies'), $opts + ['key' => $this->key(), 'actor' => $actor, 'body' => ["source_{$entity}_id" => $sourceId]]);
    }

    /** A banner on file as an earlier upload would have left it, with non-default settings. */
    private function seedBanner(string $entity, int $id, string $ext = 'png', array $settings = []): void
    {
        file_put_contents($this->w->path('banner', $entity, $id, $ext), $ext === 'png' ? self::png() : self::jpeg());
        $this->w->setColumns($entity, $id, $settings + ['has_banner' => 1, 'banner_show_logo' => 0, 'banner_vignette' => 0, 'banner_offset_x' => 10, 'banner_offset_y' => 90]);
    }

    public function testBoundaries(): void
    {
        foreach (self::ENTITIES as $e) {
            $t = [$e . '_id' => $this->w->id($e)];
            $this->assertBoundary('delete' . ucfirst($e) . 'Banner', $t);
            $this->assertBoundary('copy' . ucfirst($e) . 'Banner', $t, ["source_{$e}_id" => $this->w->id($e, 2)]);
        }
    }

    public function testDeleteRemovesTheImageAndResetsTheSettingsForEveryEntity(): void
    {
        foreach (self::ENTITIES as $e) {
            $id = $this->w->id($e);
            $this->seedBanner($e, $id, 'jpg');
            file_put_contents($this->w->path('banner', $e, $id, 'png'), self::png());
            $r = $this->delete($e, $id, $this->w->editor($e));
            $this->assertSame(204, $r->status, "$e: " . $r->body);
            $this->assertSame('', (string) $r->body);
            $this->assertSame([], $this->w->files('banner', $e, $id), "$e: both formats are gone");
            $row = $this->w->mediaRow($e, $id);
            $this->assertSame([0, 1, 1, 50, 50], [(int) $row['has_banner'], (int) $row['banner_show_logo'], (int) $row['banner_vignette'], (int) $row['banner_offset_x'], (int) $row['banner_offset_y']], $e);
            $this->assertSame(204, $this->delete($e, $id, $this->w->editor($e))->status, "$e: removing nothing succeeds");
        }
        $this->assertNotEmpty($this->w->dangerAudit('park', $this->w->parkA, 'Park::RemoveBanner'), 'the domain audits the removal itself');
        $this->assertCount(2, $this->w->dangerAudit('park', $this->w->parkA, 'Park::RemoveBanner'), 'one row per call from the domain, none added by the wrapper');
    }

    public function testAnOtherTenantsOfficerChangesNothing(): void
    {
        foreach (self::ENTITIES as $e) {
            $id = $this->w->id($e);
            $this->seedBanner($e, $id);
            $before = $this->w->mediaRow($e, $id);
            $this->assertProblem($this->delete($e, $id, $this->w->foreign), 403, 'forbidden');
            $this->assertSame(['png'], $this->w->files('banner', $e, $id), "$e keeps its banner");
            $this->assertSame($before, $this->w->mediaRow($e, $id), "$e unchanged");
        }
    }

    public function testEventStaffWhoCanManageMayRemoveAndAHiddenDraftIs404(): void
    {
        $this->seedBanner('event', $this->w->event);
        $this->assertProblem($this->delete('event', $this->w->event, $this->w->stranger), 403, 'forbidden');
        $this->assertSame(204, $this->delete('event', $this->w->event, $this->w->eventStaff)->status);
        $this->seedBanner('event', $this->w->draft);
        foreach ([$this->w->stranger, $this->w->foreign, $this->w->eventStaff] as $actor) {
            $this->assertProblem($this->delete('event', $this->w->draft, $actor), 404, 'not_found');
        }
        $this->assertSame(['png'], $this->w->files('banner', 'event', $this->w->draft));
    }

    public function testALegendsBannerAndUnknownIds(): void
    {
        $this->seedBanner('player', $this->w->legend);
        $this->assertProblem($this->delete('player', $this->w->legend, $this->w->parkEdit), 403, 'forbidden');
        $this->assertSame(['png'], $this->w->files('banner', 'player', $this->w->legend));
        $admin = ['key' => $this->key(['scopes' => ['media:write', 'admin:write']])];
        foreach (self::ENTITIES as $e) {
            $this->assertProblem($this->delete($e, 2147000000, $this->w->admin, $admin), 404, 'not_found');
            $this->assertProblem($this->copy($e, 2147000000, $this->w->id($e), $this->w->admin, $admin), 404, 'not_found');
        }
    }

    public function testACopyMovesTheImageAndTheSettingsToTheTargetForEveryEntity(): void
    {
        foreach (self::ENTITIES as $e) {
            $source = $this->w->id($e, 2);
            $target = $this->w->id($e, 1);
            $this->seedBanner($e, $source, 'jpg', ['banner_offset_x' => 15, 'banner_offset_y' => 85]);
            $this->seedBanner($e, $target, 'png');
            $r = $this->copy($e, $target, $source, $this->w->editor($e));
            $this->assertSame(200, $r->status, "$e: " . $r->body);
            $this->assertMatchesSchema($r, 'Banner');
            $this->assertSame(['has_banner' => true, 'show_logo' => false, 'vignette' => false, 'offset_x' => 15, 'offset_y' => 85], $this->json($r)['data'], $e);
            $this->assertSame(['jpg'], $this->w->files('banner', $e, $target), "$e: the target's old PNG is replaced");
            $this->assertSame(['jpg'], $this->w->files('banner', $e, $source), "$e: the source keeps its banner");
            $this->assertSame(file_get_contents($this->w->path('banner', $e, $source, 'jpg')), file_get_contents($this->w->path('banner', $e, $target, 'jpg')), $e);
            // a copy is a replacement of the same thing: asking again gives the same state
            $this->assertSame(200, $this->copy($e, $target, $source, $this->w->editor($e))->status, "$e again");
        }
    }

    public function testACopyRefusesWhatTheDomainWouldAnswerSuccessTo(): void
    {
        $e = 'kingdom';
        $a = $this->w->kingdomEdit;
        $this->assertProblem($this->copy($e, $this->w->kA, $this->w->kA, $a), 422, 'validation_failed');
        $this->assertProblem($this->copy($e, $this->w->kA, $this->w->kA2, $a), 409, 'conflict'); // the source has no banner
        $this->assertSame([], $this->w->files('banner', $e, $this->w->kA));
        $this->assertProblem($this->copy($e, $this->w->kA, 2147000000, $a), 404, 'not_found');
        $this->assertSame(0, (int) $this->w->column($e, $this->w->kA, 'has_banner'));
    }

    public function testACopyOntoARetiredParkIs409(): void
    {
        $this->seedBanner('park', $this->w->parkA);
        $this->w->setColumns('park', $this->w->parkA2, ['active' => 'Retired']);
        $this->assertProblem($this->copy('park', $this->w->parkA2, $this->w->parkA, $this->w->parkEdit), 409, 'conflict');
        $this->assertSame([], $this->w->files('banner', 'park', $this->w->parkA2));
        $this->assertSame(0, (int) $this->w->column('park', $this->w->parkA2, 'has_banner'));
    }

    public function testACopyNeedsAuthorityOnBothEnds(): void
    {
        // the target is the policy's; the source is the domain's
        $this->seedBanner('park', $this->w->parkB);
        $before = $this->w->mediaRow('park', $this->w->parkA);
        $this->assertProblem($this->copy('park', $this->w->parkA, $this->w->parkB, $this->w->parkEdit), 403, 'forbidden');
        $this->assertSame($before, $this->w->mediaRow('park', $this->w->parkA));
        $this->assertSame([], $this->w->files('banner', 'park', $this->w->parkA));
        // and the other tenant's officer cannot copy onto this tenant's park, whatever the source
        $this->seedBanner('park', $this->w->parkA2);
        $this->assertProblem($this->copy('park', $this->w->parkA, $this->w->parkA2, $this->w->foreign), 403, 'forbidden');
        $this->assertSame([], $this->w->files('banner', 'park', $this->w->parkA));
        $this->assertSame($before, $this->w->mediaRow('park', $this->w->parkA));
    }

    public function testACopyOntoAnotherPlayerNeedsOfficerOrSelfAuthorityOnTheTarget(): void
    {
        $this->seedBanner('player', $this->w->player2);
        $this->assertProblem($this->copy('player', $this->w->player, $this->w->player2, $this->w->stranger), 403, 'forbidden');
        $this->assertSame(200, $this->copy('player', $this->w->player, $this->w->player2, $this->w->parkEdit)->status);
        $this->assertSame(['png'], $this->w->files('banner', 'player', $this->w->player));
    }

    public function testAHiddenDraftEventIsNotAnAcceptableSourceOrTarget(): void
    {
        $this->seedBanner('event', $this->w->draft);
        // as a target: a refused caller gets 404, never 403
        $this->assertProblem($this->copy('event', $this->w->draft, $this->w->event, $this->w->stranger), 404, 'not_found');
        // as a source: the caller who may edit the target but not see the draft gets 404
        $this->assertProblem($this->copy('event', $this->w->event, $this->w->draft, $this->w->eventEdit), 404, 'not_found');
        $this->assertSame([], $this->w->files('banner', 'event', $this->w->event));
    }

    public function testBodyShapesAre422(): void
    {
        $id = $this->w->id('unit');
        $o = $this->w->id('unit', 2);
        $a = $this->w->unitOwner;
        foreach ([[], ['source_unit_id' => '12'], ['source_unit_id' => 0], ['source_park_id' => $o], ['source_unit_id' => $o, 'source_url' => 'http://x']] as $body) {
            $r = $this->call('POST', $this->url('unit', $id, '/copies'), ['key' => $this->key(), 'actor' => $a, 'body' => $body]);
            $this->assertProblem($r, 422, 'validation_failed');
        }
    }

    public function testAnActingKeyRemovesAndCopiesAsItsOwner(): void
    {
        $owner = $this->w->parkEdit;
        $acting = $this->actingKey($owner);
        $this->seedBanner('park', $this->w->parkA2);
        $r = $this->call('POST', $this->url('park', $this->w->parkA, '/copies'), ['key' => $acting, 'body' => ['source_park_id' => $this->w->parkA2]]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $rows = $this->auditRows($this->lastRequest->requestId);
        $this->assertSame(['request.write'], array_column($rows, 'event'));
        $this->assertSame($owner, (int) $rows[0]['actor_mundane_id'], 'the request.write audit names the owner');

        $r = $this->call('DELETE', $this->url('park', $this->w->parkA), ['key' => $acting]);
        $this->assertSame(204, $r->status, (string) $r->body);
        $this->assertSame($owner, (int) $this->auditRows($this->lastRequest->requestId)[0]['actor_mundane_id']);
        $audit = $this->w->dangerAudit('park', $this->w->parkA, 'Park::RemoveBanner');
        $this->assertSame($owner, (int) $audit[0]['by_whom_id'], 'the domain attributes the owner');
        $this->assertSame([], $this->w->files('banner', 'park', $this->w->parkA));
    }
}

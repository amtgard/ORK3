<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * AwardPhoto: upload pipeline limits, authorization on recommendations and
 * granted awards, delete rules, the RemoveAward cascade, and the read paths
 * (Report::PlayerAwardRecommendations, AwardProvenance). Images are made with GD
 * and handed over by path (the CLI escape in AwardPhoto::store replaces
 * is_uploaded_file). Skips without the sandbox database or without
 * ork_award_photo (db-migrations/2026-12-14-award-photos.sql).
 */
final class AwardPhotoTest extends TestCase
{
    use AwardPhotoFixture;

    protected function setUp(): void
    {
        $this->createPhotoFixture();
        $has = (int) $this->fx->pdo()->query(
            "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()
              AND table_name = '" . DB_PREFIX . "award_photo'"
        )->fetchColumn();
        if ($has === 0) {
            $this->markTestSkipped('Sandbox lacks ork_award_photo (2026-12-14-award-photos.sql).');
        }
        $this->useFixturePark();
    }

    protected function tearDown(): void
    {
        $this->tearDownPhotoFixture();
    }

    // ---- helpers ----------------------------------------------------------

    /** @return array<string, array> recipient, author, officer, outsider, admin */
    private function cast(): array
    {
        $c = [];
        foreach (['recipient', 'author', 'officer', 'outsider', 'admin'] as $tag) {
            $c[$tag] = $this->fx->createPlayerWithToken('aph-' . $tag, $this->k, $this->p);
        }
        $this->fx->insertScopedAuth($c['officer']['mundane_id'], $this->p, 0, 'create');
        $this->fx->insertGlobalAdmin($c['admin']['mundane_id']);
        foreach ($c as $person) {
            $this->people[] = $this->id($person);
        }

        return $c;
    }

    private function file(string $bytes, string $ext = 'bin'): string
    {
        $path = tempnam(sys_get_temp_dir(), 'aph') . '.' . $ext;
        file_put_contents($path, $bytes);

        return $this->tmp[] = $path;
    }

    private function statusOf(array $r): int
    {
        return (int) $r['Status'];
    }

    private function photoRows(string $col, int $id): array
    {
        return $this->fx->pdo()->query('SELECT * FROM ' . DB_PREFIX . 'award_photo WHERE ' . $col . ' = ' . $id)->fetchAll(PDO::FETCH_ASSOC);
    }

    // ---- upload pipeline ----------------------------------------------------

    public function testAuthorAttachesAJpegAndGetsMasterAndSmallFiles(): void
    {
        $c   = $this->cast();
        $rec = $this->rec($c);
        $r   = $this->svc->addToRecommendation($this->id($c['author']), $rec, $this->image(1000, 500), "  Caption\n here ");

        $this->assertSame(0, $this->statusOf($r), $r['Error'] ?? '');
        $photo = $r['Photo'];
        $this->assertSame('Caption here', $photo['Caption']);
        $this->assertSame(1000, $photo['Width']);
        $this->assertSame(500, $photo['Height']);
        $this->assertArrayNotHasKey('CreatedBy', $photo);

        $rows = $this->photoRows('recommendations_id', $rec);
        $this->assertCount(1, $rows);
        $this->assertSame('jpg', $rows[0]['ext']);
        $this->assertSame(0, (int) $rows[0]['awards_id']);
        $this->assertFileExists(DIR_AWARD_PHOTO . AwardPhoto::fileName($rows[0]));
        $small = DIR_AWARD_PHOTO . AwardPhoto::smallFileName($rows[0]);
        $this->assertFileExists($small);
        $dim = getimagesize($small);
        $this->assertSame(320, $dim[0]);
        $this->assertSame(160, $dim[1]);
        $medium = DIR_AWARD_PHOTO . AwardPhoto::mediumFileName($rows[0]);
        $this->assertSame([640, 320], array_slice(getimagesize($medium), 0, 2));
        $this->assertStringEndsWith('/' . AwardPhoto::mediumFileName($rows[0]), $photo['MediumUrl']);
    }

    public function testLargeImagesAreClampedTo1600(): void
    {
        $c = $this->cast();
        $r = $this->svc->addToRecommendation($this->id($c['author']), $this->rec($c), $this->image(3200, 1600), '');
        $this->assertSame(0, $this->statusOf($r), $r['Error'] ?? '');
        $this->assertSame(1600, $r['Photo']['Width']);
        $this->assertSame(800, $r['Photo']['Height']);
    }

    public function testSmallOpaqueAndTransparentPngsStayPng(): void
    {
        $c   = $this->cast();
        $rec = $this->rec($c);
        $a   = $this->svc->addToRecommendation($this->id($c['author']), $rec, $this->image(400, 400, 'png'), '');
        $b   = $this->svc->addToRecommendation($this->id($c['author']), $rec, $this->image(400, 400, 'png', true), '');
        $this->assertSame(0, $this->statusOf($a), $a['Error'] ?? '');
        $this->assertSame(0, $this->statusOf($b), $b['Error'] ?? '');
        $this->assertStringEndsWith('.png', $a['Photo']['Url']);
        $this->assertStringEndsWith('.png', $b['Photo']['Url']);
    }

    public function testRejectsOversizeUpload(): void
    {
        $c    = $this->cast();
        $big  = $this->file("\xFF\xD8\xFF" . str_repeat('x', ImageUpload::MAX_BYTES), 'jpg');
        $r    = $this->svc->addToRecommendation($this->id($c['author']), $this->rec($c), $big, '');
        $this->assertSame(4, $this->statusOf($r));
        $this->assertStringContainsString('too large', $r['Error']);
    }

    public function testRejectsNonImagesAndSpoofedExtensions(): void
    {
        $c   = $this->cast();
        $rec = $this->rec($c);
        $me  = $this->id($c['author']);
        foreach ([
            $this->file('just some text', 'jpg'),
            $this->file('<?php echo 1;', 'png'),
            $this->file("GIF89a\x01\x00\x01\x00\x00\x00\x00;", 'jpg'),
        ] as $path) {
            $this->assertSame(4, $this->statusOf($this->svc->addToRecommendation($me, $rec, $path, '')), $path);
        }
        $this->assertSame(4, $this->statusOf($this->svc->addToRecommendation($me, $rec, '/nonexistent/file.jpg', '')));
        $this->assertSame(4, $this->statusOf($this->svc->addToRecommendation($me, $rec, '', '')));
        $this->assertCount(0, $this->photoRows('recommendations_id', $rec));
    }

    public function testRejectsMoreThan40Megapixels(): void
    {
        // A header-only PNG claiming 7000x7000 (49 MP): getimagesize reads the IHDR
        // only, so this proves the guard fires before GD tries to allocate it.
        $ihdr = pack('N', 7000) . pack('N', 7000) . "\x08\x02\x00\x00\x00";
        $png  = "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . $ihdr . pack('N', crc32('IHDR' . $ihdr));
        $c    = $this->cast();
        $r    = $this->svc->addToRecommendation($this->id($c['author']), $this->rec($c), $this->file($png, 'png'), '');
        $this->assertSame(4, $this->statusOf($r));
        $this->assertStringContainsString('too many pixels', $r['Error']);
    }

    public function testCapsAtFourPhotosPerTarget(): void
    {
        $c   = $this->cast();
        $rec = $this->rec($c);
        $me  = $this->id($c['author']);
        for ($i = 0; $i < AwardPhoto::MAX_PER_TARGET; $i++) {
            $r = $this->svc->addToRecommendation($me, $rec, $this->image(200, 200), '');
            $this->assertSame(0, $this->statusOf($r), $r['Error'] ?? '');
        }
        $r = $this->svc->addToRecommendation($me, $rec, $this->image(200, 200), '');
        $this->assertSame(4, $this->statusOf($r));
        $this->assertCount(AwardPhoto::MAX_PER_TARGET, $this->photoRows('recommendations_id', $rec));
    }

    public function testCaptionIsCappedAt140(): void
    {
        $c = $this->cast();
        $r = $this->svc->addToRecommendation($this->id($c['author']), $this->rec($c), $this->image(100, 100), str_repeat('z', 400));
        $this->assertSame(0, $this->statusOf($r), $r['Error'] ?? '');
        $this->assertSame(140, mb_strlen($r['Photo']['Caption']));
    }

    // ---- recommendation authorization ----------------------------------------

    public function testOnlyTheRecommendationAuthorMayAddPhotos(): void
    {
        $c   = $this->cast();
        $rec = $this->rec($c);

        foreach (['recipient', 'officer', 'outsider', 'admin'] as $who) {
            $r = $this->svc->addToRecommendation($this->id($c[$who]), $rec, $this->image(100, 100), '');
            // Public rec: they can see it, so they get "no authorization", not "not found".
            $this->assertSame(5, $this->statusOf($r), $who);
        }
        $this->assertSame(5, $this->statusOf($this->svc->addToRecommendation(0, $rec, $this->image(100, 100), '')));
        $this->assertCount(0, $this->photoRows('recommendations_id', $rec));
    }

    public function testHiddenRecommendationReadsAsNotFoundToAnOutsider(): void
    {
        $c   = $this->cast();
        $rec = $this->rec($c, ['monarchy_only' => 1]);
        $r   = $this->svc->addToRecommendation($this->id($c['outsider']), $rec, $this->image(100, 100), '');
        $this->assertSame(4, $this->statusOf($r));
        $this->assertSame('Recommendation not found.', $r['Error']);
        // The recipient of a hidden rec must not learn it exists either.
        $r = $this->svc->addToRecommendation($this->id($c['recipient']), $rec, $this->image(100, 100), '');
        $this->assertSame('Recommendation not found.', $r['Error']);
        // Its author still may.
        $ok = $this->svc->addToRecommendation($this->id($c['author']), $rec, $this->image(100, 100), '');
        $this->assertSame(0, $this->statusOf($ok), $ok['Error'] ?? '');
    }

    public function testDeletedAndMissingRecommendationsAreNotFound(): void
    {
        $c   = $this->cast();
        $rec = $this->rec($c, ['dismissed_by' => $this->id($c['officer'])]);
        $me  = $this->id($c['author']);
        $this->assertSame('Recommendation not found.', $this->svc->addToRecommendation($me, $rec, $this->image(100, 100), '')['Error']);
        $this->assertSame('Recommendation not found.', $this->svc->addToRecommendation($me, 999999999, $this->image(100, 100), '')['Error']);
        $this->assertSame(4, $this->statusOf($this->svc->addToRecommendation($me, 0, $this->image(100, 100), '')));
    }

    // ---- award authorization --------------------------------------------------

    public function testAwardAuthorizationMatrix(): void
    {
        $c     = $this->cast();
        $award = $this->award($c);

        // A global admin passes HasAuthority at any park (the UpdateAward rule).
        $expect = ['recipient' => 0, 'officer' => 0, 'admin' => 0, 'outsider' => 5, 'author' => 5];
        foreach ($expect as $who => $status) {
            $r = $this->svc->addToAward($this->id($c[$who]), $award, $this->image(100, 100), '');
            $this->assertSame($status, $this->statusOf($r), $who . ': ' . ($r['Error'] ?? ''));
        }
        $this->assertSame(5, $this->statusOf($this->svc->addToAward(0, $award, $this->image(100, 100), '')));
        $this->assertCount(3, $this->photoRows('awards_id', $award));
    }

    public function testRevokedAndMissingAwardsAreNotFound(): void
    {
        $c       = $this->cast();
        $revoked = $this->award($c, 1);
        $r       = $this->svc->addToAward($this->id($c['officer']), $revoked, $this->image(100, 100), '');
        $this->assertSame(4, $this->statusOf($r));
        $this->assertSame('Award not found.', $r['Error']);
        $this->assertSame(4, $this->statusOf($this->svc->addToAward($this->id($c['officer']), 999999999, $this->image(100, 100), '')));
    }

    // ---- delete -------------------------------------------------------------

    public function testDeleteRulesForAwardPhotos(): void
    {
        $c     = $this->cast();
        $award = $this->award($c);
        $up    = function (string $who) use ($c, $award): array {
            $r = $this->svc->addToAward($this->id($c[$who]), $award, $this->image(500, 500), '');
            $this->assertSame(0, $this->statusOf($r), $r['Error'] ?? '');

            return $r['Photo'];
        };

        // Uploader (the recipient) removes their own.
        $mine = $up('recipient');
        $row  = $this->photoRows('awards_id', $award)[0];
        $this->assertFileExists(DIR_AWARD_PHOTO . AwardPhoto::fileName($row));
        $this->assertSame(0, $this->statusOf($this->svc->delete($this->id($c['recipient']), $mine['PhotoId'])));
        $this->assertFileDoesNotExist(DIR_AWARD_PHOTO . AwardPhoto::fileName($row));
        $this->assertFileDoesNotExist(DIR_AWARD_PHOTO . AwardPhoto::smallFileName($row));
        $this->assertCount(0, $this->photoRows('awards_id', $award));

        // An outsider cannot; an officer over the park can; a global admin can.
        $theirs = $up('recipient');
        $this->assertSame(5, $this->statusOf($this->svc->delete($this->id($c['outsider']), $theirs['PhotoId'])));
        $this->assertSame(5, $this->statusOf($this->svc->delete(0, $theirs['PhotoId'])));
        $this->assertSame(0, $this->statusOf($this->svc->delete($this->id($c['officer']), $theirs['PhotoId'])));
        $again = $up('recipient');
        $this->assertSame(0, $this->statusOf($this->svc->delete($this->id($c['admin']), $again['PhotoId'])));

        // The recipient removes a photo on their award that someone else uploaded.
        $byOfficer = $up('officer');
        $this->assertSame(0, $this->statusOf($this->svc->delete($this->id($c['recipient']), $byOfficer['PhotoId'])));

        $this->assertSame(4, $this->statusOf($this->svc->delete($this->id($c['officer']), 999999999)));
    }

    public function testLegendLocksOfficersButNotTheAuthorOfARecPhoto(): void
    {
        $c     = $this->cast();
        $rec   = $this->rec($c);
        $award = $this->award($c);
        $onRec = $this->svc->addToRecommendation($this->id($c['author']), $rec, $this->image(200, 200), '')['Photo'];
        $onAwd = $this->svc->addToAward($this->id($c['recipient']), $award, $this->image(200, 200), '')['Photo'];
        $this->fx->pdo()->exec('UPDATE ' . DB_PREFIX . 'mundane SET is_legend = 1 WHERE mundane_id = ' . $this->id($c['recipient']));
        Legend::clearMemo();

        foreach ([['officer', $onRec], ['officer', $onAwd], ['recipient', $onAwd]] as [$who, $photo]) {
            $r = $this->svc->delete($this->id($c[$who]), $photo['PhotoId']);
            $this->assertSame(5, $this->statusOf($r), $who);
            $this->assertSame(Legend::REFUSED, $r['Error']);
        }
        $park = (int) $this->p;
        $flag = function (string $who, string $kind, array $photo) use ($c, $park): bool {
            return $this->svc->withViewerFlags($this->id($c[$who]), $kind, $this->id($c['recipient']), $park, [$photo])[0]['ViewerCanDelete'];
        };
        $this->assertTrue($flag('author', 'rec', $onRec));
        $this->assertFalse($flag('officer', 'rec', $onRec));
        $this->assertFalse($flag('officer', 'award', $onAwd));
        $this->assertFalse($flag('recipient', 'award', $onAwd));
        $this->assertFalse($this->svc->canAddToAward($this->id($c['officer']), $this->id($c['recipient']), $park, 0));

        $this->assertSame(0, $this->statusOf($this->svc->delete($this->id($c['author']), $onRec['PhotoId'])));
        Legend::clearMemo();
    }

    public function testMergePlayerRehomesUploadsToTheSurvivor(): void
    {
        $c     = $this->cast();
        $rec   = $this->rec($c);
        $photo = $this->svc->addToRecommendation($this->id($c['author']), $rec, $this->image(200, 200), '')['Photo'];

        unset($_SESSION['is_authorized_mundane_id']);
        $res = Ork3::$Lib->player->MergePlayer([
            'Token'         => $c['admin']['token'],
            'FromMundaneId' => $this->id($c['author']),
            'ToMundaneId'   => $this->id($c['outsider']),
        ]);
        $this->assertSame(0, $res['Status'] ?? -1, json_encode($res));

        $this->assertSame($this->id($c['outsider']), (int) $this->photoRows('recommendations_id', $rec)[0]['created_by']);
        $this->assertSame(0, $this->statusOf($this->svc->delete($this->id($c['outsider']), $photo['PhotoId'])));
    }

    public function testCountsForAwards(): void
    {
        $c     = $this->cast();
        $two   = $this->award($c);
        $one   = $this->award($c);
        $none  = $this->award($c);
        $me    = $this->id($c['recipient']);
        $this->svc->addToAward($me, $two, $this->image(200, 200), '');
        $this->svc->addToAward($me, $two, $this->image(200, 200), '');
        $this->svc->addToAward($me, $one, $this->image(200, 200), '');

        $this->assertEquals([$two => 2, $one => 1], $this->svc->countsForAwards([$two, $one, $none, 0, -1]));
        $this->assertSame([], $this->svc->countsForAwards([]));
    }

    public function testDeleteRulesForRecommendationPhotos(): void
    {
        $c   = $this->cast();
        $rec = $this->rec($c);
        $r   = $this->svc->addToRecommendation($this->id($c['author']), $rec, $this->image(500, 500), '');
        $pid = $r['Photo']['PhotoId'];

        $this->assertSame(5, $this->statusOf($this->svc->delete($this->id($c['outsider']), $pid)));
        $this->assertSame(5, $this->statusOf($this->svc->delete($this->id($c['recipient']), $pid)));
        $this->assertCount(1, $this->photoRows('recommendations_id', $rec));
        $this->assertSame(0, $this->statusOf($this->svc->delete($this->id($c['officer']), $pid)));

        $r2 = $this->svc->addToRecommendation($this->id($c['author']), $rec, $this->image(500, 500), '');
        $this->assertSame(0, $this->statusOf($this->svc->delete($this->id($c['author']), $r2['Photo']['PhotoId'])));
        $this->assertCount(0, $this->photoRows('recommendations_id', $rec));
    }

    public function testPhotoOnAHiddenRecommendationIsNotFoundToAnOutsider(): void
    {
        $c   = $this->cast();
        $rec = $this->rec($c, ['monarchy_only' => 1]);
        $r   = $this->svc->addToRecommendation($this->id($c['author']), $rec, $this->image(300, 300), '');
        $out = $this->svc->delete($this->id($c['outsider']), $r['Photo']['PhotoId']);
        $this->assertSame(4, $this->statusOf($out));
        $this->assertSame('Photo not found.', $out['Error']);
        $this->assertCount(1, $this->photoRows('recommendations_id', $rec));
    }

    // ---- cascade ------------------------------------------------------------

    /** store() is entered with a target that was there when it was looked up. */
    public function testAnUploadWhoseTargetWentAwayMeanwhileIsNotStored(): void
    {
        $c      = $this->cast();
        $award  = $this->award($c);
        $rec    = $this->rec($c);
        $viewer = $this->id($c['recipient']);
        $this->fx->pdo()->exec('DELETE FROM ' . DB_PREFIX . 'awards WHERE awards_id = ' . $award);
        $this->fx->pdo()->exec('UPDATE ' . DB_PREFIX . 'recommendations SET deleted_at = NOW(), deleted_by = ' . $viewer . ' WHERE recommendations_id = ' . $rec);
        $store = new ReflectionMethod(AwardPhoto::class, 'store');
        foreach ([AwardPhotoStore::KIND_AWARD => $award, AwardPhotoStore::KIND_REC => $rec] as $kind => $id) {
            $target = ['Kind' => $kind, 'Id' => $id, 'RecipientId' => $viewer, 'ParkId' => $this->p];
            $r = $store->invoke($this->svc, $viewer, $target, $this->image(), '', [], [], 0);
            $this->assertSame(4, $r['Status'], $kind);
            $this->assertStringContainsString('no longer there', $r['Error']);
            $this->assertSame(0, Ork3::$Lib->awardphotostore->countFor($kind, $id));
        }
    }

    public function testRemoveAwardCascadesToPhotoRowsAndFiles(): void
    {
        $c     = $this->cast();
        $award = $this->award($c);
        $this->assertSame(0, $this->statusOf($this->svc->addToAward($this->id($c['recipient']), $award, $this->image(800, 800), '')));
        $row = $this->photoRows('awards_id', $award)[0];
        $this->assertFileExists(DIR_AWARD_PHOTO . AwardPhoto::fileName($row));
        $this->assertFileExists(DIR_AWARD_PHOTO . AwardPhoto::mediumFileName($row));

        unset($_SESSION['is_authorized_mundane_id']);
        Ork3::$Lib->player->RemoveAward(['Token' => $c['officer']['token'], 'AwardsId' => $award]);

        $this->assertCount(0, $this->photoRows('awards_id', $award));
        $this->assertFileDoesNotExist(DIR_AWARD_PHOTO . AwardPhoto::fileName($row));
        $this->assertFileDoesNotExist(DIR_AWARD_PHOTO . AwardPhoto::smallFileName($row));
        $this->assertFileDoesNotExist(DIR_AWARD_PHOTO . AwardPhoto::mediumFileName($row));
    }

    public function testDeleteForRemovesOnlyThatTarget(): void
    {
        $c  = $this->cast();
        $a1 = $this->award($c);
        $a2 = $this->award($c);
        $this->svc->addToAward($this->id($c['recipient']), $a1, $this->image(200, 200), '');
        $this->svc->addToAward($this->id($c['recipient']), $a2, $this->image(200, 200), '');
        $this->assertSame(1, $this->svc->deleteFor('award', $a1));
        try {
            $this->svc->deleteFor('bogus', $a2);
            $this->fail('An unknown kind must throw.');
        } catch (\UnhandledMatchError) {
        }
        $this->assertSame(0, $this->svc->deleteFor('award', 0));
        $this->assertCount(0, $this->photoRows('awards_id', $a1));
        $this->assertCount(1, $this->photoRows('awards_id', $a2));
    }

    // ---- failed and contended deletes ---------------------------------------

    private function tagCount(int $photoId): int
    {
        return (int) $this->fx->pdo()->query('SELECT COUNT(*) FROM ' . DB_PREFIX . "award_photo_artisan WHERE award_photo_id = $photoId")->fetchColumn();
    }

    public function testAFailedDeleteSaysSoAndKeepsRowTagsAndFiles(): void
    {
        $c     = $this->cast();
        $me    = $this->id($c['recipient']);
        $award = $this->award($c);
        $pid   = $this->svc->addToAward($me, $award, $this->image(800, 800), '', (string) $me)['Photo']['PhotoId'];
        $row   = $this->photoRows('awards_id', $award)[0];
        $real  = Ork3::$Lib->awardphotostore;
        Ork3::$Lib->awardphotostore = new class () extends AwardPhotoStore {
            public function delete(int $photoId): bool
            {
                return false;
            }
        };
        try {
            $r = $this->svc->delete($me, $pid);
        } finally {
            Ork3::$Lib->awardphotostore = $real;
        }

        $this->assertSame(4, $this->statusOf($r));
        $this->assertSame('Could not remove the photo. Please try again.', $r['Error']);
        $this->assertCount(1, $this->photoRows('awards_id', $award));
        $this->assertSame(1, $this->tagCount($pid));
        $this->assertFileExists(DIR_AWARD_PHOTO . AwardPhoto::fileName($row));
        $this->assertFileExists(DIR_AWARD_PHOTO . AwardPhoto::smallFileName($row));
        $this->assertFileExists(DIR_AWARD_PHOTO . AwardPhoto::mediumFileName($row));

        $this->assertSame(0, $this->statusOf($this->svc->delete($me, $pid)));
        $this->assertCount(0, $this->photoRows('awards_id', $award));
        $this->assertSame(0, $this->tagCount($pid));
        $this->assertFileDoesNotExist(DIR_AWARD_PHOTO . AwardPhoto::fileName($row));
        $this->assertFileDoesNotExist(DIR_AWARD_PHOTO . AwardPhoto::smallFileName($row));
        $this->assertFileDoesNotExist(DIR_AWARD_PHOTO . AwardPhoto::mediumFileName($row));
    }

    /** Slow on purpose: each refused write waits out the 5 s lock timeout. */
    public function testABusyTargetRefusesDeleteAndEditButNotTheCascade(): void
    {
        $c     = $this->cast();
        $me    = $this->id($c['recipient']);
        $award = $this->award($c);
        $pid   = $this->svc->addToAward($me, $award, $this->image(500, 500), 'before', (string) $me)['Photo']['PhotoId'];
        $row   = $this->photoRows('awards_id', $award)[0];
        $other = CourtFixture::create()->pdo();
        $name  = 'award_photo:' . AwardPhotoStore::column(AwardPhotoStore::KIND_AWARD) . ':' . $award;
        $this->assertSame(1, (int) $other->query("SELECT GET_LOCK('$name', 0)")->fetchColumn());
        try {
            $del = $this->svc->delete($me, $pid);
            $this->assertSame(4, $this->statusOf($del));
            $this->assertSame('Could not remove the photo. Please try again.', $del['Error']);
            $this->assertSame(4, $this->statusOf($this->svc->edit($me, $pid, '', 'after')));
            $this->assertSame('before', $this->photoRows('awards_id', $award)[0]['caption']);
            $this->assertSame(1, $this->tagCount($pid));
            $this->assertFileExists(DIR_AWARD_PHOTO . AwardPhoto::fileName($row));

            $this->assertSame(1, $this->svc->deleteFor('award', $award));
            $this->assertCount(0, $this->photoRows('awards_id', $award));
            $this->assertSame(0, $this->tagCount($pid));
            $this->assertFileDoesNotExist(DIR_AWARD_PHOTO . AwardPhoto::fileName($row));
        } finally {
            $other->query("SELECT RELEASE_LOCK('$name')");
        }
    }

    // ---- read paths ---------------------------------------------------------

    public function testForRecommendationsAndForAwardGroupAndOrderPhotos(): void
    {
        $c    = $this->cast();
        $r1   = $this->rec($c);
        $r2   = $this->rec($c);
        $me   = $this->id($c['author']);
        $p1   = $this->svc->addToRecommendation($me, $r1, $this->image(200, 200), 'first')['Photo'];
        $p2   = $this->svc->addToRecommendation($me, $r1, $this->image(200, 200), 'second')['Photo'];
        $map  = $this->svc->forRecommendations([$r1, $r2, 0, -5]);
        $this->assertSame([$r1], array_keys($map));
        $this->assertSame([$p1['PhotoId'], $p2['PhotoId']], array_column($map[$r1], 'PhotoId'));
        $this->assertSame([], $this->svc->forRecommendations([]));
        $this->assertSame([], $this->svc->forAward(0));
    }

    public function testReportPlayerAwardRecommendationsCarriesPhotosAndViewerFlag(): void
    {
        $c   = $this->cast();
        $rec = $this->rec($c);
        $this->svc->addToRecommendation($this->id($c['author']), $rec, $this->image(300, 300), 'on the report');

        $find = function (array $viewer) use ($c, $rec): ?array {
            unset($_SESSION['is_authorized_mundane_id']);
            $r = Ork3::$Lib->report->PlayerAwardRecommendations([
                'PlayerId'    => $this->id($c['recipient']),
                'Token'       => $viewer['token'],
                'RequestedBy' => $this->id($viewer),
                'SkipCache'   => 1,
            ]);
            foreach ($r['AwardRecommendations'] ?? [] as $row) {
                if ((int) $row['RecommendationsId'] === $rec) {
                    return $row;
                }
            }

            return null;
        };

        $asAuthor = $find($c['author']);
        $this->assertNotNull($asAuthor);
        $this->assertCount(1, $asAuthor['Photos']);
        $this->assertSame('on the report', $asAuthor['Photos'][0]['Caption']);
        $this->assertTrue($asAuthor['ViewerCanAddPhoto']);

        $asOutsider = $find($c['outsider']);
        $this->assertNotNull($asOutsider);
        $this->assertCount(1, $asOutsider['Photos']);
        $this->assertFalse($asOutsider['ViewerCanAddPhoto']);
    }

    public function testKingdomScopeCarriesPhotosAndDropsHiddenRecs(): void
    {
        $c      = $this->cast();
        $public = $this->rec($c);
        $hidden = $this->rec($c, ['monarchy_only' => 1]);
        $author = $this->id($c['author']);
        $this->svc->addToRecommendation($author, $public, $this->image(200, 200), 'public one');
        $this->svc->addToRecommendation($author, $hidden, $this->image(200, 200), 'hidden one');

        $list = function (array $viewer): array {
            unset($_SESSION['is_authorized_mundane_id']);
            $r = Ork3::$Lib->report->PlayerAwardRecommendations([
                'KingdomId'      => $this->k,
                'Token'          => $viewer['token'] ?? '',
                'RequestedBy'    => (int) ($viewer['mundane_id'] ?? 0),
                'SkipCache'      => 1,
                'IncludeKnights' => 1,
                'IncludeMasters' => 1,
                'IncludeLadder'  => 1,
                'LadderMinimum'  => 0,
            ]);

            return array_column($r['AwardRecommendations'] ?? [], null, 'RecommendationsId');
        };

        $asOutsider = $list($c['outsider']);
        $this->assertArrayHasKey($public, $asOutsider);
        $this->assertArrayNotHasKey($hidden, $asOutsider);
        $this->assertSame('public one', $asOutsider[$public]['Photos'][0]['Caption']);
        $this->assertFalse($asOutsider[$public]['Photos'][0]['ViewerCanDelete']);
        $this->assertFalse($asOutsider[$public]['ViewerCanAddPhoto']);

        $anon = $list([]);
        $this->assertArrayNotHasKey($hidden, $anon);
        $this->assertFalse($anon[$public]['Photos'][0]['ViewerCanDelete']);
        $this->assertFalse($anon[$public]['ViewerCanAddPhoto']);

        $asAuthor = $list($c['author']);
        $this->assertSame('hidden one', $asAuthor[$hidden]['Photos'][0]['Caption']);
        $this->assertTrue($asAuthor[$hidden]['Photos'][0]['ViewerCanDelete']);
        $this->assertTrue($asAuthor[$public]['ViewerCanAddPhoto']);
    }

    public function testAnonymousRecPhotoNeverExposesTheAuthorIdToAPlainViewer(): void
    {
        $c      = $this->cast();
        $rec    = $this->rec($c, ['mask_giver' => 1]);
        $author = $this->id($c['author']);
        $this->svc->addToRecommendation($author, $rec, $this->image(300, 300), 'anon');

        $find = function (array $viewer) use ($c, $rec): ?array {
            unset($_SESSION['is_authorized_mundane_id']);
            $r = Ork3::$Lib->report->PlayerAwardRecommendations([
                'PlayerId'    => $this->id($c['recipient']),
                'Token'       => $viewer['token'],
                'RequestedBy' => $this->id($viewer),
            ]);
            foreach ($r['AwardRecommendations'] ?? [] as $row) {
                if ((int) $row['RecommendationsId'] === $rec) {
                    return $row;
                }
            }

            return null;
        };

        // Warm the shared cache as the author, then read as a plain viewer.
        $asAuthor = $find($c['author']);
        $this->assertNotNull($asAuthor);
        $this->assertTrue($asAuthor['Photos'][0]['ViewerCanDelete']);

        $row = $find($c['outsider']);
        $this->assertNotNull($row);
        $this->assertCount(1, $row['Photos']);
        $this->assertFalse($row['Photos'][0]['ViewerCanDelete']);
        $this->assertArrayNotHasKey('CreatedBy', $row['Photos'][0]);
        $this->assertNull($row['RecommendedById']);
        // The author's id must appear as a value nowhere in the photo payloads.
        $this->assertNotContains($author, array_map('intval', array_filter(
            iterator_to_array(new RecursiveIteratorIterator(new RecursiveArrayIterator($row['Photos']))),
            'is_numeric'
        )) ?: [0]);
    }

    public function testAwardProvenanceShowsPhotosAndWhoMayManageThem(): void
    {
        $c     = $this->cast();
        $award = $this->award($c);
        $this->svc->addToAward($this->id($c['recipient']), $award, $this->image(300, 300), 'scroll');

        $asRecipient = Ork3::$Lib->awardprovenance->award_provenance($award, $this->id($c['recipient']));
        $this->assertCount(1, $asRecipient['Photos']);
        $this->assertTrue($asRecipient['CanAddPhoto']);
        $this->assertArrayNotHasKey('CanDeletePhotos', $asRecipient);
        $this->assertTrue($asRecipient['Photos'][0]['ViewerCanDelete']);

        $asOutsider = Ork3::$Lib->awardprovenance->award_provenance($award, $this->id($c['outsider']));
        $this->assertCount(1, $asOutsider['Photos']);
        $this->assertFalse($asOutsider['CanAddPhoto']);
        $this->assertFalse($asOutsider['Photos'][0]['ViewerCanDelete']);

        $anon = Ork3::$Lib->awardprovenance->award_provenance($award, 0);
        $this->assertFalse($anon['CanAddPhoto']);
    }

    public function testModelShimMapsViewerFromTokenAndRejectsBadInput(): void
    {
        $c   = $this->cast();
        $rec = $this->rec($c);
        $m   = new Model_Award();
        $img = $this->image(200, 200);
        $file = ['error' => UPLOAD_ERR_OK, 'tmp_name' => $img];

        unset($_SESSION['is_authorized_mundane_id']);
        $noTok = $m->award_photo_upload(['Kind' => 'rec', 'Id' => $rec], $file, '');
        $this->assertSame(5, $noTok['Status']);

        unset($_SESSION['is_authorized_mundane_id']);
        $bad = $m->award_photo_upload(['Kind' => 'nope', 'Id' => $rec], $file, $c['author']['token']);
        $this->assertSame(4, $bad['Status']);

        unset($_SESSION['is_authorized_mundane_id']);
        $none = $m->award_photo_upload(['Kind' => 'rec', 'Id' => $rec], ['error' => UPLOAD_ERR_NO_FILE], $c['author']['token']);
        $this->assertSame(4, $none['Status']);

        unset($_SESSION['is_authorized_mundane_id']);
        $ok = $m->award_photo_upload(['Kind' => 'rec', 'Id' => $rec, 'Caption' => 'via model'], $file, $c['author']['token']);
        $this->assertSame(0, $ok['Status'], $ok['Error'] ?? '');

        unset($_SESSION['is_authorized_mundane_id']);
        $del = $m->award_photo_delete(['PhotoId' => $ok['Photo']['PhotoId']], $c['author']['token']);
        $this->assertSame(0, $del['Status']);
    }

    public function testAnArrayCaptionIsRefusedOnUpload(): void
    {
        $c    = $this->cast();
        $rec  = $this->rec($c);
        $file = ['error' => UPLOAD_ERR_OK, 'tmp_name' => $this->image(200, 200)];

        unset($_SESSION['is_authorized_mundane_id']);
        $r = (new Model_Award())->award_photo_upload(['Kind' => 'rec', 'Id' => $rec, 'Caption' => ['x']], $file, $c['author']['token']);

        $this->assertSame(4, $r['Status']);
        $this->assertSame('That caption could not be read.', $r['Error']);
        $this->assertCount(0, $this->photoRows('recommendations_id', $rec));
    }

    // ---- data-access store ---------------------------------------------------

    public function testStoreRoundTripCountLockAndDelete(): void
    {
        $store = Ork3::$Lib->awardphotostore;
        $uid   = $this->id($this->cast()['author']);
        $award = 2000000000 + random_int(1, 999999);
        $a = $store->insert('award', $award, 'jpg', str_repeat('a', 16), 10, 20, "it's \"q\"", $uid);
        $b = $store->insert('award', $award, 'png', str_repeat('b', 16), 30, 40, '', $uid);
        $this->assertGreaterThan(0, $a);
        $this->assertGreaterThan($a, $b);
        $this->assertSame("it's \"q\"", $store->find($a)['caption']);
        $this->assertSame([$a, $b], array_map('intval', array_column($store->forTarget(AwardPhotoStore::KIND_AWARD, $award), 'award_photo_id')));
        $this->assertSame(2, $store->countFor('award', $award));
        $this->assertSame([$a, $b], $store->idsUploadedBy($uid, [$a, $b, 0]));
        $this->assertSame([], $store->idsUploadedBy($uid + 1, [$a, $b]));
        try {
            $store->insert('bogus', $award, 'jpg', str_repeat('a', 16), 1, 1, '', $uid);
            $this->fail('An unknown kind must throw.');
        } catch (\UnhandledMatchError) {
        }
        $this->assertTrue($store->lock('award', $award));
        $store->unlock('award', $award);
        $this->assertTrue($store->begin());
        $this->assertTrue($store->rollback());
        $this->assertTrue($store->delete($a));
        $this->assertNull($store->find($a));
        $this->assertTrue($store->delete($b));
    }
}

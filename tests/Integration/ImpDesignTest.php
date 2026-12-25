<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * ImpDesign: Print Studio's saved designs, stored as data in ork_imp_design
 * (never as images). Save with a rev conflict check, reopen with taken-down
 * photos dropped and event changes listed, list, rename, soft delete,
 * duplicate, and the summary / photoIds / photoUsage reads other modules use.
 *
 * Org: kingdom K (IMP on) with parks Y and Z; kingdom K2 (IMP on) with park W.
 * Roles: Y's park officer, two members at [K,Y], a member at [K,Z], K's
 * kingdom officer, an ORK admin, and a player with no role.
 */
final class ImpDesignTest extends TestCase
{
    use ImpPrintFixture;
    use ImpTplRender;

    private int $K = 0;

    private int $K2 = 0;

    private int $Y = 0;

    private int $Z = 0;

    private int $yOfficer = 0;

    private int $memberY = 0;

    private int $memberY2 = 0;

    private int $memberZ = 0;

    private int $kOfficer = 0;

    private int $admin = 0;

    private int $stranger = 0;

    /** @var list<string> */
    private array $tmpFiles = [];

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->assertStringNotContainsString('/assets/', DIR_IMP, 'Tests must never write into assets/imp/.');
        $this->K = $this->kingdom('dsK');
        $this->K2 = $this->kingdom('dsK2');
        $this->Y = $this->park($this->K, 'dsY');
        $this->Z = $this->park($this->K, 'dsZ');
        $this->impEnable($this->K);
        $this->impEnable($this->K2);
        $this->yOfficer = $this->player('dsYO', $this->Y, $this->K);
        $this->officer($this->yOfficer, AUTH_PARK, $this->Y, AUTH_CREATE);
        $this->memberY = $this->player('dsMY', $this->Y, $this->K);
        $this->printMember($this->K, $this->Y, $this->memberY);
        $this->memberY2 = $this->player('dsMY2', $this->Y, $this->K);
        $this->printMember($this->K, $this->Y, $this->memberY2);
        $this->memberZ = $this->player('dsMZ', $this->Z, $this->K);
        $this->printMember($this->K, $this->Z, $this->memberZ);
        $this->kOfficer = $this->player('dsKO', $this->Y, $this->K);
        $this->officer($this->kOfficer, AUTH_KINGDOM, $this->K, AUTH_CREATE);
        $this->admin = $this->player('dsA', $this->Y, $this->K);
        $this->officer($this->admin, AUTH_ADMIN, 0, AUTH_ADMIN);
        $this->stranger = $this->player('dsS', $this->Y, $this->K);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $m = implode(',', array_map('intval', $this->fx['mundane'] ?: [-1]));
            $keys = $this->pdo->query('SELECT file_key FROM ' . DB_PREFIX . "imp_photo WHERE uploader_id IN ({$m})")
                ->fetchAll(PDO::FETCH_COLUMN);
            $media = new ImpMedia();
            foreach ($keys as $key) {
                $media->delete((string) $key);
            }
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "danger_audit WHERE method_call LIKE 'Imp::%' AND by_whom_id IN ({$m})");
        }
        foreach ($this->tmpFiles as $f) {
            @unlink($f);
        }
        $this->printCleanup();
        $this->tearDownFixture();
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function designAs(int $uid): ImpDesign
    {
        $d = new ImpDesign();
        $d->setActor($uid);
        return $d;
    }

    /** A real library photo at [k,p] uploaded by $uploader (who needs a role there). */
    private function makePhoto(int $k, int $p, int $uploader, bool $creditRequired = true): int
    {
        $gd = imagecreatetruecolor(24, 16);
        imagefill($gd, 0, 0, imagecolorallocate($gd, 40, 90, 160));
        $f = tempnam(sys_get_temp_dir(), 'impds');
        imagejpeg($gd, $f, 85);
        imagedestroy($gd);
        $this->tmpFiles[] = $f;
        $photos = new ImpPhoto();
        $photos->setActor($uploader);
        $r = $photos->create($k, $p, [
            'Title' => 'Design fixture photo',
            'Description' => '',
            'CreditRequired' => $creditRequired,
            'PhotographerIsUploader' => false,
            'PhotographerCredit' => 'Design Lens',
            'Attest' => ['permission' => true, 'consent' => true, 'no_minors' => true, 'release' => true],
            'Tags' => [],
        ], $f, 'image/jpeg');
        $this->assertSame(0, (int) $r['Status'], 'makePhoto: ' . (string) ($r['Error'] ?? ''));
        return (int) $r['PhotoId'];
    }

    private function setPhotoStatus(int $photoId, string $status): void
    {
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'imp_photo SET status = ? WHERE imp_photo_id = ?')->execute([$status, $photoId]);
    }

    private function hidePhoto(int $photoId): void
    {
        $this->setPhotoStatus($photoId, 'hidden');
    }

    /** A valid v1 doc placing $photo (or none), overridden by $over. */
    private function docWith(?int $photo = null, array $over = []): array
    {
        return $over + [
            'v' => 1,
            'job' => 'recruit',
            'layout' => 'photo_hero',
            'product' => 'letter',
            'orient' => 'portrait',
            'photos' => $photo === null ? [] : [['slot' => 'hero', 'id' => $photo, 'fx' => 0.5, 'fy' => 0.4, 'zoom' => 1]],
            'text' => ['title' => 'Come fight with us', 'tagline' => ''],
            'fill' => ['kind' => 'none', 'eventId' => 0, 'detailId' => 0],
        ];
    }

    private function in(string $name, array $doc, int $id = 0, int $rev = 0, int $source = 0): array
    {
        return ['DesignId' => $id, 'Name' => $name, 'Doc' => $doc, 'Rev' => $rev, 'TemplateSourceId' => $source];
    }

    /** Save and assert success; returns the payload. */
    private function saveOk(int $uid, int $k, int $p, array $in): array
    {
        $r = $this->designAs($uid)->save($k, $p, $in);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        return $r;
    }

    private function newDesign(int $uid, int $k, int $p, string $name = 'Spring flyer', ?array $doc = null): int
    {
        return (int) $this->saveOk($uid, $k, $p, $this->in($name, $doc ?? $this->docWith()))['DesignId'];
    }

    /** @return array<string, mixed> */
    private function designRow(int $id): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'imp_design WHERE imp_design_id = ?');
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($r, 'design row ' . $id);
        return $r;
    }

    private function designName(int $id): string
    {
        return (string) $this->designRow($id)['name'];
    }

    private function designPhotoRows(int $id): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'imp_design_photo WHERE imp_design_id = ?');
        $st->execute([$id]);
        return (int) $st->fetchColumn();
    }

    /** @return list<int> */
    private function designPhotoIds(int $id): array
    {
        $st = $this->pdo->prepare('SELECT imp_photo_id FROM ' . DB_PREFIX . 'imp_design_photo WHERE imp_design_id = ? ORDER BY imp_photo_id');
        $st->execute([$id]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    private function designCount(int $k, int $p): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'imp_design WHERE kingdom_id = ? AND park_id = ?');
        $st->execute([$k, $p]);
        return (int) $st->fetchColumn();
    }

    private function getOk(int $uid, int $id, int $k, int $p): array
    {
        $r = $this->designAs($uid)->get($id, $k, $p);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        return $r;
    }

    private function auditCount(string $action, int $id): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'danger_audit WHERE method_call = ? AND entity_id = ?');
        $st->execute(['Imp::' . $action, $id]);
        return (int) $st->fetchColumn();
    }

    /** An event of Y plus a design filled from it; returns [designId, eventId, detailId, snapshot]. */
    private function eventDesign(array $occ = []): array
    {
        [$eventId, $detailId] = $this->printEvent($occ + ['kingdom' => $this->K, 'park' => $this->Y, 'start' => '+10 days', 'price' => 10, 'city' => 'Austin']);
        $print = new ImpPrint();
        $print->setActor($this->memberY);
        $ev = $print->event($this->K, $this->Y, $eventId, $detailId);
        $this->assertSame(0, $ev['Status'], (string) $ev['Error']);
        $doc = $this->docWith(null, [
            'job' => 'event_poster',
            'layout' => 'event_card',
            'fill' => ['kind' => 'event', 'eventId' => $eventId, 'detailId' => $detailId, 'parkId' => 0, 'snapshot' => $ev['Event']['Snapshot']],
        ]);
        $id = $this->newDesign($this->memberY, $this->K, $this->Y, 'Event flyer', $doc);
        return [$id, $eventId, $detailId, $ev['Event']['Snapshot']];
    }

    // -----------------------------------------------------------------------
    // Constants
    // -----------------------------------------------------------------------

    public function testConstants(): void
    {
        $this->assertSame('print', ImpDesign::MODULE_PRINT);
        $this->assertSame(120, ImpDesign::NAME_MAX);
        $this->assertSame(65535, ImpDesign::DOC_MAX_BYTES);
        $this->assertSame(200, ImpDesign::LIST_LIMIT);
    }

    // -----------------------------------------------------------------------
    // save()
    // -----------------------------------------------------------------------

    public function testCreateStoresTheRowColumnsFromTheDocAndThePhotoRows(): void
    {
        $photo = $this->makePhoto($this->K, $this->Y, $this->memberY);
        $doc = $this->docWith($photo, ['job' => 'table_sign', 'layout' => 'type_only', 'product' => 'a4']);
        $r = $this->saveOk($this->memberY, $this->K, $this->Y, $this->in('  Table sign  ', $doc));
        $id = (int) $r['DesignId'];
        $this->assertGreaterThan(0, $id);
        $this->assertSame(1, $r['Rev']);
        $this->assertSame([], $r['Dropped']);
        $this->assertNotSame('', $r['UpdatedAt']);

        $row = $this->designRow($id);
        $this->assertSame('print', $row['module']);
        $this->assertSame($this->K, (int) $row['kingdom_id']);
        $this->assertSame($this->Y, (int) $row['park_id']);
        $this->assertSame('Table sign', $row['name']);
        $this->assertSame('table_sign', $row['job']);
        $this->assertSame('a4', $row['product']);
        $this->assertSame('type_only', $row['layout']);
        $this->assertSame(1, (int) $row['rev']);
        $this->assertSame('active', $row['status']);
        $this->assertSame(0, (int) $row['is_template']);
        $this->assertSame(0, (int) $row['template_source_id']);
        $this->assertSame($this->memberY, (int) $row['created_by']);
        $this->assertSame($this->memberY, (int) $row['updated_by']);
        $this->assertSame($doc, json_decode((string) $row['doc'], true));
        $this->assertSame([$photo], $this->designPhotoIds($id));
        $this->assertSame(1, $this->auditCount('designCreate', $id));
    }

    public function testUpdateIncrementsRevCopiesColumnsAndRewritesPhotoRows(): void
    {
        $a = $this->makePhoto($this->K, $this->Y, $this->memberY);
        $b = $this->makePhoto($this->K, $this->Y, $this->memberY);
        $id = $this->newDesign($this->memberY, $this->K, $this->Y, 'Spring flyer', $this->docWith($a));
        $r = $this->saveOk($this->memberY2, $this->K, $this->Y, $this->in('Spring flyer v2', $this->docWith($b, ['product' => 'tabloid']), $id, 1));
        $this->assertSame($id, $r['DesignId']);
        $this->assertSame(2, $r['Rev']);
        $row = $this->designRow($id);
        $this->assertSame('Spring flyer v2', $row['name']);
        $this->assertSame('tabloid', $row['product']);
        $this->assertSame($this->memberY, (int) $row['created_by']);
        $this->assertSame($this->memberY2, (int) $row['updated_by']);
        $this->assertSame([$b], $this->designPhotoIds($id));
        $this->assertSame(1, $this->auditCount('designCreate', $id), 'audited on create only');
    }

    public function testSavingTheSameDocTwiceWithTheNewRevMakesOneDesign(): void
    {
        $doc = $this->docWith();
        $first = $this->saveOk($this->memberY, $this->K, $this->Y, $this->in('Once', $doc));
        $second = $this->saveOk($this->memberY, $this->K, $this->Y, $this->in('Once', $doc, (int) $first['DesignId'], (int) $first['Rev']));
        $this->assertSame($first['DesignId'], $second['DesignId']);
        $this->assertSame(2, $second['Rev']);
        $this->assertSame(1, $this->designCount($this->K, $this->Y));
        $this->assertSame(2, (int) $this->designRow((int) $first['DesignId'])['rev']);
    }

    public function testStaleRevIsAConflictNotAnOverwrite(): void
    {
        $doc = $this->docWith();
        $id = $this->newDesign($this->memberY, $this->K, $this->Y, 'Spring flyer', $doc);
        $this->saveOk($this->memberY, $this->K, $this->Y, $this->in('Spring flyer', $doc, $id, 1));
        $r = $this->designAs($this->yOfficer)->save($this->K, $this->Y, $this->in('Renamed', $doc, $id, 1));     // rev is already 2
        $this->assertSame(1, $r['Status']);
        $this->assertTrue($r['Conflict']);
        $this->assertSame(2, $r['Rev']);
        $this->assertStringContainsString('saved this design', $r['Error']);
        $this->assertStringContainsString('Save yours as a copy, or reload theirs.', $r['Error']);
        $this->assertStringContainsString('dsMY', $r['Error'], 'names who saved it');
        $this->assertSame('Spring flyer', $this->designName($id));
        $this->assertSame(2, (int) $this->designRow($id)['rev']);
    }

    public function testSaveDropsAPhotoThatIsNoLongerPlaceableAndSaysSo(): void
    {
        $photo = $this->makePhoto($this->K, $this->Y, $this->memberY);
        $id = $this->designAs($this->memberY)->save($this->K, $this->Y, $this->in('Spring flyer', $this->docWith($photo)))['DesignId'];
        $this->hidePhoto($photo);
        $r = $this->designAs($this->memberY)->save($this->K, $this->Y, $this->in('Spring flyer', $this->docWith($photo), $id, 1));
        $this->assertSame([$photo], $r['Dropped']);
        $this->assertSame(0, $this->designPhotoRows($id));
        $this->assertSame([], json_decode((string) $this->designRow($id)['doc'], true)['photos']);
        $this->assertNotContains($photo, array_keys($this->designAs($this->memberY)->get($id, $this->K, $this->Y)['Photos']));
    }

    public function testSaveDropsAPhotoOfAnotherScope(): void
    {
        $zPhoto = $this->makePhoto($this->K, $this->Z, $this->memberZ);
        $r = $this->saveOk($this->memberY, $this->K, $this->Y, $this->in('Borrowed', $this->docWith($zPhoto)));
        $this->assertSame([$zPhoto], $r['Dropped']);
        $this->assertSame(0, $this->designPhotoRows((int) $r['DesignId']));
    }

    public function testValidation(): void
    {
        $d = $this->designAs($this->memberY);
        $bad = "This design can't be read. Reload the page and try again.";
        $this->assertSame('Give the design a name.', $d->save($this->K, $this->Y, $this->in('   ', $this->docWith()))['Error']);
        $this->assertSame('Give the design a name.', $d->save($this->K, $this->Y, $this->in(str_repeat('n', 121), $this->docWith()))['Error']);
        $this->assertSame(0, $d->save($this->K, $this->Y, $this->in(str_repeat('é', 120), $this->docWith()))['Status'], '120 characters fit');
        $this->assertSame($bad, $d->save($this->K, $this->Y, $this->in('X', $this->docWith(null, ['product' => 'billboard'])))['Error']);
        $this->assertSame($bad, $d->save($this->K, $this->Y, $this->in('X', $this->docWith(null, ['job' => 'spam'])))['Error']);
        $this->assertSame($bad, $d->save($this->K, $this->Y, $this->in('X', $this->docWith(null, ['layout' => 'collage'])))['Error']);
        $this->assertSame($bad, $d->save($this->K, $this->Y, $this->in('X', $this->docWith(null, ['v' => 2])))['Error']);
        $this->assertSame($bad, $d->save($this->K, $this->Y, $this->in('X', $this->docWith(null, ['v' => '1'])))['Error']);
        $huge = $this->docWith(null, ['text' => ['title' => str_repeat('x', 65536)]]);
        $r = $d->save($this->K, $this->Y, $this->in('X', $huge));
        $this->assertSame(1, $r['Status']);
        $this->assertSame('This design is too large to save.', $r['Error']);
        $r = $d->save($this->K, $this->Y, ['DesignId' => 0, 'Name' => 'X', 'Doc' => 'not a doc', 'Rev' => 0, 'TemplateSourceId' => 0]);
        $this->assertSame(1, $r['Status']);
        $this->assertSame(1, $this->designCount($this->K, $this->Y), 'only the valid save wrote');
    }

    public function testNoRoleOrAnotherScopeIsRefused(): void
    {
        $this->assertSame(3, $this->designAs($this->stranger)->save($this->K, $this->Y, $this->in('X', $this->docWith()))['Status']);
        $this->assertSame(3, $this->designAs($this->memberY)->save($this->K, $this->Z, $this->in('X', $this->docWith()))['Status']);
        $this->assertSame(0, $this->designCount($this->K, $this->Z));
    }

    public function testADesignOfAnotherScopeCannotBeUpdated(): void
    {
        $id = $this->newDesign($this->memberY, $this->K, $this->Y);
        $r = $this->designAs($this->kOfficer)->save($this->K, $this->Z, $this->in('Hijack', $this->docWith(), $id, 1));
        $this->assertSame(1, $r['Status']);
        $this->assertSame('That design could not be found.', $r['Error']);
        $r = $this->designAs($this->kOfficer)->save($this->K, 0, $this->in('Hijack', $this->docWith(), $id, 1));
        $this->assertSame('That design could not be found.', $r['Error']);
        $this->assertSame('Spring flyer', $this->designName($id));

        $this->assertSame(0, $this->designAs($this->memberY)->delete($id)['Status']);
        $r = $this->designAs($this->memberY)->save($this->K, $this->Y, $this->in('Back', $this->docWith(), $id, 1));
        $this->assertSame('That design could not be found.', $r['Error'], 'a deleted design is not saved over');
    }

    public function testAMemberCannotSaveOverATemplate(): void
    {
        $id = $this->newDesign($this->yOfficer, $this->K, $this->Y, 'Park template');
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'imp_design SET is_template = 1 WHERE imp_design_id = ?')->execute([$id]);
        $r = $this->designAs($this->memberY)->save($this->K, $this->Y, $this->in('Mine now', $this->docWith(), $id, 1));
        $this->assertSame(3, $r['Status']);
        $this->assertSame('Only officers can change a template.', $r['Error']);
        $this->saveOk($this->yOfficer, $this->K, $this->Y, $this->in('Park template v2', $this->docWith(), $id, 1));
        $this->assertSame(1, (int) $this->designRow($id)['is_template'], 'saving keeps the template flag');
    }

    public function testTemplateSourceIsKeptOnlyWhenThatDesignIsOpenFromTheScope(): void
    {
        $own = $this->newDesign($this->memberY, $this->K, $this->Y, 'Source');
        $other = $this->newDesign($this->memberZ, $this->K, $this->Z, 'Z source');
        $a = $this->saveOk($this->memberY, $this->K, $this->Y, $this->in('From own', $this->docWith(), 0, 0, $own));
        $b = $this->saveOk($this->memberY, $this->K, $this->Y, $this->in('From Z', $this->docWith(), 0, 0, $other));
        $this->assertSame($own, (int) $this->designRow((int) $a['DesignId'])['template_source_id']);
        $this->assertSame(0, (int) $this->designRow((int) $b['DesignId'])['template_source_id']);
    }

    // -----------------------------------------------------------------------
    // get()
    // -----------------------------------------------------------------------

    public function testGetOwnScopeDesign(): void
    {
        $photo = $this->makePhoto($this->K, $this->Y, $this->memberY);
        $doc = $this->docWith($photo);
        $id = $this->newDesign($this->memberY, $this->K, $this->Y, 'Spring flyer', $doc);

        $r = $this->getOk($this->memberY, $id, $this->K, $this->Y);
        $d = $r['Design'];
        $this->assertSame($id, $d['DesignId']);
        $this->assertSame('Spring flyer', $d['Name']);
        $this->assertSame(1, $d['Rev']);
        $this->assertSame('recruit', $d['Job']);
        $this->assertSame('letter', $d['Product']);
        $this->assertSame('photo_hero', $d['Layout']);
        $this->assertFalse($d['IsTemplate']);
        $this->assertSame(0, $d['TemplateSourceId']);
        $this->assertSame('p' . $this->Y, $d['ScopeToken']);
        $this->assertStringContainsString('dsY', $d['ScopeName']);
        $this->assertStringContainsString('dsMY', $d['UpdatedBy']);
        $this->assertFalse($d['IsCopy']);
        $this->assertSame(['Save' => true, 'Rename' => true, 'Delete' => true, 'Template' => false], $d['Can']);
        $this->assertSame($doc, $r['Doc']);
        $this->assertSame([$photo], array_keys($r['Photos']));
        $this->assertSame($photo, $r['Photos'][$photo]['PhotoId']);
        $this->assertSame([], $r['Dropped']);
        $this->assertNull($r['Event']);
        $this->assertFalse($r['EventGone']);
        $this->assertSame([], $r['EventChanges']);

        $other = $this->getOk($this->memberY2, $id, $this->K, $this->Y)['Design']['Can'];
        $this->assertSame(['Save' => true, 'Rename' => false, 'Delete' => false, 'Template' => false], $other);
        $officer = $this->getOk($this->yOfficer, $id, $this->K, $this->Y)['Design']['Can'];
        $this->assertSame(['Save' => true, 'Rename' => true, 'Delete' => true, 'Template' => true], $officer);
    }

    public function testASiblingParksDesignIsNotFound(): void
    {
        $id = $this->newDesign($this->memberY, $this->K, $this->Y);
        $this->assertSame('That design could not be found.', $this->designAs($this->memberZ)->get($id, $this->K, $this->Z)['Error']);
        $this->assertSame('That design could not be found.', $this->designAs($this->kOfficer)->get($id, $this->K, 0)['Error'], 'a park design is not open from its kingdom');
        $this->assertSame(3, $this->designAs($this->stranger)->get($id, $this->K, $this->Y)['Status']);
        $this->assertSame('That design could not be found.', $this->designAs($this->memberY)->get(999999999, $this->K, $this->Y)['Error']);
    }

    public function testGetDropsHiddenAndRemovedPhotos(): void
    {
        $hidden = $this->makePhoto($this->K, $this->Y, $this->memberY);
        $id = $this->newDesign($this->memberY, $this->K, $this->Y, 'Hidden later', $this->docWith($hidden));
        $this->hidePhoto($hidden);
        $r = $this->getOk($this->memberY, $id, $this->K, $this->Y);
        $this->assertSame([$hidden], $r['Dropped'], 'even the uploader does not get a hidden photo back');
        $this->assertSame([], $r['Photos']);
        $this->assertSame($hidden, $r['Doc']['photos'][0]['id'], 'the doc is returned as stored');

        $removed = $this->makePhoto($this->K, $this->Y, $this->memberY);
        $id2 = $this->newDesign($this->memberY, $this->K, $this->Y, 'Removed later', $this->docWith($removed));
        $this->setPhotoStatus($removed, 'removed');
        $r = $this->getOk($this->yOfficer, $id2, $this->K, $this->Y);
        $this->assertSame([$removed], $r['Dropped']);
        $this->assertSame([], $r['Photos']);
    }

    public function testGetReturnsTheCorrectedCredit(): void
    {
        $photo = $this->makePhoto($this->K, $this->Y, $this->memberY);
        $id = $this->newDesign($this->memberY, $this->K, $this->Y, 'Credit', $this->docWith($photo));
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . "imp_photo SET photographer_credit = 'Corrected Lens' WHERE imp_photo_id = ?")->execute([$photo]);
        $r = $this->getOk($this->memberY, $id, $this->K, $this->Y);
        $this->assertSame('Corrected Lens', $r['Photos'][$photo]['Credit']);
        $this->assertTrue($r['Photos'][$photo]['CreditRequired']);
    }

    public function testGetReportsEventChangesAndEventGone(): void
    {
        [$id, $eventId, $detailId, $snap] = $this->eventDesign();
        $row = $this->designRow($id);
        $this->assertSame($eventId, (int) $row['event_id'], 'event id copied from the doc');
        $this->assertSame($detailId, (int) $row['event_calendardetail_id']);

        $r = $this->getOk($this->memberY, $id, $this->K, $this->Y);
        $this->assertSame($eventId, $r['Event']['EventId']);
        $this->assertSame([], $r['EventChanges'], 'nothing moved yet');
        $this->assertFalse($r['EventGone']);

        $newStart = date('Y-m-d', (int) strtotime('+17 days'));
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . "event_calendardetail SET event_start = ?, event_end = ?, price = 15 WHERE event_calendardetail_id = ?")
            ->execute([$newStart . ' 10:00:00', $newStart . ' 00:00:00', $detailId]);
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . "event SET name = 'Renamed war' WHERE event_id = ?")->execute([$eventId]);
        $changes = $this->getOk($this->memberY, $id, $this->K, $this->Y)['EventChanges'];
        $byField = array_column($changes, null, 'Field');
        $this->assertSame(['Field' => 'start', 'From' => $snap['start'], 'To' => $newStart], $byField['start']);
        $this->assertSame(['Field' => 'startTime', 'From' => '', 'To' => '10:00'], $byField['startTime']);
        $this->assertSame(['Field' => 'fee', 'From' => '10.00', 'To' => '15.00'], $byField['fee']);
        $this->assertSame('Renamed war', $byField['name']['To']);
        $this->assertArrayNotHasKey('place', $byField);

        $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'event_calendardetail WHERE event_id = ?')->execute([$eventId]);
        $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'event WHERE event_id = ?')->execute([$eventId]);
        $r = $this->getOk($this->memberY, $id, $this->K, $this->Y);
        $this->assertTrue($r['EventGone']);
        $this->assertNull($r['Event']);
        $this->assertSame([], $r['EventChanges']);
    }

    public function testADraftEventIsNotGoneButNotReturnedToAMember(): void
    {
        [$id, $eventId] = $this->eventDesign();
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . "event SET status = 'draft' WHERE event_id = ?")->execute([$eventId]);
        $r = $this->getOk($this->memberY, $id, $this->K, $this->Y);
        $this->assertNull($r['Event']);
        $this->assertFalse($r['EventGone']);
        $this->assertSame($eventId, $this->getOk($this->yOfficer, $id, $this->K, $this->Y)['Event']['EventId']);
    }

    // -----------------------------------------------------------------------
    // listFor()
    // -----------------------------------------------------------------------

    public function testListForIsTheScopesActiveDesignsNewestFirst(): void
    {
        $old = $this->newDesign($this->memberY, $this->K, $this->Y, 'Old');
        $new = $this->newDesign($this->memberY2, $this->K, $this->Y, 'New');
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'imp_design SET updated_at = NOW() - INTERVAL 1 DAY WHERE imp_design_id = ?')->execute([$old]);
        $gone = $this->newDesign($this->memberY, $this->K, $this->Y, 'Gone');
        $this->designAs($this->memberY)->delete($gone);
        $this->printDesign($this->K, $this->Y, $this->memberY, ['module' => 'image', 'name' => 'Image Studio row']);
        $this->newDesign($this->memberZ, $this->K, $this->Z, 'Z design');
        $this->newDesign($this->kOfficer, $this->K, 0, 'Kingdom design');

        $r = $this->designAs($this->memberY)->listFor($this->K, $this->Y);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertSame([$new, $old], array_column($r['Designs'], 'DesignId'));
        $first = $r['Designs'][0];
        foreach (['DesignId', 'Name', 'Job', 'Product', 'Layout', 'EventId', 'EventName', 'IsTemplate', 'UpdatedAt', 'UpdatedBy', 'Rev', 'Doc', 'Can'] as $key) {
            $this->assertArrayHasKey($key, $first);
        }
        $this->assertSame('New', $first['Name']);
        $this->assertStringContainsString('dsMY2', $first['UpdatedBy']);
        $this->assertIsArray($first['Doc']);
        $this->assertSame(['Rename' => false, 'Delete' => false, 'Template' => false], $first['Can'], 'another member\'s design');
        $this->assertSame(['Rename' => true, 'Delete' => true, 'Template' => false], $r['Designs'][1]['Can'], 'my own design');

        $officer = $this->designAs($this->yOfficer)->listFor($this->K, $this->Y);
        $this->assertSame(['Rename' => true, 'Delete' => true, 'Template' => true], $officer['Designs'][0]['Can']);

        $kingdom = $this->designAs($this->kOfficer)->listFor($this->K, 0);
        $this->assertSame(['Kingdom design'], array_column($kingdom['Designs'], 'Name'));
        $this->assertSame(3, $this->designAs($this->stranger)->listFor($this->K, $this->Y)['Status']);
    }

    public function testListForNamesTheLinkedEvent(): void
    {
        [$id, $eventId] = $this->eventDesign();
        $r = $this->designAs($this->memberY)->listFor($this->K, $this->Y);
        $row = $r['Designs'][0];
        $this->assertSame($id, $row['DesignId']);
        $this->assertSame($eventId, $row['EventId']);
        $this->assertNotSame('', $row['EventName']);
    }

    // -----------------------------------------------------------------------
    // rename() / delete()
    // -----------------------------------------------------------------------

    public function testRenameIsForTheCreatorOrAnOfficer(): void
    {
        $id = $this->newDesign($this->memberY, $this->K, $this->Y);
        $r = $this->designAs($this->memberY)->rename($id, '  Summer flyer ');
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertSame('Summer flyer', $r['Name']);
        $this->assertSame('Summer flyer', $this->designName($id));
        $this->assertSame(1, $this->auditCount('designRename', $id));

        $r = $this->designAs($this->memberY2)->rename($id, 'Mine');
        $this->assertSame(3, $r['Status']);
        $this->assertSame('Only the person who made this design or an officer can do that.', $r['Error']);
        $this->assertSame(0, $this->designAs($this->yOfficer)->rename($id, 'Officer named')['Status']);
        $this->assertSame(0, $this->designAs($this->kOfficer)->rename($id, 'Kingdom named')['Status'], 'authority climbs');
        $this->assertSame('Give the design a name.', $this->designAs($this->memberY)->rename($id, ' ')['Error']);
        $this->assertSame('Kingdom named', $this->designName($id));
        $this->assertSame(1, $this->designAs($this->memberY)->rename(999999999, 'X')['Status']);
    }

    public function testDeleteIsSoftAndOnlyTheCreatorOrAnOfficer(): void
    {
        $photo = $this->makePhoto($this->K, $this->Y, $this->memberY);
        $id = $this->newDesign($this->memberY, $this->K, $this->Y, 'Spring flyer', $this->docWith($photo));
        $r = $this->designAs($this->memberY2)->delete($id);
        $this->assertSame(3, $r['Status']);
        $this->assertSame('Only the person who made this design or an officer can do that.', $r['Error']);
        $this->assertSame('active', $this->designRow($id)['status']);

        $this->assertSame(0, $this->designAs($this->memberY)->delete($id)['Status']);
        $this->assertSame('deleted', $this->designRow($id)['status'], 'the row stays');
        $this->assertSame(0, $this->designPhotoRows($id));
        $this->assertSame(1, $this->auditCount('designDelete', $id));
        $this->assertSame([], $this->designAs($this->memberY)->listFor($this->K, $this->Y)['Designs']);
        $this->assertSame('That design could not be found.', $this->designAs($this->memberY)->get($id, $this->K, $this->Y)['Error']);
        $this->assertSame(1, $this->designAs($this->memberY)->delete($id)['Status'], 'already deleted');

        $id2 = $this->newDesign($this->memberY2, $this->K, $this->Y, 'Officer deletes');
        $this->assertSame(0, $this->designAs($this->yOfficer)->delete($id2)['Status']);
    }

    public function testACreatorWhoLostTheirRoleIsRefused(): void
    {
        $id = $this->newDesign($this->memberY, $this->K, $this->Y);
        $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'imp_member WHERE mundane_id = ?')->execute([$this->memberY]);
        $this->assertSame(3, $this->designAs($this->memberY)->rename($id, 'Still mine')['Status']);
        $this->assertSame(3, $this->designAs($this->memberY)->delete($id)['Status']);
        $this->assertSame('active', $this->designRow($id)['status']);
    }

    // -----------------------------------------------------------------------
    // duplicate()
    // -----------------------------------------------------------------------

    public function testDuplicateCopiesIntoTheScope(): void
    {
        $photo = $this->makePhoto($this->K, $this->Y, $this->memberY);
        $id = $this->newDesign($this->yOfficer, $this->K, $this->Y, 'Spring flyer', $this->docWith($photo));
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'imp_design SET is_template = 1 WHERE imp_design_id = ?')->execute([$id]);

        $r = $this->designAs($this->memberY)->duplicate($id, $this->K, $this->Y);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $copy = (int) $r['DesignId'];
        $this->assertNotSame($id, $copy);
        $this->assertNull($r['Next']);
        $row = $this->designRow($copy);
        $this->assertSame('Spring flyer (copy)', $row['name']);
        $this->assertSame(0, (int) $row['is_template']);
        $this->assertSame($id, (int) $row['template_source_id']);
        $this->assertSame($this->memberY, (int) $row['created_by']);
        $this->assertSame($this->memberY, (int) $row['updated_by']);
        $this->assertSame(1, (int) $row['rev']);
        $this->assertSame($this->Y, (int) $row['park_id']);
        $this->assertSame([$photo], $this->designPhotoIds($copy));
        $this->assertSame(json_decode((string) $this->designRow($id)['doc'], true), json_decode((string) $row['doc'], true));

        $long = $this->newDesign($this->memberY, $this->K, $this->Y, str_repeat('L', 120));
        $name = $this->designName((int) $this->designAs($this->memberY)->duplicate($long, $this->K, $this->Y)['DesignId']);
        $this->assertSame(120, mb_strlen($name));
        $this->assertStringEndsWith(' (copy)', $name);

        $this->assertSame('That design could not be found.', $this->designAs($this->memberZ)->duplicate($id, $this->K, $this->Z)['Error']);
    }

    public function testDuplicateDropsPhotosThatAreNoLongerPlaceable(): void
    {
        $photo = $this->makePhoto($this->K, $this->Y, $this->memberY);
        $id = $this->newDesign($this->memberY, $this->K, $this->Y, 'Spring flyer', $this->docWith($photo));
        $this->hidePhoto($photo);
        $r = $this->designAs($this->memberY)->duplicate($id, $this->K, $this->Y);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertSame(0, $this->designPhotoRows((int) $r['DesignId']));
        $this->assertSame([], json_decode((string) $this->designRow((int) $r['DesignId'])['doc'], true)['photos']);
    }

    public function testDuplicateOfAnEventDesignOffersTheNextOccurrence(): void
    {
        [$id, $eventId] = $this->eventDesign(['start' => '+10 days']);
        $r = $this->designAs($this->memberY)->duplicate($id, $this->K, $this->Y);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertNull($r['Next'], 'no later occurrence yet');

        $later = $this->printOccurrence($eventId, ['start' => '+40 days']);
        $r = $this->designAs($this->memberY)->duplicate($id, $this->K, $this->Y);
        $this->assertSame(['DetailId' => $later, 'Start' => date('Y-m-d', (int) strtotime('+40 days'))], $r['Next']);
    }

    // -----------------------------------------------------------------------
    // Templates: templatesFor() / setTemplate() and the wider "open from"
    // -----------------------------------------------------------------------

    private int $kDesign = 0;

    private int $kPlainDesign = 0;

    /** Two designs of kingdom K made by its officer: kDesign (to publish) and kPlainDesign (never a template). */
    private function kingdomDesigns(): void
    {
        $this->kDesign = $this->newDesign($this->kOfficer, $this->K, 0, 'Kingdom recruiting flyer');
        $this->kPlainDesign = $this->newDesign($this->kOfficer, $this->K, 0, 'Kingdom plain flyer');
    }

    /** @return list<int> the DesignIds of templatesFor() that are among $ids, in order */
    private function templateIds(array $templates, array $ids): array
    {
        return array_values(array_filter(
            array_map(static fn (array $t): int => (int) $t['DesignId'], $templates),
            static fn (int $id): bool => in_array($id, $ids, true)
        ));
    }

    public function testATemplateFlowsDownReadOnlyAndOnlyFromEnabledAncestors(): void
    {
        $this->kingdomDesigns();
        $this->assertSame(0, $this->designAs($this->kOfficer)->setTemplate($this->kDesign, true)['Status']);
        $t = $this->designAs($this->memberY)->templatesFor($this->K, $this->Y)['Templates'];
        $this->assertSame($this->kDesign, $t[0]['DesignId']);
        $this->assertFalse($t[0]['Own']);
        $this->assertSame('k' . $this->K, $t[0]['FromToken']);
        $this->assertStringContainsString('dsK', $t[0]['FromName']);
        $this->assertSame('Kingdom recruiting flyer', $t[0]['Name']);
        $this->assertSame('recruit', $t[0]['Job']);
        $this->assertSame('letter', $t[0]['Product']);
        $this->assertSame('photo_hero', $t[0]['Layout']);
        $this->assertSame(1, $t[0]['Doc']['v']);
        $this->assertNotContains($this->kPlainDesign, $this->templateIds($t, [$this->kPlainDesign]));

        $g = $this->designAs($this->memberY)->get($this->kDesign, $this->K, $this->Y);
        $this->assertSame(0, $g['Status'], (string) $g['Error']);
        $this->assertTrue($g['Design']['IsCopy']);
        $this->assertTrue($g['Design']['IsTemplate']);
        $this->assertSame('k' . $this->K, $g['Design']['ScopeToken']);
        $this->assertSame(['Save' => false, 'Rename' => false, 'Delete' => false, 'Template' => false], $g['Design']['Can']);
        $this->assertSame('That design could not be found.', $this->designAs($this->memberY)->get($this->kPlainDesign, $this->K, $this->Y)['Error'], 'not a template');

        // A park officer opening the kingdom's template from the park is also read-only.
        $this->assertFalse($this->getOk($this->yOfficer, $this->kDesign, $this->K, $this->Y)['Design']['Can']['Save']);
        // Another kingdom's template does not flow sideways.
        $this->assertSame('That design could not be found.', $this->designAs($this->admin)->get($this->kDesign, $this->K2, 0)['Error']);

        // Stop sharing: gone from below at once.
        $this->assertSame(0, $this->designAs($this->kOfficer)->setTemplate($this->kDesign, false)['Status']);
        $this->assertSame([], $this->templateIds($this->designAs($this->memberY)->templatesFor($this->K, $this->Y)['Templates'], [$this->kDesign]));
        $this->assertSame('That design could not be found.', $this->designAs($this->memberY)->get($this->kDesign, $this->K, $this->Y)['Error']);
    }

    public function testOnlyOfficersPublishATemplateAndMembersCannotSaveOverOne(): void
    {
        $own = $this->newDesign($this->memberY, $this->K, $this->Y, 'My flyer');
        $r = $this->designAs($this->memberY)->setTemplate($own, true);
        $this->assertSame(3, $r['Status']);
        $this->assertSame('Only officers can publish a template.', $r['Error'], 'even the creator');
        $this->assertSame(0, (int) $this->designRow($own)['is_template']);
        $this->assertSame(3, $this->designAs($this->stranger)->setTemplate($own, true)['Status']);
        $this->assertSame(3, $this->designAs($this->memberZ)->setTemplate($own, true)['Status'], 'a member of another park');

        $before = $this->designRow($own);
        $r = $this->designAs($this->yOfficer)->setTemplate($own, true);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertTrue($r['IsTemplate']);
        $after = $this->designRow($own);
        $this->assertSame(1, (int) $after['is_template']);
        $this->assertSame((int) $before['rev'], (int) $after['rev'], 'publishing is not an edit: an open editor does not conflict');
        $this->assertSame(1, $this->auditCount('designTemplate', $own));
        $this->assertSame(0, $this->designAs($this->kOfficer)->setTemplate($own, true)['Status'], 'the kingdom officer manages the park too');

        // The member who made it can no longer save over it, and opens it read-only.
        $r = $this->designAs($this->memberY)->save($this->K, $this->Y, $this->in('Mine again', $this->docWith(), $own, 1));
        $this->assertSame(3, $r['Status']);
        $this->assertSame('Only officers can change a template.', $r['Error']);
        $this->assertFalse($this->getOk($this->memberY, $own, $this->K, $this->Y)['Design']['Can']['Save']);
        $this->assertTrue($this->getOk($this->yOfficer, $own, $this->K, $this->Y)['Design']['Can']['Save']);

        // A kingdom template cannot be saved over from a park, not even by an officer there.
        $this->kingdomDesigns();
        $this->designAs($this->kOfficer)->setTemplate($this->kDesign, true);
        $r = $this->designAs($this->yOfficer)->save($this->K, $this->Y, $this->in('Ours now', $this->docWith(), $this->kDesign, 1));
        $this->assertSame('That design could not be found.', $r['Error']);
        $this->assertSame('Kingdom recruiting flyer', $this->designName($this->kDesign));

        $this->assertSame(1, $this->designAs($this->yOfficer)->setTemplate(999999999, true)['Status']);
        $this->designAs($this->yOfficer)->delete($own);
        $this->assertSame('That design could not be found.', $this->designAs($this->yOfficer)->setTemplate($own, false)['Error'], 'a deleted design');
    }

    public function testTemplatesForListsNearestAncestorFirstThenOwn(): void
    {
        // Parent kingdom PK > principality PR > park PP, all with IMP on.
        $pk = $this->kingdom('dsPK');
        $pr = $this->kingdom('dsPR', $pk);
        $pp = $this->park($pr, 'dsPP');
        $this->impEnable($pk);
        $this->impEnable($pr);
        $pkOfficer = $this->player('dsPKO', $pp, $pr);
        $this->officer($pkOfficer, AUTH_KINGDOM, $pk, AUTH_CREATE);
        $prOfficer = $this->player('dsPRO', $pp, $pr);
        $this->officer($prOfficer, AUTH_KINGDOM, $pr, AUTH_CREATE);
        $ppOfficer = $this->player('dsPPO', $pp, $pr);
        $this->officer($ppOfficer, AUTH_PARK, $pp, AUTH_CREATE);
        $member = $this->player('dsPPM', $pp, $pr);
        $this->printMember($pr, $pp, $member);

        $parentT = $this->newDesign($pkOfficer, $pk, 0, 'Parent template');
        $prT = $this->newDesign($prOfficer, $pr, 0, 'Principality template');
        $ownT = $this->newDesign($ppOfficer, $pr, $pp, 'Park template');
        $ownPlain = $this->newDesign($ppOfficer, $pr, $pp, 'Park plain');
        foreach ([[$pkOfficer, $parentT], [$prOfficer, $prT], [$ppOfficer, $ownT]] as [$uid, $id]) {
            $this->assertSame(0, $this->designAs($uid)->setTemplate($id, true)['Status']);
        }
        $all = [$parentT, $prT, $ownT, $ownPlain];

        $t = $this->designAs($member)->templatesFor($pr, $pp)['Templates'];
        $this->assertSame([$prT, $parentT, $ownT], $this->templateIds($t, $all), 'principality, then its parent kingdom, then own');
        $byId = array_column($t, null, 'DesignId');
        $this->assertSame('k' . $pr, $byId[$prT]['FromToken']);
        $this->assertSame('k' . $pk, $byId[$parentT]['FromToken']);
        $this->assertFalse($byId[$parentT]['Own']);
        $this->assertTrue($byId[$ownT]['Own']);
        $this->assertSame('p' . $pp, $byId[$ownT]['FromToken']);

        $this->assertSame([$parentT, $prT], $this->templateIds($this->designAs($prOfficer)->templatesFor($pr, 0)['Templates'], $all));
        $this->assertTrue(array_column($this->designAs($prOfficer)->templatesFor($pr, 0)['Templates'], 'Own', 'DesignId')[$prT]);

        // The parent's template opens as a copy from the park, and duplicates into it.
        $this->assertTrue($this->getOk($member, $parentT, $pr, $pp)['Design']['IsCopy']);
        $d = $this->designAs($member)->duplicate($parentT, $pr, $pp);
        $this->assertSame(0, $d['Status'], (string) $d['Error']);
        $copy = $this->designRow((int) $d['DesignId']);
        $this->assertSame($pp, (int) $copy['park_id']);
        $this->assertSame($parentT, (int) $copy['template_source_id']);
        $this->assertSame(0, (int) $copy['is_template']);
        // Saving a copy records which template it came from.
        $s = $this->saveOk($member, $pr, $pp, $this->in('Parent template for PP', $this->docWith(), 0, 0, $prT));
        $this->assertSame($prT, (int) $this->designRow((int) $s['DesignId'])['template_source_id']);

        $this->assertSame(3, $this->designAs($this->stranger)->templatesFor($pr, $pp)['Status'], 'no role');
    }

    public function testATemplateOfADisabledAncestorIsNotFound(): void
    {
        $pk = $this->kingdom('dsOFF');
        $pr = $this->kingdom('dsON', $pk);
        $this->impEnable($pr);   // the parent kingdom has IMP off
        $prOfficer = $this->player('dsONO', 0, $pr);
        $this->officer($prOfficer, AUTH_KINGDOM, $pr, AUTH_CREATE);
        $parentT = $this->printDesign($pk, 0, $prOfficer, ['name' => 'Parent template']);
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'imp_design SET is_template = 1 WHERE imp_design_id = ?')->execute([$parentT]);

        $this->assertSame([], $this->templateIds($this->designAs($prOfficer)->templatesFor($pr, 0)['Templates'], [$parentT]));
        $this->assertSame('That design could not be found.', $this->designAs($prOfficer)->get($parentT, $pr, 0)['Error']);
        $this->assertSame('That design could not be found.', $this->designAs($prOfficer)->duplicate($parentT, $pr, 0)['Error']);
        $this->assertNull($this->designAs($prOfficer)->summary($parentT, $pr, 0));

        $this->impEnable($pk);
        $this->assertSame([$parentT], $this->templateIds($this->designAs($prOfficer)->templatesFor($pr, 0)['Templates'], [$parentT]));
        $this->assertSame(0, $this->designAs($prOfficer)->get($parentT, $pr, 0)['Status']);
    }

    /** The shell data Controller_ImpPrint hands a page of [k,p] (as ImpPrintIndexTplTest builds it). */
    private function pageData(int $k, int $p, string $role, string $page): array
    {
        $token = ImpAccess::scopeToken($k, $p);
        $urls = ['home' => 'Imp/home/' . $token, 'print' => 'ImpPrint/index/' . $token];
        return [
            'ImpScope' => ['kingdom_id' => $k, 'park_id' => $p, 'token' => $token, 'name' => 'Here', 'enabled' => true],
            'ImpRole' => $role,
            'ImpIsAdmin' => false,
            'ImpShell' => [
                'Module' => ['key' => 'print', 'label' => 'Print Studio', 'title' => 'Print Studio', 'icon' => 'fa-print'],
                'Page' => $page, 'PageTitle' => 'Print Studio · Marketing', 'Nav' => [], 'Subnav' => [],
                'Scopes' => [], 'Pending' => null, 'HelpDoc' => 'print', 'HelpTitle' => 'Print Studio', 'HelpRelease' => false,
                'ShowRule' => false, 'Urls' => $urls,
            ],
            'ImpScopes' => [], 'ImpPending' => null, 'ImpContext' => null, 'ImpCsrf' => 'csrf-x', 'ImpBrand' => null,
        ];
    }

    /** templatesFor() as Controller_ImpPrint passes it to the pages (without the docs). */
    private function pageTemplates(int $uid, int $k, int $p): array
    {
        return array_map(static function (array $t): array {
            unset($t['Doc']);
            return $t;
        }, $this->designAs($uid)->templatesFor($k, $p)['Templates']);
    }

    public function testThePagesOfferTheTemplatesAndOfficersPublishThem(): void
    {
        $this->kingdomDesigns();
        $this->designAs($this->kOfficer)->setTemplate($this->kDesign, true);
        $kName = (string) $this->pdo->query('SELECT name FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = ' . $this->K)->fetchColumn();

        // The studio's chooser at park Y: "Start from a template", from the kingdom, opening a copy.
        $html = $this->impRender('ImpPrint_index.tpl', $this->pageData($this->K, $this->Y, 'member', 'make') + [
            'Print' => ['Token' => 'p' . $this->Y, 'Level' => 'park', 'Wordmark' => ['Rank' => '', 'Name' => 'Here'],
                'QrEnv' => ['PublicHost' => 'ork.amtgard.com', 'IsTestServer' => false], 'Open' => [],
                'Jobs' => ImpPrint::JOBS, 'Products' => ImpPrint::PRODUCTS, 'Layouts' => ImpPrint::LAYOUTS],
            'Templates' => $this->pageTemplates($this->memberY, $this->K, $this->Y),
        ]);
        $this->assertStringContainsString('id="impp-templates"', $html);
        $this->assertStringContainsString('Start from a template', $html);
        $this->assertStringContainsString('From ' . htmlspecialchars($kName, ENT_QUOTES), $html);
        $this->assertStringContainsString('ImpPrint/index/p' . $this->Y . '&amp;template=' . $this->kDesign, $html);
        $this->assertStringNotContainsString('template=' . $this->kPlainDesign, $html);
        foreach (['impp-matching', 'Make the matching post', 'impp-gray', 'impp-copy-notes', 'impp-dl-crop', 'Crop marks', 'impp-dl-screens', 'Download for screens'] as $needle) {
            $this->assertStringContainsString($needle, $html, $needle);
        }
        $this->assertStringNotContainsString(' title="', $html, 'tooltips use data-tip');
        // Nothing to start from: no row.
        $none = $this->impRender('ImpPrint_index.tpl', $this->pageData($this->K2, 0, 'manager', 'make') + ['Print' => [], 'Templates' => []]);
        $this->assertStringNotContainsString('id="impp-templates"', $none);

        // Designs at K for its officer: the toggle on every row, pressed on the template.
        $html = $this->impRender('ImpPrint_designs.tpl', $this->pageData($this->K, 0, 'manager', 'designs') + [
            'Designs' => $this->designAs($this->kOfficer)->listFor($this->K, 0)['Designs'],
            'Templates' => $this->pageTemplates($this->kOfficer, $this->K, 0),
        ]);
        $this->assertSame(2, substr_count($html, 'data-act="template"'));
        $this->assertStringContainsString('Stop sharing as a template', $html);
        $this->assertStringContainsString('Publish as a template', $html);
        $this->assertStringNotContainsString('Templates from', $html, "a scope's own templates are in its table");

        // Designs at Y for a member: no toggle, and the kingdom's template under "Templates from".
        $html = $this->impRender('ImpPrint_designs.tpl', $this->pageData($this->K, $this->Y, 'member', 'designs') + [
            'Designs' => $this->designAs($this->memberY)->listFor($this->K, $this->Y)['Designs'],
            'Templates' => $this->pageTemplates($this->memberY, $this->K, $this->Y),
        ]);
        $this->assertStringNotContainsString('data-act="template"', $html);
        $this->assertStringContainsString('Templates from ' . htmlspecialchars($kName, ENT_QUOTES), $html);
        $this->assertStringContainsString('Open a copy', $html);
        $this->assertStringContainsString('ImpPrint/index/p' . $this->Y . '&amp;template=' . $this->kDesign, $html);
        $this->assertStringNotContainsString(' title="', $html, 'tooltips use data-tip');
    }

    // -----------------------------------------------------------------------
    // summary() / photoIds() / photoUsage()
    // -----------------------------------------------------------------------

    public function testSummaryForOtherModules(): void
    {
        $photo = $this->makePhoto($this->K, $this->Y, $this->memberY);
        $id = $this->newDesign($this->memberY, $this->K, $this->Y, 'Spring flyer', $this->docWith($photo));
        $s = $this->designAs($this->memberY)->summary($id, $this->K, $this->Y);
        $this->assertIsArray($s);
        $this->assertSame($id, $s['DesignId']);
        $this->assertSame('Spring flyer', $s['Name']);
        $this->assertSame('recruit', $s['Job']);
        $this->assertSame('letter', $s['Product']);
        $this->assertSame('active', $s['Status']);
        $this->assertFalse($s['IsTemplate']);
        $this->assertSame([$photo], $s['PhotoIds']);
        $this->assertNotSame('', $s['UpdatedAt']);
        $this->assertSame('ImpPrint/index/p' . $this->Y . '&design=' . $id, $s['Route']);
        $this->assertSame('ImpPrint/index/p' . $this->Y . '&template=' . $id, $s['CopyRoute']);

        $this->assertNull($this->designAs($this->memberZ)->summary($id, $this->K, $this->Z), 'not visible');
        $this->assertNull($this->designAs($this->stranger)->summary($id, $this->K, $this->Y), 'no role');

        $this->designAs($this->memberY)->delete($id);
        $s = $this->designAs($this->memberY2)->summary($id, $this->K, $this->Y);
        $this->assertIsArray($s);
        $this->assertSame('deleted', $s['Status']);
        $this->assertSame([], $s['PhotoIds']);
        $this->assertNull($this->designAs($this->memberY)->summary(999999999, $this->K, $this->Y));
    }

    public function testSummaryCarriesTheRevAndPhotoIdsListsTheStoredPhotos(): void
    {
        $a = $this->makePhoto($this->K, $this->Y, $this->memberY);
        $b = $this->makePhoto($this->K, $this->Y, $this->memberY);
        $id = $this->newDesign($this->memberY, $this->K, $this->Y, 'Spring flyer', $this->docWith($a));
        $this->assertSame(1, $this->designAs($this->memberY)->summary($id, $this->K, $this->Y)['Rev']);
        $this->saveOk($this->memberY, $this->K, $this->Y, $this->in('Spring flyer', $this->docWith($b), $id, 1));
        $this->assertSame(2, $this->designAs($this->memberY)->summary($id, $this->K, $this->Y)['Rev']);

        $design = new ImpDesign();
        $this->assertSame([$b], $design->photoIds($id));
        $this->assertSame($this->designPhotoIds($id), $design->photoIds($id));
        $this->assertSame([], $design->photoIds(999999999));

        $this->assertNull($this->designAs($this->admin)->summary($id, $this->K2, 0), 'a design of another kingdom');

        $this->designAs($this->memberY)->delete($id);
        $this->assertSame([], $design->photoIds($id));
    }

    public function testPhotoUsageListsActiveDesignsThatPlaceThePhoto(): void
    {
        $photo = $this->makePhoto($this->K, $this->Y, $this->memberY);
        $a = $this->newDesign($this->memberY, $this->K, $this->Y, 'Uses it', $this->docWith($photo));
        $b = $this->newDesign($this->memberY, $this->K, $this->Y, 'Also uses it', $this->docWith($photo));
        $this->newDesign($this->memberY, $this->K, $this->Y, 'Does not');
        $this->designAs($this->memberY)->delete($b);

        $usage = (new ImpDesign())->photoUsage($photo);
        $this->assertSame([['DesignId' => $a, 'Name' => 'Uses it', 'KingdomId' => $this->K, 'ParkId' => $this->Y]], $usage);
        $this->assertSame([], (new ImpDesign())->photoUsage(999999999));
    }

    // -----------------------------------------------------------------------
    // Posts (module 'image'): the same library, kept apart from print
    // -----------------------------------------------------------------------

    private function postDoc(?int $photo = null, array $over = []): array
    {
        return $over + [
            'v' => 1, 'job' => 'event', 'product' => 'ig_portrait', 'layout' => 'poster_event',
            'photos' => $photo === null ? [] : [['id' => $photo, 'slot' => 'hero']],
            'post' => ['title' => 'Rift War'],
        ];
    }

    public function testPostsAndPrintDesignsNeverSeeEachOther(): void
    {
        $print = $this->designAs($this->memberY);
        $posts = $print->forModule(ImpDesign::MODULE_IMAGE);
        $flyer = $this->newDesign($this->memberY, $this->K, $this->Y, 'A flyer');
        $r = $posts->save($this->K, $this->Y, $this->in('A post', $this->postDoc()));
        $this->assertSame(0, $r['Status'], $r['Error']);
        $post = (int) $r['DesignId'];
        $this->assertSame('image', $this->designRow($post)['module']);
        $this->assertSame('ig_portrait', $this->designRow($post)['product']);

        $ids = static fn (array $l): array => array_column($l['Designs'], 'DesignId');
        $this->assertSame([$flyer], $ids($print->listFor($this->K, $this->Y)));
        $this->assertSame([$post], $ids($posts->listFor($this->K, $this->Y)));
        // Neither module reads, saves over, copies or deletes the other's row.
        $this->assertNotSame(0, $print->get($post, $this->K, $this->Y)['Status']);
        $this->assertNotSame(0, $posts->get($flyer, $this->K, $this->Y)['Status']);
        $this->assertNotSame(0, $print->save($this->K, $this->Y, $this->in('X', $this->docWith(), $post, 1))['Status']);
        $this->assertNotSame(0, $posts->save($this->K, $this->Y, $this->in('X', $this->postDoc(), $flyer, 1))['Status']);
        $this->assertNotSame(0, $posts->duplicate($flyer, $this->K, $this->Y)['Status']);
        $this->assertNotSame(0, $posts->delete($flyer)['Status']);
        $this->assertNotSame(0, $print->delete($post)['Status']);
        // The shared instance stays on print.
        $this->assertSame([$flyer], $ids($print->listFor($this->K, $this->Y)));
    }

    public function testAPostReopensDuplicatesAndLosesATakenDownPhoto(): void
    {
        $posts = $this->designAs($this->memberY)->forModule(ImpDesign::MODULE_IMAGE);
        $photo = $this->makePhoto($this->K, $this->Y, $this->memberY);
        $id = (int) $posts->save($this->K, $this->Y, $this->in('A post', $this->postDoc($photo)))['DesignId'];
        $r = $posts->get($id, $this->K, $this->Y);
        $this->assertSame(0, $r['Status'], $r['Error']);
        $this->assertSame('Rift War', $r['Doc']['post']['title']);
        $this->assertSame([$photo], array_keys($r['Photos']));
        $copy = $posts->duplicate($id, $this->K, $this->Y);
        $this->assertSame(0, $copy['Status'], $copy['Error']);
        $this->assertSame('image', $this->designRow((int) $copy['DesignId'])['module']);
        $this->assertStringStartsWith('Imp/studio/', (string) $posts->summary($id, $this->K, $this->Y)['Route']);

        $this->pdo->prepare('UPDATE ' . DB_PREFIX . "imp_photo SET status = 'hidden' WHERE imp_photo_id = ?")->execute([$photo]);
        $r = $posts->get($id, $this->K, $this->Y);
        $this->assertSame([], $r['Photos']);
        $this->assertSame([$photo], $r['Dropped']);
        // A stale rev is a conflict here too; a player with no role can't list them.
        $this->assertTrue($posts->save($this->K, $this->Y, $this->in('B', $this->postDoc(), $id, 9))['Conflict']);
        $this->assertSame(3, $this->designAs($this->stranger)->forModule(ImpDesign::MODULE_IMAGE)->listFor($this->K, $this->Y)['Status']);
    }

    public function testAPostDocMustBeOne(): void
    {
        $posts = $this->designAs($this->memberY)->forModule(ImpDesign::MODULE_IMAGE);
        foreach ([['job' => 'flyer'], ['post' => 'x'], ['layout' => 'No Such'], ['product' => str_repeat('a', 21)], ['v' => 2]] as $bad) {
            $this->assertSame(1, $posts->save($this->K, $this->Y, $this->in('X', $this->postDoc(null, $bad)))['Status'], json_encode($bad));
        }
        // A retired layout still saves and reopens.
        $this->assertSame(0, $posts->save($this->K, $this->Y, $this->in('Old', $this->postDoc(null, ['layout' => 'crest_card'])))['Status']);
        // A print doc is not a post.
        $this->assertSame(1, $posts->save($this->K, $this->Y, $this->in('X', $this->docWith()))['Status']);
    }
}

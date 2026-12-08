<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Press Use consent (press-1.0): a separate, versioned, withdrawable grant
 * that only a photo's uploader gives or withdraws. It lives in
 * ork_imp_photo_press and never touches ork_imp_photo. Org tree: kingdom K
 * with park Y; memberY uploads; yOfficer manages Y; admin is an ORK admin.
 */
final class ImpPressConsentTest extends TestCase
{
    use ImpPressFixture;

    private int $K = 0;

    private int $Y = 0;

    private int $memberY = 0;

    private int $otherMember = 0;

    private int $yOfficer = 0;

    private int $admin = 0;

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->assertStringNotContainsString('/assets/', DIR_IMP, 'Tests must never write into assets/imp/.');

        $this->K = $this->kingdom('impPcK');
        $this->Y = $this->park($this->K, 'impPcY');
        $this->memberY = $this->player('impPcM', $this->Y, $this->K);
        $this->pressMember($this->K, $this->Y, $this->memberY);
        $this->otherMember = $this->player('impPcO', $this->Y, $this->K);
        $this->pressMember($this->K, $this->Y, $this->otherMember);
        $this->yOfficer = $this->player('impPcYO', $this->Y, $this->K);
        $this->officer($this->yOfficer, AUTH_PARK, $this->Y, AUTH_CREATE);
        $this->admin = $this->player('impPcA', $this->Y, $this->K);
        $this->officer($this->admin, AUTH_ADMIN, 0, AUTH_ADMIN);
        $this->impEnable($this->K);
    }

    protected function tearDown(): void
    {
        $this->pressCleanup();
        $this->tearDownFixture();
    }

    private function consentAs(int $uid): ImpPressConsent
    {
        $c = new ImpPressConsent();
        $c->setActor($uid);
        return $c;
    }

    /** @return array<string, mixed> */
    private function photoRow(int $id): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'imp_photo WHERE imp_photo_id = ?');
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC);
    }

    /** @return array<string, mixed>|null */
    private function pressRow(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'imp_photo_press WHERE imp_photo_id = ?');
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r === false ? null : $r;
    }

    private function setPhotoStatus(int $id, string $status): void
    {
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'imp_photo SET status = ? WHERE imp_photo_id = ?')->execute([$status, $id]);
    }

    public function testVersionConstant(): void
    {
        $this->assertSame('press-1.0', ImpPressConsent::VERSION);
    }

    public function testOnlyTheUploaderGrantsOrWithdraws(): void
    {
        $id = $this->pressPhoto($this->K, $this->Y, $this->memberY);
        foreach ([$this->yOfficer, $this->admin, $this->otherMember, 0] as $u) {
            $r = $this->consentAs($u)->set($id, true);
            $this->assertSame(3, $r['Status'], "actor {$u}");
            $this->assertSame('Only the person who uploaded this photo can change press use.', $r['Error']);
        }
        $this->assertNull($this->pressRow($id), 'A refused grant writes nothing.');

        $r = $this->consentAs($this->memberY)->set($id, true);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertTrue($r['Granted']);
        $this->assertSame('press-1.0', $r['Version']);
        $s = $this->consentAs($this->memberY)->state($id);
        $this->assertSame([true, 'press-1.0', true], [$s['Granted'], $s['Version'], $s['CanSet']]);
        $this->assertNotSame('', $s['ChangedAt']);

        $this->assertFalse($this->consentAs($this->yOfficer)->state($id)['CanSet']);
        $this->assertTrue($this->consentAs($this->yOfficer)->state($id)['Granted']);
        foreach ([$this->yOfficer, $this->admin, $this->otherMember] as $u) {
            $this->assertSame(3, $this->consentAs($u)->set($id, false)['Status'], "withdraw by {$u}");
        }
        $this->assertTrue($this->consentAs(0)->isGranted($id));
    }

    public function testGrantStoresTheVersionAndWho(): void
    {
        $id = $this->pressPhoto($this->K, $this->Y, $this->memberY);
        $this->consentAs($this->memberY)->set($id, true);
        $row = $this->pressRow($id);
        $this->assertSame('press-1.0', $row['press_version']);
        $this->assertSame(1, (int) $row['granted']);
        $this->assertSame($this->memberY, (int) $row['changed_by']);
    }

    public function testWithdrawKeepsTheRowAndNeverChangesThePhotoRecord(): void
    {
        $id = $this->pressPhoto($this->K, $this->Y, $this->memberY);
        $before = $this->photoRow($id);
        $this->consentAs($this->memberY)->set($id, true);
        $r = $this->consentAs($this->memberY)->set($id, false);
        $this->assertSame(0, $r['Status']);
        $this->assertFalse($r['Granted']);
        $this->assertSame($before, $this->photoRow($id));
        $this->assertSame(0, (int) $this->pressRow($id)['granted']);
        $this->assertSame('press-1.0', $this->pressRow($id)['press_version']);
        $this->assertFalse($this->consentAs($this->memberY)->isGranted($id));
        $s = $this->consentAs($this->memberY)->state($id);
        $this->assertSame([false, 'press-1.0', true], [$s['Granted'], $s['Version'], $s['CanSet']]);
    }

    public function testCreditNotRequiredPhotoIsUnaffectedToo(): void
    {
        $id = $this->pressPhoto($this->K, $this->Y, $this->memberY, false);
        $before = $this->photoRow($id);
        $this->assertSame(0, (int) $before['credit_required']);
        $this->assertSame(0, $this->consentAs($this->memberY)->set($id, true)['Status']);
        $this->assertSame($before, $this->photoRow($id));
    }

    public function testRemovedOrUnknownPhotoIsRefused(): void
    {
        $id = $this->pressPhoto($this->K, $this->Y, $this->memberY);
        $this->consentAs($this->memberY)->set($id, true);
        $this->setPhotoStatus($id, 'removed');
        foreach ([true, false] as $on) {
            $r = $this->consentAs($this->memberY)->set($id, $on);
            $this->assertSame(1, $r['Status']);
            $this->assertSame('Unknown photo.', $r['Error']);
        }
        $this->assertFalse($this->consentAs($this->memberY)->state($id)['CanSet']);
        $this->assertSame(1, $this->consentAs($this->memberY)->set(0, true)['Status']);
        $this->assertSame(1, $this->consentAs($this->memberY)->set(999999999, true)['Status']);

        $s = $this->consentAs($this->memberY)->state(999999999);
        $this->assertSame(['Granted' => false, 'Version' => '', 'ChangedAt' => '', 'CanSet' => false, 'InKits' => 0], $s);
    }

    public function testHiddenPhotoCanStillChange(): void
    {
        $id = $this->pressPhoto($this->K, $this->Y, $this->memberY);
        $this->setPhotoStatus($id, 'hidden');
        $this->assertTrue($this->consentAs($this->memberY)->state($id)['CanSet']);
        $this->assertSame(0, $this->consentAs($this->memberY)->set($id, true)['Status']);
        $this->assertSame(0, $this->consentAs($this->memberY)->set($id, false)['Status']);
    }

    public function testAnUploaderWhoLostTheirRoleCanStillWithdraw(): void
    {
        $id = $this->pressPhoto($this->K, $this->Y, $this->memberY);
        $this->assertSame(0, $this->consentAs($this->memberY)->set($id, true)['Status']);
        $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'imp_member WHERE mundane_id = ?')->execute([$this->memberY]);
        $this->assertNull(Ork3::$Lib->impaccess->roleFor($this->memberY, $this->K, $this->Y));
        $this->assertTrue($this->consentAs($this->memberY)->state($id)['CanSet']);
        $this->assertSame(0, $this->consentAs($this->memberY)->set($id, false)['Status']);
        $this->assertFalse($this->consentAs($this->memberY)->isGranted($id));
    }

    public function testWithdrawWithNoRowWritesNothingAndRepeatIsANoOp(): void
    {
        $id = $this->pressPhoto($this->K, $this->Y, $this->memberY);
        $this->assertSame(0, $this->consentAs($this->memberY)->set($id, false)['Status']);
        $this->assertNull($this->pressRow($id), 'Withdrawing consent never given must not read as "withdrawn".');
        $this->assertSame(0, $this->auditCount($id));

        $this->consentAs($this->memberY)->set($id, true);
        $this->consentAs($this->memberY)->set($id, true);
        $this->assertSame(1, $this->auditCount($id), 'A repeated identical grant writes no second audit row.');
    }

    public function testReGrantAfterWithdraw(): void
    {
        $id = $this->pressPhoto($this->K, $this->Y, $this->memberY);
        $c = $this->consentAs($this->memberY);
        $c->set($id, true);
        $c->set($id, false);
        $c->set($id, true);
        $this->assertTrue($c->isGranted($id));
        $this->assertSame('press-1.0', $this->pressRow($id)['press_version']);
    }

    public function testGrantedMap(): void
    {
        $a = $this->pressPhoto($this->K, $this->Y, $this->memberY);
        $b = $this->pressPhoto($this->K, $this->Y, $this->memberY);
        $w = $this->pressPhoto($this->K, $this->Y, $this->memberY);
        $c = $this->consentAs($this->memberY);
        $c->set($a, true);
        $c->set($w, true);
        $c->set($w, false);
        $this->assertSame([$a => true, $b => false], $c->grantedMap([$a, $b]));
        $this->assertSame([$a => true, $b => false, $w => false], $c->grantedMap([$a, (string) $b, $w, $a, 0, -3]));
        $this->assertSame([], $c->grantedMap([]));
    }

    public function testStateCountsKitsThatNameThePhoto(): void
    {
        $id = $this->pressPhoto($this->K, $this->Y, $this->memberY);
        $other = $this->pressPhoto($this->K, $this->Y, $this->memberY);
        $this->assertSame(0, $this->consentAs($this->memberY)->state($id)['InKits']);
        $this->pressItem($this->K, $this->Y, ['type' => 'photo', 'imp_photo_id' => $id, 'status' => 'live']);
        $this->pressItem($this->K, 0, ['type' => 'photo', 'imp_photo_id' => $id, 'status' => 'draft']);
        $this->pressItem($this->K, $this->Y, ['type' => 'photo', 'imp_photo_id' => $id, 'status' => 'deleted']);
        $this->pressItem($this->K, $this->Y, ['type' => 'photo', 'imp_photo_id' => $other, 'status' => 'live']);
        $this->pressItem($this->K, $this->Y, ['type' => 'document', 'imp_photo_id' => $id, 'status' => 'live']);
        $this->assertSame(2, $this->consentAs($this->memberY)->state($id)['InKits']);
        $this->assertSame(2, $this->consentAs($this->yOfficer)->state($id)['InKits']);
    }

    public function testEveryChangeIsAuditedAsPressUse(): void
    {
        $id = $this->pressPhoto($this->K, $this->Y, $this->memberY);
        $this->consentAs($this->memberY)->set($id, true);
        $this->consentAs($this->memberY)->set($id, false);
        $this->consentAs($this->yOfficer)->set($id, true); // refused: no audit row
        $st = $this->pdo->prepare(
            'SELECT parameters, prior_state, post_state, entity, by_whom_id FROM ' . DB_PREFIX
            . "danger_audit WHERE method_call = 'Imp::pressUse' AND entity_id = ? ORDER BY danger_audit_id"
        );
        $st->execute([$id]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $this->assertCount(2, $rows);
        foreach ($rows as $r) {
            $this->assertSame('imp_photo', $r['entity']);
            $this->assertSame($this->memberY, (int) $r['by_whom_id']);
            $p = json_decode($r['parameters'], true);
            $this->assertSame($id, (int) $p['imp_photo_id']);
            $this->assertSame('press-1.0', $p['version']);
        }
        $this->assertSame(['granted' => 0], json_decode($rows[0]['prior_state'], true));
        $this->assertSame(['granted' => 1], json_decode($rows[0]['post_state'], true));
        $this->assertSame(['granted' => 1], json_decode($rows[1]['prior_state'], true));
        $this->assertSame(['granted' => 0], json_decode($rows[1]['post_state'], true));
    }

    public function testFixtureFileHelpers(): void
    {
        $pdf = $this->pressPdf();
        $this->assertStringStartsWith('%PDF-1.4', (string) file_get_contents($pdf));
        $this->assertStringContainsString('%%EOF', (string) file_get_contents($pdf));

        $png = $this->pressPng();
        $info = getimagesize($png);
        $this->assertSame(IMAGETYPE_PNG, $info[2]);
        $gd = imagecreatefrompng($png);
        $this->assertGreaterThan(0, (imagecolorat($gd, 0, 0) >> 24) & 0x7F, 'Alpha PNG has a transparent corner.');
        $gd2 = imagecreatefrompng($this->pressPng(false));
        $this->assertSame(0, (imagecolorat($gd2, 0, 0) >> 24) & 0x7F);

        $zip = $this->pressZip(['[Content_Types].xml' => '<Types/>', 'word/document.xml' => '<w:document/>']);
        $bytes = (string) file_get_contents($zip);
        $this->assertStringStartsWith("PK\x03\x04", $bytes);
        if (class_exists('ZipArchive')) {
            $z = new ZipArchive();
            $this->assertTrue($z->open($zip) === true);
            $this->assertSame('<w:document/>', $z->getFromName('word/document.xml'));
            $z->close();
        }
        $this->assertStringContainsString("PK\x05\x06", $bytes);

        $item = $this->pressItem($this->K, $this->Y, ['type' => 'document', 'title' => 'Flyer']);
        $v1 = $this->pressVersion($item, []);
        $v2 = $this->pressVersion($item, ['note' => 'second']);
        $this->assertGreaterThan(0, $v1);
        $st = $this->pdo->prepare('SELECT version_no FROM ' . DB_PREFIX . 'imp_press_version WHERE imp_press_version_id IN (?, ?) ORDER BY version_no');
        $st->execute([$v1, $v2]);
        $this->assertSame([1, 2], array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)));

        $this->pressKitRow($this->K, $this->Y, ['contact_name' => 'Press officer']);
        $st = $this->pdo->prepare('SELECT contact_name FROM ' . DB_PREFIX . 'imp_press_kit WHERE kingdom_id = ? AND park_id = ?');
        $st->execute([$this->K, $this->Y]);
        $this->assertSame('Press officer', $st->fetchColumn());
    }

    private function auditCount(int $id): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . "danger_audit WHERE method_call = 'Imp::pressUse' AND entity_id = ?");
        $st->execute([$id]);
        return (int) $st->fetchColumn();
    }
}

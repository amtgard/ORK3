<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * ImpDesign final-review fixes:
 * - a rename from the Designs list bumps rev, so an editor still open on the
 *   old rev gets the conflict sentence instead of saving the old name back;
 * - reopen compares event snapshot values at the doc's 200-character clamp,
 *   so a long place is not a false "Place changed" on every reopen.
 *
 * Org: kingdom K (IMP on) with parks Y and Z. Roles: Y's park officer and a
 * member at [K,Y].
 */
final class ImpDesignRenameTest extends TestCase
{
    use ImpPrintFixture;

    private int $K = 0;

    private int $Y = 0;

    private int $Z = 0;

    private int $yOfficer = 0;

    private int $memberY = 0;

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->K = $this->kingdom('drK');
        $this->Y = $this->park($this->K, 'drY');
        $this->Z = $this->park($this->K, 'drZ');
        $this->impEnable($this->K);
        $this->yOfficer = $this->player('drYO', $this->Y, $this->K);
        $this->officer($this->yOfficer, AUTH_PARK, $this->Y, AUTH_CREATE);
        $this->memberY = $this->player('drMY', $this->Y, $this->K);
        $this->printMember($this->K, $this->Y, $this->memberY);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $m = implode(',', array_map('intval', $this->fx['mundane'] ?: [-1]));
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "danger_audit WHERE method_call LIKE 'Imp::%' AND by_whom_id IN ({$m})");
        }
        $this->printCleanup();
        $this->tearDownFixture();
    }

    private function designAs(int $uid): ImpDesign
    {
        $d = new ImpDesign();
        $d->setActor($uid);
        return $d;
    }

    private function doc(array $over = []): array
    {
        return $over + [
            'v' => 1,
            'job' => 'recruit',
            'layout' => 'photo_hero',
            'product' => 'letter',
            'orient' => 'portrait',
            'photos' => [],
            'text' => ['title' => 'Come fight with us', 'tagline' => ''],
            'fill' => ['kind' => 'none', 'eventId' => 0, 'detailId' => 0],
        ];
    }

    private function in(string $name, array $doc, int $id = 0, int $rev = 0): array
    {
        return ['DesignId' => $id, 'Name' => $name, 'Doc' => $doc, 'Rev' => $rev, 'TemplateSourceId' => 0];
    }

    private function saveOk(int $uid, array $in): array
    {
        $r = $this->designAs($uid)->save($this->K, $this->Y, $in);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        return $r;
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

    // -----------------------------------------------------------------------
    // rename() bumps rev
    // -----------------------------------------------------------------------

    public function testARenameIsNotUndoneByAnOpenEditorsNextSave(): void
    {
        $doc = $this->doc();
        $id = (int) $this->saveOk($this->memberY, $this->in('Spring flyer', $doc))['DesignId'];
        $this->assertSame(1, (int) $this->designRow($id)['rev']);

        // The officer renames it from the Designs list while the member's editor is open on rev 1.
        $r = $this->designAs($this->yOfficer)->rename($id, 'Summer flyer');
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $row = $this->designRow($id);
        $this->assertSame(2, (int) $row['rev'], 'rename bumps rev');
        $this->assertSame($this->yOfficer, (int) $row['updated_by']);

        // The open editor saves with its old name and old rev: a conflict, not an overwrite.
        $stale = $this->designAs($this->memberY)->save($this->K, $this->Y, $this->in('Spring flyer', $doc, $id, 1));
        $this->assertSame(1, $stale['Status']);
        $this->assertTrue($stale['Conflict']);
        $this->assertSame(2, $stale['Rev']);
        $this->assertStringContainsString('drYO', $stale['Error'], 'names who renamed it');
        $this->assertStringContainsString('Save yours as a copy, or reload theirs.', $stale['Error']);
        $this->assertSame('Summer flyer', (string) $this->designRow($id)['name'], 'the rename stands');

        // After reloading (rev 2) the editor saves normally and keeps the new name.
        $ok = $this->saveOk($this->memberY, $this->in('Summer flyer', $doc, $id, 2));
        $this->assertSame(3, $ok['Rev']);
        $this->assertSame('Summer flyer', (string) $this->designRow($id)['name']);
    }

    public function testARefusedOrInvalidRenameLeavesRevAlone(): void
    {
        $id = (int) $this->saveOk($this->memberY, $this->in('Spring flyer', $this->doc()))['DesignId'];
        $stranger = $this->player('drS', $this->Y, $this->K);
        $this->printMember($this->K, $this->Y, $stranger);
        $this->assertSame(3, $this->designAs($stranger)->rename($id, 'Mine')['Status']);
        $this->assertSame(1, $this->designAs($this->memberY)->rename($id, ' ')['Status']);
        $this->assertSame(1, (int) $this->designRow($id)['rev']);
    }

    // -----------------------------------------------------------------------
    // Reopen compares snapshots at the doc's 200-character clamp
    // -----------------------------------------------------------------------

    /** A Y event whose place joins to exactly 440 characters, and a design filled from it as the studio saves it. */
    private function longPlaceDesign(): array
    {
        $parkName = 'Z' . str_repeat('Long park name ', 6) . str_repeat('x', 7);         // 98
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'park SET name = ? WHERE park_id = ?')->execute([$parkName, $this->Z]);
        $address = 'Château Road ' . str_repeat('é', 10) . ' ' . str_repeat('a', 231);  // 255
        $city = str_repeat('c', 50);
        $province = str_repeat('p', 31);
        [$eventId, $detailId] = $this->printEvent([
            'kingdom' => $this->K, 'park' => $this->Y, 'start' => '+10 days', 'price' => 10,
            'at_park' => $this->Z, 'address' => $address, 'city' => $city, 'province' => $province,
        ]);
        $print = new ImpPrint();
        $print->setActor($this->memberY);
        $ev = $print->event($this->K, $this->Y, $eventId, $detailId);
        $this->assertSame(0, $ev['Status'], (string) $ev['Error']);
        $snap = $ev['Event']['Snapshot'];
        $this->assertSame(440, mb_strlen($snap['place']), 'fixture place is 440 characters');

        // imp-print-core.js normSnapshot clamps every snapshot value to 200 characters before saving.
        $stored = array_map(static fn ($v) => mb_substr((string) $v, 0, 200), $snap);
        $doc = $this->doc([
            'job' => 'event_poster',
            'layout' => 'event_card',
            'fill' => ['kind' => 'event', 'eventId' => $eventId, 'detailId' => $detailId, 'parkId' => 0, 'snapshot' => $stored],
        ]);
        $id = (int) $this->saveOk($this->memberY, $this->in('Long place flyer', $doc))['DesignId'];
        return [$id, $eventId, $detailId, $stored];
    }

    private function changes(int $id): array
    {
        $r = $this->designAs($this->memberY)->get($id, $this->K, $this->Y);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        return $r['EventChanges'];
    }

    public function testALongPlaceIsNotAFalseChangeOnReopen(): void
    {
        [$id] = $this->longPlaceDesign();
        $this->assertSame([], $this->changes($id), 'nothing moved: no "Place changed"');
        $this->assertSame([], $this->changes($id), 'and not on the next reopen either');
    }

    public function testARealPlaceChangeInsideTheClampIsStillReported(): void
    {
        [$id, , $detailId, $stored] = $this->longPlaceDesign();
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'event_calendardetail SET at_park_id = 0 WHERE event_calendardetail_id = ?')
            ->execute([$detailId]);
        $byField = array_column($this->changes($id), null, 'Field');
        $this->assertArrayHasKey('place', $byField);
        $this->assertSame($stored['place'], $byField['place']['From']);
        $this->assertStringStartsWith('Château Road ', $byField['place']['To']);
        $this->assertSame(200, mb_strlen($byField['place']['To']), 'compared at the same 200-character bound');
        $this->assertSame(['place'], array_keys($byField));
    }
}

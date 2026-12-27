<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * IMP Brand public rules: the public resolve (denied unless the switch is on
 * and IMP is on), what it strips, ancestors' uploaded marks only when the
 * ancestor's page is on, canServeFile / fileRef, setPublic and the profile
 * link.
 *
 * Org tree: kingdom K (IMP on) with parks Y and Z. yOfficer manages Y,
 * kOfficer manages K, memberY is a member at (K,Y), memberK a member at
 * (K,0), stranger has no role anywhere, admin is an ORK admin.
 */
final class ImpBrandPublicTest extends TestCase
{
    use ImpBrandFixture;

    private int $K = 0;

    private int $Y = 0;

    private int $Z = 0;

    private int $yOfficer = 0;

    private int $kOfficer = 0;

    private int $memberY = 0;

    private int $memberK = 0;

    private int $stranger = 0;

    private int $admin = 0;

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->K = $this->kingdom('brPbK');
        $this->Y = $this->park($this->K, 'brPbY');
        $this->Z = $this->park($this->K, 'brPbZ');
        $this->impEnable($this->K);
        $this->yOfficer = $this->player('brPbYO', $this->Y, $this->K);
        $this->officer($this->yOfficer, AUTH_PARK, $this->Y, AUTH_CREATE);
        $this->kOfficer = $this->player('brPbKO', $this->Y, $this->K);
        $this->officer($this->kOfficer, AUTH_KINGDOM, $this->K, AUTH_CREATE);
        $this->memberY = $this->player('brPbMY', $this->Y, $this->K);
        $this->memberK = $this->player('brPbMK', $this->Z, $this->K);
        $ins = $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_member (kingdom_id, park_id, mundane_id, role, granted_by, granted_at) VALUES (?, ?, ?, 'member', 0, NOW())");
        $ins->execute([$this->K, $this->Y, $this->memberY]);
        $ins->execute([$this->K, 0, $this->memberK]);
        $this->stranger = $this->player('brPbS', $this->Z, $this->K);
        $this->admin = $this->player('brPbA', $this->Z, $this->K);
        $this->officer($this->admin, AUTH_ADMIN, 0, AUTH_ADMIN);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $ids = implode(',', array_map('intval', [$this->yOfficer, $this->kOfficer]));
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "danger_audit WHERE method_call LIKE 'Imp::brand%' AND by_whom_id IN ({$ids})");
        }
        $this->impBrandCleanup();
        $this->tearDownFixture();
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function as(int $uid): ImpBrand
    {
        $b = new ImpBrand();
        $b->setActor($uid);
        return $b;
    }

    private function anon(): ImpBrand
    {
        return new ImpBrand();
    }

    private function on(int $k, int $p, bool $listed = false): void
    {
        $uid = $p > 0 ? $this->yOfficer : $this->kOfficer;
        if ($p > 0 && $p !== $this->Y) {
            $uid = $this->admin;
        }
        $r = $this->as($uid)->setPublic($k, $p, true, $listed);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
    }

    private function fileIdOf(int $markId, string $version = 'full'): int
    {
        $st = $this->pdo->prepare('SELECT imp_brand_mark_file_id FROM ' . DB_PREFIX . 'imp_brand_mark_file WHERE imp_brand_mark_id = ? AND version = ?');
        $st->execute([$markId, $version]);
        return (int) $st->fetchColumn();
    }

    private function publicBrand(int $k, int $p): array
    {
        $r = $this->anon()->resolve($k, $p, 'public');
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        return $r['Brand'];
    }

    private function personas(): array
    {
        $ids = implode(',', array_map('intval', $this->fx['mundane']));
        return $this->pdo->query('SELECT persona FROM ' . DB_PREFIX . "mundane WHERE mundane_id IN ({$ids})")->fetchAll(PDO::FETCH_COLUMN);
    }

    // -----------------------------------------------------------------------
    // Public resolve
    // -----------------------------------------------------------------------

    public function testPublicResolveIsDeniedUnlessTheSwitchAndImpAreOn(): void
    {
        $denied = static fn (array $r): array => [$r['Status'], $r['Error']];
        $unavailable = [3, "This brand page isn't available."];
        // No row, then a row with the switch off.
        $this->assertSame($unavailable, $denied($this->anon()->resolve($this->K, $this->Y, 'public')));
        $this->brandSet($this->K, $this->Y, ['short_name' => 'Ambient']);
        $this->assertSame($unavailable, $denied($this->anon()->resolve($this->K, $this->Y, 'public')));

        $this->on($this->K, $this->Y);
        $this->assertSame('Ambient', $this->publicBrand($this->K, $this->Y)['scope']['shortName']);

        // IMP off for the park's kingdom: the park's page is gone too, and publicState says off.
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'imp_enabled WHERE kingdom_id = ' . $this->K);
        $this->assertSame($unavailable, $denied($this->anon()->resolve($this->K, $this->Y, 'public')));
        $this->assertSame(['On' => false, 'Listed' => false, 'Url' => ''], $this->anon()->publicState($this->K, $this->Y));
        $this->impEnable($this->K);

        // IMP off for the scope itself (a kingdom-level page).
        $this->on($this->K, 0);
        $this->assertSame(0, $this->anon()->resolve($this->K, 0, 'public')['Status']);
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'imp_enabled WHERE kingdom_id = ' . $this->K);
        $this->assertSame($unavailable, $denied($this->anon()->resolve($this->K, 0, 'public')));
        $this->impEnable($this->K);

        // Switching off again.
        $off = $this->as($this->yOfficer)->setPublic($this->K, $this->Y, false, false);
        $this->assertSame(0, $off['Status']);
        $this->assertSame($unavailable, $denied($this->anon()->resolve($this->K, $this->Y, 'public')));
        // Unknown scope.
        $this->assertSame($unavailable, $denied($this->anon()->resolve($this->K, 999999999, 'public')));
    }

    public function testPublicResolveStripsInternalThingsAndEveryPersona(): void
    {
        $y = $this->as($this->yOfficer);
        $this->assertSame(0, $y->save($this->K, $this->Y, 'rules', [
            ['kind' => 'do', 'text' => 'Public rule', 'below' => true, 'internal' => false],
            ['kind' => 'dont', 'text' => 'Secret rule', 'below' => true, 'internal' => true],
        ])['Status']);
        $this->assertSame(0, $y->save($this->K, $this->Y, 'voice', ['words' => ['bold'], 'note' => 'Secret voice note', 'internal' => true, 'below' => false])['Status']);
        $visible = $this->brandMark($this->K, $this->Y, ['name' => 'Public logo'], [['version' => 'full']]);
        $hidden = $this->brandMark($this->K, $this->Y, ['name' => 'Internal logo', 'internal' => 1], [['version' => 'full']]);
        $this->on($this->K, $this->Y);

        $member = $y->resolve($this->K, $this->Y)['Brand'];
        $this->assertNotNull($member['lastChange']);
        $this->assertContains($hidden, array_column($member['marks'], 'id'));

        $brand = $this->publicBrand($this->K, $this->Y);
        $ids = array_column($brand['marks'], 'id');
        $this->assertContains($visible, $ids);
        $this->assertNotContains($hidden, $ids);
        $this->assertSame(['Public rule'], array_column($brand['voice']['rules'], 'text'));
        $this->assertSame([], $brand['voice']['notes']);
        $this->assertNull($brand['lastChange']);
        $this->assertTrue($brand['public']['on']);
        $json = (string) json_encode($brand);
        $this->assertStringNotContainsString('Secret', $json);
        $this->assertStringNotContainsString('Internal logo', $json);
        foreach ($this->personas() as $persona) {
            $this->assertStringNotContainsString((string) $persona, $json);
            $this->assertStringNotContainsString((string) json_encode((string) $persona), $json);
        }
    }

    public function testAncestorUploadedMarkOnlyWhenTheAncestorPageIsOn(): void
    {
        $kLogo = $this->brandMark($this->K, 0, ['name' => 'Kingdom logo'], [['version' => 'full']]);
        $this->on($this->K, $this->Y);

        $brand = $this->publicBrand($this->K, $this->Y);
        $this->assertNotContains($kLogo, array_column($brand['marks'], 'id'));
        // The member view still sees it.
        $this->assertContains($kLogo, array_column($this->as($this->memberY)->resolve($this->K, $this->Y)['Brand']['marks'], 'id'));

        $this->on($this->K, 0);
        $brand = $this->publicBrand($this->K, $this->Y);
        $this->assertContains($kLogo, array_column($brand['marks'], 'id'));
        // With no heraldry anywhere below Amtgard, the kingdom upload is now the park's primary.
        $this->assertSame($kLogo, $brand['marks'][0]['id']);
    }

    // -----------------------------------------------------------------------
    // Files
    // -----------------------------------------------------------------------

    public function testCanServeFile(): void
    {
        $yLogo = $this->brandMark($this->K, $this->Y, ['name' => 'Y logo'], [['version' => 'full', 'ext' => 'jpg'], ['version' => 'dark']]);
        $yInternal = $this->brandMark($this->K, $this->Y, ['name' => 'Y internal', 'internal' => 1], [['version' => 'full']]);
        $kLogo = $this->brandMark($this->K, 0, ['name' => 'K logo'], [['version' => 'full']]);
        $f = $this->fileIdOf($yLogo);
        $fi = $this->fileIdOf($yInternal);
        $fk = $this->fileIdOf($kLogo);

        $ref = $this->anon()->fileRef($f);
        $this->assertSame('jpg', $ref['Ext']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $ref['FileKey']);
        $this->assertNull($this->anon()->fileRef(999999999));

        $b = $this->anon();
        // Member of the scope; officer; member of a descendant scope (Y's member sees K's file); ORK admin.
        $this->assertTrue($b->canServeFile($this->memberY, $f));
        $this->assertTrue($b->canServeFile($this->memberY, $fi));
        $this->assertTrue($b->canServeFile($this->yOfficer, $fi));
        $this->assertTrue($b->canServeFile($this->memberY, $fk));
        $this->assertTrue($b->canServeFile($this->admin, $fi));
        // A kingdom member is not a member of the park below it, and a stranger is nobody.
        $this->assertFalse($b->canServeFile($this->memberK, $f));
        $this->assertTrue($b->canServeFile($this->memberK, $fk));
        $this->assertFalse($b->canServeFile($this->stranger, $f));
        $this->assertFalse($b->canServeFile($this->stranger, $fk));
        // Anonymous: only with the owner's page on, and never an internal mark.
        $this->assertFalse($b->canServeFile(0, $f));
        $this->on($this->K, $this->Y);
        $this->assertTrue($b->canServeFile(0, $f));
        $this->assertTrue($b->canServeFile(0, $this->fileIdOf($yLogo, 'dark')));
        $this->assertTrue($b->canServeFile($this->stranger, $f));
        $this->assertFalse($b->canServeFile(0, $fi));
        $this->assertFalse($b->canServeFile($this->stranger, $fi));
        $this->assertFalse($b->canServeFile(0, $fk));
        $this->assertFalse($b->canServeFile(0, 999999999));

        // IMP off for the owner scope: nobody, the admin included.
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'imp_enabled WHERE kingdom_id = ' . $this->K);
        $this->assertFalse($b->canServeFile(0, $f));
        $this->assertFalse($b->canServeFile($this->memberY, $f));
        $this->assertFalse($b->canServeFile($this->admin, $f));
        $this->impEnable($this->K);

        // Removed: never, and fileRef says gone.
        $this->assertSame(0, $this->as($this->yOfficer)->markRemove($this->K, $this->Y, $yLogo)['Status']);
        $this->assertFalse($b->canServeFile(0, $f));
        $this->assertFalse($b->canServeFile($this->memberY, $f));
        $this->assertFalse($b->canServeFile($this->admin, $f));
        $this->assertNull($b->fileRef($f));
        // A file row whose mark was set to removed directly is also refused.
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "imp_brand_mark SET status = 'removed' WHERE imp_brand_mark_id = {$kLogo}");
        $this->assertFalse($b->canServeFile($this->admin, $fk));
        $this->assertNull($b->fileRef($fk));
    }

    // -----------------------------------------------------------------------
    // The switch
    // -----------------------------------------------------------------------

    public function testSetPublicForcesListedOffWithOn(): void
    {
        $b = $this->as($this->yOfficer);
        $on = $b->setPublic($this->K, $this->Y, true, true);
        $this->assertSame(0, $on['Status'], (string) $on['Error']);
        $this->assertTrue($on['On']);
        $this->assertTrue($on['Listed']);
        $this->assertSame(ImpSuite::publicUrl('ImpBrand/public/p' . $this->Y), $on['Url']);

        $off = $b->setPublic($this->K, $this->Y, false, true);
        $this->assertSame(0, $off['Status']);
        $this->assertFalse($off['On']);
        $this->assertFalse($off['Listed']);
        $this->assertSame('', $off['Url']);
        $row = $this->pdo->query('SELECT public_on, public_listed, public_by FROM ' . DB_PREFIX . "imp_brand WHERE kingdom_id = {$this->K} AND park_id = {$this->Y}")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame([0, 0, $this->yOfficer], [(int) $row['public_on'], (int) $row['public_listed'], (int) $row['public_by']]);

        // Logged in the brand log and the danger audit; a repeat writes nothing.
        $entries = $b->log($this->K, $this->Y)['Entries'];
        $this->assertSame(['public', 'public'], array_column($entries, 'element'));
        $this->assertSame(0, $b->setPublic($this->K, $this->Y, false, false)['Status']);
        $this->assertCount(2, $b->log($this->K, $this->Y)['Entries']);
        $this->assertSame(2, (int) $this->pdo->query(
            'SELECT COUNT(*) FROM ' . DB_PREFIX . "danger_audit WHERE method_call = 'Imp::brandPublic' AND by_whom_id = " . $this->yOfficer
        )->fetchColumn());

        // Members and strangers cannot flip it.
        $this->assertSame(3, $this->as($this->memberY)->setPublic($this->K, $this->Y, true, false)['Status']);
        $this->assertSame(3, $this->as($this->stranger)->setPublic($this->K, $this->Y, true, false)['Status']);
    }

    public function testPublicStateUrlAndTheProfileLink(): void
    {
        $this->assertSame([], $this->anon()->suiteProfileLinks($this->K, $this->Y, 0));
        $this->on($this->K, $this->Y, false);
        $state = $this->anon()->publicState($this->K, $this->Y);
        $this->assertTrue($state['On']);
        $this->assertFalse($state['Listed']);
        $this->assertStringStartsWith(ImpSuite::publicBase(), $state['Url']);
        $this->assertStringEndsWith('index.php?Route=ImpBrand/public/p' . $this->Y, $state['Url']);
        $this->assertSame([], $this->anon()->suiteProfileLinks($this->K, $this->Y, 0));

        $this->on($this->K, $this->Y, true);
        $links = $this->anon()->suiteProfileLinks($this->K, $this->Y, 0);
        $this->assertCount(1, $links);
        $this->assertSame('ImpBrand/public/p' . $this->Y, $links[0]['Route']);
        // The member resolve carries the same state.
        $this->assertSame(['on' => true, 'listed' => true, 'url' => $state['Url']], $this->as($this->memberY)->resolve($this->K, $this->Y)['Brand']['public']);
    }
}

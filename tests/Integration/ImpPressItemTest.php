<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Press Kit items (presskit-design 4.3, 4.4, 5.7; spec 5.6): text drafts,
 * uploaded documents and graphics with versions, press photos linked from the
 * library, and setMeta. There is no About item type.
 *
 * Org tree: kingdom K with park Y, and kingdom K2. kOfficer manages K, memberK
 * is an IMP member at K, memberY at park Y, memberK2 at K2.
 */
final class ImpPressItemTest extends TestCase
{
    use ImpPressFixture;

    private int $K = 0;

    private int $Y = 0;

    private int $K2 = 0;

    private int $kOfficer = 0;

    private int $memberK = 0;

    private int $memberY = 0;

    private int $memberK2 = 0;

    private int $outsider = 0;

    private int $photoOfAnotherKingdom = 0;

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->assertStringNotContainsString('/assets/', DIR_IMP, 'Tests must never write into assets/imp/.');

        $this->K = $this->kingdom('impPiK');
        $this->Y = $this->park($this->K, 'impPiY');
        $this->K2 = $this->kingdom('impPiK2');
        $y2 = $this->park($this->K2, 'impPiY2');
        $this->kOfficer = $this->player('impPiKO', $this->Y, $this->K);
        $this->officer($this->kOfficer, AUTH_KINGDOM, $this->K, AUTH_CREATE);
        $this->memberK = $this->player('impPiM', $this->Y, $this->K);
        $this->pressMember($this->K, 0, $this->memberK);
        $this->memberY = $this->player('impPiMY', $this->Y, $this->K);
        $this->pressMember($this->K, $this->Y, $this->memberY);
        $this->memberK2 = $this->player('impPiM2', $y2, $this->K2);
        $this->pressMember($this->K2, 0, $this->memberK2);
        $this->outsider = $this->player('impPiO', $this->Y, $this->K);
        $this->impEnable($this->K);
        $this->impEnable($this->K2);
        $this->photoOfAnotherKingdom = $this->pressPhoto($this->K2, 0, $this->memberK2);
    }

    protected function tearDown(): void
    {
        $this->pressCleanup();
        $this->tearDownFixture();
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function pressAs(int $uid): ImpPress
    {
        $p = new ImpPress();
        $p->setActor($uid);
        return $p;
    }

    /** @return array<string, mixed> */
    private function itemRow(int $id): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'imp_press_item WHERE imp_press_item_id = ?');
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($r, "item {$id}");
        return $r;
    }

    /** @return list<array<string, mixed>> */
    private function versionRows(int $itemId): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'imp_press_version WHERE imp_press_item_id = ? ORDER BY version_no');
        $st->execute([$itemId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** A valid PDF padded with a comment line to exactly $bytes bytes. */
    private function pdfOfBytes(int $bytes): string
    {
        $base = (string) file_get_contents($this->pressPdf());
        $head = "%PDF-1.4\n";
        $rest = substr($base, strlen($head));
        $pad = $bytes - strlen($base) - 3;
        $this->assertGreaterThan(0, $pad);
        return $this->pressTemp($head . '%' . str_repeat('A', $pad) . "\n" . "\n" . $rest, 'pdf');
    }

    private function uploadIn(int $uid, string $audience = 'team', ?string $path = null, string $name = 'kit.pdf'): array
    {
        $r = $this->pressAs($uid)->createFile($this->K, 0, ['Title' => 'Park list', 'Summary' => 'Where we play.', 'Audience' => $audience, 'Attest' => true], $path ?? $this->pressPdf(), $name);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        return $r;
    }

    private function auditCount(string $action, int $itemId): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'danger_audit WHERE method_call = ? AND entity_id = ?');
        $st->execute(['Imp::' . $action, $itemId]);
        return (int) $st->fetchColumn();
    }

    // -----------------------------------------------------------------------
    // Constants
    // -----------------------------------------------------------------------

    public function testConstantsAndAttestationText(): void
    {
        $this->assertSame(['factsheet', 'release', 'statement', 'photo', 'document', 'graphic'], ImpPress::TYPES);
        $this->assertSame(['factsheet', 'release', 'statement'], ImpPress::TEXT_TYPES);
        $this->assertSame(['factsheet'], ImpPress::SINGLETONS);
        $this->assertSame(['team', 'players', 'public'], ImpPress::AUDIENCES);
        $this->assertSame([180, 90, 30], [ImpPress::REVIEW_DAYS, ImpPress::RELEASE_SHOW_DAYS, ImpPress::EVENT_SHOW_DAYS]);
        $this->assertStringStartsWith('This is not a photograph of people.', ImpPress::attestationText('graphic'));
        $this->assertStringContainsString('no one under 18', ImpPress::attestationText('document'));
        $this->assertFalse(defined('ImpPress::SUITE_MODULE'), 'No SUITE_* constants in this task.');
    }

    // -----------------------------------------------------------------------
    // Text
    // -----------------------------------------------------------------------

    public function testThereIsNoAboutType(): void
    {
        $this->assertSame(1, $this->pressAs($this->kOfficer)->saveText($this->K, 0, 0, 'about', ['Title' => 'About'])['Status']);
    }

    public function testAMemberSavesAStatementDraft(): void
    {
        $r = $this->pressAs($this->memberK)->saveText($this->K, 0, 0, 'statement', [
            'Title' => 'On the park move', 'Summary' => 'Our statement.', 'Body' => ['body' => "First line.\r\n\r\nSecond."],
        ]);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertSame([], $r['Warnings']);
        $row = $this->itemRow($r['ItemId']);
        $this->assertSame(['statement', 'draft', 'team', 'On the park move', 'Our statement.', ''], [$row['type'], $row['status'], $row['audience'], $row['title'], $row['summary'], $row['body']]);
        $this->assertSame(['body' => "First line.\n\nSecond."], json_decode($row['draft_body'], true));
        $this->assertSame(1, $this->auditCount('pressSave', $r['ItemId']));

        // A statement needs its title; an outsider is refused.
        $this->assertSame(1, $this->pressAs($this->memberK)->saveText($this->K, 0, 0, 'statement', ['Title' => '', 'Summary' => 's', 'Body' => ['body' => 'x']])['Status']);
        $this->assertSame(3, $this->pressAs($this->outsider)->saveText($this->K, 0, 0, 'statement', ['Title' => 't', 'Summary' => 's', 'Body' => ['body' => 'x']])['Status']);
        // Another scope's item id is not found from here.
        $this->assertSame(1, $this->pressAs($this->memberK2)->saveText($this->K2, 0, $r['ItemId'], 'statement', ['Title' => 't', 'Summary' => 's', 'Body' => ['body' => 'x']])['Status']);
    }

    public function testReleaseTitleIsItsHeadlineAndTheFactSheetIsASingleton(): void
    {
        $press = $this->pressAs($this->memberK);
        $r = $press->saveText($this->K, 0, 0, 'release', ['Summary' => 'Spring War.', 'Body' => [
            'headline' => 'Spring War comes to town', 'date' => '2026-12-07', 'body' => 'It happens.', 'city' => 'Austin',
        ]]);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertSame('Spring War comes to town', $this->itemRow($r['ItemId'])['title']);

        $a = $press->saveText($this->K, 0, 0, 'factsheet', ['Summary' => '', 'Body' => ['body' => 'Facts.', 'facts' => ['as_of' => 'x']]]);
        $this->assertSame(0, $a['Status'], (string) $a['Error']);
        $b = $press->saveText($this->K, 0, 0, 'factsheet', ['Summary' => 'One page.', 'Body' => ['body' => 'More facts.']]);
        $this->assertSame($a['ItemId'], $b['ItemId'], 'A second fact sheet updates the first.');
        $row = $this->itemRow($a['ItemId']);
        $name = (string) $this->scalar('SELECT name FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = ' . $this->K);
        $this->assertSame($name . ' fact sheet', $row['title']);
        $this->assertSame(['body' => 'More facts.', 'facts' => null], json_decode($row['draft_body'], true), 'Posted facts are ignored.');
    }

    public function testSavingADraftOnAPublicItemLeavesTheLiveTitleAndBodyAlone(): void
    {
        $body = json_encode(['body' => 'Live words.']);
        $id = $this->pressItem($this->K, 0, ['type' => 'statement', 'title' => 'Live title', 'summary' => 'Live summary', 'status' => 'live', 'audience' => 'public', 'body' => $body]);
        $in = ['Title' => 'New title', 'Summary' => 'New summary', 'Body' => ['body' => 'Draft words.']];
        $this->assertSame(3, $this->pressAs($this->memberK)->saveText($this->K, 0, $id, 'statement', $in)['Status']);

        $r = $this->pressAs($this->kOfficer)->saveText($this->K, 0, $id, 'statement', $in);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $row = $this->itemRow($id);
        $this->assertSame(['Live title', 'Live summary', $body], [$row['title'], $row['summary'], $row['body']]);
        $this->assertSame(['body' => 'Draft words.', '_title' => 'New title', '_summary' => 'New summary'], json_decode($row['draft_body'], true));

        $item = $this->pressAs($this->kOfficer)->get($id, $this->K, 0);
        $this->assertTrue($item['HasDraft']);
        $this->assertSame(['body' => 'Live words.'], $item['Body']);
        $this->assertSame('Draft words.', $item['DraftBody']['body']);
    }

    // -----------------------------------------------------------------------
    // Files
    // -----------------------------------------------------------------------

    public function testAMemberAskingForPublicLandsAtTeamWithARequest(): void
    {
        $r = $this->pressAs($this->memberK)->createFile($this->K, 0, ['Title' => 'Fact sheet', 'Summary' => 'One page.', 'Audience' => 'public', 'Attest' => true], $this->pressPdf(), 'facts.pdf');
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        $this->assertSame('team', $r['Audience']);
        $this->assertSame('Saved for the team. An officer needs to make it public.', $r['Notice']);
        $row = $this->itemRow($r['ItemId']);
        $this->assertSame(1, (int) $row['public_requested']);
        $this->assertSame($this->memberK, (int) $row['requested_by']);
    }

    public function testAManagerUploadGoesLiveAtTheAskedAudience(): void
    {
        $r = $this->uploadIn($this->kOfficer, 'public');
        $this->assertSame(['public', '', 1], [$r['Audience'], $r['Notice'], $r['Version']]);
        $row = $this->itemRow($r['ItemId']);
        $this->assertSame(['document', 'live', 1, 0], [$row['type'], $row['status'], (int) $row['current_version'], (int) $row['public_requested']]);
        $this->assertNotNull($row['published_at']);
        $v = $this->versionRows($r['ItemId']);
        $this->assertCount(1, $v);
        $this->assertSame(['pdf', 'application/pdf'], [$v[0]['ext'], $v[0]['mime']]);
        $this->assertNotNull((new ImpPressMedia())->path($v[0]['file_key'], 'pdf'));
        $this->assertSame(1, $this->auditCount('pressUpload', $r['ItemId']));

        $item = $this->pressAs($this->memberK)->get($r['ItemId'], $this->K, 0);
        $this->assertSame(['live', '', false], [$item['State'], $item['Block'], $item['CanEdit']]);
        $this->assertTrue($this->pressAs($this->kOfficer)->get($r['ItemId'], $this->K, 0)['CanEdit']);
        $this->assertSame('ImpPress/file/' . $r['ItemId'], $item['Url']);
        $this->assertCount(1, $item['Versions']);
        $this->assertTrue($item['Versions'][0]['Current']);
    }

    public function testCreateFileNeedsTitleSummaryAndTheStatement(): void
    {
        $p = $this->pressAs($this->kOfficer);
        $ok = ['Title' => 'T', 'Summary' => 'S', 'Audience' => 'team', 'Attest' => true];
        $this->assertSame(1, $p->createFile($this->K, 0, ['Title' => ''] + $ok, $this->pressPdf(), 'a.pdf')['Status']);
        $this->assertSame(1, $p->createFile($this->K, 0, ['Summary' => ''] + $ok, $this->pressPdf(), 'a.pdf')['Status']);
        $r = $p->createFile($this->K, 0, ['Attest' => false] + $ok, $this->pressPdf(), 'a.pdf');
        $this->assertSame([1, 'Confirm the statement to upload.'], [$r['Status'], $r['Error']]);
        $this->assertSame(1, $p->createFile($this->K, 0, $ok, $this->pressZip(['a.txt' => 'x']), 'a.zip')['Status']);
        $this->assertSame(3, $this->pressAs($this->outsider)->createFile($this->K, 0, $ok, $this->pressPdf(), 'a.pdf')['Status']);
        $this->assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM ' . DB_PREFIX . 'imp_press_item WHERE kingdom_id = ' . $this->K));
    }

    public function testGraphicNeedsTheNotAPhotographAttestation(): void
    {
        $this->assertSame(1, $this->pressAs($this->kOfficer)->createFile($this->K, 0, ['Title' => 'Map', 'Summary' => 's', 'Audience' => 'team', 'Attest' => false], $this->pressPng(), 'map.png')['Status']);
        $r = $this->pressAs($this->kOfficer)->createFile($this->K, 0, ['Title' => 'Map', 'Summary' => 's', 'Audience' => 'team', 'Attest' => true], $this->pressPng(), 'map.png');
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        $this->assertSame('graphic', $this->itemRow($r['ItemId'])['type']);
        $v = $this->versionRows($r['ItemId'])[0];
        $this->assertSame([32, 24], [(int) $v['width'], (int) $v['height']]);
    }

    public function testAVersionKeepsTheItemsLinkAndItsFamily(): void
    {
        $r = $this->uploadIn($this->memberK);
        $id = $r['ItemId'];
        $p = $this->pressAs($this->memberK);
        $this->assertSame(1, $p->addVersion($id, 'New map', true, $this->pressPng(), 'map.png')['Status'], 'A PNG onto a PDF item.');
        $miss = $p->addVersion($id, '  ', true, $this->pressPdf(), 'kit.pdf');
        $this->assertSame([1, "Say what changed, like 'New park day time'."], [$miss['Status'], $miss['Error']]);
        $this->assertSame(1, $p->addVersion($id, 'x', false, $this->pressPdf(), 'kit.pdf')['Status'], 'Attestation.');

        $v = $p->addVersion($id, 'New park day time', true, $this->pressPdf(), 'kit2.pdf');
        $this->assertSame(0, $v['Status'], (string) ($v['Error'] ?? ''));
        $this->assertSame([$id, 2], [$v['ItemId'], $v['Version']]);
        $row = $this->itemRow($id);
        $this->assertSame(2, (int) $row['current_version']);
        $rows = $this->versionRows($id);
        $this->assertSame(['', 'New park day time'], array_column($rows, 'note'));
        $this->assertSame(1, $this->auditCount('pressReplace', $id));
        $this->assertSame(1, $this->pressAs($this->memberK)->addVersion(999999999, 'n', true, $this->pressPdf(), 'a.pdf')['Status']);
    }

    public function testAMemberCannotReplaceAPublicItem(): void
    {
        $r = $this->uploadIn($this->kOfficer, 'public');
        $this->assertSame(3, $this->pressAs($this->memberK)->addVersion($r['ItemId'], 'n', true, $this->pressPdf(), 'a.pdf')['Status']);
        $this->assertSame(0, $this->pressAs($this->kOfficer)->addVersion($r['ItemId'], 'n', true, $this->pressPdf(), 'a.pdf')['Status']);
    }

    public function testQuotaRefusal(): void
    {
        $this->pressKitRow($this->K, 0, ['quota_bytes' => 1048576]);
        $r = $this->pressAs($this->kOfficer)->createFile($this->K, 0, ['Title' => 'Big', 'Summary' => 's', 'Audience' => 'team', 'Attest' => true], $this->pdfOfBytes(2097152), 'big.pdf');
        $this->assertSame(1, $r['Status']);
        $this->assertSame('Your press kit is full (1 MB). Delete old versions to make room, or ask an ORK admin to raise the limit.', $r['Error']);
        $this->assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM ' . DB_PREFIX . 'imp_press_item WHERE kingdom_id = ' . $this->K));

        // A version counts against the quota too.
        $this->pdo->exec('UPDATE ' . DB_PREFIX . 'imp_press_kit SET quota_bytes = 3145728 WHERE kingdom_id = ' . $this->K . ' AND park_id = 0');
        $ok = $this->uploadIn($this->kOfficer, 'team', $this->pdfOfBytes(2097152));
        $this->assertSame(1, $this->pressAs($this->kOfficer)->addVersion($ok['ItemId'], 'Bigger', true, $this->pdfOfBytes(2097152), 'big.pdf')['Status']);
    }

    public function testDeleteVersionIsManagerOnlyNeverTheCurrentOneAndFreesTheFile(): void
    {
        $id = $this->uploadIn($this->memberK)['ItemId'];
        $this->assertSame(0, $this->pressAs($this->memberK)->addVersion($id, 'Second', true, $this->pressPdf(), 'b.pdf')['Status']);
        $old = $this->versionRows($id)[0];
        $media = new ImpPressMedia();
        $this->assertNotNull($media->path($old['file_key'], 'pdf'));

        $this->assertSame(3, $this->pressAs($this->memberK)->deleteVersion($id, 1)['Status']);
        $this->assertSame(1, $this->pressAs($this->kOfficer)->deleteVersion($id, 2)['Status'], 'Never the current one.');
        $this->assertSame(1, $this->pressAs($this->kOfficer)->deleteVersion($id, 7)['Status']);

        $used = (new ImpPressKit())->usedBytes($this->K, 0);
        $r = $this->pressAs($this->kOfficer)->deleteVersion($id, 1);
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        $this->assertSame((int) $old['bytes'], $r['FreedBytes']);
        $this->assertNull($media->path($old['file_key'], 'pdf'));
        $this->assertNotNull($this->versionRows($id)[0]['deleted_at']);
        $this->assertSame($used - (int) $old['bytes'], (new ImpPressKit())->usedBytes($this->K, 0));
        $this->assertSame(1, $this->pressAs($this->kOfficer)->deleteVersion($id, 1)['Status'], 'Already deleted.');
        $this->assertSame(1, $this->auditCount('pressDeleteVersion', $id));

        $versions = $this->pressAs($this->kOfficer)->get($id, $this->K, 0)['Versions'];
        $this->assertSame([true, false], array_column($versions, 'Deleted'));
    }

    // -----------------------------------------------------------------------
    // Photos
    // -----------------------------------------------------------------------

    public function testPressPhotoRules(): void
    {
        $photo = $this->pressPhoto($this->K, 0, $this->memberK);
        $r = $this->pressAs($this->kOfficer)->addPhoto($this->K, 0, $photo, 'Shield wall at Spring War.', 'public');
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        $this->assertSame('team', $r['Audience']);   // no consent yet
        $this->assertNotSame('', $r['Notice']);
        $this->assertSame(1, $this->pressAs($this->kOfficer)->addPhoto($this->K, 0, $photo, 'Again.', 'team')['Status']);   // duplicate
        $this->assertSame(1, $this->pressAs($this->kOfficer)->addPhoto($this->K, 0, $this->photoOfAnotherKingdom, 'x', 'team')['Status']);   // not visible here

        // A link, never a copy: the item holds the photo id and a caption, and no version or file.
        $row = $this->itemRow($r['ItemId']);
        $this->assertSame(['photo', $photo, 'live', 0], [$row['type'], (int) $row['imp_photo_id'], $row['status'], (int) $row['current_version']]);
        $this->assertSame(['caption' => 'Shield wall at Spring War.'], json_decode($row['body'], true));
        $this->assertSame([], $this->versionRows($r['ItemId']));
        $this->assertSame('Press fixture photo', substr($row['title'], 0, 19));

        $this->assertSame(1, $this->pressAs($this->kOfficer)->addPhoto($this->K, 0, $photo, str_repeat('word ', 41), 'team')['Status'], '41 words.');
        $this->assertSame(1, $this->pressAs($this->kOfficer)->addPhoto($this->K, 0, $photo, 'x', 'players')['Status'], 'Team or public only.');
    }

    public function testAPublicPhotoNeedsConsentAndAManager(): void
    {
        $a = $this->pressPhoto($this->K, 0, $this->memberK);
        $b = $this->pressPhoto($this->K, 0, $this->memberK);
        $consent = new ImpPressConsent();
        $consent->setActor($this->memberK);
        $consent->set($a, true);
        $consent->set($b, true);

        $r = $this->pressAs($this->kOfficer)->addPhoto($this->K, 0, $a, 'Consented.', 'public');
        $this->assertSame(['public', ''], [$r['Audience'], $r['Notice']]);
        $m = $this->pressAs($this->memberK)->addPhoto($this->K, 0, $b, 'By a member.', 'public');
        $this->assertSame(['team', 'Saved for the team. An officer needs to make it public.'], [$m['Audience'], $m['Notice']]);

        $item = $this->pressAs($this->kOfficer)->get($r['ItemId'], $this->K, 0);
        $this->assertSame(['live', ''], [$item['State'], $item['Block']]);
        $this->assertSame($a, $item['Photo']['PhotoId']);
        $this->assertTrue($item['Photo']['PressGranted']);
        $this->assertSame('ImpPress/photo/' . $r['ItemId'] . '.web', $item['Url']);

        $consent->set($a, false);
        $item = $this->pressAs($this->kOfficer)->get($r['ItemId'], $this->K, 0);
        $this->assertSame('press_withdrawn', $item['Block']);
        $this->assertStringStartsWith('The uploader withdrew press use on ', $item['BlockText']);
    }

    public function testAHiddenPhotoBlocksItsItemOnRead(): void
    {
        $photo = $this->pressPhoto($this->K, 0, $this->memberK);
        $id = $this->pressAs($this->kOfficer)->addPhoto($this->K, 0, $photo, 'A caption.', 'team')['ItemId'];
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "imp_photo SET status = 'hidden' WHERE imp_photo_id = " . $photo);
        $item = $this->pressAs($this->kOfficer)->get($id, $this->K, 0);
        $this->assertSame('photo_hidden', $item['Block']);
        $this->assertSame('Hidden in the library while a report is reviewed', $item['BlockText']);
        $this->assertTrue($item['Blocked']);

        $this->pdo->exec('UPDATE ' . DB_PREFIX . "imp_photo SET status = 'removed' WHERE imp_photo_id = " . $photo);
        $item = $this->pressAs($this->kOfficer)->get($id, $this->K, 0);
        $this->assertSame('photo_removed', $item['Block']);
        $this->assertStringStartsWith('Removed from the library on ', $item['BlockText']);
    }

    // -----------------------------------------------------------------------
    // setMeta
    // -----------------------------------------------------------------------

    public function testSetMetaRules(): void
    {
        $team = $this->uploadIn($this->memberK)['ItemId'];
        $r = $this->pressAs($this->memberK)->setMeta($team, ['Title' => 'Renamed', 'NamesOfficers' => true]);
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        $this->assertSame('Renamed', $r['Item']['Title']);
        $row = $this->itemRow($team);
        $this->assertSame(['Renamed', 'Where we play.', 1, 0], [$row['title'], $row['summary'], (int) $row['names_officers'], (int) $row['show_below']]);
        $this->assertSame(1, $this->pressAs($this->memberK)->setMeta($team, ['Title' => ''])['Status']);
        $this->assertSame(1, $this->pressAs($this->memberK)->setMeta($team, ['ShowUntil' => '2026-02-31'])['Status']);
        $this->assertSame(3, $this->pressAs($this->memberK)->setMeta($team, ['ShowBelow' => true])['Status'], 'ShowBelow is manager-only.');
        $this->assertSame(0, $this->pressAs($this->kOfficer)->setMeta($team, ['ShowBelow' => true])['Status']);
        $this->assertSame(1, (int) $this->itemRow($team)['show_below']);
        $this->assertSame(1, $this->auditCount('pressMeta', $team) >= 1 ? 1 : 0);

        $public = $this->uploadIn($this->kOfficer, 'public')['ItemId'];
        $this->assertSame(3, $this->pressAs($this->memberK)->setMeta($public, ['Title' => 'No'])['Status']);
        $this->assertSame(3, $this->pressAs($this->outsider)->setMeta($team, ['Title' => 'No'])['Status']);

        $photo = $this->pressPhoto($this->K, 0, $this->memberK);
        $pid = $this->pressAs($this->memberK)->addPhoto($this->K, 0, $photo, 'Old caption.', 'team')['ItemId'];
        $this->assertSame(0, $this->pressAs($this->memberK)->setMeta($pid, ['Caption' => 'New caption.'])['Status']);
        $this->assertSame(['caption' => 'New caption.'], json_decode($this->itemRow($pid)['body'], true));
        $this->assertSame(1, $this->pressAs($this->memberK)->setMeta($team, ['Caption' => 'Not a photo.'])['Status']);
    }

    public function testShowUntilAndReviewByCanBeSetAndCleared(): void
    {
        $id = $this->uploadIn($this->memberK)['ItemId'];
        $p = $this->pressAs($this->memberK);
        $this->assertSame(0, $p->setMeta($id, ['ShowUntil' => '2030-01-02', 'ReviewBy' => '2020-01-02'])['Status']);
        $row = $this->itemRow($id);
        $this->assertSame(['2030-01-02', '2020-01-02'], [$row['show_until'], $row['review_by']]);
        $this->assertTrue($p->get($id, $this->K, 0)['ReviewDue'], 'A past Review by is due.');

        $this->assertSame(0, $p->setMeta($id, ['ShowUntil' => '', 'ReviewBy' => ''])['Status']);
        $n = (int) $this->scalar('SELECT COUNT(*) FROM ' . DB_PREFIX . "imp_press_item WHERE imp_press_item_id = {$id} AND show_until IS NULL AND review_by IS NULL");
        $this->assertSame(1, $n);
        $item = $p->get($id, $this->K, 0);
        $this->assertFalse($item['ReviewDue']);
        $this->assertSame(['', ''], [$item['ShowUntil'], $item['ReviewBy']]);
    }

    // -----------------------------------------------------------------------
    // Reads
    // -----------------------------------------------------------------------

    public function testTeamListAndWhoCanViewTheTeamSide(): void
    {
        $a = $this->uploadIn($this->memberK)['ItemId'];
        $b = $this->pressItem($this->K, 0, ['type' => 'statement', 'title' => 'Gone', 'status' => 'deleted']);
        $c = $this->pressItem($this->K, $this->Y, ['type' => 'statement', 'title' => 'Park item']);

        $list = $this->pressAs($this->memberK)->teamList($this->K, 0);
        $this->assertSame(0, $list['Status'], (string) $list['Error']);
        $this->assertSame([$a], array_column($list['Items'], 'ItemId'));
        $this->assertSame([], $list['Inherited']);
        $this->assertSame(3, $this->pressAs($this->outsider)->teamList($this->K, 0)['Status']);

        $p = new ImpPress();
        $this->assertTrue($p->canViewTeam($this->memberK, $this->K, 0));
        $this->assertTrue($p->canViewTeam($this->memberK, $this->K, $this->Y), 'From above.');
        $this->assertTrue($p->canViewTeam($this->memberY, $this->K, 0), 'From below.');
        $this->assertFalse($p->canViewTeam($this->memberK2, $this->K, 0));
        $this->assertFalse($p->canViewTeam($this->outsider, $this->K, 0));

        $this->assertNull($this->pressAs($this->memberK)->get($b, $this->K, 0), 'Deleted.');
        $this->assertNull($this->pressAs($this->memberK2)->get($a, $this->K2, 0), 'Another kingdom.');
        $this->assertNull($this->pressAs($this->outsider)->get($a, $this->K, 0));
        $this->assertNull($this->pressAs($this->memberK)->get($c, $this->K, 0), 'Nothing flows up.');
        $this->assertSame($c, $this->pressAs($this->memberY)->get($c, $this->K, $this->Y)['ItemId']);
    }
}

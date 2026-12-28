<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Press Kit lifecycle (presskit-design 4.4, 4.5, 5.7; spec 4.2, 5.6, 7.7):
 * publish, request public, unpublish, archive, restore, delete, mark
 * reviewed; the attention counts and the awaiting-publish list; the shell
 * provider methods; what the Planner may pick and reference; and the file
 * sweep of DIR_IMP . 'press/'.
 *
 * Org tree: kingdom K with park Y, and kingdom K2. kOfficer manages K, memberK
 * is an IMP member at K, memberY at park Y, yOfficer manages Y; admin is an
 * ORK admin.
 */
final class ImpPressLifecycleTest extends TestCase
{
    use ImpPressFixture;

    private int $K = 0;

    private int $Y = 0;

    private int $K2 = 0;

    private int $kOfficer = 0;

    private int $memberK = 0;

    private int $memberY = 0;

    private int $yOfficer = 0;

    private int $outsider = 0;

    private int $admin = 0;

    private int $prevAccessActor = 0;

    private int $prevPressActor = 0;

    /** Files a sweep test wrote by hand. @var list<string> */
    private array $sweepFiles = [];

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->assertStringNotContainsString('/assets/', DIR_IMP, 'Tests must never write into assets/imp/.');

        $this->K = $this->kingdom('impPlK');
        $this->Y = $this->park($this->K, 'impPlY');
        $this->K2 = $this->kingdom('impPlK2');
        $this->kOfficer = $this->player('impPlKO', $this->Y, $this->K);
        $this->officer($this->kOfficer, AUTH_KINGDOM, $this->K, AUTH_CREATE);
        $this->memberK = $this->player('impPlM', $this->Y, $this->K);
        $this->impMember($this->K, 0, $this->memberK);
        $this->memberY = $this->player('impPlMY', $this->Y, $this->K);
        $this->impMember($this->K, $this->Y, $this->memberY);
        $this->yOfficer = $this->player('impPlYO', $this->Y, $this->K);
        $this->officer($this->yOfficer, AUTH_PARK, $this->Y, AUTH_CREATE);
        $this->outsider = $this->player('impPlO', $this->Y, $this->K);
        $this->admin = $this->player('impPlA', $this->Y, $this->K);
        $this->officer($this->admin, AUTH_ADMIN, 0, AUTH_ADMIN);
        $this->impEnable($this->K);
        $this->impEnable($this->K2);
        $this->prevAccessActor = Ork3::$Lib->impaccess->actor();
        $this->prevPressActor = Ork3::$Lib->imppress->actor();
    }

    protected function tearDown(): void
    {
        ImpSuite::setProviders(null);
        foreach ($this->sweepFiles as $f) {
            @unlink($f);
        }
        if (isset($this->pdo)) {
            Ork3::$Lib->impaccess->setActor($this->prevAccessActor);
            Ork3::$Lib->imppress->setActor($this->prevPressActor);
            $m = implode(',', array_map('intval', $this->fx['mundane'] ?: [-1]));
            $pk = implode(',', array_map('intval', $this->fx['park'] ?: [-1]));
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "danger_audit WHERE method_call LIKE 'Imp::%' AND (by_whom_id IN ({$m}) OR entity_id IN ({$pk}))");
        }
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

    private function releaseIn(string $date = ''): array
    {
        return [
            'Summary' => 'Spring War comes to town.',
            'Body' => ['headline' => 'Spring War comes to town', 'date' => $date !== '' ? $date : $this->today(), 'body' => 'It happens in May.', 'city' => 'Austin'],
        ];
    }

    /** The site's local date: ImpPress's clock()['today'] is PHP-local, not the DB's (UTC) CURDATE(). */
    private function today(): string
    {
        return date('Y-m-d');
    }

    private function daysFromToday(int $n): string
    {
        return date('Y-m-d', strtotime(($n < 0 ? '' : '+') . $n . ' days'));
    }

    private function auditCount(string $action, int $itemId): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'danger_audit WHERE method_call = ? AND entity_id = ?');
        $st->execute(['Imp::' . $action, $itemId]);
        return (int) $st->fetchColumn();
    }

    private function upload(int $uid, string $audience = 'team'): int
    {
        $r = $this->pressAs($uid)->createFile($this->K, 0, ['Title' => 'Park list', 'Summary' => 'Where we play.', 'Audience' => $audience, 'Attest' => true], $this->pressPdf(), 'kit.pdf');
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        return (int) $r['ItemId'];
    }

    // -----------------------------------------------------------------------
    // Lifecycle
    // -----------------------------------------------------------------------

    public function testOnlyManagersPublishAtPublicOrChangeAPublicItem(): void
    {
        $id = $this->pressAs($this->memberK)->saveText($this->K, 0, 0, 'release', $this->releaseIn())['ItemId'];
        $r = $this->pressAs($this->memberK)->publish($id, 'players');
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertSame('live', $r['Item']['State']);
        $this->assertSame(3, $this->pressAs($this->memberK)->publish($id, 'public')['Status']);
        $this->assertSame(0, $this->pressAs($this->kOfficer)->publish($id, 'public')['Status']);
        $this->assertSame(3, $this->pressAs($this->memberK)->unpublish($id)['Status']);
        $this->assertSame(3, $this->pressAs($this->memberK)->archive($id)['Status']);
        $this->assertSame(3, $this->pressAs($this->memberK)->delete($id)['Status']);
        $this->assertSame(3, $this->pressAs($this->memberK)->markReviewed($id)['Status']);
        $this->assertSame(3, $this->pressAs($this->outsider)->publish($id, 'team')['Status']);
        $this->assertSame(1, $this->pressAs($this->kOfficer)->publish($id, 'everyone')['Status']);
        $this->assertSame(2, $this->auditCount('pressPublish', $id));

        $this->assertSame(0, $this->pressAs($this->kOfficer)->unpublish($id)['Status']);
        $row = $this->itemRow($id);
        $this->assertSame('draft', $row['status']);
        $this->assertSame(json_decode($row['body'], true), json_decode($row['draft_body'], true), 'Unpublishing a text item with no draft keeps its words as the draft.');
        $this->assertSame(1, $this->auditCount('pressUnpublish', $id));
        // No longer a Public item: a member may change it again.
        $this->assertSame(0, $this->pressAs($this->memberK)->publish($id, 'team')['Status']);
    }

    public function testADraftOnALivePublicItemDoesNotChangeTheLiveBody(): void
    {
        $press = $this->pressAs($this->kOfficer);
        $id = $press->saveText($this->K, 0, 0, 'statement', ['Title' => 'On the move', 'Summary' => 'Our statement.', 'Body' => ['body' => 'First words.']])['ItemId'];
        $this->assertSame(0, $press->publish($id, 'public')['Status']);
        $row = $this->itemRow($id);
        $this->assertSame(['body' => 'First words.'], json_decode($row['body'], true));
        $this->assertSame('', $row['draft_body']);
        $this->assertSame(0, (int) $row['public_requested']);

        $this->assertSame(3, $this->pressAs($this->memberK)->saveText($this->K, 0, $id, 'statement', ['Title' => 'x', 'Summary' => 'y', 'Body' => ['body' => 'Sneaky.']])['Status']);
        $this->assertSame(0, $press->saveText($this->K, 0, $id, 'statement', ['Title' => 'On the move, again', 'Summary' => 'Updated.', 'Body' => ['body' => 'Second words.']])['Status']);
        $row = $this->itemRow($id);
        $this->assertSame(['body' => 'First words.'], json_decode($row['body'], true));
        $this->assertSame(['On the move', 'Our statement.'], [$row['title'], $row['summary']]);

        $item = $press->publish($id, 'public')['Item'];
        $row = $this->itemRow($id);
        $this->assertSame(['body' => 'Second words.'], json_decode($row['body'], true), 'Publishing swaps the draft in.');
        $this->assertSame('', $row['draft_body']);
        $this->assertSame(['On the move, again', 'Updated.'], [$row['title'], $row['summary']], 'The draft title and summary go live with it.');
        $this->assertFalse($item['HasDraft']);
    }

    public function testAStatementBeyondTeamNeedsAManager(): void
    {
        $id = $this->pressAs($this->memberK)->saveText($this->K, 0, 0, 'statement', ['Title' => 'On the move', 'Summary' => 's', 'Body' => ['body' => 'Words.']])['ItemId'];
        $this->assertSame(3, $this->pressAs($this->memberK)->publish($id, 'players')['Status']);
        $this->assertSame(0, $this->pressAs($this->memberK)->publish($id, 'team')['Status']);
        $this->assertSame(0, $this->pressAs($this->kOfficer)->publish($id, 'players')['Status']);
    }

    public function testPublishValidationReturnsTheFirstProblem(): void
    {
        // A release draft whose stored words no longer pass (written straight into the row).
        $id = $this->pressItem($this->K, 0, ['type' => 'release', 'title' => 'Headline', 'summary' => 'S', 'status' => 'draft', 'draft_body' => json_encode(['headline' => 'Headline', 'date' => '', 'body' => ''])]);
        $r = $this->pressAs($this->kOfficer)->publish($id, 'team');
        $this->assertSame(1, $r['Status']);
        $this->assertNotSame('', $r['Error']);
        // A document with no version.
        $doc = $this->pressItem($this->K, 0, ['type' => 'document', 'title' => 'Doc', 'summary' => 'S', 'status' => 'draft']);
        $this->assertSame(1, $this->pressAs($this->kOfficer)->publish($doc, 'team')['Status']);
        // No summary.
        $bare = $this->pressItem($this->K, 0, ['type' => 'statement', 'title' => 'T', 'summary' => '', 'status' => 'draft', 'draft_body' => json_encode(['body' => 'x'])]);
        $this->assertSame('Add a one-line description.', $this->pressAs($this->kOfficer)->publish($bare, 'team')['Error']);
    }

    public function testAPublicPhotoNeedsPressUse(): void
    {
        $photo = $this->pressPhoto($this->K, 0, $this->memberK);
        $id = $this->pressAs($this->kOfficer)->addPhoto($this->K, 0, $photo, 'Shield wall at Spring War.', 'team')['ItemId'];
        $r = $this->pressAs($this->kOfficer)->publish($id, 'public');
        $this->assertSame(1, $r['Status']);
        $this->assertSame('No press use consent. Ask the uploader.', $r['Error']);

        $consent = new ImpPressConsent();
        $consent->setActor($this->memberK);
        $consent->set($photo, true);
        $r = $this->pressAs($this->kOfficer)->publish($id, 'public');
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertSame(['public', 'live', ''], [$r['Item']['Audience'], $r['Item']['State'], $r['Item']['Block']]);
        $this->assertSame(3, $this->pressAs($this->memberK)->publish($id, 'team')['Status'], 'A Public photo is a manager change.');
    }

    public function testDefaults(): void
    {
        $press = $this->pressAs($this->kOfficer);
        $fs = $press->saveText($this->K, 0, 0, 'factsheet', ['Summary' => 'One page.', 'Body' => ['body' => 'Facts.']])['ItemId'];
        $this->assertSame(0, $press->publish($fs, 'players')['Status']);
        $row = $this->itemRow($fs);
        $this->assertSame($this->daysFromToday(ImpPress::REVIEW_DAYS), $row['review_by']);
        $this->assertNull($row['show_until']);
        $this->assertSame($this->kOfficer, (int) $row['published_by']);
        $this->assertNotNull($row['reviewed_at']);

        $rel = $press->saveText($this->K, 0, 0, 'release', $this->releaseIn())['ItemId'];
        $this->assertSame(0, $press->publish($rel, 'public')['Status']);
        $row = $this->itemRow($rel);
        $this->assertNull($row['show_until'], 'A release stays up until someone says otherwise.');
        $this->assertNull($row['review_by']);

        // A date already set is kept.
        $kept = $press->saveText($this->K, 0, 0, 'release', $this->releaseIn() + ['ShowUntil' => $this->daysFromToday(5)])['ItemId'];
        $press->publish($kept, 'team');
        $this->assertSame($this->daysFromToday(5), $this->itemRow($kept)['show_until']);

        // A release dated last year does not expire the moment it is published.
        $old = $press->saveText($this->K, 0, 0, 'release', $this->releaseIn($this->daysFromToday(-400)))['ItemId'];
        $this->assertSame('live', $press->publish($old, 'team')['Item']['State']);
    }

    public function testClearingShowUntilKeepsALivePublicItemLive(): void
    {
        $press = $this->pressAs($this->kOfficer);
        $id = $press->saveText($this->K, 0, 0, 'release', $this->releaseIn())['ItemId'];
        $this->assertSame(0, $press->publish($id, 'public')['Status']);
        $this->assertSame(0, $press->setMeta($id, ['ShowUntil' => $this->daysFromToday(3)])['Status']);
        $this->assertSame(0, $press->setMeta($id, ['ShowUntil' => ''])['Status']);
        $this->assertSame(1, (int) $this->scalar('SELECT show_until IS NULL FROM ' . DB_PREFIX . 'imp_press_item WHERE imp_press_item_id = ' . $id));
        $this->assertSame('live', $press->get($id, $this->K, 0)['State']);
    }

    public function testADraftKeepsTheAudienceItsRoleMayChoose(): void
    {
        $officer = $this->pressAs($this->kOfficer);
        $id = $officer->saveText($this->K, 0, 0, 'release', $this->releaseIn() + ['Audience' => 'public'])['ItemId'];
        $this->assertSame(['public', 'draft', null], [$this->itemRow($id)['audience'], $this->itemRow($id)['status'], $this->itemRow($id)['first_public_at']]);
        $this->assertNull((new ImpPressPublic())->item(0, $id), 'A draft is private whatever its audience says.');
        $this->assertNull((new ImpPressPublic())->withdrawn($id));

        // A member edits the words but can't replace the officer's choice, nor set Public themselves.
        $member = $this->pressAs($this->memberK);
        $this->assertSame(0, $member->saveText($this->K, 0, $id, 'release', $this->releaseIn() + ['Audience' => 'team'])['Status']);
        $this->assertSame('public', $this->itemRow($id)['audience']);
        $theirs = $member->saveText($this->K, 0, 0, 'release', $this->releaseIn() + ['Audience' => 'public'])['ItemId'];
        $this->assertSame('team', $this->itemRow($theirs)['audience']);
        $member->saveText($this->K, 0, $theirs, 'release', $this->releaseIn() + ['Audience' => 'players']);
        $this->assertSame('players', $this->itemRow($theirs)['audience']);
        $statement = $member->saveText($this->K, 0, 0, 'statement', ['Title' => 'S', 'Summary' => 'x', 'Body' => ['body' => 'x'], 'Audience' => 'players'])['ItemId'];
        $this->assertSame('team', $this->itemRow($statement)['audience']);

        // Saving changes to a published item never moves it to another audience.
        $this->assertSame(0, $officer->publish($id, 'public')['Status']);
        $officer->saveText($this->K, 0, $id, 'release', $this->releaseIn() + ['Audience' => 'team']);
        $this->assertSame('public', $this->itemRow($id)['audience']);
    }

    public function testAMemberArchivesAndDeletesOnlyTheirOwn(): void
    {
        $member = $this->pressAs($this->memberK);
        $theirs = $this->pressAs($this->kOfficer)->saveText($this->K, 0, 0, 'release', $this->releaseIn())['ItemId'];
        $this->assertFalse($member->get($theirs, $this->K, 0)['Can']['Remove']);
        $this->assertSame(3, $member->delete($theirs)['Status']);
        $this->assertSame(3, $member->archive($theirs)['Status']);
        $this->assertSame('draft', $this->itemRow($theirs)['status']);

        $own = $member->saveText($this->K, 0, 0, 'release', $this->releaseIn())['ItemId'];
        $this->assertTrue($member->get($own, $this->K, 0)['Can']['Remove']);
        $this->assertSame(0, $member->archive($own)['Status']);
        $this->assertSame(0, $member->delete($own)['Status']);
        $this->assertSame(0, $this->pressAs($this->kOfficer)->delete($theirs)['Status'], 'An officer may delete anything.');
    }

    public function testOnlySomethingOncePublicSaysItWasWithdrawn(): void
    {
        $press = $this->pressAs($this->kOfficer);
        $pub = new ImpPressPublic();
        $id = $press->saveText($this->K, 0, 0, 'release', $this->releaseIn())['ItemId'];
        $press->publish($id, 'team');
        $press->unpublish($id);
        $this->assertNull($pub->withdrawn($id), 'Only the team ever saw it.');

        // Scheduled, then taken down before its time: the public never saw it.
        $press->publish($id, 'public', gmdate('Y-m-d H:i', time() + 86400), 'UTC');
        $this->assertNotNull($this->itemRow($id)['first_public_at']);
        $this->assertNull($pub->withdrawn($id));
        $press->unpublish($id);
        $this->assertNull($this->itemRow($id)['first_public_at']);

        $press->publish($id, 'public');
        $press->setMeta($id, ['ShowUntil' => $this->daysFromToday(3)]);
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'imp_press_item SET show_until = ?, first_public_at = ? WHERE imp_press_item_id = ?')
            ->execute([$this->daysFromToday(-1), $this->daysFromToday(-9) . ' 12:00:00', $id]);
        $this->assertNull($pub->item(0, $id));
        $gone = $pub->withdrawn($id);
        $this->assertSame(['Type', 'Scope', 'KitUrl'], array_keys($gone), 'Nothing about the item itself.');
        $this->assertSame('release', $gone['Type']);
        $press->delete($id);
        $this->assertNotNull($pub->withdrawn($id), 'Deleting it is withdrawing it.');
        $this->assertNull($pub->withdrawn(999999999));
    }

    public function testRequestArchiveRestoreAndMarkReviewed(): void
    {
        $id = $this->upload($this->memberK);
        $this->assertSame(0, $this->pressAs($this->memberK)->requestPublic($id)['Status']);
        $row = $this->itemRow($id);
        $this->assertSame([1, $this->memberK], [(int) $row['public_requested'], (int) $row['requested_by']]);
        $this->assertNotNull($row['requested_at']);
        $this->assertSame(1, $this->auditCount('pressRequestPublic', $id));
        $this->assertSame(3, $this->pressAs($this->outsider)->requestPublic($id)['Status']);

        $this->assertSame(1, $this->pressAs($this->memberK)->restore($id)['Status'], 'Only an archived item is restored.');
        $this->assertSame(0, $this->pressAs($this->memberK)->archive($id)['Status']);
        $this->assertSame('archived', $this->itemRow($id)['status']);
        $this->assertSame(0, $this->pressAs($this->memberK)->restore($id)['Status']);
        $this->assertSame('draft', $this->itemRow($id)['status']);
        $this->assertSame([1, 1], [$this->auditCount('pressArchive', $id), $this->auditCount('pressRestore', $id)]);

        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'imp_press_item SET review_by = ? WHERE imp_press_item_id = ?')->execute([$this->daysFromToday(-2), $id]);
        $this->assertTrue($this->pressAs($this->memberK)->get($id, $this->K, 0)['ReviewDue']);
        $this->assertSame(0, $this->pressAs($this->memberK)->markReviewed($id)['Status']);
        $row = $this->itemRow($id);
        $this->assertSame([$this->daysFromToday(ImpPress::REVIEW_DAYS), $this->memberK], [$row['review_by'], (int) $row['reviewed_by']]);
        $this->assertFalse($this->pressAs($this->memberK)->get($id, $this->K, 0)['ReviewDue']);
        $this->assertSame(1, $this->auditCount('pressReviewed', $id));

        // A member's own publish to a smaller audience leaves it waiting.
        $this->assertSame(0, $this->pressAs($this->memberK)->publish($id, 'team')['Status']);
        $this->assertSame(1, (int) $this->itemRow($id)['public_requested']);

        // Making it public clears the request.
        $this->assertSame(0, $this->pressAs($this->kOfficer)->publish($id, 'public')['Status']);
        $this->assertSame(0, (int) $this->itemRow($id)['public_requested']);
        $this->assertSame(1, $this->pressAs($this->kOfficer)->requestPublic($id)['Status'], 'Already public.');
    }

    public function testDeleteRemovesEveryVersionFile(): void
    {
        $id = $this->upload($this->memberK);
        $this->assertSame(0, $this->pressAs($this->memberK)->addVersion($id, 'New park day time', true, $this->pressPdf(), 'v2.pdf')['Status']);
        $media = new ImpPressMedia();
        $keys = $this->pdo->query('SELECT file_key FROM ' . DB_PREFIX . "imp_press_version WHERE imp_press_item_id = {$id}")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertCount(2, $keys);
        foreach ($keys as $key) {
            $this->assertNotNull($media->path((string) $key, 'pdf'));
        }

        $this->assertSame(3, $this->pressAs($this->outsider)->delete($id)['Status']);
        $this->assertSame(0, $this->pressAs($this->memberK)->delete($id)['Status']);
        foreach ($keys as $key) {
            $this->assertNull($media->path((string) $key, 'pdf'), 'file gone');
        }
        $this->assertSame('deleted', $this->itemRow($id)['status']);
        $this->assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM ' . DB_PREFIX . "imp_press_version WHERE imp_press_item_id = {$id} AND deleted_at IS NULL"));
        $this->assertNull($this->pressAs($this->memberK)->get($id, $this->K, 0));
        $this->assertSame(1, $this->auditCount('pressDelete', $id));
        $this->assertSame(1, $this->pressAs($this->memberK)->delete($id)['Status'], 'Already gone.');

        // A photo item just flips its status; the library photo is untouched.
        $photo = $this->pressPhoto($this->K, 0, $this->memberK);
        $pid = $this->pressAs($this->memberK)->addPhoto($this->K, 0, $photo, 'A caption.', 'team')['ItemId'];
        $this->assertSame(0, $this->pressAs($this->memberK)->delete($pid)['Status']);
        $this->assertSame('deleted', $this->itemRow($pid)['status']);
        $this->assertSame('active', (string) $this->scalar('SELECT status FROM ' . DB_PREFIX . "imp_photo WHERE imp_photo_id = {$photo}"));
    }

    // -----------------------------------------------------------------------
    // Attention and the shell providers
    // -----------------------------------------------------------------------

    public function testAttentionCountsForMemberAndManager(): void
    {
        $this->upload($this->memberK, 'public');                           // awaiting publish
        $due = $this->upload($this->memberK);
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'imp_press_item SET review_by = ? WHERE imp_press_item_id = ?')->execute([$this->daysFromToday(-1), $due]);
        $photo = $this->pressPhoto($this->K, 0, $this->memberK);
        $this->pressAs($this->kOfficer)->addPhoto($this->K, 0, $photo, 'A caption.', 'team');
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "imp_photo SET status = 'hidden' WHERE imp_photo_id = {$photo}");   // blocked
        $arch = $this->upload($this->memberK);
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . "imp_press_item SET review_by = ?, status = 'archived' WHERE imp_press_item_id = ?")->execute([$this->daysFromToday(-1), $arch]);

        $m = $this->pressAs($this->memberK)->attention($this->K, 0);
        $this->assertSame(['Awaiting', 'ReviewDue', 'Blocked', 'ContactStale', 'Total'], array_keys($m));
        $this->assertSame([0, 1, 1, false, 2], array_values($m));
        $o = $this->pressAs($this->kOfficer)->attention($this->K, 0);
        $this->assertSame([1, 1, 1, false, 3], array_values($o));
        $this->assertSame([0, 0, 0, false, 0], array_values($this->pressAs($this->outsider)->attention($this->K, 0)));

        // A stale media contact counts once.
        $this->pressKitRow($this->K, 0, ['contact_name' => 'Comms', 'contact_email' => 'press@example.org', 'contact_confirmed_by' => $this->kOfficer,
            'contact_confirmed_at' => date('Y-m-d H:i:s', strtotime('-200 days'))]);
        $o = $this->pressAs($this->kOfficer)->attention($this->K, 0);
        $this->assertTrue($o['ContactStale']);
        $this->assertSame(4, $o['Total']);
    }

    public function testProviderShapes(): void
    {
        $id = $this->pressAs($this->memberK)->saveText($this->K, 0, 0, 'release', $this->releaseIn())['ItemId'];
        $this->pressAs($this->memberK)->requestPublic($id);
        $this->assertSame(1, $this->pressAs($this->kOfficer)->suitePendingCount($this->K, 0));
        $this->assertSame(0, $this->pressAs($this->memberK)->suitePendingCount($this->K, 0));
        $this->assertSame([], $this->pressAs($this->memberK)->suitePendingItems($this->K, 0, 20));
        $row = $this->pressAs($this->kOfficer)->suitePendingItems($this->K, 0, 20)[0];
        $this->assertSame(['Id', 'What', 'Who', 'Since', 'Urgent', 'UrgentLabel', 'Route'], array_keys($row));
        $this->assertSame('ImpPress/edit/k' . $this->K . '&item=' . $id, $row['Route']);
        $this->assertSame('Make public: “Spring War comes to town”', $row['What']);
        $this->assertSame([$id, false, ''], [$row['Id'], $row['Urgent'], $row['UrgentLabel']]);
        $this->assertNotSame('', $row['Since']);
        $this->assertSame((string) $this->scalar('SELECT persona FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ' . $this->memberK), $row['Who']);

        $aw = $this->pressAs($this->kOfficer)->awaiting($this->K, 0);
        $this->assertSame(['ItemId', 'Type', 'Title', 'By', 'Since', 'Url'], array_keys($aw[0]));
        $this->assertSame(1, $this->pressAs($this->kOfficer)->awaitingCount($this->K, 0));
        $this->assertSame([], $this->pressAs($this->memberK)->awaiting($this->K, 0));

        // An ORK admin is a manager everywhere; the park's officer does not manage the kingdom's kit.
        $this->assertSame(1, $this->pressAs($this->admin)->suitePendingCount($this->K, 0));
        $this->assertSame(0, $this->pressAs($this->yOfficer)->suitePendingCount($this->K, 0));

        $this->assertSame((new ImpPressKit())->profileLinks($this->K, 0, $this->memberK), $this->pressAs($this->memberK)->suiteProfileLinks($this->K, 0, $this->memberK));
    }

    public function testCalendarEntriesAndPickerAndItemRef(): void
    {
        $press = $this->pressAs($this->kOfficer);
        $pub = $this->upload($this->kOfficer, 'public');
        $players = $this->upload($this->kOfficer, 'players');
        $team = $this->upload($this->kOfficer, 'team');
        $draft = $press->saveText($this->K, 0, 0, 'statement', ['Title' => 'Draft', 'Summary' => 's', 'Body' => ['body' => 'x']])['ItemId'];
        $press->setMeta($pub, ['ReviewBy' => $this->daysFromToday(10)]);
        $press->setMeta($players, ['ShowUntil' => $this->daysFromToday(12)]);
        $press->setMeta($team, ['ReviewBy' => $this->daysFromToday(60)]);   // out of range

        $from = $this->today();
        $to = $this->daysFromToday(30);
        $e = $this->pressAs($this->memberK)->suiteCalendarEntries($this->K, 0, $from, $to);
        $this->assertCount(2, $e);
        $byKind = array_column($e, null, 'Kind');
        $this->assertSame(['Date', 'Time', 'Title', 'Route', 'Icon', 'Kind'], array_keys($byKind['review']));
        $this->assertSame([$this->daysFromToday(10), '', 'ImpPress/edit/k' . $this->K . '&item=' . $pub], [$byKind['review']['Date'], $byKind['review']['Time'], $byKind['review']['Route']]);
        $this->assertSame($this->daysFromToday(12), $byKind['show_until']['Date']);
        $this->assertStringStartsWith('fa-', $byKind['review']['Icon']);
        $this->assertSame([], $this->pressAs($this->outsider)->suiteCalendarEntries($this->K, 0, $from, $to));
        $this->assertSame([], $this->pressAs($this->memberK)->suiteCalendarEntries($this->K, 0, 'nope', $to));

        $picker = $this->pressAs($this->memberK)->pickerItems($this->K, 0);
        $ids = array_column($picker, 'Id');
        sort($ids);
        $expect = [$pub, $players, $team];
        sort($expect);
        $this->assertSame($expect, $ids, 'Live items only; the draft is not offered.');
        $this->assertNotContains($draft, $ids);
        $this->assertSame(['Id', 'Title', 'Kind', 'Audience', 'PublicUrl'], array_keys($picker[0]));
        $rows = array_column($picker, null, 'Id');
        $this->assertStringStartsWith(ImpSuite::publicBase(), $rows[$pub]['PublicUrl']);
        $this->assertStringEndsWith('ImpPress/file/' . $pub, $rows[$pub]['PublicUrl']);
        $this->assertSame(['', ''], [$rows[$players]['PublicUrl'], $rows[$team]['PublicUrl']]);
        $this->assertSame(['public', 'players', 'document'], [$rows[$pub]['Audience'], $rows[$players]['Audience'], $rows[$pub]['Kind']]);
        $this->assertSame([], $this->pressAs($this->outsider)->pickerItems($this->K, 0));

        $ref = $this->pressAs($this->memberK)->itemRef($pub);
        $this->assertSame(['Id', 'Title', 'Kind', 'Audience', 'Available', 'PublicUrl'], array_keys($ref));
        $this->assertTrue($ref['Available']);
        $this->assertSame($rows[$pub]['PublicUrl'], $ref['PublicUrl']);
        $this->assertSame('', $this->pressAs($this->memberK)->itemRef($players)['PublicUrl']);
        $this->assertSame(0, $press->delete($pub)['Status']);
        $ref = $this->pressAs($this->memberK)->itemRef($pub);
        $this->assertFalse($ref['Available']);
        $this->assertSame('', $ref['PublicUrl']);
        $this->assertNull($this->pressAs($this->outsider)->itemRef($players));
        $this->assertNull($this->pressAs($this->memberK)->itemRef(0));
    }

    public function testKitRowsFollowAParkThroughTheSharedHook(): void
    {
        $a = $this->pressAs($this->memberY)->createFile($this->K, $this->Y, ['Title' => 'Park day', 'Summary' => 'When.', 'Audience' => 'team', 'Attest' => true], $this->pressPdf(), 'a.pdf')['ItemId'];
        $this->pressKitRow($this->K, $this->Y);
        $kingdomItem = $this->upload($this->kOfficer);
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'imp_press_hide (kingdom_id, park_id, imp_press_item_id, hidden_by, hidden_at) VALUES (?, ?, ?, ?, NOW())')
            ->execute([$this->K, $this->Y, $kingdomItem, $this->yOfficer]);

        $press = $this->pressAs($this->admin);
        $this->assertSame(3, $press->suiteParkRows($this->Y, $this->K2));
        $this->assertSame(0, $press->suiteParkRows($this->Y, $this->K));
        $this->assertSame(0, $press->suiteParkRows(0, $this->K2));
        $this->assertFalse($press->suiteParkTransferred(0, $this->K2));

        ImpSuite::setProviders(['press' => Ork3::$Lib->imppress, 'print' => null, 'brand' => null, 'planner' => null]);
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "park SET kingdom_id = {$this->K2} WHERE park_id = {$this->Y}");
        Ork3::$Lib->impaccess->setActor($this->admin);
        $r = Ork3::$Lib->impaccess->onParkTransferred($this->Y, $this->K2);
        $this->assertSame(0, $r['Status'], $r['Error']);

        $this->assertSame($this->K2, (int) $this->itemRow($a)['kingdom_id']);
        $this->assertSame($this->K, (int) $this->itemRow($kingdomItem)['kingdom_id'], "The kingdom's own item stays.");
        $this->assertSame($this->K2, (int) $this->scalar('SELECT kingdom_id FROM ' . DB_PREFIX . "imp_press_kit WHERE park_id = {$this->Y}"));
        $this->assertSame($this->K2, (int) $this->scalar('SELECT kingdom_id FROM ' . DB_PREFIX . "imp_press_hide WHERE park_id = {$this->Y}"));
        $this->assertSame(0, $press->suiteParkRows($this->Y, $this->K2));
        $this->assertSame($this->prevPressActor, Ork3::$Lib->imppress->actor(), 'The provider gets its previous actor back.');
    }

    public function testFileSweepDryRunVersusApply(): void
    {
        // fileSweep() is for the CLI or an ORK admin; PHPUnit runs as the CLI, so the gate itself is not exercised here.
        $this->assertSame(1, $this->pressAs($this->admin)->fileSweep(false, 'not-hex')['Status'], 'A prefix is part of a file key.');

        $prefix = bin2hex(random_bytes(6));
        $dir = DIR_IMP . 'press/' . date('Ym') . '/';
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $orphanKey = $prefix . str_repeat('0', 32 - strlen($prefix));
        $orphan = $dir . $orphanKey . '.pdf';
        file_put_contents($orphan, '%PDF-1.4 orphan');
        touch($orphan, time() - 25 * 3600);
        $this->sweepFiles[] = $orphan;
        $freshKey = $prefix . str_repeat('1', 32 - strlen($prefix));
        $fresh = $dir . $freshKey . '.pdf';
        file_put_contents($fresh, '%PDF-1.4 still saving');
        $this->sweepFiles[] = $fresh;

        // A deleted version whose file stayed behind, and a live version whose file is missing.
        $item = $this->pressItem($this->K, 0, ['type' => 'document', 'title' => 'Doc', 'summary' => 's', 'status' => 'live', 'current_version' => 2]);
        $deletedKey = $prefix . str_repeat('2', 32 - strlen($prefix));
        $this->pressVersion($item, ['file_key' => $deletedKey, 'version_no' => 1, 'deleted_at' => date('Y-m-d H:i:s')]);
        $leftover = $dir . $deletedKey . '.pdf';
        file_put_contents($leftover, '%PDF-1.4 old');
        $this->sweepFiles[] = $leftover;
        $missingKey = $prefix . str_repeat('3', 32 - strlen($prefix));
        $this->pressVersion($item, ['file_key' => $missingKey, 'version_no' => 2]);

        $dry = $this->pressAs($this->admin)->fileSweep(false, $prefix);
        $this->assertSame(0, $dry['Status'], (string) $dry['Error']);
        $this->assertFalse($dry['Applied']);
        $this->assertSame([$orphanKey], array_column($dry['Orphans'], 'FileKey'));
        $this->assertSame([$deletedKey], array_column($dry['Removed'], 'FileKey'));
        $this->assertSame([$missingKey], array_column($dry['Missing'], 'FileKey'));
        $this->assertSame([], $dry['Failed']);
        $this->assertFileExists($orphan);
        $this->assertFileExists($leftover);

        $applied = $this->pressAs($this->admin)->fileSweep(true, $prefix);
        $this->assertTrue($applied['Applied']);
        $this->assertFileDoesNotExist($orphan);
        $this->assertFileDoesNotExist($leftover);
        $this->assertFileExists($fresh, 'A file under 24 hours old may be an upload still saving its row.');
        $this->assertSame([], $applied['Failed']);
    }

    public function testTheSweepScriptIsCliOnlyAndUsesThePressSweep(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/bin/imp-press-sweep-files.php');
        $this->assertStringContainsString("'cli' !== PHP_SAPI", $src);
        $this->assertStringContainsString('imppress->fileSweep($apply)', $src);
        $this->assertStringContainsString('--apply', $src);
    }
}

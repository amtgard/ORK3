<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * IMP takedowns: member requests (consent, photographer and minor reasons hide
 * the photo at once), direct removals by managers of any scope that can see
 * the photo, the review queue, decisions, and the requester's own list.
 * Org tree: kingdom K with parks Y and Z. Photos are created for real through
 * ImpPhoto::create(); files are deleted in tearDown.
 */
final class ImpTakedownTest extends TestCase
{
    use ImpOrgFixture;

    private ImpPhoto $photos;

    private ImpTakedown $takedowns;

    private int $k = 0;

    private int $y = 0;

    /** Kingdom officer of K. */
    private int $kOfficer = 0;

    /** Park officer of Y. */
    private int $yOfficer = 0;

    /** Members at [K,0], no officer role. */
    private int $member = 0;

    private int $member2 = 0;

    /** A player with no IMP role anywhere. */
    private int $stranger = 0;

    private string $marker = '';

    /** @var list<string> */
    private array $tmp = [];

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->assertStringNotContainsString('/assets/', DIR_IMP, 'Tests must never write into assets/imp/.');
        $this->photos = new ImpPhoto();
        $this->takedowns = new ImpTakedown();

        $this->k = $this->kingdom('impTdK');
        $this->y = $this->park($this->k, 'impTdY');

        $this->kOfficer = $this->player('impTdKO', $this->y, $this->k);
        $this->officer($this->kOfficer, AUTH_KINGDOM, $this->k, AUTH_CREATE);
        $this->yOfficer = $this->player('impTdYO', $this->y, $this->k);
        $this->officer($this->yOfficer, AUTH_PARK, $this->y, AUTH_CREATE);
        $this->member = $this->player('impTdM', $this->y, $this->k);
        $this->member2 = $this->player('impTdM2', $this->y, $this->k);
        $this->stranger = $this->player('impTdS', $this->y, $this->k);
        $st = $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_member (kingdom_id, park_id, mundane_id, role, granted_by, granted_at) VALUES (?, 0, ?, 'member', 0, NOW())");
        $st->execute([$this->k, $this->member]);
        $st->execute([$this->k, $this->member2]);

        $this->impEnable($this->k);
        $this->marker = substr(md5(random_bytes(8)), 0, 10);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $m = implode(',', array_map('intval', $this->fx['mundane'] ?: [0]));
            $keys = $this->pdo->query('SELECT file_key FROM ' . DB_PREFIX . "imp_photo WHERE uploader_id IN ({$m})")->fetchAll(PDO::FETCH_COLUMN);
            $media = new ImpMedia();
            foreach ($keys as $key) {
                $media->delete((string) $key);
            }
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "danger_audit WHERE method_call LIKE 'Imp::%' AND by_whom_id IN ({$m})");
        }
        foreach ($this->tmp as $f) {
            @unlink($f);
        }
        $this->impCleanup();
        $this->tearDownFixture();
    }

    private function jpeg(): string
    {
        $gd = imagecreatetruecolor(24, 16);
        imagefill($gd, 0, 0, imagecolorallocate($gd, 160, 60, 40));
        $f = tempnam(sys_get_temp_dir(), 'imptd');
        imagejpeg($gd, $f, 85);
        imagedestroy($gd);
        $this->tmp[] = $f;
        return $f;
    }

    /** A photo owned by kingdom K. */
    private function photo(): int
    {
        return $this->photoAt($this->k, 0, $this->kOfficer);
    }

    /** A photo owned by scope [k,p], uploaded by $uploader (who needs a role there). */
    private function photoAt(int $k, int $p, int $uploader): int
    {
        $this->photos->setActor($uploader);
        $r = $this->photos->create($k, $p, [
            'Title' => 'Takedown ' . $this->marker,
            'Description' => '',
            'CreditRequired' => false,
            'PhotographerIsUploader' => false,
            'PhotographerCredit' => 'Lens of ' . $this->marker,
            'Attest' => ['permission' => true, 'consent' => true, 'no_minors' => true, 'release' => true],
            'Tags' => [],
        ], $this->jpeg(), 'image/jpeg');
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        return (int) $r['PhotoId'];
    }

    private function request(int $actor, int $photoId, string $reason, string $details = ''): array
    {
        $this->takedowns->setActor($actor);
        return $this->takedowns->request($photoId, $reason, $details);
    }

    private function requestOk(int $actor, int $photoId, string $reason, string $details = ''): int
    {
        $r = $this->request($actor, $photoId, $reason, $details);
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        $this->assertGreaterThan(0, $r['TakedownId']);
        return (int) $r['TakedownId'];
    }

    private function decide(int $actor, int $takedownId, string $outcome, string $note = ''): array
    {
        $this->takedowns->setActor($actor);
        return $this->takedowns->decide($takedownId, $outcome, $note);
    }

    private function photoStatus(int $photoId): string
    {
        return (string) $this->scalar('SELECT status FROM ' . DB_PREFIX . 'imp_photo WHERE imp_photo_id = ' . $photoId);
    }

    private function takedownStatus(int $takedownId): string
    {
        return (string) $this->scalar('SELECT status FROM ' . DB_PREFIX . 'imp_takedown WHERE imp_takedown_id = ' . $takedownId);
    }

    private function fileKey(int $photoId): string
    {
        return (string) $this->scalar('SELECT file_key FROM ' . DB_PREFIX . 'imp_photo WHERE imp_photo_id = ' . $photoId);
    }

    public function test_minor_request_hides_immediately(): void
    {
        $id = $this->photo();

        $bad = $this->request($this->member, $id, 'spam');
        $this->assertSame([1, 'Choose a reason.'], [$bad['Status'], $bad['Error']]);
        $vague = $this->request($this->member, $id, 'other', '   ');
        $this->assertSame([1, "Tell the reviewers what's wrong."], [$vague['Status'], $vague['Error']]);
        $this->assertSame('active', $this->photoStatus($id));

        $t = $this->requestOk($this->member, $id, 'minor', 'The kid on the left is about 12.');
        $this->assertSame('hidden', $this->photoStatus($id));
        $this->assertFalse($this->photos->isVisible($id, $this->k, 0));
        $this->assertTrue($this->photos->isVisible($id, $this->k, 0, true));
        $row = $this->pdo->query('SELECT kind, reason, details, filed_by, status FROM ' . DB_PREFIX . "imp_takedown WHERE imp_takedown_id = {$t}")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(
            ['kind' => 'request', 'reason' => 'minor', 'details' => 'The kid on the left is about 12.', 'filed_by' => (string) $this->member, 'status' => 'open'],
            array_map('strval', $row)
        );
        $this->assertSame(1, (int) $this->scalar(
            'SELECT COUNT(*) FROM ' . DB_PREFIX . "danger_audit WHERE method_call = 'Imp::takedownRequest' AND entity_id = {$t}"
        ));

        // A second hide reason from another member keeps it hidden.
        $this->requestOk($this->member2, $id, 'no_consent');
        $this->assertSame('hidden', $this->photoStatus($id));
    }

    public function test_inappropriate_request_leaves_visible(): void
    {
        $id = $this->photo();
        $this->assertSame(3, $this->request($this->stranger, $id, 'inappropriate')['Status'], 'no role at any scope that sees the photo');

        $t = $this->requestOk($this->member, $id, 'inappropriate');
        $this->assertSame('active', $this->photoStatus($id));
        $this->assertTrue($this->photos->isVisible($id, $this->k, 0));
        $this->assertSame('open', $this->takedownStatus($t));
        $dup = $this->request($this->member, $id, 'inappropriate');
        $this->assertSame([1, "You've already reported this photo for that reason."], [$dup['Status'], $dup['Error']]);
        $this->assertSame('active', $this->photoStatus($id), 'a refused report changes nothing');

        // The same filer may escalate with a hide reason; the photo is hidden at once.
        $esc = $this->requestOk($this->member, $id, 'minor');
        $this->assertNotSame($t, $esc);
        $this->assertSame('minor', (string) $this->scalar('SELECT reason FROM ' . DB_PREFIX . 'imp_takedown WHERE imp_takedown_id = ' . $esc));
        $this->assertSame('hidden', $this->photoStatus($id));
        $this->assertSame('open', $this->takedownStatus($t));
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "imp_photo SET status = 'active' WHERE imp_photo_id = {$id}");

        $this->requestOk($this->member2, $id, 'other', 'Wrong event in the title.');
        $this->assertSame('active', $this->photoStatus($id));
    }

    public function test_direct_takedown_by_downstream_manager(): void
    {
        $id = $this->photo();
        $key = $this->fileKey($id);
        $media = new ImpMedia();
        $this->assertNotNull($media->path($key, 'master'));
        $open = $this->requestOk($this->member, $id, 'inappropriate');

        // The park Y officer manages no placement of this K-owned photo, but sees it from Y.
        $this->takedowns->setActor($this->yOfficer);
        $r = $this->takedowns->direct($id, 'no_consent', 'Subject asked us in person.');
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        $direct = (int) $r['TakedownId'];
        $this->assertGreaterThan(0, $direct);

        $this->assertSame('removed', $this->photoStatus($id), 'the photo row is kept');
        $this->assertSame($key, $this->fileKey($id));
        foreach (['master', 'display', 'thumb'] as $size) {
            $this->assertNull($media->path($key, $size), "{$size} file is gone");
        }
        $row = $this->pdo->query('SELECT kind, status, decided_by, decision_note FROM ' . DB_PREFIX . "imp_takedown WHERE imp_takedown_id = {$direct}")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(
            ['kind' => 'direct', 'status' => 'removed', 'decided_by' => (string) $this->yOfficer, 'decision_note' => 'Subject asked us in person.'],
            array_map('strval', $row)
        );
        $this->assertSame('removed', $this->takedownStatus($open), 'open requests close as removed');
        $this->assertFalse($this->photos->isVisible($id, $this->k, $this->y, true));
        $this->assertSame(1, (int) $this->scalar(
            'SELECT COUNT(*) FROM ' . DB_PREFIX . "danger_audit WHERE method_call = 'Imp::takedownDirect' AND entity_id = {$direct}"
        ));

        $again = $this->takedowns->direct($id, 'no_consent', '');
        $this->assertNotSame(0, $again['Status'], 'a removed photo cannot be removed twice');
    }

    public function test_member_cannot_direct(): void
    {
        $id = $this->photo();
        $this->takedowns->setActor($this->member);
        $this->assertSame(3, $this->takedowns->direct($id, 'minor', '')['Status']);
        $this->assertSame('active', $this->photoStatus($id));
        $this->assertNotNull((new ImpMedia())->path($this->fileKey($id), 'master'));

        $t = $this->requestOk($this->member, $id, 'inappropriate');
        $this->assertSame(3, $this->decide($this->member, $t, 'remove')['Status']);
        $this->assertSame(3, $this->decide($this->yOfficer, $t, 'remove')['Status'], 'decide is for placement managers');
        $this->takedowns->setActor($this->member);
        $this->assertSame(3, $this->takedowns->queue($this->k, 0)['Status']);
        $this->assertSame('open', $this->takedownStatus($t));
    }

    public function test_reinstate_blocked_while_other_hide_request_open(): void
    {
        $id = $this->photo();
        $a = $this->requestOk($this->member, $id, 'no_consent');
        $b = $this->requestOk($this->member2, $id, 'photographer');

        $bad = $this->decide($this->kOfficer, $a, 'ignore');
        $this->assertSame(1, $bad['Status']);

        // Reinstating A closes A, but B still holds the photo hidden.
        $r = $this->decide($this->kOfficer, $a, 'reinstate', 'Looks fine.');
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertSame(['reinstated', 'hidden'], [$r['TakedownStatus'], $r['PhotoStatus']]);
        $this->assertSame('reinstated', $this->takedownStatus($a));
        $this->assertSame('hidden', $this->photoStatus($id));
        $this->assertSame('open', $this->takedownStatus($b));

        // Reinstating the last open hide report shows the photo again.
        $r = $this->decide($this->kOfficer, $b, 'reinstate', 'Photographer agreed.');
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertSame('active', $r['PhotoStatus']);
        $this->assertSame('reinstated', $this->takedownStatus($b));
        $this->assertSame('active', $this->photoStatus($id));

        // An open report that doesn't hide the photo does not block reinstatement.
        $id2 = $this->photo();
        $c = $this->requestOk($this->member, $id2, 'minor');
        $d = $this->requestOk($this->member2, $id2, 'inappropriate');
        $this->assertSame(0, $this->decide($this->kOfficer, $c, 'reinstate', 'Everyone is an adult.')['Status']);
        $this->assertSame('active', $this->photoStatus($id2));
        $this->assertSame('reinstated', $this->takedownStatus($c));
        $this->assertSame('open', $this->takedownStatus($d));

        $again = $this->decide($this->kOfficer, $c, 'remove');
        $this->assertSame([1, 'This report was already decided.'], [$again['Status'], $again['Error']]);
    }

    public function test_requester_sees_outcome(): void
    {
        $id = $this->photo();
        $id2 = $this->photo();
        $t = $this->requestOk($this->member, $id, 'minor', 'Looks under 18.');
        $t2 = $this->requestOk($this->member, $id2, 'no_consent');

        $this->takedowns->setActor($this->kOfficer);
        $q = $this->takedowns->queue($this->k, 0);
        $this->assertSame(0, $q['Status']);
        $this->assertSame([$t, $t2], array_column($q['Takedowns'], 'TakedownId'));
        $row = $q['Takedowns'][0];
        $this->assertSame($id, $row['PhotoId']);
        $this->assertSame('Takedown ' . $this->marker, $row['Title']);
        $this->assertStringEndsWith('Imp/file/' . $id . '.thumb', $row['ThumbUrl']);
        $this->assertSame('minor', $row['Reason']);
        $this->assertSame('Looks under 18.', $row['Details']);
        $this->assertSame('T11SHARE impTdM', $row['FiledBy']);
        $this->assertNotSame('', $row['FiledAt']);
        $this->assertSame('hidden', $row['PhotoStatus']);

        $this->takedowns->setActor($this->yOfficer);
        $this->assertSame([], $this->takedowns->queue($this->k, $this->y)['Takedowns'], 'no photo is placed at park Y');

        $this->assertSame(0, $this->decide($this->kOfficer, $t, 'reinstate', 'Checked ID; all adults.')['Status']);
        $this->assertSame('active', $this->photoStatus($id));
        $key2 = $this->fileKey($id2);
        $this->assertSame(0, $this->decide($this->kOfficer, $t2, 'remove', 'Agreed.')['Status']);
        $this->assertSame('removed', $this->photoStatus($id2));
        $this->assertNull((new ImpMedia())->path($key2, 'master'));
        $this->assertSame(2, (int) $this->scalar(
            'SELECT COUNT(*) FROM ' . DB_PREFIX . "danger_audit WHERE method_call = 'Imp::takedownDecide' AND entity_id IN ({$t}, {$t2})"
        ));

        $this->takedowns->setActor($this->member);
        $mine = $this->takedowns->mine();
        $this->assertSame(0, $mine['Status']);
        $byId = array_column($mine['Reports'], null, 'TakedownId');
        $this->assertEqualsCanonicalizing([$t, $t2], array_keys($byId));
        $this->assertSame('reinstated', $byId[$t]['Status']);
        $this->assertSame('Checked ID; all adults.', $byId[$t]['DecisionNote']);
        $this->assertSame($id, $byId[$t]['PhotoId']);
        $this->assertSame('Takedown ' . $this->marker, $byId[$t]['Title']);
        $this->assertSame('minor', $byId[$t]['Reason']);
        $this->assertNotSame('', $byId[$t]['FiledAt']);
        $this->assertNotSame('', $byId[$t]['DecidedAt']);
        $this->assertSame('removed', $byId[$t2]['Status']);
        $this->assertSame('Agreed.', $byId[$t2]['DecisionNote']);

        $this->takedowns->setActor($this->member2);
        $this->assertSame([], $this->takedowns->mine()['Reports']);
        $this->takedowns->setActor($this->kOfficer);
        $this->assertSame([], $this->takedowns->queue($this->k, 0)['Takedowns']);
    }

    /**
     * Authority from a higher scope: a kingdom officer reaches park Y through
     * roleFor's climb and may report or remove its photos; a member of a
     * sibling park may not even report them.
     */
    public function test_kingdom_officer_reports_and_removes_a_park_photo(): void
    {
        $z = $this->park($this->k, 'impTdZ');
        $zMember = $this->player('impTdZM', $z, $this->k);
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_member (kingdom_id, park_id, mundane_id, role, granted_by, granted_at) VALUES (?, ?, ?, 'member', 0, NOW())")
            ->execute([$this->k, $z, $zMember]);

        $id = $this->photoAt($this->k, $this->y, $this->yOfficer);
        $this->assertSame(3, $this->request($zMember, $id, 'inappropriate')['Status'], 'sibling-park member');
        $this->takedowns->setActor($zMember);
        $this->assertSame(3, $this->takedowns->direct($id, 'inappropriate', '')['Status']);
        $this->assertSame(3, $this->request($this->member, $id, 'inappropriate')['Status'], 'kingdom member: membership does not climb down');

        $this->requestOk($this->kOfficer, $id, 'inappropriate');
        $this->takedowns->setActor($this->kOfficer);
        $r = $this->takedowns->direct($id, 'inappropriate', 'Not ours to post.');
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        $this->assertSame('removed', $this->photoStatus($id));
    }

    public function test_parent_kingdom_officer_removes_a_principality_photo(): void
    {
        $pr = $this->kingdom('impTdPr', $this->k);
        $prMember = $this->player('impTdPrM', $this->y, $this->k);
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_member (kingdom_id, park_id, mundane_id, role, granted_by, granted_at) VALUES (?, 0, ?, 'member', 0, NOW())")
            ->execute([$pr, $prMember]);
        $this->impEnable($pr);
        $id = $this->photoAt($pr, 0, $prMember);

        $this->assertSame(3, $this->request($this->member, $id, 'inappropriate')['Status'], 'parent-kingdom member');
        $this->takedowns->setActor($this->kOfficer);
        $r = $this->takedowns->direct($id, 'inappropriate', 'Parent-kingdom call.');
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        $this->assertSame('removed', $this->photoStatus($id));
    }

    public function test_direct_other_needs_a_note(): void
    {
        $id = $this->photo();
        $this->takedowns->setActor($this->kOfficer);
        $r = $this->takedowns->direct($id, 'other', '   ');
        $this->assertSame([1, 'Say why the photo is coming down.'], [$r['Status'], $r['Error']]);
        $this->assertSame('active', $this->photoStatus($id));
        $this->assertSame(0, $this->takedowns->direct($id, 'other', 'Duplicate of another upload.')['Status']);
        $this->assertSame('removed', $this->photoStatus($id));
    }
}

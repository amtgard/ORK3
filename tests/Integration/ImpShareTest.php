<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * IMP share-up: a photo climbs one rung at a time (park -> principality ->
 * parent kingdom -> Amtgard), each rung approved by a manager of the scope it
 * enters; ORK admins approve Amtgard-wide. Org tree: kingdom K with park Y,
 * principality P (parent K) with park X. Photos are created for real through
 * ImpPhoto::create(); files are deleted in tearDown.
 */
final class ImpShareTest extends TestCase
{
    use ImpOrgFixture;

    private ImpPhoto $photos;

    private ImpShare $shares;

    private int $k = 0;

    private int $y = 0;

    private int $kx = 0;

    private int $pr = 0;

    private int $x = 0;

    /** Park officer of X (in principality P). */
    private int $xOfficer = 0;

    /** Park officer of KX (park in K). */
    private int $kxOfficer = 0;

    /** Principality officer of P. */
    private int $pOfficer = 0;

    /** Kingdom officer of K. */
    private int $kOfficer = 0;

    /** ORK admin. */
    private int $admin = 0;

    /** Member at [K,0], no officer role. */
    private int $member = 0;

    private string $marker = '';

    /** True when this test turned on the Amtgard row (0) and must remove it. */
    private bool $amtgardEnabledHere = false;

    /** @var list<string> */
    private array $tmp = [];

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->assertStringNotContainsString('/assets/', DIR_IMP, 'Tests must never write into assets/imp/.');
        $this->photos = new ImpPhoto();
        $this->shares = new ImpShare();

        $this->k = $this->kingdom('impShK');
        $this->y = $this->park($this->k, 'impShY');
        $this->kx = $this->park($this->k, 'impShKX');
        $this->pr = $this->kingdom('impShP', $this->k);
        $this->x = $this->park($this->pr, 'impShX');

        $this->xOfficer = $this->player('impShXO', $this->x, $this->pr);
        $this->officer($this->xOfficer, AUTH_PARK, $this->x, AUTH_CREATE);
        $this->kxOfficer = $this->player('impShKXO', $this->kx, $this->k);
        $this->officer($this->kxOfficer, AUTH_PARK, $this->kx, AUTH_CREATE);
        $this->pOfficer = $this->player('impShPO', $this->x, $this->pr);
        $this->officer($this->pOfficer, AUTH_KINGDOM, $this->pr, AUTH_CREATE);
        $this->kOfficer = $this->player('impShKO', $this->y, $this->k);
        $this->officer($this->kOfficer, AUTH_KINGDOM, $this->k, AUTH_CREATE);
        $this->admin = $this->player('impShA', $this->y, $this->k);
        $this->officer($this->admin, AUTH_ADMIN, 0, AUTH_ADMIN);
        $this->member = $this->player('impShM', $this->y, $this->k);
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_member (kingdom_id, park_id, mundane_id, role, granted_by, granted_at) VALUES (?, 0, ?, 'member', 0, NOW())")
            ->execute([$this->k, $this->member]);

        $this->impEnable($this->k);
        $this->impEnable($this->pr);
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
        if ($this->amtgardEnabledHere && isset($this->pdo)) {
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'imp_enabled WHERE kingdom_id = 0');
        }
        $this->impCleanup();
        $this->tearDownFixture();
    }

    private function enableAmtgard(): void
    {
        if ((int) $this->scalar('SELECT COUNT(*) FROM ' . DB_PREFIX . 'imp_enabled WHERE kingdom_id = 0') === 0) {
            $this->impEnable(0);
            $this->amtgardEnabledHere = true;
        }
    }

    private function jpeg(): string
    {
        $gd = imagecreatetruecolor(24, 16);
        imagefill($gd, 0, 0, imagecolorallocate($gd, 40, 90, 160));
        $f = tempnam(sys_get_temp_dir(), 'imps');
        imagejpeg($gd, $f, 85);
        imagedestroy($gd);
        $this->tmp[] = $f;
        return $f;
    }

    private function photo(int $actor, int $k, int $p): int
    {
        $this->photos->setActor($actor);
        $r = $this->photos->create($k, $p, [
            'Title' => 'Share ' . $this->marker,
            'Description' => '',
            'CreditRequired' => true,
            'PhotographerIsUploader' => false,
            'PhotographerCredit' => 'Lens of ' . $this->marker,
            'Attest' => ['permission' => true, 'consent' => true, 'no_minors' => true, 'release' => true],
            'Tags' => [],
        ], $this->jpeg(), 'image/jpeg');
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        return (int) $r['PhotoId'];
    }

    private function request(int $actor, int $photoId): array
    {
        $this->shares->setActor($actor);
        return $this->shares->request($photoId);
    }

    private function decide(int $actor, int $shareId, bool $approve, string $reason = ''): array
    {
        $this->shares->setActor($actor);
        return $this->shares->decide($shareId, $approve, $reason);
    }

    private function requestOk(int $actor, int $photoId, string $target): int
    {
        $r = $this->request($actor, $photoId);
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        $this->assertSame($target, $r['Target']);
        $this->assertGreaterThan(0, $r['ShareId']);
        return (int) $r['ShareId'];
    }

    private function approveOk(int $actor, int $shareId): void
    {
        $r = $this->decide($actor, $shareId, true);
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
    }

    public function test_park_photo_climbs_one_rung_at_a_time(): void
    {
        $id = $this->photo($this->xOfficer, $this->pr, $this->x);

        // Park X -> principality P.
        $s1 = $this->requestOk($this->xOfficer, $id, 'k' . $this->pr);
        $again = $this->request($this->xOfficer, $id);
        $this->assertSame([1, 'A share request is already waiting.'], [$again['Status'], $again['Error']]);

        $this->shares->setActor($this->pOfficer);
        $queue = $this->shares->queue($this->pr);
        $this->assertSame(0, $queue['Status']);
        $this->assertSame([$s1], array_column($queue['Shares'], 'ShareId'));
        $row = $queue['Shares'][0];
        $this->assertSame($id, $row['PhotoId']);
        $this->assertSame('Share ' . $this->marker, $row['Title']);
        $this->assertStringEndsWith('Imp/file/' . $id . '.thumb', $row['ThumbUrl']);
        $this->assertStringStartsWith('T11SHARE impShX ', $row['From']);
        $this->assertSame('T11SHARE impShXO', $row['RequestedBy']);
        $this->assertNotSame('', $row['RequestedAt']);
        $this->assertTrue($row['CreditRequired']);
        $this->assertSame('Lens of ' . $this->marker, $row['Credit']);
        $this->approveOk($this->pOfficer, $s1);
        $this->assertSame([[$this->pr, $this->x], [$this->pr, 0]], $this->photos->placements($id));

        // Principality P -> parent kingdom K. The park officer is no longer a
        // manager of the highest placement, but the uploader may still ask.
        $s2 = $this->requestOk($this->xOfficer, $id, 'k' . $this->k);
        $this->shares->setActor($this->kOfficer);
        $this->assertSame([$s2], array_column($this->shares->queue($this->k)['Shares'], 'ShareId'));
        $this->approveOk($this->kOfficer, $s2);

        // Kingdom K -> Amtgard: only an ORK admin decides.
        $this->enableAmtgard();
        $this->assertSame(3, $this->request($this->pOfficer, $id)['Status'], 'P no longer holds the highest placement');
        $s3 = $this->requestOk($this->kOfficer, $id, 'a');
        $this->assertSame(3, $this->decide($this->kOfficer, $s3, true)['Status']);
        $this->shares->setActor($this->kOfficer);
        $this->assertSame(3, $this->shares->queue(0)['Status']);
        $this->shares->setActor($this->admin);
        $this->assertContains($s3, array_column($this->shares->queue(0)['Shares'], 'ShareId'));
        $this->approveOk($this->admin, $s3);
        $this->assertTrue($this->photos->isVisible($id, 0, 0));

        $top = $this->request($this->xOfficer, $id);
        $this->assertSame([1, 'Already shared Amtgard-wide.'], [$top['Status'], $top['Error']]);

        $this->assertSame([$s1, $s2, $s3], array_column($this->shares->historyFor($id), 'ShareId'));
        $this->assertSame(2, (int) $this->scalar(
            'SELECT COUNT(*) FROM ' . DB_PREFIX . "danger_audit WHERE method_call = 'Imp::shareRequest' AND entity_id IN ({$s1}, {$s2})"
        ));
        $this->assertSame(1, (int) $this->scalar(
            'SELECT COUNT(*) FROM ' . DB_PREFIX . "danger_audit WHERE method_call = 'Imp::shareDecide' AND entity_id = {$s3}"
        ));
    }

    public function test_request_permissions_and_status(): void
    {
        $id = $this->photo($this->kxOfficer, $this->k, $this->kx);
        $this->assertSame(3, $this->request($this->member, $id)['Status'], 'a member is neither uploader nor manager');
        $this->assertSame(3, $this->request($this->xOfficer, $id)['Status'], 'another park\'s officer');

        $this->pdo->exec('UPDATE ' . DB_PREFIX . "imp_photo SET status = 'hidden' WHERE imp_photo_id = {$id}");
        $r = $this->request($this->kxOfficer, $id);
        $this->assertSame([1, 'Only active photos can be shared.'], [$r['Status'], $r['Error']]);
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "imp_photo SET status = 'active' WHERE imp_photo_id = {$id}");

        // A manager of the highest placement who is not the uploader may ask.
        $this->requestOk($this->kOfficer, $id, 'k' . $this->k);
    }

    public function test_member_cannot_decide(): void
    {
        $id = $this->photo($this->kxOfficer, $this->k, $this->kx);
        $s = $this->requestOk($this->kxOfficer, $id, 'k' . $this->k);
        $this->assertSame(3, $this->decide($this->member, $s, true)['Status']);
        $this->assertSame(3, $this->decide($this->member, $s, false, 'No.')['Status']);
        $this->shares->setActor($this->member);
        $this->assertSame(3, $this->shares->queue($this->k)['Status']);
        $this->assertSame('pending', $this->shareStatus($s));
    }

    public function test_reject_needs_reason_and_is_visible_to_uploader(): void
    {
        $id = $this->photo($this->kxOfficer, $this->k, $this->kx);
        $s = $this->requestOk($this->kxOfficer, $id, 'k' . $this->k);

        $r = $this->decide($this->kOfficer, $s, false, '   ');
        $this->assertSame([1, 'Give the uploader a reason.'], [$r['Status'], $r['Error']]);
        $this->assertSame('pending', $this->shareStatus($s));

        $r = $this->decide($this->kOfficer, $s, false, 'Too blurry for the kingdom page.');
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertSame('rejected', $this->shareStatus($s));
        $this->assertFalse($this->photos->isVisible($id, $this->k, $this->y), 'a rejected share places nothing');

        $this->shares->setActor($this->kxOfficer);
        $history = $this->shares->historyFor($id);
        $this->assertCount(1, $history);
        $this->assertSame('rejected', $history[0]['Status']);
        $this->assertSame('Too blurry for the kingdom page.', $history[0]['Reason']);
        $this->assertSame('k' . $this->k, $history[0]['Target']);

        $this->shares->setActor($this->member);
        $this->assertSame([], $this->shares->historyFor($id), 'history is for the uploader and managers only');

        // Re-requesting after a rejection is allowed.
        $again = $this->requestOk($this->kxOfficer, $id, 'k' . $this->k);
        $this->assertNotSame($s, $again);
        $this->shares->setActor($this->kOfficer);
        $this->assertSame([$again], array_column($this->shares->queue($this->k)['Shares'], 'ShareId'));
    }

    public function test_double_decide_second_fails(): void
    {
        $id = $this->photo($this->kxOfficer, $this->k, $this->kx);
        $s = $this->requestOk($this->kxOfficer, $id, 'k' . $this->k);
        $this->approveOk($this->kOfficer, $s);

        $r = $this->decide($this->admin, $s, false, 'Changed my mind.');
        $this->assertSame([1, 'This request was already decided.'], [$r['Status'], $r['Error']]);
        $this->assertSame('approved', $this->shareStatus($s));
        $this->assertSame($this->kOfficer, (int) $this->scalar('SELECT decided_by FROM ' . DB_PREFIX . 'imp_share WHERE imp_share_id = ' . $s));
    }

    public function test_approved_share_makes_photo_visible_in_sibling_park(): void
    {
        $id = $this->photo($this->kxOfficer, $this->k, $this->kx);
        $this->assertFalse($this->photos->isVisible($id, $this->k, $this->y));
        $s = $this->requestOk($this->kxOfficer, $id, 'k' . $this->k);
        $this->assertFalse($this->photos->isVisible($id, $this->k, $this->y), 'pending places nothing');
        $this->approveOk($this->kOfficer, $s);
        $this->assertTrue($this->photos->isVisible($id, $this->k, $this->y));
        $this->assertFalse($this->photos->isVisible($id, 0, 0));
    }

    public function test_target_scope_must_have_imp_enabled(): void
    {
        $id = $this->photo($this->xOfficer, $this->pr, $this->x);
        $this->approveOk($this->pOfficer, $this->requestOk($this->xOfficer, $id, 'k' . $this->pr));

        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'imp_enabled WHERE kingdom_id = ' . $this->k);
        $kName = (string) $this->scalar('SELECT name FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = ' . $this->k);
        $r = $this->request($this->xOfficer, $id);
        $this->assertSame(
            [1, "The photo library isn't turned on for {$kName} yet, so the photo can't be shared there."],
            [$r['Status'], $r['Error']]
        );
        $this->assertSame(0, (int) $this->scalar(
            'SELECT COUNT(*) FROM ' . DB_PREFIX . "imp_share WHERE imp_photo_id = {$id} AND status = 'pending'"
        ));

        $this->impEnable($this->k);
        $this->requestOk($this->xOfficer, $id, 'k' . $this->k);
    }

    public function test_stale_request_cannot_be_approved(): void
    {
        $id = $this->photo($this->kxOfficer, $this->k, $this->kx);
        $this->approveOk($this->kOfficer, $this->requestOk($this->kxOfficer, $id, 'k' . $this->k));

        // A pending row for a rung the photo already holds (cannot arise through request()).
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_share (imp_photo_id, target_kingdom_id, status, requested_by, requested_at) VALUES (?, ?, 'pending', ?, NOW())")
            ->execute([$id, $this->k, $this->kxOfficer]);
        $stale = (int) $this->pdo->lastInsertId();

        $r = $this->decide($this->kOfficer, $stale, true);
        $this->assertSame([1, 'This request is out of date.'], [$r['Status'], $r['Error']]);
        $this->assertSame('pending', $this->shareStatus($stale));

        // Rejecting it clears the way for a fresh request.
        $this->assertSame(0, $this->decide($this->kOfficer, $stale, false, 'Already in the kingdom library.')['Status']);
        $this->assertSame('rejected', $this->shareStatus($stale));
    }

    public function test_uploader_needs_a_live_role_to_request(): void
    {
        $id = $this->photo($this->member, $this->k, 0);
        $this->assertTrue($this->shares->canRequest($this->member, $id));
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'imp_member WHERE mundane_id = ' . $this->member);

        $this->assertFalse($this->shares->canRequest($this->member, $id), 'membership revoked');
        $this->assertSame(3, $this->request($this->member, $id)['Status'], 'a former member may not ask');
        $this->assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM ' . DB_PREFIX . "imp_share WHERE imp_photo_id = {$id}"));
        $this->assertTrue($this->shares->canRequest($this->kOfficer, $id), 'the owner-scope manager still may');
    }

    public function test_decide_refused_when_target_scope_turned_off(): void
    {
        $id = $this->photo($this->kxOfficer, $this->k, $this->kx);
        $s = $this->requestOk($this->kxOfficer, $id, 'k' . $this->k);
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'imp_enabled WHERE kingdom_id = ' . $this->k);

        $this->assertSame(3, $this->decide($this->kOfficer, $s, true)['Status']);
        $this->assertSame(3, $this->decide($this->kOfficer, $s, false, 'Not now.')['Status']);
        $this->assertSame('pending', $this->shareStatus($s));

        $this->impEnable($this->k);
        $this->approveOk($this->kOfficer, $s);
    }

    public function test_queue_lists_only_active_photos(): void
    {
        $id = $this->photo($this->kxOfficer, $this->k, $this->kx);
        $s = $this->requestOk($this->kxOfficer, $id, 'k' . $this->k);
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "imp_photo SET status = 'hidden' WHERE imp_photo_id = {$id}");

        $this->shares->setActor($this->kOfficer);
        $this->assertSame([], $this->shares->queue($this->k)['Shares'], 'a hidden photo waits on its takedown review');

        $this->pdo->exec('UPDATE ' . DB_PREFIX . "imp_photo SET status = 'active' WHERE imp_photo_id = {$id}");
        $this->assertSame([$s], array_column($this->shares->queue($this->k)['Shares'], 'ShareId'));
    }

    /** DR30: pending shares for the queue badge, for the target's managers only. */
    public function test_pending_count(): void
    {
        $this->shares->setActor($this->kOfficer);
        $base = $this->shares->pendingCount($this->k);
        $id = $this->photo($this->kxOfficer, $this->k, $this->kx);
        $this->requestOk($this->kxOfficer, $id, 'k' . $this->k);
        $this->shares->setActor($this->kOfficer);
        $this->assertSame($base + 1, $this->shares->pendingCount($this->k));
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "imp_photo SET status = 'hidden' WHERE imp_photo_id = {$id}");
        $this->assertSame($base, $this->shares->pendingCount($this->k), 'as the queue: active photos only');
        $this->shares->setActor($this->member);
        $this->assertSame(0, $this->shares->pendingCount($this->k));
    }

    /** LL1: history needs a live role; an uploader who lost theirs reads nothing. */
    public function test_history_needs_a_live_role(): void
    {
        $id = $this->photo($this->member, $this->k, 0);
        $this->shares->setActor($this->member);
        $this->assertSame([], $this->shares->historyFor($id));
        $this->enableAmtgard();
        $this->requestOk($this->member, $id, 'a');
        $this->shares->setActor($this->member);
        $this->assertCount(1, $this->shares->historyFor($id));
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'imp_member WHERE mundane_id = ' . $this->member);
        $this->assertSame([], $this->shares->historyFor($id), 'membership revoked');
    }

    private function shareStatus(int $shareId): string
    {
        return (string) $this->scalar('SELECT status FROM ' . DB_PREFIX . 'imp_share WHERE imp_share_id = ' . $shareId);
    }
}

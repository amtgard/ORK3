<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Marketing leads: ork_imp_member rows with role 'lead'. A lead runs Marketing
 * in exactly one group without holding office. What stays with officers, and
 * that an Amtgard lead is not an ORK admin, is the point of most of these.
 */
final class ImpLeadTest extends TestCase
{
    use ImpOrgFixture;

    private ImpPhoto $photos;

    private int $k = 0;

    private int $y = 0;

    private int $officer = 0;

    private int $admin = 0;

    private int $lead = 0;

    private int $member = 0;

    private int $other = 0;

    private string $marker = '';

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->assertStringNotContainsString('/assets/', DIR_IMP, 'Tests must never write into assets/imp/.');
        $this->photos = new ImpPhoto();
        $this->k = $this->kingdom('impLdK');
        $this->y = $this->park($this->k, 'impLdY');
        $this->officer = $this->player('impLdO', $this->y, $this->k);
        $this->officer($this->officer, AUTH_KINGDOM, $this->k, AUTH_CREATE);
        $this->admin = $this->player('impLdA', $this->y, $this->k);
        $this->officer($this->admin, AUTH_ADMIN, 0, AUTH_ADMIN);
        $this->lead = $this->player('impLdL', $this->y, $this->k);
        $this->member = $this->player('impLdM', $this->y, $this->k);
        $this->other = $this->player('impLdX', $this->y, $this->k);
        $this->impEnable($this->k);
        $this->marker = substr(md5(random_bytes(8)), 0, 10);
        $this->assertOk($this->as($this->officer)->grant($this->k, 0, $this->lead, 'lead'));
        $this->assertOk($this->as($this->officer)->grant($this->k, 0, $this->member));
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $m = implode(',', array_map('intval', $this->fx['mundane'] ?: [0]));
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "danger_audit WHERE method_call LIKE 'Imp::%' AND by_whom_id IN ({$m})");
        }
        $this->impCleanup();
        $this->tearDownFixture();
    }

    /** The access lib acting as $uid. */
    private function as(int $uid): ImpAccess
    {
        $a = new ImpAccess();
        $a->setActor($uid);
        return $a;
    }

    private function assertOk(array $r): void
    {
        $this->assertSame(0, (int) $r['Status'], (string) ($r['Error'] ?? ''));
    }

    private function suspend(int $uid, int $on): void
    {
        $this->pdo->exec('UPDATE ' . DB_PREFIX . 'mundane SET suspended = ' . $on . ' WHERE mundane_id = ' . $uid);
    }

    // -----------------------------------------------------------------------

    public function testALeadRunsMarketingInExactlyOneGroup(): void
    {
        $a = new ImpAccess();
        $this->assertSame('manager', $a->roleFor($this->lead, $this->k, 0));
        $this->assertFalse($a->isOfficer($this->lead, $this->k, 0));
        $this->assertNull($a->roleFor($this->lead, $this->k, $this->y), 'not in its parks');
        $this->assertNull($a->roleFor($this->lead, 0, 0), 'not above');
        $this->assertFalse((bool) Ork3::$Lib->authorization->HasAuthority($this->lead, AUTH_KINGDOM, $this->k, AUTH_EDIT), 'nothing outside Marketing');
        $r = $a->checkScope($this->lead, 'k' . $this->k, ImpAccess::NEED_MANAGE);
        $this->assertOk($r);
        $this->assertFalse($r['IsOfficer']);
        $this->assertTrue($a->checkScope($this->officer, 'k' . $this->k, ImpAccess::NEED_MANAGE)['IsOfficer']);
        $this->assertSame(['k' . $this->k], array_column($a->myScopes($this->lead), 'token'));
    }

    public function testALeadCannotSwitchMarketingOrChooseLeads(): void
    {
        $lead = $this->as($this->lead);
        $this->assertSame(3, $lead->setEnabled($this->k, false)['Status']);
        $this->assertFalse($lead->canToggle($this->lead, $this->k, 0));
        $this->assertSame(3, $lead->checkScope($this->lead, 'k' . $this->k, ImpAccess::NEED_TOGGLE)['Status']);
        $this->assertSame(3, $lead->grant($this->k, 0, $this->other, 'lead')['Status']);
        $this->assertSame(3, $lead->setRole($this->k, 0, $this->member, 'lead')['Status']);
        $this->assertSame(3, $lead->setRole($this->k, 0, $this->lead, 'member')['Status']);
        $this->assertSame(3, $lead->revoke($this->k, 0, $this->lead)['Status']);
        $this->assertNull($lead->roleFor($this->other, $this->k, 0));
        // Members are theirs to manage; re-adding a lead as a member changes nothing.
        $this->assertOk($lead->grant($this->k, 0, $this->other));
        $this->assertOk($lead->revoke($this->k, 0, $this->other));
        $this->assertOk($lead->grant($this->k, 0, $this->lead, 'member'));
        $this->assertTrue($lead->isLead($this->lead, $this->k, 0));
        $can = array_column($lead->members($this->k, 0), 'can_remove', 'mundane_id');
        $this->assertSame([false, true], [$can[$this->lead], $can[$this->member]]);
    }

    public function testAnOfficerChangesRoles(): void
    {
        $o = $this->as($this->officer);
        $this->assertOk($o->setRole($this->k, 0, $this->member, 'lead'));
        $this->assertTrue($o->isLead($this->member, $this->k, 0));
        $this->assertOk($o->setRole($this->k, 0, $this->member, 'member'));
        $this->assertSame('member', $o->roleFor($this->member, $this->k, 0));
        $this->assertSame(1, $o->setRole($this->k, 0, $this->other, 'lead')['Status'], 'not on the team');
        $this->assertSame(1, $o->setRole($this->k, 0, $this->member, 'king')['Status']);
        $this->assertSame(1, $o->grant($this->k, 0, $this->other, 'king')['Status']);
        $this->assertSame(3, $o->grant(0, 0, $this->other, 'lead')['Status'], 'Amtgard leads are for ORK admins to choose');
    }

    public function testASuspendedLeadOrASwitchedOffKingdomHasNoLead(): void
    {
        $a = $this->as($this->officer);
        $this->suspend($this->lead, 1);
        $this->assertFalse($a->isManager($this->lead, $this->k, 0));
        $this->suspend($this->other, 1);
        $this->assertSame(1, $a->grant($this->k, 0, $this->other, 'lead')['Status']);
        $this->suspend($this->lead, 0);
        $this->assertTrue($a->isManager($this->lead, $this->k, 0));
        $this->assertOk($a->setEnabled($this->k, false));
        $this->assertFalse($a->isManager($this->lead, $this->k, 0));
    }

    public function testAnAmtgardLeadIsNotAnOrkAdmin(): void
    {
        $was = (int) $this->scalar('SELECT COUNT(*) FROM ' . DB_PREFIX . 'imp_enabled WHERE kingdom_id = 0');
        if ($was === 0) {
            $this->impEnable(0);
        }
        try {
            $this->assertOk($this->as($this->admin)->grant(0, 0, $this->other, 'lead'));
            $a = $this->as($this->other);
            $this->assertSame('manager', $a->roleFor($this->other, 0, 0));
            $this->assertFalse($a->isOrkAdmin($this->other));
            $this->assertNull($a->roleFor($this->other, $this->k, 0));
            $this->assertFalse($a->checkScope($this->other, 'a', ImpAccess::NEED_MANAGE)['IsAdmin']);
            $this->assertSame(3, $a->setEnabled(0, false)['Status']);

            $photo = $this->impPhoto($this->k, 0, $this->member);
            $this->assertFalse($this->photos->canTakeDown($this->other, $photo), "a kingdom's photo is not theirs");
            $this->assertFalse($this->photos->canServe($this->other, $photo));
            $td = new ImpTakedown();
            $td->setActor($this->member);
            $id = (int) $td->request($photo, 'minor', 'x')['TakedownId'];
            $td->setActor($this->other);
            $this->assertNotContains($id, array_column($td->queue(0, 0)['Takedowns'], 'TakedownId'), 'only reports on Amtgard photos');
            $this->assertSame(3, $td->decide($id, 'remove', '')['Status']);
            $td->setActor($this->admin);
            $this->assertContains($id, array_column($td->queue(0, 0)['Takedowns'], 'TakedownId'));
            $kit = new ImpPressKit();
            $kit->setActor($this->other);
            $this->assertSame(3, $kit->setQuota($this->k, 0, 10485760)['Status']);
        } finally {
            if ($was === 0) {
                $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'imp_enabled WHERE kingdom_id = 0');
            }
        }
    }

    public function testALeadRemovesButNeverReinstatesASensitiveReport(): void
    {
        $td = new ImpTakedown();
        $photo = $this->impPhoto($this->k, 0, $this->member);
        $td->setActor($this->officer);
        $minor = (int) $td->request($photo, 'minor', 'x')['TakedownId'];
        $td->setActor($this->lead);
        $row = array_column($td->queue($this->k, 0)['Takedowns'], null, 'TakedownId')[$minor];
        $this->assertFalse($row['CanReinstate']);
        $r = $td->decide($minor, 'reinstate', 'Checked it.');
        $this->assertSame(3, $r['Status']);
        $this->assertStringContainsString('Only an officer', $r['Error']);
        $this->assertOk($td->decide($minor, 'remove', ''));

        $photo = $this->impPhoto($this->k, 0, $this->member);
        $td->setActor($this->officer);
        $odd = (int) $td->request($photo, 'inappropriate', 'x')['TakedownId'];
        $td->setActor($this->lead);
        $this->assertTrue(array_column($td->queue($this->k, 0)['Takedowns'], 'CanReinstate', 'TakedownId')[$odd]);
        $this->assertOk($td->decide($odd, 'reinstate', ''));
    }

    public function testOpeningPublicPagesStaysWithOfficers(): void
    {
        $kit = new ImpPressKit();
        $brand = new ImpBrand();
        $contact = ['Name' => 'Press office', 'Email' => 'press@example.org', 'Phone' => '', 'Reply' => ''];
        $kit->setActor($this->lead);
        $brand->setActor($this->lead);
        $this->assertSame(3, $kit->saveContact($this->k, 0, $contact)['Status']);
        $this->assertSame(3, $brand->setPublic($this->k, 0, true, false)['Status']);
        $kit->setActor($this->officer);
        $brand->setActor($this->officer);
        $this->assertOk($kit->saveContact($this->k, 0, $contact));
        $this->assertOk($brand->setPublic($this->k, 0, true, false));
        $kit->setActor($this->lead);
        $this->assertSame(3, $kit->confirmContact($this->k, 0)['Status']);
    }

    public function testOnlyOfficersReviewTheTeamAndALeadNeedsAnOfficersChoice(): void
    {
        $suite = new ImpSuite();
        $suite->setActor($this->lead);
        $this->assertSame(3, $suite->teamReview($this->k, 0)['Status']);
        $this->assertSame(3, $suite->teamReviewed($this->k, 0)['Status']);
        // A member added by a lead is fine while the lead is one, and due a look after.
        $this->assertOk($this->as($this->lead)->grant($this->k, 0, $this->other));
        $suite->setActor($this->officer);
        $this->assertSame([], $suite->teamReview($this->k, 0)['Stale']);
        $this->assertOk($this->as($this->officer)->setRole($this->k, 0, $this->lead, 'member'));
        $this->assertSame([$this->other], array_column($suite->teamReview($this->k, 0)['Stale'], 'mundane_id'));
        // A lead whose officer left office is due a look too.
        $this->assertOk($this->as($this->officer)->setRole($this->k, 0, $this->member, 'lead'));
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'authorization WHERE mundane_id = ' . $this->officer);
        $suite->setActor($this->admin);
        $this->assertContains($this->member, array_column($suite->teamReview($this->k, 0)['Stale'], 'mundane_id'));
    }

    public function testALeadMaySeeAnUnpublishedEventAndAMemberMayNot(): void
    {
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "event (kingdom_id, park_id, mundane_id, unit_id, name, status) VALUES (?, 0, 0, 0, ?, 'draft')")
            ->execute([$this->k, 'Lead test ' . $this->marker]);
        $id = (int) $this->pdo->lastInsertId();
        try {
            $print = new ImpPrint();
            foreach ([[$this->lead, 0], [$this->officer, 0], [$this->member, 3]] as [$uid, $status]) {
                $print->setActor($uid);
                $this->assertSame($status, $print->event($this->k, 0, $id)['Status']);
            }
        } finally {
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'event WHERE event_id = ' . $id);
        }
    }

    /** ORK admins look after any group's photos, on or off; nobody else gets in while it is off. */
    public function testAnOrkAdminReachesEveryLibraryWhateverTheSwitchSays(): void
    {
        $this->assertOk($this->as($this->officer)->grant($this->k, $this->y, $this->member));
        foreach ([true, false] as $on) {
            $park = $this->impPhoto($this->k, $this->y, $this->member);
            $kingdom = $this->impPhoto($this->k, 0, $this->member);
            $td = new ImpTakedown();
            $td->setActor($this->officer);
            $report = (int) $td->request($kingdom, 'no_consent', 'x')['TakedownId'];
            if (!$on) {
                $this->assertOk($this->as($this->officer)->setEnabled($this->k, false));
            }
            $a = $this->as($this->admin);
            $this->assertOk($a->checkScope($this->admin, 'p' . $this->y, ImpAccess::NEED_LIBRARY));
            $this->assertOk($a->checkScope($this->admin, 'k' . $this->k, ImpAccess::NEED_REVIEW));
            $this->assertSame($on ? 0 : 3, $a->checkScope($this->admin, 'k' . $this->k, ImpAccess::NEED_VIEW)['Status'], 'the other tools stay shut');

            $ph = $this->photos;
            $ph->setActor($this->admin);
            $this->assertContains($park, array_column($ph->search($this->k, $this->y, [])['Photos'], 'PhotoId'));
            $got = $ph->get($park, $this->k, $this->y);
            $this->assertSame([true, true, $on], [$got['CanEdit'], $got['CanTakeDown'], $got['CanPost']]);
            $this->assertOk($ph->update($park, ['Title' => 'Renamed', 'Description' => '', 'Tags' => ['battle']]));
            $this->assertOk($ph->correctCredit($park, 'Someone Else', 'They wrote to us.'));
            $td->setActor($this->admin);
            $this->assertContains($report, array_column($td->queue($this->k, 0)['Takedowns'], 'TakedownId'));
            $this->assertOk($td->decide($report, 'remove', ''));
            $this->assertOk($td->direct($park, 'no_consent', 'Asked twice.', ['RequesterName' => 'A parent']));
            $this->assertFalse($ph->isVisible($park, $this->k, $this->y));
        }
        $this->assertNotSame(0, $this->photos->create($this->k, 0, ['Title' => 'New'], $this->impJpeg(), 'image/jpeg')['Status'], 'nothing new goes in while it is off');
        foreach ([$this->officer, $this->lead, $this->member] as $uid) {
            foreach ([ImpAccess::NEED_LIBRARY, ImpAccess::NEED_REVIEW] as $need) {
                $this->assertSame(3, (new ImpAccess())->checkScope($uid, 'k' . $this->k, $need)['Status'], $need);
            }
        }
        $keys = static fn (bool $admin): array => array_column(ImpSuite::buildNav(['token' => 'k1', 'enabled' => false], 'manager', $admin, ImpSuite::shippedKeys(), [], 'library', 'browse')['Nav'], 'key');
        $this->assertSame(['library', 'team'], $keys(true));
        $this->assertSame(['team'], $keys(false));
    }

    public function testAKingdomLeadSeesNothingThatBelongsToItsParks(): void
    {
        // A sensitive report on a park officer's own upload goes up to the kingdom's officers only.
        $yOfficer = $this->player('impLdYO', $this->y, $this->k);
        $this->officer($yOfficer, AUTH_PARK, $this->y, AUTH_CREATE);
        $photo = $this->impPhoto($this->k, $this->y, $yOfficer);
        $td = new ImpTakedown();
        $td->setActor($this->admin);
        $id = (int) $td->request($photo, 'no_consent', 'private words')['TakedownId'];
        foreach ([[$this->officer, 1], [$this->lead, 0]] as [$uid, $n]) {
            $td->setActor($uid);
            $this->assertSame($n, count($td->queue($this->k, 0)['Takedowns']));
            $this->assertSame($n, $td->openCount($this->k, 0));
        }
        $td->setActor($this->admin);
        $this->assertOk($td->decide($id, 'reinstate', 'Checked.'));

        // A tag only a park's photo carries.
        $word = 'zq' . $this->marker;
        $this->photos->setActor($yOfficer);
        $this->assertOk($this->photos->update($photo, ['Title' => 'T', 'Description' => '', 'Tags' => [$word]]));
        $tag = new ImpTag();
        foreach ([[$this->officer, true], [$this->lead, false]] as [$uid, $sees]) {
            $tag->setActor($uid);
            $this->assertSame($sees, str_contains(json_encode($tag->suggest($word)), $word));
        }

        // Unpublished events: the kingdom's own, not the parks'.
        $events = [];
        foreach ([0, $this->y] as $p) {
            $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "event (kingdom_id, park_id, mundane_id, unit_id, name, status) VALUES (?, ?, 0, 0, ?, 'draft')")
                ->execute([$this->k, $p, 'Lead test ' . $this->marker]);
            $events[$p] = (int) $this->pdo->lastInsertId();
            $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "event_calendardetail (event_id, event_start, event_end, description, url, url_name, city, province, country, postal_code, map_url, map_url_name, address, google_geocode, location, price, at_park_id, current)
                SELECT ?, NOW() + INTERVAL 20 DAY, NOW() + INTERVAL 21 DAY, '', '', '', '', '', '', '', '', '', '', '', '', 0, 0, 1")->execute([$events[$p]]);
        }
        try {
            $print = new ImpPrint();
            $listed = function (int $uid) use ($print): array {
                $print->setActor($uid);
                return array_column($print->events($this->k, 0)['Events'], 'EventId');
            };
            $this->assertEqualsCanonicalizing(array_values($events), $listed($this->officer));
            $this->assertSame([$events[0]], $listed($this->lead));
            $this->assertSame([], $listed($this->member));
        } finally {
            $in = implode(',', $events);
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "event_calendardetail WHERE event_id IN ({$in})");
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "event WHERE event_id IN ({$in})");
        }
    }

    public function testAMergeKeepsTheLeadRole(): void
    {
        $this->assertTrue((new ImpAccess())->mergePlayer($this->lead, $this->member));
        $this->assertTrue((new ImpAccess())->isLead($this->member, $this->k, 0));
    }
}

<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Marketing Planner private calendar feeds (ImpPlanFeed, PL-S6): enable,
 * reset (the old URL stops working) and disable; the feed for "my items"
 * and for one scope; the owner's access re-checked on every fetch (reset,
 * lost role, IMP off); titles, type, channels, times and a link only, never
 * captions, notes or press contacts, a private item as "Private item"; the
 * window; a social post's event opening its posting kit; links only on the
 * public base; and the RFC 5545 text itself (CRLF, folding, escaping).
 */
final class ImpPlanFeedTest extends TestCase
{
    use ImpPlanFixture;

    private const NOW = '2027-03-10 15:00:00';

    private int $K = 0;
    private int $Y = 0;
    private int $Z = 0;
    private int $yOfficer = 0;
    private int $memberY = 0;
    private int $outsider = 0;
    private int $group = 0;
    private int $discord = 0;

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->K = $this->kingdom('PLFEED K');
        $this->Y = $this->park($this->K, 'PLFEED Y');
        $this->Z = $this->park($this->K, 'PLFEED Z');
        $this->impEnable($this->K);
        $this->yOfficer = $this->player('plfeedoff', $this->Y, $this->K);
        $this->officer($this->yOfficer, AUTH_PARK, $this->Y);
        $this->memberY = $this->player('plfeedmem', $this->Y, $this->K);
        $this->outsider = $this->player('plfeedout', $this->Z, $this->K);
        $this->grantMember($this->K, $this->Y, $this->memberY);
        $this->group = $this->planChannel($this->K, $this->Y, 'facebook_group', 'PLFEED Group');
        $this->discord = $this->planChannel($this->K, $this->Y, 'discord', 'PLFEED Discord');
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->planCleanup();
            $this->tearDownFixture();
        }
    }

    // -----------------------------------------------------------------------
    // Switches
    // -----------------------------------------------------------------------

    public function testEnableResetDisable(): void
    {
        $f = $this->feedAs($this->memberY);
        $st = $f->status($this->K, $this->Y);
        $this->assertSame(0, $st['Status']);
        $this->assertSame(['On' => false, 'Url' => ''], $st['Mine']);
        $this->assertSame(['On' => false, 'Url' => ''], $st['Scope']);

        $on = $f->enable('scope', $this->K, $this->Y);
        $this->assertSame(0, $on['Status']);
        $this->assertTrue($on['On']);
        $this->assertStringStartsWith(ImpSuite::publicUrl('ImpPlan/feed/'), $on['Url']);
        $this->assertMatchesRegularExpression('#/feed/[0-9a-f]{40}\.ics$#', $on['Url']);
        $this->assertSame($on['Url'], $f->enable('scope', $this->K, $this->Y)['Url'], 'Enabling again keeps the URL');
        $token = $this->tokenOf($on['Url']);
        $this->assertNotNull($this->render($token));
        $this->assertNotNull($this->render($token . '.ics'), 'The .ics suffix is accepted');

        $st = $f->status($this->K, $this->Y);
        $this->assertSame(['On' => true, 'Url' => $on['Url']], $st['Scope']);
        $this->assertFalse($st['Mine']['On']);

        $reset = $f->reset('scope', $this->K, $this->Y);
        $this->assertSame(0, $reset['Status']);
        $this->assertNotSame($on['Url'], $reset['Url']);
        $this->assertNull($this->render($token), 'The old URL stops working');
        $this->assertNotNull($this->render($this->tokenOf($reset['Url'])));

        $off = $f->disable('scope', $this->K, $this->Y);
        $this->assertSame(0, $off['Status']);
        $this->assertFalse($off['On']);
        $this->assertNull($this->render($this->tokenOf($reset['Url'])));
        $this->assertFalse($f->status($this->K, $this->Y)['Scope']['On']);

        // "mine" is stored at (0,0) and is the same feed from any page.
        $mine = $f->enable('mine', $this->K, $this->Y)['Url'];
        $this->assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM ' . DB_PREFIX . "imp_plan_feed WHERE mundane_id = {$this->memberY} AND kind = 'mine' AND kingdom_id = 0 AND park_id = 0"));
        $this->assertSame(['On' => true, 'Url' => $mine], $f->status($this->K, $this->Y)['Mine']);
        $this->assertNotSame($mine, $this->feedAs($this->memberY)->reset('mine', $this->K, $this->Y)['Url'], 'Reset changes it');

        // A reset of a feed that is off turns it on.
        $this->assertTrue($f->reset('scope', $this->K, $this->Y)['On']);
    }

    public function testSwitchRefusals(): void
    {
        $this->assertSame(1, $this->feedAs($this->memberY)->enable('everyone', $this->K, $this->Y)['Status']);
        $this->assertSame(3, $this->feedAs($this->outsider)->enable('scope', $this->K, $this->Y)['Status']);
        $this->assertSame(3, $this->feedAs($this->outsider)->status($this->K, $this->Y)['Status']);
        $this->assertSame(3, $this->feedAs($this->outsider)->reset('mine', $this->K, $this->Y)['Status']);
        $this->assertSame(3, $this->feedAs(0)->enable('mine', $this->K, $this->Y)['Status']);
        $this->assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM ' . DB_PREFIX . "imp_plan_feed WHERE mundane_id IN ({$this->outsider}, 0)"));
    }

    // -----------------------------------------------------------------------
    // render
    // -----------------------------------------------------------------------

    public function testRenderForMineAndScope(): void
    {
        $this->grantMember($this->K, $this->Z, $this->memberY);
        $mineY = $this->planItem($this->K, $this->Y, $this->yOfficer, ['title' => 'Mine at Y', 'plan_date' => '2027-03-12', 'assignee_id' => $this->memberY]);
        $mineZ = $this->planItem($this->K, $this->Z, $this->outsider, ['title' => 'Mine at Z', 'plan_date' => '2027-03-13', 'assignee_id' => $this->memberY]);
        $teamY = $this->planItem($this->K, $this->Y, $this->yOfficer, ['title' => 'Team item at Y', 'plan_date' => '2027-03-14']);

        $mine = $this->render($this->tokenOf($this->feedAs($this->memberY)->enable('mine', $this->K, $this->Y)['Url']));
        $this->assertSame([$mineY, $mineZ], $this->uids($mine));
        $this->assertStringContainsString('X-WR-CALNAME:My marketing items', $mine);

        $scope = $this->render($this->tokenOf($this->feedAs($this->memberY)->enable('scope', $this->K, $this->Y)['Url']));
        $this->assertSame([$mineY, $teamY], $this->uids($scope));
        $parkName = (string) $this->scalar('SELECT name FROM ' . DB_PREFIX . 'park WHERE park_id = ' . $this->Y);
        $this->assertStringContainsString('X-WR-CALNAME:Marketing plan · ' . $this->escaped($parkName), $this->unfold($scope));

        // The mine feed drops a scope the owner lost; the other stays.
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "imp_member WHERE mundane_id = {$this->memberY} AND park_id = {$this->Z}");
        $this->assertSame([$mineY], $this->uids($this->render($this->tokenOf($this->feedAs($this->memberY)->status($this->K, $this->Y)['Mine']['Url']))));
    }

    public function testFeedIsGoneAfterResetAfterLosingAccessAndWhileImpIsOff(): void
    {
        $this->planItem($this->K, $this->Y, $this->yOfficer, ['title' => 'Anything', 'plan_date' => '2027-03-12']);
        $url = $this->feedAs($this->memberY)->enable('scope', $this->K, $this->Y)['Url'];
        $token = $this->tokenOf($url);
        $this->assertNotNull($this->render($token));

        $this->disableImp($this->K);
        $this->assertNull($this->render($token), 'IMP off');
        $this->impEnable($this->K);
        $this->assertNotNull($this->render($token));

        $this->revokeMember($this->K, $this->Y, $this->memberY);
        $this->assertNull($this->render($token), 'Lost the role');
        $this->grantMember($this->K, $this->Y, $this->memberY);
        $this->assertNotNull($this->render($token));

        $this->pdo->exec('UPDATE ' . DB_PREFIX . "mundane SET suspended = 1 WHERE mundane_id = {$this->memberY}");
        $this->assertNull($this->render($token), 'Suspended owner');
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "mundane SET suspended = 0 WHERE mundane_id = {$this->memberY}");

        $this->feedAs($this->memberY)->reset('scope', $this->K, $this->Y);
        $this->assertNull($this->render($token), 'Reset');

        $this->assertNull($this->render(str_repeat('0', 40)));
        $this->assertNull($this->render('not-a-token'));
        $this->assertNull($this->render(''));
    }

    public function testMineFeedNeedsImpOnPerItemScope(): void
    {
        $this->planItem($this->K, $this->Y, $this->yOfficer, ['title' => 'Mine', 'plan_date' => '2027-03-12', 'assignee_id' => $this->memberY]);
        $token = $this->tokenOf($this->feedAs($this->memberY)->enable('mine', $this->K, $this->Y)['Url']);
        $this->assertCount(1, $this->uids($this->render($token)));
        $this->disableImp($this->K);
        $ics = $this->render($token);
        $this->assertNotNull($ics, 'A mine feed still answers, without that scope\'s items');
        $this->assertSame([], $this->uids($ics));
    }

    public function testFeedCarriesTitlesAndTimesOnly(): void
    {
        $post = $this->planItem($this->K, $this->Y, $this->yOfficer, [
            'title' => 'Spring muster', 'plan_date' => '2027-03-12', 'has_time' => 1, 'plan_time' => '18:30:00',
            'due_utc' => '2027-03-13 00:30:00', 'overdue_utc' => '2027-03-13 00:30:00', 'tz' => 'America/Chicago',
            'caption' => 'SECRETCAPTION', 'notes' => 'SECRETNOTES',
        ]);
        $this->linkChannel($post, $this->group);
        $this->linkChannel($post, $this->discord);
        $this->pdo->exec('INSERT INTO ' . DB_PREFIX . "imp_plan_item_channel (imp_plan_item_id, imp_plan_channel_id, caption_override)
                          VALUES ({$post}, " . $this->planChannel($this->K, $this->Y, 'x', 'PLFEED X') . ", 'SECRETOVERRIDE')");
        $press = $this->planItem($this->K, $this->Y, $this->yOfficer, [
            'type' => 'press', 'status' => 'todo', 'title' => 'Call the paper', 'plan_date' => '2027-03-15',
            'caption' => 'SECRETWHAT', 'notes' => 'SECRETPRESSNOTES',
            'details' => json_encode(['contact_name' => 'SECRETCONTACT', 'contact_email' => 'secret@example.test', 'outlet' => 'SECRETOUTLET']),
        ]);
        $private = $this->planItem($this->K, $this->Y, $this->yOfficer, ['title' => 'SECRETHONOREE knighting', 'plan_date' => '2027-03-16', 'is_private' => 1]);
        $this->linkChannel($private, $this->group);

        $ics = $this->render($this->tokenOf($this->feedAs($this->yOfficer)->enable('scope', $this->K, $this->Y)['Url']));
        $this->assertNotNull($ics);
        $this->assertStringNotContainsString('SECRET', $this->unfold($ics));
        $this->assertStringNotContainsString('secret@', $this->unfold($ics));

        $ev = $this->events($ics);
        $this->assertSame([$post, $press, $private], array_keys($ev));
        $this->assertSame('Spring muster', $ev[$post]['SUMMARY']);
        $this->assertSame('20270313T003000Z', $ev[$post]['DTSTART']);
        $this->assertSame('20270313T010000Z', $ev[$post]['DTEND'], 'Timed items last 30 minutes');
        $this->assertStringStartsWith('Social post · PLFEED Discord\, PLFEED Group\, PLFEED X\n', $ev[$post]['DESCRIPTION']);

        $this->assertSame('Call the paper', $ev[$press]['SUMMARY']);
        $this->assertSame('20270315', $ev[$press]['DTSTART;VALUE=DATE'], 'Untimed items are all-day');
        $this->assertSame('20270316', $ev[$press]['DTEND;VALUE=DATE']);
        $this->assertStringStartsWith('Press outreach\n', $ev[$press]['DESCRIPTION']);

        $this->assertSame('Private item', $ev[$private]['SUMMARY'], 'Even for its own team: feeds are read by outside services');
        $this->assertStringStartsWith('Private item\n', $ev[$private]['DESCRIPTION']);
    }

    public function testASocialPostsEventLinksToItsKit(): void
    {
        $post = $this->planItem($this->K, $this->Y, $this->yOfficer, ['title' => 'Post', 'plan_date' => '2027-03-12']);
        $print = $this->planItem($this->K, $this->Y, $this->yOfficer, ['type' => 'print', 'status' => 'todo', 'title' => 'Flyer', 'plan_date' => '2027-03-13']);
        $ics = $this->render($this->tokenOf($this->feedAs($this->memberY)->enable('scope', $this->K, $this->Y)['Url']));
        $ev = $this->events($ics);

        $postUrl = ImpSuite::publicUrl('ImpPlan/item/p' . $this->Y . '&id=' . $post . '&kit=1');
        $this->assertSame($postUrl, $ev[$post]['URL']);
        $this->assertStringEndsWith('&kit=1', $ev[$post]['URL']);
        $this->assertStringEndsWith('\n' . $postUrl, $ev[$post]['DESCRIPTION']);
        $printUrl = ImpSuite::publicUrl('ImpPlan/item/p' . $this->Y . '&id=' . $print);
        $this->assertSame($printUrl, $ev[$print]['URL']);
        $this->assertStringNotContainsString('kit=1', $ev[$print]['URL']);
        $this->assertStringEndsWith('\n' . $printUrl, $ev[$print]['DESCRIPTION']);

        $base = ImpSuite::publicBase();
        $this->assertNotSame('', $base);
        preg_match_all('#https?://[^\s\\\\]+#', $this->unfold($ics), $m);
        $this->assertNotEmpty($m[0]);
        foreach ($m[0] as $link) {
            $this->assertStringStartsWith($base, $link);
        }
        $host = (string) parse_url($base, PHP_URL_HOST);
        $this->assertStringContainsString('UID:imp-plan-' . $post . '@' . ($host === '' ? 'ork' : $host), $ics);
    }

    public function testWindowBounds(): void
    {
        $in = [];
        $out = [];
        $out[] = $this->planItem($this->K, $this->Y, $this->yOfficer, ['title' => 'Too old', 'plan_date' => '2027-02-07']);
        $in[] = $this->planItem($this->K, $this->Y, $this->yOfficer, ['title' => 'Oldest', 'plan_date' => '2027-02-08']);
        $in[] = $this->planItem($this->K, $this->Y, $this->yOfficer, ['title' => 'Posted', 'plan_date' => '2027-03-01', 'status' => 'posted']);
        $out[] = $this->planItem($this->K, $this->Y, $this->yOfficer, ['title' => 'Skipped', 'plan_date' => '2027-03-11', 'status' => 'skipped']);
        $in[] = $this->planItem($this->K, $this->Y, $this->yOfficer, ['title' => 'Farthest', 'plan_date' => '2027-09-06']);
        $out[] = $this->planItem($this->K, $this->Y, $this->yOfficer, ['title' => 'Too far', 'plan_date' => '2027-09-07']);
        $out[] = $this->planItem($this->K, $this->Z, $this->yOfficer, ['title' => 'Other park', 'plan_date' => '2027-03-11']);

        $ics = $this->render($this->tokenOf($this->feedAs($this->memberY)->enable('scope', $this->K, $this->Y)['Url']));
        $this->assertSame($in, $this->uids($ics));
    }

    public function testLastUsedIsStampedAtMostHourly(): void
    {
        $token = $this->tokenOf($this->feedAs($this->memberY)->enable('scope', $this->K, $this->Y)['Url']);
        $last = fn () => $this->scalar('SELECT last_used_at FROM ' . DB_PREFIX . "imp_plan_feed WHERE token = '{$token}'");
        $this->assertNull($last());
        $this->assertNotNull((new ImpPlanFeed())->render($token, '2027-03-10 15:00:00'));
        $this->assertSame('2027-03-10 15:00:00', $last());
        (new ImpPlanFeed())->render($token, '2027-03-10 15:30:00');
        $this->assertSame('2027-03-10 15:00:00', $last());
        (new ImpPlanFeed())->render($token, '2027-03-10 16:00:01');
        $this->assertSame('2027-03-10 16:00:01', $last());
    }

    // -----------------------------------------------------------------------
    // ics (pure)
    // -----------------------------------------------------------------------

    public function testIcsFoldsAt75OctetsEscapesAndUsesCrlf(): void
    {
        $long = str_repeat('Banner and blades, ', 8) . 'é' . str_repeat('ü', 40);
        $ics = ImpPlanFeed::ics([
            ['Id' => 7, 'Title' => 'A; B, C \\ D' . "\n" . 'E', 'Description' => $long, 'Url' => 'https://ork.example/index.php?Route=ImpPlan/item/p1&id=7&kit=1',
             'AllDay' => false, 'StartUtc' => '2027-03-13 00:30:00', 'StampUtc' => '2027-03-01 08:00:00'],
            ['Id' => 8, 'Title' => 'All day', 'Description' => '', 'Url' => '', 'AllDay' => true, 'Date' => '2027-12-31', 'StampUtc' => ''],
            ['Id' => 9, 'Title' => 'Bad date', 'AllDay' => true, 'Date' => 'soon'],
            ['Id' => 10, 'Title' => 'Bad time', 'AllDay' => false, 'StartUtc' => 'later'],
        ], 'Plan, the; "best"', 'ork.example');

        $this->assertStringEndsWith("END:VCALENDAR\r\n", $ics);
        $this->assertSame(0, preg_match("/(?<!\r)\n/", $ics), 'Every line ends in CRLF');
        foreach (explode("\r\n", rtrim($ics, "\r\n")) as $line) {
            $this->assertLessThanOrEqual(75, strlen($line), 'Folded at 75 octets: ' . $line);
            $this->assertTrue(mb_check_encoding($line, 'UTF-8'), 'Never folded inside a character');
        }
        $this->assertStringStartsWith("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//ORK//IMP Planner//EN\r\n", $ics);
        $this->assertStringContainsString("X-WR-CALNAME:Plan\\, the\\; \"best\"\r\n", $ics);

        $unfolded = $this->unfold($ics);
        $this->assertStringContainsString("\r\nSUMMARY:A\\; B\\, C \\\\ D\\nE\r\n", $unfolded);
        $this->assertStringContainsString("\r\nDESCRIPTION:" . str_replace(',', '\\,', $long) . "\r\n", $unfolded);
        $this->assertStringContainsString("\r\nURL:https://ork.example/index.php?Route=ImpPlan/item/p1&id=7&kit=1\r\n", $unfolded);
        $this->assertStringContainsString("\r\nUID:imp-plan-7@ork.example\r\nDTSTAMP:20270301T080000Z\r\nDTSTART:20270313T003000Z\r\nDTEND:20270313T010000Z\r\n", $unfolded);
        $this->assertStringContainsString("\r\nUID:imp-plan-8@ork.example\r\nDTSTAMP:19700101T000000Z\r\nDTSTART;VALUE=DATE:20271231\r\nDTEND;VALUE=DATE:20280101\r\nSUMMARY:All day\r\nEND:VEVENT\r\n", $unfolded);
        $this->assertStringNotContainsString('imp-plan-9@', $unfolded);
        $this->assertStringNotContainsString('imp-plan-10@', $unfolded);
        $this->assertSame(2, substr_count($ics, 'BEGIN:VEVENT'));

        $empty = ImpPlanFeed::ics([], 'Empty', '');
        $this->assertSame("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//ORK//IMP Planner//EN\r\nCALSCALE:GREGORIAN\r\nMETHOD:PUBLISH\r\nX-WR-CALNAME:Empty\r\nEND:VCALENDAR\r\n", $empty);
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function feedAs(int $uid): ImpPlanFeed
    {
        $f = new ImpPlanFeed();
        $f->setActor($uid);
        return $f;
    }

    private function render(string $token): ?string
    {
        return (new ImpPlanFeed())->render($token, self::NOW);
    }

    private function tokenOf(string $url): string
    {
        $this->assertSame(1, preg_match('#/feed/([0-9a-f]{40})\.ics$#', $url, $m), $url);
        return $m[1];
    }

    private function grantMember(int $k, int $p, int $uid): void
    {
        $this->pdo->prepare('INSERT IGNORE INTO ' . DB_PREFIX . "imp_member (kingdom_id, park_id, mundane_id, role, granted_by, granted_at)
                              VALUES (?, ?, ?, 'member', 0, NOW())")->execute([$k, $p, $uid]);
    }

    private function revokeMember(int $k, int $p, int $uid): void
    {
        $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'imp_member WHERE kingdom_id = ? AND park_id = ? AND mundane_id = ?')->execute([$k, $p, $uid]);
    }

    private function disableImp(int $k): void
    {
        $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'imp_enabled WHERE kingdom_id = ?')->execute([$k]);
    }

    private function linkChannel(int $itemId, int $channelId): void
    {
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_plan_item_channel (imp_plan_item_id, imp_plan_channel_id, caption_override) VALUES (?, ?, '')")
            ->execute([$itemId, $channelId]);
    }

    private function unfold(?string $ics): string
    {
        return str_replace("\r\n ", '', (string) $ics);
    }

    private function escaped(string $s): string
    {
        return str_replace(['\\', ';', ','], ['\\\\', '\\;', '\\,'], $s);
    }

    /** @return list<int> item ids in feed order */
    private function uids(?string $ics): array
    {
        $this->assertNotNull($ics);
        preg_match_all('/^UID:imp-plan-(\d+)@/m', $this->unfold($ics), $m);
        return array_map('intval', $m[1]);
    }

    /** @return array<int, array<string, string>> item id => property => value */
    private function events(?string $ics): array
    {
        $this->assertNotNull($ics);
        $out = [];
        $cur = null;
        foreach (explode("\r\n", $this->unfold($ics)) as $line) {
            if ($line === 'BEGIN:VEVENT') {
                $cur = [];
            } elseif ($line === 'END:VEVENT') {
                $this->assertSame(1, preg_match('/^imp-plan-(\d+)@/', $cur['UID'] ?? '', $m));
                $out[(int) $m[1]] = $cur;
                $cur = null;
            } elseif ($cur !== null && ($i = strpos($line, ':')) !== false) {
                $cur[substr($line, 0, $i)] = substr($line, $i + 1);
            }
        }
        return $out;
    }
}

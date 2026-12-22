<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Support/BeltlineFixture.php';

/** Write-in custom alias titles (design addendum): request, confirm, readers, refusals, end, promotion. */
final class BeltlineCustomAliasTest extends TestCase
{
    private BeltlineFixture $f;
    /** @var list<int> temp kingdomaward rows to delete */
    private array $tempKa = [];
    /** @var list<array{0: int, 1: int}> Custom Title kingdomaward rows hidden for a test: [kingdomaward_id, kingdom_id] */
    private array $hiddenKa = [];

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        unset($_SESSION['is_authorized_mundane_id']);
        Legend::clearMemo();
        $this->f = BeltlineFixture::create();
        if ($this->customKa() === 0 || $this->customAwardId() === 0) {
            $this->markTestSkipped('Sandbox kingdom has no Custom Title.');
        }
    }

    protected function tearDown(): void
    {
        unset($_SESSION['is_authorized_mundane_id']);
        if (isset($this->f)) {
            foreach ($this->hiddenKa as [$id, $kingdom]) {
                $this->f->pdo()->exec('UPDATE ' . DB_PREFIX . 'kingdomaward SET kingdom_id = ' . (int) $kingdom . ' WHERE kingdomaward_id = ' . (int) $id);
            }
            $this->f->cleanup();
            foreach ($this->tempKa as $id) {
                $this->f->pdo()->exec('DELETE FROM ' . DB_PREFIX . 'kingdomaward WHERE kingdomaward_id = ' . (int) $id);
            }
        }
    }

    private function customAwardId(): int
    {
        return (int) $this->f->pdo()->query('SELECT award_id FROM ' . DB_PREFIX . "award WHERE name = 'Custom Title' AND officer_role = 'none' ORDER BY award_id LIMIT 1")->fetchColumn();
    }

    private function customKa(): int
    {
        return $this->f->ka($this->customAwardId(), false);
    }

    private function sponsor(string $peerage, string $suffix = 'ck'): int
    {
        $k = $this->f->player($suffix);
        $this->f->grant($k, $this->f->awardIdFor($peerage));

        return $k;
    }

    /** Request (sponsor asks) and confirm (associate answers); returns [requestId, awardsId]. */
    private function link(int $sponsor, int $assoc, string $name, string $peerage): array
    {
        $r = Beltline::request($sponsor, 'associate', $assoc, 0, '2019-05-01', '', $name, $peerage);
        $this->assertSame(0, $r['Status'], json_encode($r));
        $id = (int) $r['Request']['RequestId'];
        $c = Beltline::confirm($assoc, $id);
        $this->assertSame(0, $c['Status'], json_encode($c));

        return [$id, (int) $this->f->requestRow($id)['awards_id']];
    }

    private function assertRefused(array $r, int $status, string $code): void
    {
        $this->assertSame($status, $r['Status'], json_encode($r));
        $this->assertSame($code, $r['Code'], json_encode($r));
    }

    /** @return array<string, mixed> */
    private function peersFor(int $p): array
    {
        $token = $this->f->legend->addSession($p);
        unset($_SESSION['is_authorized_mundane_id']);

        return (new Player())->GetBeltlineForPlayer(['Token' => $token, 'MundaneId' => $p]);
    }

    /** @return list<array<string, mixed>> */
    private function relFor(string $mode, int $recipient): array
    {
        $req = ['KingdomId' => $this->f->kingdom];
        if ($mode !== '') {
            $req['Mode'] = $mode;
        }
        $rels = (new Report())->BeltlineData($req)['Relationships'];

        return array_values(array_filter($rels, static fn (array $r): bool => (int) $r['RecipientId'] === $recipient));
    }

    /** @return array<string, array{0: string, 1: string, 2: int}> sponsor peerage, alias peerage, base award */
    public static function ranks(): array
    {
        return [
            'squire'      => ['Knight', 'Squire', 16],
            'man-at-arms' => ['Knight', 'Man-At-Arms', 14],
            'page'        => ['Knight', 'Page', 15],
            'apprentice'  => ['Paragon', 'Apprentice', 203],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('ranks')]
    public function test_request_and_confirm_each_rank(string $sponsorPeerage, string $alias, int $base): void
    {
        $k = $this->sponsor($sponsorPeerage);
        $p = $this->f->player('cp');
        $name = 'Valkyrie-at-Arms';
        $r = Beltline::request($k, 'associate', $p, 0, '2019-05-01', 'note', $name, $alias);
        $this->assertSame(0, $r['Status'], json_encode($r));
        $req = $r['Request'];
        $this->assertSame($name, $req['CustomName']);
        $this->assertSame($alias, $req['AliasPeerage']);
        $this->assertSame($name, $req['TitleName']);
        $this->assertSame($alias, $req['Peerage']);
        $row = $this->f->requestRow((int) $req['RequestId']);
        $this->assertSame($name, $row['custom_name']);
        $this->assertSame((string) $base, (string) $row['alias_award_id']);
        $this->assertSame((string) $this->customKa(), (string) $row['kingdomaward_id']);
        $this->assertSame((string) $this->customAwardId(), (string) $row['award_id']);
        $this->assertStringStartsWith("$k:$p:" . $this->customAwardId() . ':', (string) $row['pending_key']);
        $this->assertLessThanOrEqual(48, strlen((string) $row['pending_key']));
        $n = $this->f->notices($p, 'beltline_request');
        $this->assertCount(1, $n);
        $this->assertStringContainsString($name, (string) $n[0]['message']);
        $this->assertSame('incoming', Beltline::pendingFor($p)['Incoming'][0]['Direction']);
        $this->assertSame($name, Beltline::pendingFor($p)['Incoming'][0]['CustomName']);

        $c = Beltline::confirm($p, (int) $req['RequestId']);
        $this->assertSame(0, $c['Status'], json_encode($c));
        $this->assertSame($name, $c['Association']['TitleName']);
        $this->assertSame($alias, $c['Association']['Peerage']);
        $awards = $this->f->awardRow((int) $this->f->requestRow((int) $req['RequestId'])['awards_id']);
        $this->assertSame($name, $awards['custom_name']);
        $this->assertSame((string) $base, (string) $awards['alias_award_id']);
        $this->assertSame((string) $this->customAwardId(), (string) $awards['award_id']);
        $this->assertSame((string) $this->customKa(), (string) $awards['kingdomaward_id']);
        $this->assertSame((string) $p, (string) $awards['mundane_id']);
        $this->assertSame((string) $k, (string) $awards['given_by_id']);
        $this->assertSame('0', (string) $awards['revoked']);
        $this->assertCount(1, $this->f->notices($k, 'beltline_confirmed'));
        $this->assertStringContainsString($name, (string) $this->f->notices($k, 'beltline_confirmed')[0]['message']);

        $peers = Beltline::forPlayer($p)['Peers'];
        $this->assertCount(1, $peers);
        $this->assertSame($name, $peers[0]['TitleName']);
        $this->assertSame($alias, $peers[0]['Peerage']);
        $assoc = Beltline::forPlayer($k)['Associates'];
        $this->assertSame($name, $assoc[0]['TitleName']);
        $this->assertSame($name, $this->peersFor($p)['Peers'][0]['TitleName']);
        $this->assertSame($alias, $this->peersFor($p)['Peers'][0]['Peerage']);
    }

    public function test_report_modes_see_the_effective_peerage(): void
    {
        $k = $this->sponsor('Knight');
        foreach (['Squire', 'Man-At-Arms', 'Page'] as $i => $alias) {
            $p = $this->f->player('cq' . $i);
            $this->link($k, $p, "Custom $alias One", $alias);
            $rels = $this->relFor('', $p);
            $this->assertCount(1, $rels, $alias);
            $this->assertSame([], $this->relFor('Paragon', $p), $alias);
        }
        $pg = $this->sponsor('Paragon', 'cg');
        $a = $this->f->player('ca');
        $this->link($pg, $a, 'Student of Light', 'Apprentice');
        $this->assertCount(1, $this->relFor('Paragon', $a));
        $this->assertSame([], $this->relFor('', $a));
    }

    public function test_ineligible_sponsor_is_refused_at_request_and_confirm(): void
    {
        $sq = $this->sponsor('Squire');
        $p = $this->f->player('cp');
        $text = Award::BeltlineSponsorIneligibleText('Apprentice', (string) $this->f->pdo()->query('SELECT persona FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ' . $sq)->fetchColumn());
        $r = Beltline::request($sq, 'associate', $p, 0, '2019-05-01', '', 'Student of Light', 'Apprentice');
        $this->assertRefused($r, 1, 'sponsor_not_eligible');
        $this->assertSame($text, $r['Error']);
        $this->assertSame(0, $this->f->legend->count('beltline_request', "sponsor_id = $sq"));

        // The sponsor loses the qualifying award while a request is pending: confirm refuses.
        $k = $this->f->player('ck2');
        $g = $this->f->grant($k, $this->f->awardIdFor('Knight'));
        $q = Beltline::request($k, 'associate', $p, 0, '2019-05-01', '', 'Shield Maiden', 'Squire');
        $this->assertSame(0, $q['Status'], json_encode($q));
        $this->f->revoke($g);
        $this->assertRefused(Beltline::confirm($p, (int) $q['Request']['RequestId']), 1, 'sponsor_not_eligible');
        $this->assertSame('pending', $this->f->requestRow((int) $q['Request']['RequestId'])['status']);
        $this->assertSame(0, $this->f->awardCount($p));
    }

    public function test_bad_names_are_refused(): void
    {
        $k = $this->sponsor('Knight');
        $p = $this->f->player('cp');
        foreach (['Ab', str_repeat('a', 61), '<script>alert(1)</script>', '⚔️⚔️⚔️', '12345', 'Page; DROP', '   '] as $bad) {
            $r = Beltline::request($k, 'associate', $p, 0, '2019-05-01', '', $bad, 'Squire');
            $code = trim($bad) === '' ? 'bad_title' : 'bad_custom_name';
            $this->assertRefused($r, 1, $code);
        }
        $this->assertSame(0, $this->f->legend->count('beltline_request', "sponsor_id = $k"));
        $this->assertCount(0, $this->f->notices($p, 'beltline_request'));
    }

    public function test_mixed_or_incomplete_modes_are_bad_title(): void
    {
        $k = $this->sponsor('Knight');
        $p = $this->f->player('cp');
        $ka = $this->f->ka(16);
        $this->assertRefused(Beltline::request($k, 'associate', $p, $ka, '2019-05-01', '', 'Shield Maiden', 'Squire'), 1, 'bad_title');
        $this->assertRefused(Beltline::request($k, 'associate', $p, $ka, '2019-05-01', '', 'Shield Maiden', ''), 1, 'bad_title');
        $this->assertRefused(Beltline::request($k, 'associate', $p, $ka, '2019-05-01', '', '', 'Squire'), 1, 'bad_title');
        $this->assertRefused(Beltline::request($k, 'associate', $p, 0, '2019-05-01', '', 'Shield Maiden', ''), 1, 'bad_title');
        $this->assertRefused(Beltline::request($k, 'associate', $p, 0, '2019-05-01', '', 'Shield Maiden', 'Lords-Page'), 1, 'bad_title');
        $this->assertRefused(Beltline::request($k, 'associate', $p, 0, '2019-05-01', '', 'Shield Maiden', 'Knight'), 1, 'bad_title');
        $this->assertRefused(Beltline::request($k, 'associate', $p, 0, '2019-05-01', '', '', ''), 1, 'bad_title');
        $this->assertSame(0, $this->f->legend->count('beltline_request', "sponsor_id = $k"));
    }

    public function test_duplicate_pending_and_distinct_names(): void
    {
        $k = $this->sponsor('Knight');
        $p = $this->f->player('cp');
        $first = Beltline::request($k, 'associate', $p, 0, '2019-05-01', '', 'Valkyrie-at-Arms', 'Man-At-Arms');
        $this->assertSame(0, $first['Status'], json_encode($first));
        $this->assertRefused(Beltline::request($k, 'associate', $p, 0, '2019-05-01', '', 'valkyrie-AT-arms', 'Man-At-Arms'), 1, 'already_pending');
        // The associate asking the same thing in reverse hits the other side's message.
        $this->assertRefused(Beltline::request($p, 'peer', $k, 0, '2019-05-01', '', 'Valkyrie-at-Arms', 'Man-At-Arms'), 1, 'incoming_exists');
        // A different name for the same pair is a different request.
        $second = Beltline::request($k, 'associate', $p, 0, '2019-05-01', '', 'Wizard-at-Arms', 'Man-At-Arms');
        $this->assertSame(0, $second['Status'], json_encode($second));
        $keys = [$this->f->requestRow((int) $first['Request']['RequestId'])['pending_key'], $this->f->requestRow((int) $second['Request']['RequestId'])['pending_key']];
        $this->assertNotSame($keys[0], $keys[1]);
    }

    public function test_confirmed_duplicate_is_refused(): void
    {
        $k = $this->sponsor('Knight');
        $p = $this->f->player('cp');
        $this->link($k, $p, 'Valkyrie-at-Arms', 'Man-At-Arms');
        $this->assertRefused(Beltline::request($k, 'associate', $p, 0, '2019-05-01', '', 'valkyrie-at-arms', 'Man-At-Arms'), 1, 'already_recorded');
        $this->assertRefused(Beltline::request($k, 'associate', $p, $this->f->ka(14), '2019-05-01', '', '', ''), 1, 'already_recorded');
    }

    public function test_kingdom_without_custom_title(): void
    {
        $k = $this->sponsor('Knight');
        $p = $this->f->player('cp');
        $ka = $this->customKa();
        $kingdom = $this->f->kingdom;
        $this->f->pdo()->exec('UPDATE ' . DB_PREFIX . 'kingdomaward SET kingdom_id = 0 WHERE kingdomaward_id = ' . $ka);
        $this->hiddenKa[] = [$ka, $kingdom];
        $this->assertSame(0, $this->f->ka($this->customAwardId(), false));
        $this->assertRefused(Beltline::request($k, 'associate', $p, 0, '2019-05-01', '', 'Valkyrie-at-Arms', 'Man-At-Arms'), 1, 'no_custom_title');
        $o = Beltline::options($k, 'associate', $p);
        $this->assertSame(0, $o['Status']);
        $this->assertFalse($o['CustomAlias']['available']);
        $this->assertCount(4, $o['CustomAlias']['ranks']);
    }

    public function test_options_block(): void
    {
        $k = $this->sponsor('Knight');
        $p = $this->f->player('cp');
        $o = Beltline::options($k, 'associate', $p);
        $c = $o['CustomAlias'];
        $this->assertTrue($c['available']);
        $this->assertSame(3, $c['minLength']);
        $this->assertSame(60, $c['maxLength']);
        $this->assertSame(['Squire', 'Man-At-Arms', 'Page', 'Apprentice'], array_column($c['ranks'], 'Peerage'));
        $this->assertSame([16, 14, 15, 203], array_column($c['ranks'], 'BaseAwardId'));
        $this->assertSame([true, true, true, false], array_column($c['ranks'], 'Allowed'));
        $this->assertSame('', $c['ranks'][0]['Reason']);
        $this->assertStringContainsString('Paragon', $c['ranks'][3]['Reason']);

        // Same Reason text as the kingdom title list.
        $ap = array_values(array_filter($o['Titles'], static fn (array $t): bool => $t['Peerage'] === 'Apprentice'));
        $this->assertSame($ap[0]['Reason'], $c['ranks'][3]['Reason']);

        // Shell cases still carry the block, unavailable.
        $self = Beltline::options($k, 'associate', $k);
        $this->assertFalse($self['CustomAlias']['available']);
        $this->assertCount(4, $self['CustomAlias']['ranks']);
        $nobody = $this->f->player('cn');
        $shell = Beltline::options($nobody, 'associate', $p);
        $this->assertNotNull($shell['Blocked']);
        $this->assertFalse($shell['CustomAlias']['available']);
        $this->assertCount(4, $shell['CustomAlias']['ranks']);
    }

    public function test_end_reasons_unchanged_and_notice_names_alias(): void
    {
        $k = $this->sponsor('Knight');
        $p = $this->f->player('cp');
        [, $awardsId] = $this->link($k, $p, 'Valkyrie-at-Arms', 'Man-At-Arms');
        $e = Beltline::end($p, $awardsId);
        $this->assertSame(0, $e['Status'], json_encode($e));
        $this->assertSame('Relinquished by recipient', $e['Reason']);
        $row = $this->f->awardRow($awardsId);
        $this->assertSame('Relinquished by recipient', $row['revocation']);
        $this->assertSame('1', (string) $row['revoked']);
        $n = $this->f->notices($k, 'beltline_relinquished');
        $this->assertStringContainsString('Valkyrie-at-Arms', (string) $n[0]['message']);
        $this->assertSame([], Beltline::forPlayer($p)['Peers']);

        [, $a2] = $this->link($k, $p, 'Wizard-at-Arms', 'Man-At-Arms');
        $this->assertSame('Released by sponsor', Beltline::end($k, $a2)['Reason']);
    }

    public function test_decline_and_withdraw_notices_use_the_write_in(): void
    {
        $k = $this->sponsor('Knight');
        $p = $this->f->player('cp');
        $r = Beltline::request($k, 'associate', $p, 0, '2019-05-01', '', 'Valkyrie-at-Arms', 'Man-At-Arms');
        $this->assertSame(0, Beltline::decline($p, (int) $r['Request']['RequestId'])['Status']);
        $n = $this->f->notices($k, 'beltline_declined');
        $this->assertCount(1, $n);
        $this->assertStringContainsString('Valkyrie-at-Arms', (string) $n[0]['message']);
        // Declined: asking again with the same name is in cooldown, a different name is not.
        $this->assertRefused(Beltline::request($k, 'associate', $p, 0, '2019-05-01', '', 'Valkyrie-at-Arms', 'Man-At-Arms'), 1, 'cooldown');
        $again = Beltline::request($k, 'associate', $p, 0, '2019-05-01', '', 'Wizard-at-Arms', 'Man-At-Arms');
        $this->assertSame(0, $again['Status'], json_encode($again));
        $this->assertSame(0, Beltline::withdraw($k, (int) $again['Request']['RequestId'])['Status']);
    }

    public function test_promotion_leaves_the_alias_row_alone(): void
    {
        $k = $this->sponsor('Knight');
        $p = $this->f->player('cp');
        [, $awardsId] = $this->link($k, $p, 'Valkyrie-at-Arms', 'Man-At-Arms');
        $before = $this->f->awardRow($awardsId);
        $this->f->grant($p, $this->f->awardIdFor('Knight'));
        $this->f->grant($p, $this->f->awardIdFor('Paragon'));
        $this->assertSame($before, $this->f->awardRow($awardsId));
        $peers = Beltline::forPlayer($p)['Peers'];
        $this->assertSame('Valkyrie-at-Arms', $peers[0]['TitleName']);
        $this->assertSame('Man-At-Arms', $peers[0]['Peerage']);
    }

    public function test_write_in_is_stored_unescaped_and_text_is_case_preserved(): void
    {
        $k = $this->sponsor('Knight');
        $p = $this->f->player('cp');
        $name = "Knight's Ward & Co.";
        $r = Beltline::request($k, 'associate', $p, 0, '2019-05-01', '', $name, 'Page');
        $this->assertSame(0, $r['Status'], json_encode($r));
        $this->assertSame($name, $this->f->requestRow((int) $r['Request']['RequestId'])['custom_name']);
    }
}

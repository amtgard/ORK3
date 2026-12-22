<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Support/BeltlineFixture.php';

final class BeltlineEligibilityTest extends TestCase
{
    private BeltlineFixture $f;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        Legend::clearMemo();
        $this->f = BeltlineFixture::create();
        if ($this->f->ka(16) === 0 || $this->f->ka(203) === 0 || $this->f->ka(14) === 0 || $this->f->ka(15) === 0) {
            $this->markTestSkipped('Sandbox kingdom lacks belt title kingdom awards.');
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->f)) {
            $this->f->cleanup();
        }
    }

    /** A Knight sponsor and a plain associate. */
    private function knightAndPlayer(): array
    {
        $k = $this->f->player('bk');
        $this->f->grant($k, $this->f->awardIdFor('Knight'));

        return [$k, $this->f->player('bp')];
    }

    /** Make $sponsor hold a rank: a peerage name, or an int base award id. */
    private function holds(int $sponsor, string|int $what): void
    {
        $this->f->grant($sponsor, is_int($what) ? $what : $this->f->awardIdFor($what));
    }

    public static function allowedPathways(): array
    {
        $out = [];
        $paths = [
            'Knight>Squire' => ['Knight', 16], 'Knight>MaA' => ['Knight', 14], 'Knight>Page' => ['Knight', 15],
            'Squire>MaA' => [16, 14], 'Squire>Page' => [16, 15], 'MaA>Page' => [14, 15], 'Paragon>Apprentice' => ['Paragon', 203],
        ];
        foreach ($paths as $name => [$holder, $award]) {
            foreach (['associate', 'peer'] as $side) {
                $out["$name/$side"] = [$holder, $award, $side];
            }
        }

        return $out;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('allowedPathways')]
    public function test_allowed_pathways(string|int $holder, int $awardId, string $side): void
    {
        $s = $this->f->player('es');
        $a = $this->f->player('ea');
        $this->holds($s, $holder);
        $ka = $this->f->ka($awardId);
        $r = $side === 'associate'
            ? Beltline::request($s, 'associate', $a, $ka, '2019-05-01', '')
            : Beltline::request($a, 'peer', $s, $ka, '2019-05-01', '');
        $this->assertSame(0, $r['Status'], json_encode($r));
    }

    public static function refusedPathways(): array
    {
        $out = [];
        $paths = [
            'Page>Squire' => [15, 16], 'Squire>Squire' => [16, 16], 'MaA>Squire' => [14, 16], 'MaA>MaA' => [14, 14],
            'Knight>Apprentice' => ['Knight', 203], 'Master>Squire' => ['Master', 16], 'Master>Page' => ['Master', 15],
            'Master>Apprentice' => ['Master', 203], 'LordsPage>Page' => [13, 15], 'Apprentice>Page' => [203, 15],
            'Paragon>Squire' => ['Paragon', 16], 'Nothing>Page' => [0, 15],
        ];
        foreach ($paths as $name => [$holder, $award]) {
            foreach (['associate', 'peer'] as $side) {
                $out["$name/$side"] = [$holder, $award, $side];
            }
        }

        return $out;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refusedPathways')]
    public function test_refused_pathways(string|int $holder, int $awardId, string $side): void
    {
        $s = $this->f->player('es');
        $a = $this->f->player('ea');
        if ($holder !== 0) {
            $this->holds($s, $holder);
        }
        $ka = $this->f->ka($awardId);
        $r = $side === 'associate'
            ? Beltline::request($s, 'associate', $a, $ka, '2019-05-01', '')
            : Beltline::request($a, 'peer', $s, $ka, '2019-05-01', '');
        $this->assertSame(1, $r['Status'], json_encode($r));
        $this->assertSame('sponsor_not_eligible', $r['Code']);
    }

    public function test_revoked_qualifying_award(): void
    {
        [$k, $p] = $this->knightAndPlayer();
        $id = (int) $this->f->pdo()->query('SELECT MAX(awards_id) FROM ' . DB_PREFIX . 'awards WHERE mundane_id = ' . $k)->fetchColumn();
        $this->f->revoke($id);
        $r = Beltline::request($k, 'associate', $p, $this->f->ka(16), '2019-05-01', '');
        $this->assertSame('sponsor_not_eligible', $r['Code'] ?? null, json_encode($r));
    }

    public function test_alias_counts(): void
    {
        $pdo = $this->f->pdo();
        $ka = (int) $pdo->query(
            'SELECT kingdomaward_id FROM ' . DB_PREFIX . 'kingdomaward WHERE kingdom_id = ' . $this->f->kingdom
            . " AND award_id = 14 AND name <> 'Man-at-Arms' AND is_title = 1 LIMIT 1"
        )->fetchColumn();
        $made = 0;
        if ($ka === 0) {
            // The sandbox has no alias: add one for this test and remove it after.
            $pdo->exec('INSERT INTO ' . DB_PREFIX . 'kingdomaward (kingdom_id, award_id, name, is_title) VALUES (' . $this->f->kingdom . ", 14, 'Woman-at-Arms BeltlineTest', 1)");
            $made = $ka = (int) $pdo->lastInsertId();
        }
        try {
            $s = $this->f->player('es');
            $a = $this->f->player('ea');
            $this->f->grant($s, 14, 0, '2015-06-01', $ka);
            $r = Beltline::request($s, 'associate', $a, $this->f->ka(15), '2019-05-01', '');
            $this->assertSame(0, $r['Status'], json_encode($r));
        } finally {
            if ($made > 0) {
                $this->f->cleanup();
                $pdo->exec('DELETE FROM ' . DB_PREFIX . 'kingdomaward WHERE kingdomaward_id = ' . $made);
            }
        }
    }

    public function test_disabled_kingdom_title_is_neither_offered_nor_accepted(): void
    {
        $pdo = $this->f->pdo();
        $has = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = '" . DB_PREFIX . "kingdomaward' AND column_name = 'disabled'")->fetchColumn();
        if ($has === 0) {
            $this->markTestSkipped('This database has no ork_kingdomaward.disabled column.');
        }
        $k = $this->f->player('ek');
        $this->f->grant($k, $this->f->awardIdFor('Knight'));
        $a = $this->f->player('ea');
        $ka = $this->f->ka(16);
        $r = Beltline::request($k, 'associate', $a, $ka, '2019-05-01', '');
        $this->assertSame(0, $r['Status'], json_encode($r));
        $pdo->exec('UPDATE ' . DB_PREFIX . 'kingdomaward SET disabled = 1 WHERE kingdomaward_id = ' . $ka);
        try {
            $ids = array_column(Beltline::options($k, 'associate', $this->f->player('eb'))['Titles'], 'KingdomAwardId');
            $this->assertNotContains($ka, $ids);
            $this->assertSame('bad_title', Beltline::request($k, 'associate', $this->f->player('ec'), $ka, '2019-05-01', '')['Code'] ?? '');
            $this->assertSame('bad_title', Beltline::confirm($a, $r['Request']['RequestId'])['Code'] ?? '');
        } finally {
            $pdo->exec('UPDATE ' . DB_PREFIX . 'kingdomaward SET disabled = 0 WHERE kingdomaward_id = ' . $ka);
        }
    }

    public function test_options_for_squire_sponsor(): void
    {
        $s = $this->f->player('es');
        $a = $this->f->player('ea');
        $this->holds($s, 16);
        $o = Beltline::options($s, 'associate', $a);
        $this->assertSame(0, $o['Status']);
        $this->assertNull($o['Blocked']);
        $persona = (string) $this->f->legend->value('mundane', 'persona', 'mundane_id = ' . $s);
        $byAward = [];
        foreach ($o['Titles'] as $t) {
            $this->assertNotSame(13, $t['AwardId']);
            $byAward[$t['AwardId']][] = $t;
        }
        foreach ([16 => 'Squire', 203 => 'Apprentice'] as $award => $rank) {
            foreach ($byAward[$award] as $t) {
                $this->assertFalse($t['Allowed']);
                $this->assertSame(Award::BeltlineSponsorIneligibleText($rank, $persona), $t['Reason']);
            }
        }
        foreach ([14, 15] as $award) {
            foreach ($byAward[$award] as $t) {
                $this->assertTrue($t['Allowed']);
                $this->assertSame('', $t['Reason']);
            }
        }
    }

    public function test_options_blocked_for_pageless_peer(): void
    {
        $page = $this->f->player('ep');
        $a = $this->f->player('ea');
        $this->holds($page, 15);
        $o = Beltline::options($a, 'peer', $page);
        $this->assertSame(0, $o['Status']);
        $this->assertNotNull($o['Blocked']);
        $this->assertSame([], $o['Titles']);
    }

    public function test_confirm_after_loss(): void
    {
        $s = $this->f->player('es');
        $a = $this->f->player('ea');
        $this->holds($s, 16);
        $squireRow = (int) $this->f->pdo()->query('SELECT MAX(awards_id) FROM ' . DB_PREFIX . 'awards WHERE mundane_id = ' . $s)->fetchColumn();
        $r = Beltline::request($s, 'associate', $a, $this->f->ka(15), '2019-05-01', '');
        $this->assertSame(0, $r['Status'], json_encode($r));
        $this->f->revoke($squireRow);
        $before = $this->f->awardCount($a);
        $c = Beltline::confirm($a, $r['Request']['RequestId']);
        $this->assertSame('sponsor_not_eligible', $c['Code'] ?? null, json_encode($c));
        $this->assertSame('pending', $this->f->requestRow($r['Request']['RequestId'])['status']);
        $this->assertSame($before, $this->f->awardCount($a));
    }

    public function test_sponsor_ranks(): void
    {
        [$k] = $this->knightAndPlayer();
        $this->f->grant($k, 16);
        $this->assertSame(['Squire', 'Man-At-Arms', 'Page'], Beltline::sponsorRanks($k));
        $m = $this->f->player('em');
        $this->f->grant($m, $this->f->awardIdFor('Master'));
        $this->assertSame([], Beltline::sponsorRanks($m));
        $p = $this->f->player('ep');
        $this->f->grant($p, $this->f->awardIdFor('Paragon'));
        $this->assertSame(['Apprentice'], Beltline::sponsorRanks($p));
    }

    public function test_holds_peerage(): void
    {
        [$k, $p] = $this->knightAndPlayer();
        $this->assertTrue(Beltline::holdsPeerage($k, 'Knight'));
        $this->assertFalse(Beltline::holdsPeerage($p, 'Knight'));
        $this->assertFalse(Beltline::holdsPeerage($k, 'Nonsense'));
        $this->f->grant($p, 16, $k);
        $this->assertTrue(Beltline::holdsPeerage($p, 'Squire'));
    }
}

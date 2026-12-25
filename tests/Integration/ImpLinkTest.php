<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * ImpLink: counted short links for printed codes. One code per design and
 * target, adopted by the design a download came before, counted by day
 * without bots, and always landing somewhere: the target, else the group's
 * page, else its kingdom's, else the front page. Org: kingdom K (IMP on) with
 * park X; an officer of X.
 */
final class ImpLinkTest extends TestCase
{
    use ImpPrintFixture;

    private const PHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 Safari/604.1';

    private ImpPrintQr $qr;

    private ImpLink $links;

    private int $k = 0;

    private int $x = 0;

    private int $officer = 0;

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->k = $this->kingdom('lkK');
        $this->x = $this->park($this->k, 'lkX');
        $this->impEnable($this->k);
        $this->officer = $this->player('lkO', $this->x, $this->k);
        $this->officer($this->officer, AUTH_PARK, $this->x, AUTH_CREATE);
        $this->qr = new ImpPrintQr();
        $this->qr->setActor($this->officer);
        $this->links = new ImpLink();
        $this->links->setActor($this->officer);
    }

    protected function tearDown(): void
    {
        $this->printCleanup();
        $this->tearDownFixture();
    }

    private function counted(array $target, int $designId = 0): array
    {
        $r = $this->qr->buildCounted($this->k, $this->x, $target, $designId);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        return $r;
    }

    public function testACodeIsShortAndKeepsThePageAsThePrintedAddress(): void
    {
        $q = $this->counted(['kind' => 'scope'])['Qr'];
        $this->assertMatchesRegularExpression('/^[2-9a-z]{7}$/', $q['Code']);
        $this->assertSame(ImpSuite::publicBase() . '?Route=Go/' . $q['Code'], $q['Payload']);
        $this->assertSame(ImpPrintQr::scopeUrl($this->k, $this->x), $q['Opens']);
        $this->assertSame(ImpPrintQr::scopeUrl($this->k, $this->x), $this->links->visit($q['Code'], self::PHONE));
    }

    public function testOneCodePerDesignAndTarget(): void
    {
        $d = $this->printDesign($this->k, $this->x, $this->officer);
        $a = $this->counted(['kind' => 'scope'], $d)['Qr']['Code'];
        $this->assertSame($a, $this->counted(['kind' => 'scope'], $d)['Qr']['Code']);
        $u = $this->counted(['kind' => 'url', 'url' => 'https://example.org/A'], $d)['Qr']['Code'];
        $this->assertNotSame($a, $u);
        $this->assertNotSame($u, $this->counted(['kind' => 'url', 'url' => 'https://example.org/a'], $d)['Qr']['Code']);
        $other = $this->printDesign($this->k, $this->x, $this->officer);
        $this->assertNotSame($a, $this->counted(['kind' => 'scope'], $other)['Qr']['Code']);
    }

    public function testOnlyCheckedTargetsGetACodeAndAContactCardStaysAsItIs(): void
    {
        foreach (['javascript:alert(1)', 'ftp://example.org/x', '//example.org'] as $bad) {
            $this->assertNotSame(0, $this->qr->buildCounted($this->k, $this->x, ['kind' => 'url', 'url' => $bad], 0)['Status'], $bad);
            $this->assertSame('', $this->links->codeFor('design', 0, $this->k, $this->x, ['Kind' => 'url', 'Url' => $bad]), $bad);
        }
        $this->assertSame('', $this->links->codeFor('other', 0, $this->k, $this->x, ['Kind' => 'url', 'Url' => 'https://example.org/']));
        $card = $this->counted(['kind' => 'vcard', 'vcard' => ['org' => 'Group', 'email' => 'a@example.org']])['Qr'];
        $this->assertSame('', $card['Code']);
        $this->assertStringStartsWith('BEGIN:VCARD', $card['Payload']);
    }

    public function testVisitsAreCountedPerDayWithoutBots(): void
    {
        $d = $this->printDesign($this->k, $this->x, $this->officer);
        $this->assertSame([], $this->links->visitsFor('design', [$d]));
        $code = $this->counted(['kind' => 'scope'], $d)['Qr']['Code'];
        $this->assertSame([$d => 0], $this->links->visitsFor('design', [$d]));
        foreach ([self::PHONE, self::PHONE, 'facebookexternalhit/1.1', 'Googlebot/2.1', 'curl/8.0', ''] as $agent) {
            $this->links->visit($code, $agent);
        }
        $this->links->visit($code, self::PHONE, true);   // a prefetch
        $this->links->visit(strtoupper($code), self::PHONE);
        $this->assertSame([$d => 3], $this->links->visitsFor('design', [$d]));
        $this->assertSame(3, $this->counted(['kind' => 'scope'], $d)['Scans']);
        $columns = $this->pdo->query('SHOW COLUMNS FROM ' . DB_PREFIX . 'imp_link_day')->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame(['imp_link_id', 'day', 'visits'], $columns);
    }

    public function testACodeDownloadedBeforeTheFirstSaveBecomesTheDesigns(): void
    {
        $code = $this->counted(['kind' => 'scope'])['Qr']['Code'];
        $d = $this->printDesign($this->k, $this->x, $this->officer);
        $stranger = new ImpLink();
        $stranger->setActor($this->player('lkN', $this->x, $this->k));
        $stranger->adopt('design', $d, $this->k, $this->x, [$code]);
        $this->assertSame([], $this->links->visitsFor('design', [$d]));
        $this->links->adopt('design', $d, $this->k, $this->x, [$code, 'nonsense', 5]);
        $this->assertSame($code, $this->counted(['kind' => 'scope'], $d)['Qr']['Code']);
    }

    public function testADesignOfAnotherGroupIsNotCounted(): void
    {
        $y = $this->park($this->k, 'lkY');
        $d = $this->printDesign($this->k, $y, $this->officer);
        $r = $this->counted(['kind' => 'scope'], $d);
        $this->assertNull($r['Scans']);
        $this->assertSame([], $this->links->visitsFor('design', [$d]));
    }

    public function testAGoneTargetLandsOnTheGroupThenItsKingdomThenTheFrontPage(): void
    {
        [$event] = $this->printEvent(['kingdom' => $this->k, 'park' => $this->x]);
        $code = $this->counted(['kind' => 'event', 'event_id' => $event])['Qr']['Code'];
        $this->assertSame(ImpPrintQr::eventUrl($event), $this->links->visit($code, self::PHONE));
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'event WHERE event_id = ' . $event);
        $this->assertSame(ImpPrintQr::scopeUrl($this->k, $this->x), $this->links->visit($code, self::PHONE));
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "park SET active = 'Retired' WHERE park_id = " . $this->x);
        $this->assertSame(ImpPrintQr::scopeUrl($this->k, 0), $this->links->visit($code, self::PHONE));
        foreach (['zzzzzzz', '', "x' OR 1=1", str_repeat('a', 500)] as $unknown) {
            $this->assertSame(ImpPrintQr::scopeUrl(0, 0), $this->links->visit($unknown, self::PHONE));
        }
    }

    public function testACodeWorksWithMarketingOffAndItsDesignDeleted(): void
    {
        $d = $this->printDesign($this->k, $this->x, $this->officer);
        $code = $this->counted(['kind' => 'url', 'url' => 'https://example.org/join'], $d)['Qr']['Code'];
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'imp_enabled WHERE kingdom_id = ' . $this->k);
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "imp_design SET status = 'deleted' WHERE imp_design_id = " . $d);
        $this->links->setActor(0);
        $this->assertSame('https://example.org/join', $this->links->visit($code, self::PHONE));
    }

    public function testAWebsiteCodeFollowsTheParksWebsite(): void
    {
        $set = $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'park SET url = ? WHERE park_id = ?');
        $set->execute(['https://old.example.org', $this->x]);
        $code = $this->counted(['kind' => 'website'])['Qr']['Code'];
        $set->execute(['https://new.example.org', $this->x]);
        $this->assertSame('https://new.example.org', $this->links->visit($code, self::PHONE));
        $set->execute(['', $this->x]);
        $this->assertSame('https://old.example.org', $this->links->visit($code, self::PHONE));
    }
}

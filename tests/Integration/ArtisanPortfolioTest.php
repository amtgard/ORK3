<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Artisan tags and the Artisan Portfolio: upload defaults, who may edit or
 * remove tags (AwardPhoto), declines, caps, player merge, and what the public
 * portfolio shows (ArtisanPortfolio). Skips without the sandbox database or
 * without ork_award_photo_artisan (db-migrations/2026-12-25-artisan-portfolio.sql).
 */
final class ArtisanPortfolioTest extends TestCase
{
    private CourtFixture $fx;

    private AwardPhoto $svc;

    private ArtisanPortfolio $folio;

    private int $k = 0;

    private int $p = 0;

    private int $ka = 0;

    private int $awardId = 0;

    /** @var list<int> every player this test made */
    private array $people = [];

    /** @var list<string> */
    private array $tmp = [];

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Sandbox database not reachable.');
        }
        if (!function_exists('imagecreatetruecolor')) {
            $this->markTestSkipped('GD is not available.');
        }
        $this->fx = CourtFixture::create();
        $has = (int) $this->fx->pdo()->query(
            "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()
              AND table_name = '" . DB_PREFIX . "award_photo_artisan'"
        )->fetchColumn();
        if ($has === 0) {
            $this->markTestSkipped('Sandbox lacks ork_award_photo_artisan (2026-12-25-artisan-portfolio.sql).');
        }
        $this->k = $this->fx->firstKingdomId();
        $this->p = $this->fx->firstParkId($this->k);
        $ka      = $this->fx->firstKingdomAwardId($this->k);
        if (!$ka || $this->p <= 0) {
            $this->markTestSkipped('No park / kingdomaward in the sandbox kingdom.');
        }
        $this->ka      = (int) $ka['kingdomaward_id'];
        $this->awardId = (int) $ka['award_id'];
        $this->svc     = Ork3::$Lib->awardphoto;
        $this->folio   = Ork3::$Lib->artisanportfolio;
        Legend::clearMemo();
        unset($_SESSION['is_authorized_mundane_id']);
    }

    protected function tearDown(): void
    {
        unset($_SESSION['is_authorized_mundane_id']);
        foreach ($this->tmp as $f) {
            @unlink($f);
        }
        if (!isset($this->fx)) {
            return;
        }
        $pdo = $this->fx->pdo();
        if ($this->people) {
            $in    = implode(',', $this->people);
            $where = "created_by IN ($in) OR portfolio_mundane_id IN ($in)";
            foreach ($pdo->query('SELECT * FROM ' . DB_PREFIX . "award_photo WHERE $where")->fetchAll(PDO::FETCH_ASSOC) as $row) {
                @unlink(DIR_AWARD_PHOTO . AwardPhoto::fileName($row));
                @unlink(DIR_AWARD_PHOTO . AwardPhoto::smallFileName($row));
                $pdo->exec('DELETE FROM ' . DB_PREFIX . 'award_photo_artisan WHERE award_photo_id = ' . (int) $row['award_photo_id']);
            }
            $pdo->exec('DELETE FROM ' . DB_PREFIX . "award_photo WHERE $where");
            $pdo->exec('DELETE FROM ' . DB_PREFIX . "awards WHERE mundane_id IN ($in)");
            $pdo->exec('DELETE FROM ' . DB_PREFIX . "court_award_artisan WHERE mundane_id IN ($in)");
        }
        $this->fx->cleanup();
        Legend::clearMemo();
    }

    // ---- helpers ----------------------------------------------------------

    private function person(string $tag): array
    {
        $p = $this->fx->createPlayerWithToken('art-' . $tag, $this->k, $this->p);
        $this->people[] = (int) $p['mundane_id'];

        return $p;
    }

    /** @return array<string, array> recipient, author, officer, outsider, maker, helper */
    private function cast(): array
    {
        $c = [];
        foreach (['recipient', 'author', 'officer', 'outsider', 'maker', 'helper'] as $tag) {
            $c[$tag] = $this->person($tag);
        }
        $this->fx->insertScopedAuth($c['officer']['mundane_id'], $this->p, 0, 'create');

        return $c;
    }

    private function id(array $person): int
    {
        return (int) $person['mundane_id'];
    }

    private function rec(array $c, array $over = []): int
    {
        return $this->fx->createRecommendation(
            $this->id($c['recipient']),
            $this->ka,
            $this->awardId,
            ['rank' => 1, 'recommended_by_id' => $this->id($c['author'])] + $over
        );
    }

    /** Close a rec the way the grant path leaves it (or dismiss / restore it). */
    private function resolve(int $recId, ?string $resolution, int $by): void
    {
        $st = $this->fx->pdo()->prepare(
            'UPDATE ' . DB_PREFIX . 'recommendations SET resolution = ?, deleted_by = ?, deleted_at = ?
              WHERE recommendations_id = ?'
        );
        $st->execute([$resolution, $by > 0 ? $by : null, $by > 0 ? date('Y-m-d H:i:s') : null, $recId]);
    }

    private function award(array $c, int $revoked = 0): int
    {
        return $this->fx->createLedgerAward($this->id($c['recipient']), $this->ka, $this->awardId, 1, '', '', $revoked);
    }

    private function image(int $w = 400, int $h = 300): string
    {
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, imagecolorallocate($im, 200, 40, 40));
        $path = tempnam(sys_get_temp_dir(), 'art') . '.jpg';
        imagejpeg($im, $path, 90);
        imagedestroy($im);

        return $this->tmp[] = $path;
    }

    private function onRec(array $c, int $rec, ?string $artisans = null): array
    {
        return $this->ok($this->svc->addToRecommendation($this->id($c['author']), $rec, $this->image(), 'rec photo', $artisans));
    }

    private function onAward(array $c, int $award, ?string $artisans = null): array
    {
        return $this->ok($this->svc->addToAward($this->id($c['recipient']), $award, $this->image(), 'award photo', $artisans));
    }

    private function direct(array $owner, ?string $artisans = null, int $madeFor = 0): array
    {
        return $this->ok($this->svc->addToPortfolio($this->id($owner), $this->image(), 'mine', $artisans, $madeFor));
    }

    private function ok(array $r): array
    {
        $this->assertSame(0, (int) $r['Status'], $r['Error'] ?? '');

        return $r['Photo'] ?? [];
    }

    /** @return list<int> */
    private function tagged(int $photoId): array
    {
        return array_map('intval', $this->fx->pdo()->query(
            'SELECT mundane_id FROM ' . DB_PREFIX . "award_photo_artisan
              WHERE award_photo_id = $photoId AND declined_at IS NULL ORDER BY mundane_id"
        )->fetchAll(PDO::FETCH_COLUMN, 0));
    }

    /** @return list<int> */
    private function ids(array ...$people): array
    {
        $ids = array_map([$this, 'id'], $people);
        sort($ids);

        return $ids;
    }

    private function csv(array ...$people): string
    {
        return implode(',', array_map([$this, 'id'], $people));
    }

    /** Photo ids in $artisan's portfolio as $viewer sees it. @return array<int, array> */
    private function portfolio(array $artisan, ?array $viewer = null): array
    {
        $page = $this->folio->page($this->id($artisan), $viewer ? $this->id($viewer) : 0);
        $this->assertNotNull($page);
        $this->assertCount($page['Total'], $page['Items']);

        return array_column($page['Items'], null, 'PhotoId');
    }

    private function photoCount(): int
    {
        return (int) $this->fx->pdo()->query(
            'SELECT COUNT(*) FROM ' . DB_PREFIX . 'award_photo WHERE created_by IN (' . implode(',', $this->people) . ')'
        )->fetchColumn();
    }

    // ---- defaults ------------------------------------------------------------

    public function testRecPhotoDefaultsToTheRecipientAndAnEmptyListTagsNobody(): void
    {
        $c   = $this->cast();
        $rec = $this->rec($c);

        $byDefault = $this->onRec($c, $rec);
        $this->assertSame([['MundaneId' => $this->id($c['recipient']), 'Persona' => $c['recipient']['persona']]], $byDefault['Artisans']);
        $this->assertTrue($byDefault['ViewerCanDelete']);
        $this->assertFalse($byDefault['ViewerIsArtisan']);

        $nobody = $this->onRec($c, $rec, '');
        $this->assertSame([], $nobody['Artisans']);

        $chosen = $this->onRec($c, $rec, $this->csv($c['maker'], $c['author']));
        $this->assertSame($this->ids($c['maker'], $c['author']), $this->tagged($chosen['PhotoId']));
        $this->assertTrue($chosen['ViewerIsArtisan']);
    }

    public function testAwardPhotoDefaultsToTheCourtArtisans(): void
    {
        $c     = $this->cast();
        $bare  = $this->award($c);
        $this->assertSame([], $this->onAward($c, $bare)['Artisans']);

        $award = $this->award($c);
        $court = $this->fx->createCourt(['kingdom_id' => $this->k, 'park_id' => $this->p, 'status' => 'complete']);
        $line  = $this->fx->createAward($court, $this->id($c['recipient']), [
            'status'           => 'given',
            'scroll_maker_id'  => $this->id($c['maker']),
            'regalia_maker_id' => $this->id($c['helper']),
        ]);
        $pdo = $this->fx->pdo();
        $pdo->exec('UPDATE ' . DB_PREFIX . "court_award SET award_id = $award WHERE court_award_id = $line");
        foreach ([$c['helper'], $c['author']] as $who) {
            $pdo->exec('INSERT INTO ' . DB_PREFIX . "court_award_artisan (court_award_id, mundane_id, contribution)
                        VALUES ($line, " . $this->id($who) . ", 'helped')");
        }

        $expected = [$this->id($c['maker']), $this->id($c['helper']), $this->id($c['author'])];
        $this->assertSame($expected, array_column(Ork3::$Lib->awardprovenance->courtArtisans($award), 'MundaneId'));

        $info = Ork3::$Lib->awardprovenance->award_provenance($award, 0);
        $this->assertSame($expected, array_column($info['PhotoArtisans']['Defaults'], 'MundaneId'));
        $this->assertSame(
            ['MundaneId' => $this->id($c['recipient']), 'Persona' => $c['recipient']['persona']],
            $info['PhotoArtisans']['Recipient']
        );

        $photo = $this->onAward($c, $award);
        $this->assertSame($this->ids($c['maker'], $c['helper'], $c['author']), $this->tagged($photo['PhotoId']));

        // A court that is not finalized is not the record yet.
        $pdo->exec('UPDATE ' . DB_PREFIX . "court SET status = 'published' WHERE court_id = $court");
        $this->assertSame([], Ork3::$Lib->awardprovenance->courtArtisans($award));
    }

    // ---- direct uploads ---------------------------------------------------------

    public function testDirectUploadAlwaysTagsTheOwnerAndNamesWhoItWasMadeFor(): void
    {
        $c     = $this->cast();
        $photo = $this->direct($c['maker'], $this->csv($c['helper']), $this->id($c['recipient']));
        $this->assertSame($this->ids($c['maker'], $c['helper']), $this->tagged($photo['PhotoId']));
        $this->assertTrue($photo['ViewerCanDelete']);
        $this->assertTrue($photo['ViewerIsArtisan']);

        $item = $this->portfolio($c['maker'])[$photo['PhotoId']];
        $this->assertSame('portfolio', $item['Kind']);
        $this->assertSame($this->id($c['recipient']), $item['Context']['ForId']);
        $this->assertSame($c['recipient']['persona'], $item['Context']['ForPersona']);
        $this->assertSame('', $item['Context']['AwardName']);
        $this->assertNotSame('', $item['CreatedAt']);
        $this->assertFalse($item['ViewerCanDelete']);
        $this->assertArrayHasKey($photo['PhotoId'], $this->portfolio($c['helper']));

        // "For X" is blank on X's own page.
        $self = $this->direct($c['maker'], null, $this->id($c['maker']));
        $this->assertSame([$this->id($c['maker'])], $this->tagged($self['PhotoId']));
        $this->assertSame(0, $this->portfolio($c['maker'])[$self['PhotoId']]['Context']['ForId']);

        $bad = $this->svc->addToPortfolio($this->id($c['maker']), $this->image(), '', null, 999999999);
        $this->assertSame(4, $bad['Status']);
        $this->assertSame(5, $this->svc->addToPortfolio(0, $this->image(), '')['Status']);
        $this->assertSame(2, $this->photoCount());
    }

    public function testPortfolioDeleteAndTagRightsAreOwnerOfficerOrAdmin(): void
    {
        $c     = $this->cast();
        $photo = $this->direct($c['maker'], $this->csv($c['helper']));
        $pid   = $photo['PhotoId'];

        foreach (['helper', 'outsider', 'recipient'] as $who) {
            $this->assertSame(5, $this->svc->setArtisans($this->id($c[$who]), $pid, $this->csv($c[$who]))['Status'], $who);
            $this->assertSame(5, $this->svc->delete($this->id($c[$who]), $pid)['Status'], $who);
        }
        $this->assertSame($this->ids($c['maker'], $c['helper']), $this->tagged($pid));

        // The owner cannot be untagged, by anyone.
        $this->ok($this->svc->setArtisans($this->id($c['officer']), $pid, ''));
        $this->assertSame($this->ids($c['maker']), $this->tagged($pid));
        $self = $this->svc->untagMe($this->id($c['maker']), $pid);
        $this->assertSame(4, $self['Status']);
        $this->assertStringContainsString('Delete it', $self['Error']);

        $this->ok($this->svc->delete($this->id($c['officer']), $pid));
        $this->assertSame([], $this->tagged($pid));
        $left = (int) $this->fx->pdo()->query('SELECT COUNT(*) FROM ' . DB_PREFIX . "award_photo_artisan WHERE award_photo_id = $pid")->fetchColumn();
        $this->assertSame(0, $left);
    }

    public function testLegendPortfolioIsLocked(): void
    {
        $c     = $this->cast();
        $photo = $this->direct($c['maker']);
        $this->fx->pdo()->exec('UPDATE ' . DB_PREFIX . 'mundane SET is_legend = 1 WHERE mundane_id = ' . $this->id($c['maker']));
        Legend::clearMemo();

        foreach (['maker', 'officer'] as $who) {
            $this->assertSame(Legend::REFUSED, $this->svc->delete($this->id($c[$who]), $photo['PhotoId'])['Error'], $who);
            $this->assertSame(Legend::REFUSED, $this->svc->setArtisans($this->id($c[$who]), $photo['PhotoId'], '')['Error'], $who);
        }
        $this->assertSame(Legend::REFUSED, $this->svc->addToPortfolio($this->id($c['maker']), $this->image(), '')['Error']);
        // A Legend is still a valid tag target.
        $this->ok($this->svc->addToPortfolio($this->id($c['helper']), $this->image(), '', $this->csv($c['maker'])));
    }

    // ---- validation and caps --------------------------------------------------

    public function testUnknownOrTooManyArtisansChangeNothing(): void
    {
        $c     = $this->cast();
        $photo = $this->direct($c['maker'], $this->csv($c['helper']));
        $before = $this->tagged($photo['PhotoId']);
        $seven = $this->csv($c['maker'], $c['helper'], $c['outsider'], $c['author'], $c['officer'], $c['recipient'], $this->person('seventh'));

        foreach (['999999999', 'abc', '-4', $this->csv($c['outsider']) . ',999999999', $seven] as $list) {
            $r = $this->svc->setArtisans($this->id($c['maker']), $photo['PhotoId'], $list);
            $this->assertSame(4, $r['Status'], $list);
            $u = $this->svc->addToPortfolio($this->id($c['maker']), $this->image(), '', $list);
            $this->assertSame(4, $u['Status'], $list);
        }
        $this->assertSame($before, $this->tagged($photo['PhotoId']));
        $this->assertSame(1, $this->photoCount());

        $six = $this->csv($c['maker'], $c['helper'], $c['outsider'], $c['author'], $c['officer'], $c['recipient']);
        $this->assertCount(AwardPhoto::MAX_ARTISANS, $this->ok($this->svc->setArtisans($this->id($c['maker']), $photo['PhotoId'], $six))['Artisans']);
    }

    public function testPortfolioCapIsPerOwner(): void
    {
        $c     = $this->cast();
        $store = Ork3::$Lib->awardphotostore;
        for ($i = 0; $i < AwardPhoto::MAX_PER_PORTFOLIO - 1; $i++) {
            $store->insert('portfolio', $this->id($c['maker']), 'jpg', str_repeat('a', 16), 1, 1, '', $this->id($c['maker']));
        }
        $this->direct($c['maker']);
        $r = $this->svc->addToPortfolio($this->id($c['maker']), $this->image(), '');
        $this->assertSame(4, $r['Status']);
        $this->assertStringContainsString('200', $r['Error']);
        $this->direct($c['helper']);
    }

    // ---- who may touch tags ------------------------------------------------------

    public function testTagEditsFollowTheDeleteRule(): void
    {
        $c     = $this->cast();
        $photo = $this->onAward($c, $this->award($c), $this->csv($c['maker']));
        $pid   = $photo['PhotoId'];

        foreach (['outsider', 'maker', 'author'] as $who) {
            $this->assertSame(5, $this->svc->setArtisans($this->id($c[$who]), $pid, $this->csv($c['outsider']))['Status'], $who);
        }
        $this->assertSame(5, $this->svc->setArtisans(0, $pid, '')['Status']);
        $this->assertSame('Photo not found.', $this->svc->setArtisans($this->id($c['officer']), 999999999, '')['Error']);
        $this->assertSame($this->ids($c['maker']), $this->tagged($pid));

        $after = $this->ok($this->svc->setArtisans($this->id($c['officer']), $pid, $this->csv($c['helper'])));
        $this->assertSame([$this->id($c['helper'])], array_column($after['Artisans'], 'MundaneId'));
        // Removed by a manager, not declined: they can be tagged again.
        $this->ok($this->svc->setArtisans($this->id($c['recipient']), $pid, $this->csv($c['maker'])));
        $this->assertSame($this->ids($c['maker']), $this->tagged($pid));
    }

    public function testDeclinesStickUntilTheArtisanUndoesThem(): void
    {
        $c     = $this->cast();
        $award = $this->award($c);
        $pid   = $this->onAward($c, $award, $this->csv($c['maker'], $c['officer']))['PhotoId'];

        $this->assertSame(4, $this->svc->untagMe($this->id($c['outsider']), $pid)['Status']);
        $this->ok($this->svc->untagMe($this->id($c['maker']), $pid));
        $this->ok($this->svc->untagMe($this->id($c['maker']), $pid));
        $this->assertSame($this->ids($c['officer']), $this->tagged($pid));
        $this->assertArrayNotHasKey($pid, $this->portfolio($c['maker']));

        // Someone else re-tagging them is silently skipped.
        $this->ok($this->svc->setArtisans($this->id($c['recipient']), $pid, $this->csv($c['maker'], $c['officer'])));
        $this->assertSame($this->ids($c['officer']), $this->tagged($pid));

        // A manager dropping their own tag declines it; re-adding it themselves undoes that.
        $this->ok($this->svc->setArtisans($this->id($c['officer']), $pid, ''));
        $this->ok($this->svc->setArtisans($this->id($c['recipient']), $pid, $this->csv($c['officer'])));
        $this->assertSame([], $this->tagged($pid));
        $back = $this->ok($this->svc->setArtisans($this->id($c['officer']), $pid, $this->csv($c['officer'])));
        $this->assertTrue($back['ViewerIsArtisan']);
        $this->assertSame($this->ids($c['officer']), $this->tagged($pid));
    }

    public function testHiddenRecPhotoIsNotFoundUntilItIsGranted(): void
    {
        $c   = $this->cast();
        $rec = $this->rec($c, ['monarchy_only' => 1]);
        $pid = $this->onRec($c, $rec, $this->csv($c['maker']))['PhotoId'];

        foreach (['maker', 'outsider', 'recipient'] as $who) {
            $this->assertSame('Photo not found.', $this->svc->untagMe($this->id($c[$who]), $pid)['Error'], $who);
            $this->assertSame('Photo not found.', $this->svc->setArtisans($this->id($c[$who]), $pid, '')['Error'], $who);
        }
        $this->assertSame($this->ids($c['maker']), $this->tagged($pid));
        $this->assertSame([], $this->portfolio($c['maker'], $c['author']));

        // Granted: public, so the artisan can act on their tag; managing still needs sight of the rec.
        $this->resolve($rec, Player::REC_RESOLUTION_GRANTED, $this->id($c['officer']));
        $this->assertFalse($this->portfolio($c['maker'])[$pid]['ViewerCanDelete']);
        $asMaker = $this->portfolio($c['maker'], $c['maker'])[$pid];
        $this->assertFalse($asMaker['ViewerCanDelete']);
        $this->assertTrue($asMaker['ViewerIsArtisan']);
        $this->assertTrue($this->portfolio($c['maker'], $c['officer'])[$pid]['ViewerCanDelete']);
        $this->assertTrue($this->portfolio($c['maker'], $c['author'])[$pid]['ViewerCanDelete']);
        $this->assertSame('Photo not found.', $this->svc->setArtisans($this->id($c['maker']), $pid, '')['Error']);

        $this->ok($this->svc->untagMe($this->id($c['maker']), $pid));
        $this->assertSame([], $this->portfolio($c['maker']));
    }

    // ---- what the portfolio shows ---------------------------------------------

    public function testRecPhotosAppearOnlyOnceGrantedAndCarryNoRecTrace(): void
    {
        $c   = $this->cast();
        $rec = $this->rec($c);
        $pid = $this->onRec($c, $rec, $this->csv($c['maker']))['PhotoId'];

        $this->assertSame([], $this->portfolio($c['maker']), 'pending');
        $this->resolve($rec, 'dismissed', $this->id($c['officer']));
        $this->assertSame([], $this->portfolio($c['maker']), 'dismissed');
        $this->resolve($rec, Player::REC_RESOLUTION_GRANTED, 0);
        $this->assertSame([], $this->portfolio($c['maker']), 'restored');

        $this->resolve($rec, Player::REC_RESOLUTION_GRANTED, $this->id($c['officer']));
        $item = $this->portfolio($c['maker'], $c['outsider'])[$pid];
        // An outsider cannot tell it from a direct upload; the tagged artisan can act on it.
        $this->assertSame('portfolio', $item['Kind']);
        $this->assertSame('other', $this->portfolio($c['maker'], $c['maker'])[$pid]['Kind']);
        $this->assertSame(
            ['AwardName' => '', 'AwardsId' => 0, 'ForId' => 0, 'ForPersona' => '', 'Date' => ''],
            $item['Context']
        );
        $this->assertSame(
            ['PhotoId', 'Url', 'SmallUrl', 'Width', 'Height', 'Caption', 'Artisans', 'ViewerCanDelete', 'ViewerIsArtisan', 'Kind', 'CreatedAt', 'Context'],
            array_keys($item)
        );
        $json = json_encode($item);
        $this->assertStringNotContainsString($c['author']['persona'], $json);
        $this->assertStringNotContainsString($c['recipient']['persona'], $json);
        $this->assertSame([$this->id($c['maker'])], array_column($item['Artisans'], 'MundaneId'));
    }

    public function testAwardItemsNameTheAwardAndRecipientAndRevokedOnesDrop(): void
    {
        $c     = $this->cast();
        $award = $this->award($c);
        $pid   = $this->onAward($c, $award, $this->csv($c['maker'], $c['recipient']))['PhotoId'];

        $item = $this->portfolio($c['maker'])[$pid];
        $this->assertSame('award', $item['Kind']);
        $this->assertSame($award, $item['Context']['AwardsId']);
        $this->assertNotSame('', $item['Context']['AwardName']);
        $this->assertSame(date('Y-m-d'), $item['Context']['Date']);
        $this->assertSame($this->id($c['recipient']), $item['Context']['ForId']);
        $this->assertSame($c['recipient']['persona'], $item['Context']['ForPersona']);
        $own = $this->portfolio($c['recipient'])[$pid];
        $this->assertSame(0, $own['Context']['ForId']);
        $this->assertSame('', $own['Context']['ForPersona']);

        $this->fx->pdo()->exec('UPDATE ' . DB_PREFIX . "awards SET revoked = 1 WHERE awards_id = $award");
        $this->assertSame([], $this->portfolio($c['maker']));
    }

    public function testPagingNewestFirstAndSummary(): void
    {
        $c   = $this->cast();
        $ids = [];
        for ($i = 0; $i < ArtisanPortfolio::PAGE_SIZE + 2; $i++) {
            $ids[] = Ork3::$Lib->awardphotostore->insert('portfolio', $this->id($c['maker']), 'jpg', str_repeat('a', 16), 1, 1, '', $this->id($c['maker']));
            Ork3::$Lib->artisantagstore->add(end($ids), $this->id($c['maker']), $this->id($c['maker']));
        }
        $first = $this->folio->page($this->id($c['maker']), $this->id($c['maker']));
        $this->assertTrue($first['IsOwn']);
        $this->assertSame($c['maker']['persona'], $first['Persona']);
        $this->assertCount(ArtisanPortfolio::PAGE_SIZE, $first['Items']);
        $this->assertSame(count($ids), $first['Total']);
        $this->assertTrue($first['HasMore']);
        $this->assertSame(ArtisanPortfolio::PAGE_SIZE, $first['NextOffset']);
        $this->assertSame(end($ids), $first['Items'][0]['PhotoId']);

        $second = $this->folio->page($this->id($c['maker']), 0, $first['NextOffset']);
        $this->assertFalse($second['IsOwn']);
        $this->assertCount(2, $second['Items']);
        $this->assertFalse($second['HasMore']);
        $this->assertSame($ids[0], $second['Items'][1]['PhotoId']);

        $summary = $this->folio->summary($this->id($c['maker']), 0);
        $this->assertSame(count($ids), $summary['Total']);
        $this->assertCount(ArtisanPortfolio::SUMMARY_LATEST, $summary['Latest']);
        $this->assertArrayNotHasKey('Context', $summary['Latest'][0]);
        $this->assertSame(['Total' => 0, 'Latest' => []], $this->folio->summary($this->id($c['helper']), 0));
        $this->assertNull($this->folio->page(999999999, 0));
    }

    // ---- recommendation lists ---------------------------------------------------

    public function testRecListsCarryArtisansWithAPerViewerFlagAndRefreshOnTagChange(): void
    {
        $c   = $this->cast();
        $rec = $this->rec($c);
        $pid = $this->onRec($c, $rec, $this->csv($c['maker']))['PhotoId'];

        $photo = function (array $viewer) use ($c, $rec): array {
            unset($_SESSION['is_authorized_mundane_id']);
            $r = Ork3::$Lib->report->PlayerAwardRecommendations([
                'PlayerId'    => $this->id($c['recipient']),
                'Token'       => $viewer['token'] ?? '',
                'RequestedBy' => (int) ($viewer['mundane_id'] ?? 0),
            ]);

            return array_column($r['AwardRecommendations'], null, 'RecommendationsId')[$rec]['Photos'][0];
        };

        $this->assertFalse($photo($c['outsider'])['ViewerIsArtisan']);
        $this->assertTrue($photo($c['maker'])['ViewerIsArtisan']);
        $this->assertFalse($photo([])['ViewerIsArtisan']);
        $this->assertSame([$this->id($c['maker'])], array_column($photo([])['Artisans'], 'MundaneId'));

        $this->ok($this->svc->setArtisans($this->id($c['author']), $pid, $this->csv($c['helper'])));
        $this->assertSame([$this->id($c['helper'])], array_column($photo($c['outsider'])['Artisans'], 'MundaneId'));
        $this->ok($this->svc->untagMe($this->id($c['helper']), $pid));
        $this->assertSame([], $photo($c['outsider'])['Artisans']);
    }

    // ---- model shim and merge ------------------------------------------------------

    public function testModelShimPassesArtisansOnlyWhenTheRequestHadThem(): void
    {
        $c = $this->cast();
        $m = new Model_Award();
        $up = function (array $extra) use ($c, $m): array {
            unset($_SESSION['is_authorized_mundane_id']);

            return $m->award_photo_upload(
                ['Kind' => 'portfolio'] + $extra,
                ['error' => UPLOAD_ERR_OK, 'tmp_name' => $this->image()],
                $c['maker']['token']
            );
        };
        $this->assertSame([$this->id($c['maker'])], array_column($this->ok($up([]))['Artisans'], 'MundaneId'));
        $photo = $this->ok($up(['Artisans' => $this->csv($c['helper']), 'MadeForId' => $this->id($c['recipient'])]));
        $this->assertSame($this->ids($c['maker'], $c['helper']), $this->tagged($photo['PhotoId']));
        $this->assertSame(4, $up(['Artisans' => ['1']])['Status']);

        unset($_SESSION['is_authorized_mundane_id']);
        $this->assertSame(4, $m->award_photo_set_artisans(['PhotoId' => $photo['PhotoId']], $c['maker']['token'])['Status']);
        unset($_SESSION['is_authorized_mundane_id']);
        $this->assertSame(5, $m->award_photo_untag_me(['PhotoId' => $photo['PhotoId']], '')['Status']);
        unset($_SESSION['is_authorized_mundane_id']);
        $this->assertSame(0, $m->award_photo_untag_me(['PhotoId' => $photo['PhotoId']], $c['helper']['token'])['Status']);
        $this->assertSame($this->ids($c['maker']), $this->tagged($photo['PhotoId']));
    }

    public function testMergePlayerMovesPortfoliosMadeForAndTags(): void
    {
        $c     = $this->cast();
        $admin = $this->person('admin');
        $this->fx->insertGlobalAdmin($this->id($admin));
        $from = $c['maker'];
        $to   = $c['helper'];

        $mine    = $this->direct($from)['PhotoId'];
        $madeFor = $this->direct($c['author'], null, $this->id($from))['PhotoId'];
        $award   = $this->award($c);
        $both    = $this->onAward($c, $award, $this->csv($from, $to))['PhotoId'];
        $fromNo  = $this->onAward($c, $award, $this->csv($from, $to))['PhotoId'];
        $toNo    = $this->onAward($c, $award, $this->csv($from, $to))['PhotoId'];
        $onlyNo  = $this->onAward($c, $award, $this->csv($from))['PhotoId'];
        $this->ok($this->svc->untagMe($this->id($from), $fromNo));
        $this->ok($this->svc->untagMe($this->id($to), $toNo));
        $this->ok($this->svc->untagMe($this->id($from), $onlyNo));
        // The survivor declined the portfolio photo they are about to own.
        $shared = $this->direct($from, $this->csv($to))['PhotoId'];
        $this->ok($this->svc->untagMe($this->id($to), $shared));

        unset($_SESSION['is_authorized_mundane_id']);
        $res = Ork3::$Lib->player->MergePlayer([
            'Token'         => $admin['token'],
            'FromMundaneId' => $this->id($from),
            'ToMundaneId'   => $this->id($to),
        ]);
        $this->assertSame(0, $res['Status'] ?? -1, json_encode($res));

        foreach ([$mine, $both, $shared] as $pid) {
            $this->assertSame($this->ids($to), $this->tagged($pid), (string) $pid);
        }
        foreach ([$fromNo, $toNo, $onlyNo] as $pid) {
            $this->assertSame([], $this->tagged($pid), (string) $pid);
        }
        $left = (int) $this->fx->pdo()->query(
            'SELECT COUNT(*) FROM ' . DB_PREFIX . 'award_photo_artisan WHERE mundane_id = ' . $this->id($from) . ' OR tagged_by = ' . $this->id($from)
        )->fetchColumn();
        $this->assertSame(0, $left);
        $row = $this->fx->pdo()->query('SELECT * FROM ' . DB_PREFIX . "award_photo WHERE award_photo_id = $mine")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame($this->id($to), (int) $row['portfolio_mundane_id']);
        $for = (int) $this->fx->pdo()->query('SELECT made_for_id FROM ' . DB_PREFIX . "award_photo WHERE award_photo_id = $madeFor")->fetchColumn();
        $this->assertSame($this->id($to), $for);
        $this->assertArrayHasKey($mine, $this->portfolio($to));
    }

    public function testDeleteForRemovesTagsWithTheAward(): void
    {
        $c     = $this->cast();
        $award = $this->award($c);
        $pid   = $this->onAward($c, $award, $this->csv($c['maker']))['PhotoId'];
        $this->assertSame(1, $this->svc->deleteFor('award', $award));
        $left = (int) $this->fx->pdo()->query('SELECT COUNT(*) FROM ' . DB_PREFIX . "award_photo_artisan WHERE award_photo_id = $pid")->fetchColumn();
        $this->assertSame(0, $left);
    }
}

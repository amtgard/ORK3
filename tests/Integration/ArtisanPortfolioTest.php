<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Artisan tags and the Artisan Portfolio: upload defaults, who may edit,
 * approve or remove tags (AwardPhoto), pending tags, declines, caps, player
 * merge, and what the public portfolio shows (ArtisanPortfolio). Skips without
 * the sandbox database or without ork_award_photo_artisan.pending
 * (db-migrations/2026-12-25 and 2026-12-26).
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
        if ($has === 0 || !$this->fx->pdo()->query('SHOW COLUMNS FROM ' . DB_PREFIX . "award_photo_artisan LIKE 'pending'")->fetchColumn()) {
            $this->markTestSkipped('Sandbox lacks the artisan tag migrations (2026-12-25, 2026-12-26).');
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
            $pdo->exec('DELETE FROM ' . DB_PREFIX . "awards WHERE mundane_id IN ($in) OR stripped_from IN ($in)");
            $pdo->exec('DELETE FROM ' . DB_PREFIX . "notification WHERE mundane_id IN ($in)");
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

    /**
     * Close a rec the way the grant path leaves it (or dismiss / restore it). A
     * grant by someone gets a real backing award; its id is returned.
     */
    private function resolve(int $recId, ?string $resolution, int $by): int
    {
        $backing = 0;
        if ($resolution === Player::REC_RESOLUTION_GRANTED) {
            $for     = (int) $this->fx->fetchRecommendation($recId)['mundane_id'];
            $backing = $this->fx->createLedgerAward($for, $this->ka, $this->awardId, 1);
        }
        $st = $this->fx->pdo()->prepare(
            'UPDATE ' . DB_PREFIX . 'recommendations SET resolution = ?, granted_awards_id = ?, deleted_by = ?, deleted_at = ?
              WHERE recommendations_id = ?'
        );
        $st->execute([$resolution, $backing, $by > 0 ? $by : null, $by > 0 ? date('Y-m-d H:i:s') : null, $recId]);

        return $backing;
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
        $this->assertSame([['MundaneId' => $this->id($c['recipient']), 'Persona' => $c['recipient']['persona'], 'Note' => '']], $byDefault['Artisans']);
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
        $this->assertSame($this->id($c['recipient']), $item['Context']['ForId']);
        $this->assertSame($c['recipient']['persona'], $item['Context']['ForPersona']);
        $this->assertSame('', $item['Context']['AwardName']);
        $this->assertNotSame('', $item['CreatedAt']);
        $this->assertFalse($item['ViewerCanDelete']);
        $this->assertArrayNotHasKey($photo['PhotoId'], $this->portfolio($c['helper']));
        $this->ok($this->svc->approveTag($this->id($c['helper']), $photo['PhotoId']));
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
            $this->assertSame(5, $this->svc->edit($this->id($c[$who]), $pid, $this->csv($c[$who]))['Status'], $who);
            $this->assertSame(5, $this->svc->delete($this->id($c[$who]), $pid)['Status'], $who);
        }
        $this->assertSame($this->ids($c['maker'], $c['helper']), $this->tagged($pid));

        // The owner cannot be untagged, by anyone.
        $this->ok($this->svc->edit($this->id($c['officer']), $pid, ''));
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
            $this->assertSame(Legend::REFUSED, $this->svc->edit($this->id($c[$who]), $photo['PhotoId'], '')['Error'], $who);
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
            $r = $this->svc->edit($this->id($c['maker']), $photo['PhotoId'], $list);
            $this->assertSame(4, $r['Status'], $list);
            $u = $this->svc->addToPortfolio($this->id($c['maker']), $this->image(), '', $list);
            $this->assertSame(4, $u['Status'], $list);
        }
        $this->assertSame($before, $this->tagged($photo['PhotoId']));
        $this->assertSame(1, $this->photoCount());

        $six = $this->csv($c['maker'], $c['helper'], $c['outsider'], $c['author'], $c['officer'], $c['recipient']);
        $full = $this->ok($this->svc->edit($this->id($c['maker']), $photo['PhotoId'], $six));
        $this->assertCount(AwardPhoto::MAX_ARTISANS, array_merge($full['Artisans'], $full['PendingArtisans']));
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
            $this->assertSame(5, $this->svc->edit($this->id($c[$who]), $pid, $this->csv($c['outsider']))['Status'], $who);
        }
        $this->assertSame(5, $this->svc->edit(0, $pid, '')['Status']);
        $this->assertSame('Photo not found.', $this->svc->edit($this->id($c['officer']), 999999999, '')['Error']);
        $this->assertSame($this->ids($c['maker']), $this->tagged($pid));

        $after = $this->ok($this->svc->edit($this->id($c['officer']), $pid, $this->csv($c['helper'])));
        $this->assertSame([$this->id($c['helper'])], array_column($after['Artisans'], 'MundaneId'));
        // Removed by a manager, not declined: they can be tagged again.
        $this->ok($this->svc->edit($this->id($c['recipient']), $pid, $this->csv($c['maker'])));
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
        $this->ok($this->svc->edit($this->id($c['recipient']), $pid, $this->csv($c['maker'], $c['officer'])));
        $this->assertSame($this->ids($c['officer']), $this->tagged($pid));

        // A manager dropping their own tag declines it; re-adding it themselves undoes that.
        $this->ok($this->svc->edit($this->id($c['officer']), $pid, ''));
        $this->ok($this->svc->edit($this->id($c['recipient']), $pid, $this->csv($c['officer'])));
        $this->assertSame([], $this->tagged($pid));
        $back = $this->ok($this->svc->edit($this->id($c['officer']), $pid, $this->csv($c['officer'])));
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
            $this->assertSame('Photo not found.', $this->svc->edit($this->id($c[$who]), $pid, '')['Error'], $who);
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
        $this->assertSame('Photo not found.', $this->svc->edit($this->id($c['maker']), $pid, '')['Error']);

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
        // Nobody can tell it from a direct upload: same keys, empty context.
        $direct = $this->direct($c['maker'])['PhotoId'];
        $this->assertSame(array_keys($this->portfolio($c['maker'], $c['outsider'])[$direct]), array_keys($item));
        $this->assertArrayNotHasKey('Kind', $item);
        $this->assertNull($item['MadeFor']);
        $this->assertSame(0, $item['OwnerId']);
        $this->assertSame(
            ['AwardName' => '', 'AwardsId' => 0, 'ForId' => 0, 'ForPersona' => '', 'Date' => ''],
            $item['Context']
        );
        $this->assertEqualsCanonicalizing(
            ['PhotoId', 'Url', 'SmallUrl', 'Width', 'Height', 'Caption', 'Artisans', 'PendingArtisans', 'ViewerCanDelete',
                'ViewerCanEditCaption', 'ViewerIsArtisan', 'CreatedAt', 'Context', 'MadeFor', 'OwnerId', 'ViewerCanUntagLegend', 'ViewerCanHide'],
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
        $this->assertSame(['Total' => 0, 'Latest' => [], 'PendingCount' => 0], $this->folio->summary($this->id($c['helper']), 0));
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
        foreach ([[], $c['outsider'], $c['maker'], $c['author']] as $who) {
            $seen = $photo($who);
            $this->assertSame([], $seen['PendingArtisans']);
            $this->assertSame(($who['mundane_id'] ?? 0) === $c['author']['mundane_id'], $seen['ViewerCanEditCaption']);
        }
        $this->assertSame([$this->id($c['maker'])], array_column($photo([])['Artisans'], 'MundaneId'));

        $this->ok($this->svc->edit($this->id($c['author']), $pid, $this->csv($c['helper'])));
        $this->assertSame([$this->id($c['helper'])], array_column($photo($c['outsider'])['Artisans'], 'MundaneId'));
        $this->ok($this->svc->untagMe($this->id($c['helper']), $pid));
        $this->assertSame([], $photo($c['outsider'])['Artisans']);
    }

    // ---- approval ------------------------------------------------------------

    /** @return list<int> tags in the database still waiting for approval */
    private function pendingIn(int $photoId): array
    {
        return array_map('intval', $this->fx->pdo()->query(
            'SELECT mundane_id FROM ' . DB_PREFIX . "award_photo_artisan
              WHERE award_photo_id = $photoId AND declined_at IS NULL AND pending = 1 ORDER BY mundane_id"
        )->fetchAll(PDO::FETCH_COLUMN, 0));
    }

    private function makeLegend(array $person): void
    {
        $this->fx->pdo()->exec('UPDATE ' . DB_PREFIX . 'mundane SET is_legend = 1 WHERE mundane_id = ' . $this->id($person));
        Legend::clearMemo();
    }

    public function testPendingTagsShowOnlyToManagersAndTheTaggedPlayer(): void
    {
        $c     = $this->cast();
        $photo = $this->direct($c['maker'], $this->csv($c['helper']));
        $pid   = $photo['PhotoId'];
        $this->assertSame($this->ids($c['helper']), $this->pendingIn($pid));
        $this->assertSame([$this->id($c['maker'])], array_column($photo['Artisans'], 'MundaneId'));
        $this->assertSame([['MundaneId' => $this->id($c['helper']), 'Persona' => $c['helper']['persona'], 'Note' => '']], $photo['PendingArtisans']);
        $this->assertTrue($photo['ViewerCanEditCaption']);

        foreach ([null, $c['outsider'], $c['maker'], $c['officer'], $c['helper']] as $viewer) {
            $manages = $viewer !== null && in_array($viewer['mundane_id'], [$c['maker']['mundane_id'], $c['officer']['mundane_id']], true);
            $item    = $this->portfolio($c['maker'], $viewer)[$pid];
            $this->assertSame([$this->id($c['maker'])], array_column($item['Artisans'], 'MundaneId'));
            $this->assertSame($manages ? [$this->id($c['helper'])] : [], array_column($item['PendingArtisans'], 'MundaneId'));
            $this->assertSame([], $this->portfolio($c['helper'], $viewer));

            $page = $this->folio->page($this->id($c['helper']), $viewer ? $this->id($viewer) : 0);
            $self = $viewer !== null && $viewer['mundane_id'] === $c['helper']['mundane_id'];
            $this->assertSame($self, $page['CanApprove']);
            $this->assertSame($self ? [$pid] : [], array_column($page['Pending'], 'PhotoId'));
            $summary = $this->folio->summary($this->id($c['helper']), $viewer ? $this->id($viewer) : 0);
            $this->assertSame(0, $summary['Total']);
            $this->assertSame([], $summary['Latest']);
            $this->assertSame($self ? 1 : 0, $summary['PendingCount']);
        }

        $item = $this->folio->page($this->id($c['helper']), $this->id($c['helper']))['Pending'][0];
        $this->assertSame(['MundaneId' => $this->id($c['maker']), 'Persona' => $c['maker']['persona']], $item['TaggedBy']);
        $this->assertFalse($item['ViewerCanDelete']);
        $this->assertFalse($item['ViewerIsArtisan']);
        $this->assertSame([], $item['PendingArtisans']);
        $this->assertSame('mine', $item['Caption']);

        $this->ok($this->svc->approveTag($this->id($c['helper']), $pid));
        $this->ok($this->svc->approveTag($this->id($c['helper']), $pid));
        $this->assertSame([], $this->pendingIn($pid));
        $page = $this->folio->page($this->id($c['helper']), $this->id($c['helper']));
        $this->assertSame([], $page['Pending']);
        $this->assertSame([$pid], array_column($page['Items'], 'PhotoId'));
        $this->assertTrue($page['Items'][0]['ViewerIsArtisan']);
    }

    public function testOnlyOthersOnDirectUploadsArePending(): void
    {
        $c = $this->cast();
        $this->assertSame([], $this->pendingIn($this->direct($c['maker'])['PhotoId']));
        $this->assertSame([], $this->pendingIn($this->onAward($c, $this->award($c), $this->csv($c['maker'], $c['helper']))['PhotoId']));
        $this->assertSame([], $this->pendingIn($this->onRec($c, $this->rec($c), $this->csv($c['maker']))['PhotoId']));

        // An officer tagging themselves on someone's upload is not asked.
        $pid = $this->direct($c['maker'])['PhotoId'];
        $this->ok($this->svc->edit($this->id($c['officer']), $pid, $this->csv($c['officer'], $c['helper'])));
        $this->assertSame($this->ids($c['helper']), $this->pendingIn($pid));
    }

    public function testApprovalSurvivesEditsAndReAddingAsksAgain(): void
    {
        $c   = $this->cast();
        $me  = $this->id($c['maker']);
        $pid = $this->direct($c['maker'], $this->csv($c['helper']))['PhotoId'];
        $this->ok($this->svc->approveTag($this->id($c['helper']), $pid));

        $this->ok($this->svc->edit($me, $pid, $this->csv($c['helper'], $c['outsider'])));
        $this->assertSame($this->ids($c['outsider']), $this->pendingIn($pid));

        $this->ok($this->svc->edit($me, $pid, ''));
        $this->ok($this->svc->edit($me, $pid, $this->csv($c['helper'])));
        $this->assertSame($this->ids($c['helper']), $this->pendingIn($pid));

        // Declining a pending tag sticks.
        $this->ok($this->svc->untagMe($this->id($c['helper']), $pid));
        $this->ok($this->svc->edit($me, $pid, $this->csv($c['helper'])));
        $this->assertSame($this->ids($c['maker']), $this->tagged($pid));
        $this->assertSame(4, $this->svc->approveTag($this->id($c['helper']), $pid)['Status']);
        $this->assertSame([], $this->folio->page($this->id($c['helper']), $this->id($c['helper']))['Pending']);
    }

    public function testNobodyApprovesOrRemovesAnotherPlayersTag(): void
    {
        $c   = $this->cast();
        $pid = $this->direct($c['maker'], $this->csv($c['helper']))['PhotoId'];

        foreach (['maker', 'officer', 'outsider'] as $who) {
            $this->assertSame(5, $this->svc->approveTag($this->id($c[$who]), $pid, $this->id($c['helper']))['Status'], $who);
            $this->assertSame(5, $this->svc->untagMe($this->id($c[$who]), $pid, $this->id($c['helper']))['Status'], $who);
        }
        $this->assertSame(5, $this->svc->approveTag(0, $pid)['Status']);
        $this->assertSame(4, $this->svc->approveTag($this->id($c['outsider']), $pid)['Status']);
        $this->assertSame('Photo not found.', $this->svc->approveTag($this->id($c['outsider']), 999999999)['Error']);
        $this->assertSame($this->ids($c['helper']), $this->pendingIn($pid));
    }

    public function testALegendsManagerApprovesAndRemovesTheirTags(): void
    {
        $c    = $this->cast();
        $king = $this->person('king');
        $this->fx->insertScopedAuth($this->id($king), 0, $this->k, 'edit');
        $legend = $c['helper'];
        $lid    = $this->id($legend);

        $direct = $this->direct($c['maker'], $this->csv($legend))['PhotoId'];
        $own    = $this->direct($legend)['PhotoId'];
        $award  = $this->onAward($c, $this->award($c), $this->csv($legend))['PhotoId'];
        $rec    = $this->rec($c);
        $onRec  = $this->onRec($c, $rec, $this->csv($legend))['PhotoId'];
        $this->resolve($rec, Player::REC_RESOLUTION_GRANTED, $this->id($c['officer']));
        $this->makeLegend($legend);

        // Unapproved by anyone who may, it just stays pending.
        $this->assertSame($this->ids($legend), $this->pendingIn($direct));
        $this->assertSame(5, $this->svc->approveTag($this->id($c['officer']), $direct, $lid)['Status']);
        $page = $this->folio->page($lid, $this->id($king));
        $this->assertTrue($page['CanApprove']);
        $this->assertSame([$direct], array_column($page['Pending'], 'PhotoId'));
        $items = array_column($page['Items'], null, 'PhotoId');
        $this->assertTrue($items[$award]['ViewerCanUntagLegend']);
        $this->assertTrue($items[$onRec]['ViewerCanUntagLegend']);
        $this->assertFalse($items[$own]['ViewerCanUntagLegend']);
        $this->assertSame(1, $this->folio->summary($lid, $this->id($king))['PendingCount']);
        foreach ($this->folio->page($lid, $this->id($c['officer']))['Items'] as $item) {
            $this->assertFalse($item['ViewerCanUntagLegend']);
        }

        $this->ok($this->svc->approveTag($this->id($king), $direct, $lid));
        $this->assertArrayHasKey($direct, $this->portfolio($legend));
        foreach ([$direct, $award, $onRec] as $pid) {
            $this->ok($this->svc->untagMe($this->id($king), $pid, $lid));
        }
        $this->assertSame([$own], array_keys($this->portfolio($legend)));
        $this->assertSame(4, $this->svc->untagMe($this->id($king), $own, $lid)['Status']);

        // A decline: a photo manager who cannot act for them cannot undo it.
        $this->ok($this->svc->edit($this->id($c['maker']), $direct, $this->csv($legend)));
        $this->assertSame($this->ids($c['maker']), $this->tagged($direct));
        // The Legend's manager cannot manage this photo, so cannot undo it either.
        $this->assertSame(5, $this->svc->edit($this->id($king), $direct, $this->csv($legend))['Status']);
        // Someone who is both can.
        $admin = $this->person('admin');
        $this->fx->insertGlobalAdmin($this->id($admin));
        $this->ok($this->svc->edit($this->id($admin), $direct, $this->csv($legend)));
        $this->assertSame($this->ids($c['maker'], $legend), $this->tagged($direct));
        $this->assertSame([], $this->pendingIn($direct));
    }

    public function testOneUnreadNoticePerPersonForPendingTags(): void
    {
        $c       = $this->cast();
        $notices = function (array $who): array {
            return $this->fx->pdo()->query(
                'SELECT message, link FROM ' . DB_PREFIX . 'notification
                  WHERE mundane_id = ' . $this->id($who) . " AND type = 'artisan_tag'"
            )->fetchAll(PDO::FETCH_ASSOC);
        };

        $this->onAward($c, $this->award($c), $this->csv($c['helper']));
        $this->assertSame([], $notices($c['helper']), 'approved tags send nothing');

        $pid = $this->direct($c['maker'], $this->csv($c['helper']))['PhotoId'];
        $got = $notices($c['helper']);
        $this->assertSame([[
            'message' => $c['maker']['persona'] . ' tagged you as an artisan on a photo. Approve it to show it in your Artisan Portfolio.',
            'link'    => (defined('UIR') ? UIR : '') . 'Player/portfolio/' . $this->id($c['helper']),
        ]], $got);
        $this->assertSame([], $notices($c['maker']));

        $this->direct($c['maker'], $this->csv($c['helper']));
        $this->ok($this->svc->edit($this->id($c['maker']), $pid, $this->csv($c['helper'], $c['outsider'])));
        $this->assertCount(1, $notices($c['helper']), 'still unread');
        $this->assertCount(1, $notices($c['outsider']), 'added by an edit');

        $this->fx->pdo()->exec('UPDATE ' . DB_PREFIX . 'notification SET read_at = NOW() WHERE mundane_id = ' . $this->id($c['helper']));
        $this->direct($c['maker'], $this->csv($c['helper']));
        $this->assertCount(2, $notices($c['helper']));

        $this->makeLegend($c['recipient']);
        $this->direct($c['maker'], $this->csv($c['recipient']));
        $this->assertSame([], $notices($c['recipient']));
    }

    // ---- editing ---------------------------------------------------------------

    public function testEditsArePartialAndAllOrNothing(): void
    {
        $c     = $this->cast();
        $me    = $this->id($c['maker']);
        $pid   = $this->direct($c['maker'], $this->csv($c['helper']), $this->id($c['recipient']))['PhotoId'];
        $state = function () use ($pid): array {
            $row = $this->fx->pdo()->query('SELECT caption, made_for_id FROM ' . DB_PREFIX . "award_photo WHERE award_photo_id = $pid")->fetch(PDO::FETCH_ASSOC);

            return [$row['caption'], (int) $row['made_for_id'], $this->tagged($pid)];
        };
        $tags = $this->ids($c['maker'], $c['helper']);

        $this->assertSame("It's new", $this->ok($this->svc->edit($me, $pid, null, "  It's\n new "))['Caption']);
        $this->assertSame(["It's new", $this->id($c['recipient']), $tags], $state());
        $this->ok($this->svc->edit($me, $pid, null, null, $this->id($c['outsider'])));
        $this->assertSame(["It's new", $this->id($c['outsider']), $tags], $state());
        $this->ok($this->svc->edit($me, $pid, null, null, 0));
        $this->assertSame(["It's new", 0, $tags], $state());
        $this->assertNull($this->portfolio($c['maker'], $c['maker'])[$pid]['MadeFor']);
        $this->ok($this->svc->edit($me, $pid, null, '', $this->id($c['maker'])));
        $item = $this->portfolio($c['maker'], $c['officer'])[$pid];
        $this->assertSame(['MundaneId' => $me, 'Persona' => $c['maker']['persona']], $item['MadeFor']);
        $this->assertSame($me, $item['OwnerId']);
        $this->assertFalse($item['ViewerCanEditCaption']);
        $this->assertNull($this->portfolio($c['maker'], $c['outsider'])[$pid]['MadeFor']);

        $before = $state();
        $this->assertSame(4, $this->svc->edit($me, $pid, '999999999', 'changed', 0)['Status']);
        $this->assertSame(4, $this->svc->edit($me, $pid, '', 'changed', 999999999)['Status']);
        // An officer manages the photo but does not rewrite its owner's words.
        $r = $this->svc->edit($this->id($c['officer']), $pid, '', 'officer words', 0);
        $this->assertSame(5, $r['Status']);
        $this->assertSame($before, $state());
        $this->ok($this->svc->edit($this->id($c['officer']), $pid, null, null, $this->id($c['recipient'])));
        $this->assertSame($this->id($c['recipient']), $state()[1]);

        $onAward = $this->onAward($c, $this->award($c))['PhotoId'];
        $this->assertSame(4, $this->svc->edit($this->id($c['recipient']), $onAward, null, null, $me)['Status']);
        $this->assertSame(4, $this->svc->edit($this->id($c['recipient']), $onAward, null, null, 0)['Status']);
        $this->assertSame('ours', $this->ok($this->svc->edit($this->id($c['recipient']), $onAward, null, 'ours'))['Caption']);
        $this->assertSame(5, $this->svc->edit($this->id($c['officer']), $onAward, null, 'theirs')['Status']);
    }

    public function testChangingTheWordsOfAnUploadAsksForApprovalAgain(): void
    {
        $c    = $this->cast();
        $me   = $this->id($c['maker']);
        $pid  = $this->direct($c['maker'], $this->csv($c['helper'], $c['outsider']), $this->id($c['recipient']))['PhotoId'];
        $this->ok($this->svc->approveTag($this->id($c['helper']), $pid));
        $this->ok($this->svc->untagMe($this->id($c['outsider']), $pid));
        $unread = function () use ($c): int {
            return (int) $this->fx->pdo()->query(
                'SELECT COUNT(*) FROM ' . DB_PREFIX . 'notification
                  WHERE mundane_id = ' . $this->id($c['helper']) . " AND type = 'artisan_tag' AND read_at IS NULL"
            )->fetchColumn();
        };
        $read = fn () => $this->fx->pdo()->exec('UPDATE ' . DB_PREFIX . 'notification SET read_at = NOW() WHERE mundane_id = ' . $this->id($c['helper']));
        $read();

        // Resending what is stored, or editing only the tags, asks nothing.
        $this->ok($this->svc->edit($me, $pid, null, "  mine\n", $this->id($c['recipient'])));
        $this->ok($this->svc->edit($me, $pid, $this->csv($c['helper'])));
        $this->assertSame([], $this->pendingIn($pid));
        $this->assertSame(0, $unread());

        $after = $this->ok($this->svc->edit($me, $pid, $this->csv($c['helper'], $c['outsider']), 'something else'));
        $this->assertSame([$me], array_column($after['Artisans'], 'MundaneId'));
        $this->assertSame([$this->id($c['helper'])], $this->pendingIn($pid));
        $this->assertSame([], $this->portfolio($c['helper']));
        $this->assertSame(1, $unread());
        // The declined row stays declined.
        $this->assertSame($this->ids($c['maker'], $c['helper']), $this->tagged($pid));
        $this->assertSame(4, $this->svc->approveTag($this->id($c['outsider']), $pid)['Status']);

        // An officer changing "made for", including clearing it, asks again.
        foreach ([$this->id($c['author']), 0] as $for) {
            $this->ok($this->svc->approveTag($this->id($c['helper']), $pid));
            $read();
            $this->ok($this->svc->edit($this->id($c['officer']), $pid, null, null, $for));
            $this->assertSame([$this->id($c['helper'])], $this->pendingIn($pid), (string) $for);
            $this->assertSame(1, $unread());
        }

        // Rec and award photos are never sent back.
        $onAward = $this->onAward($c, $this->award($c), $this->csv($c['helper']))['PhotoId'];
        $this->ok($this->svc->edit($this->id($c['recipient']), $onAward, null, 'new words'));
        $rec   = $this->rec($c);
        $onRec = $this->onRec($c, $rec, $this->csv($c['helper']))['PhotoId'];
        $this->ok($this->svc->edit($this->id($c['author']), $onRec, null, 'new words'));
        $this->assertSame([], $this->pendingIn($onAward));
        $this->assertSame([], $this->pendingIn($onRec));
    }

    public function testALegendsManagerEditingDoesNotAskAgainForThatLegend(): void
    {
        $c     = $this->cast();
        $admin = $this->person('admin');
        $this->fx->insertGlobalAdmin($this->id($admin));
        $pid = $this->direct($c['maker'], $this->csv($c['helper'], $c['outsider']))['PhotoId'];
        $this->ok($this->svc->approveTag($this->id($c['helper']), $pid));
        $this->ok($this->svc->approveTag($this->id($c['outsider']), $pid));
        $this->makeLegend($c['helper']);

        $this->ok($this->svc->edit($this->id($admin), $pid, null, null, $this->id($c['recipient'])));
        $this->assertSame([$this->id($c['outsider'])], $this->pendingIn($pid));
        // The owner, who cannot act for the Legend, sends their tag back too.
        $this->ok($this->svc->edit($this->id($c['maker']), $pid, null, 'new words'));
        $this->assertSame($this->ids($c['helper'], $c['outsider']), $this->pendingIn($pid));
    }

    // ---- contribution notes ----------------------------------------------------

    /** @param array<int, string> $byId */
    private function said(array $byId): string
    {
        return json_encode((object) $byId, JSON_UNESCAPED_UNICODE);
    }

    /** @return array<int, string> stored notes of a photo's tags, by mundane id */
    private function notes(int $photoId): array
    {
        // Read the way the app does: its connection's charset is not the fixture's.
        $out = array_filter(array_column(array_map(
            fn (int $id, array $row): array => ['id' => $id, 'note' => $row['Note']],
            array_keys($rows = Ork3::$Lib->artisantagstore->rowsFor($photoId)),
            $rows
        ), 'note', 'id'), 'strlen');
        ksort($out);

        return $out;
    }

    public function testNotesAreCleanedStoredAndShown(): void
    {
        $c    = $this->cast();
        $me   = $this->id($c['maker']);
        $help = $this->id($c['helper']);
        $long = str_repeat('兜', 70);
        $r    = $this->svc->addToPortfolio($me, $this->image(), '', $this->csv($c['helper']), 0, $this->said([
            $me                        => "  the \"helmet\"\n\\ it's 兜 ",
            $help                      => $long,
            $this->id($c['outsider'])  => 'not tagged',
        ]));
        $photo = $this->ok($r);
        $mine  = 'the "helmet" \\ it\'s 兜';
        $this->assertEquals([$me => $mine, $help => str_repeat('兜', AwardPhoto::NOTE_MAX)], $this->notes($photo['PhotoId']));
        $this->assertSame($mine, $photo['Artisans'][0]['Note']);
        $this->assertSame(str_repeat('兜', AwardPhoto::NOTE_MAX), $photo['PendingArtisans'][0]['Note']);
        $this->assertSame($mine, $this->portfolio($c['maker'])[$photo['PhotoId']]['Artisans'][0]['Note']);

        $count = $this->photoCount();
        foreach (['', 'nope', '[]', '["a"]', '{"abc":"x"}', '{"' . $me . '":5}', '{"' . $me . '":null}', '{"' . $me . '":{"a":"b"}}'] as $bad) {
            $this->assertSame(4, $this->svc->addToPortfolio($me, $this->image(), '', null, 0, $bad)['Status'], $bad);
            $this->assertSame(4, $this->svc->edit($me, $photo['PhotoId'], '', 'changed', null, $bad)['Status'], $bad);
        }
        $this->assertSame($count, $this->photoCount());
        $this->assertSame($this->ids($c['maker']), array_values(array_diff($this->tagged($photo['PhotoId']), [$help])));
        $this->assertSame('', $this->portfolio($c['maker'])[$photo['PhotoId']]['Caption']);
    }

    public function testNoteEditsChangeOnlyWhatTheyName(): void
    {
        $c     = $this->cast();
        $award = $this->award($c);
        $pid   = $this->onAward($c, $award, $this->csv($c['maker'], $c['helper']))['PhotoId'];
        $m     = $this->id($c['maker']);
        $h     = $this->id($c['helper']);
        $mgr   = $this->id($c['recipient']);

        $this->ok($this->svc->edit($mgr, $pid, null, null, null, $this->said([$m => 'helmet', $h => 'surcoat'])));
        $this->ok($this->svc->edit($this->id($c['officer']), $pid, null, null, null, $this->said([$m => '', $this->id($c['outsider']) => 'x'])));
        $this->assertSame([$h => 'surcoat'], $this->notes($pid));
        $this->assertSame($this->ids($c['maker'], $c['helper']), $this->tagged($pid));
        $this->assertSame([], $this->pendingIn($pid));
        // Being tagged is not managing.
        $this->assertSame(5, $this->svc->edit($m, $pid, null, null, null, $this->said([$m => 'mine']))['Status']);

        // A new tag takes its note in the same save; a removed one comes back bare.
        $this->ok($this->svc->edit($mgr, $pid, $this->csv($c['maker']), null, null, $this->said([$m => 'belt', $h => 'gone'])));
        $this->assertSame([$m => 'belt'], $this->notes($pid));
        $this->ok($this->svc->edit($mgr, $pid, $this->csv($c['maker'], $c['helper'])));
        $this->assertSame([$m => 'belt'], $this->notes($pid));
    }

    public function testAChangedNoteOnAnUploadAsksAgain(): void
    {
        $c   = $this->cast();
        $me  = $this->id($c['maker']);
        $h   = $this->id($c['helper']);
        $o   = $this->id($c['outsider']);
        $pid = $this->ok($this->svc->addToPortfolio($me, $this->image(), '', $this->csv($c['helper'], $c['outsider']), 0, $this->said([$h => 'surcoat'])))['PhotoId'];
        $approve = function () use ($pid, $h, $o): void {
            $this->ok($this->svc->approveTag($h, $pid));
            $this->ok($this->svc->approveTag($o, $pid));
            $this->fx->pdo()->exec('UPDATE ' . DB_PREFIX . "notification SET read_at = NOW() WHERE mundane_id IN ($h, $o)");
        };
        $unread = fn (int $id): int => (int) $this->fx->pdo()->query(
            'SELECT COUNT(*) FROM ' . DB_PREFIX . "notification WHERE mundane_id = $id AND type = 'artisan_tag' AND read_at IS NULL"
        )->fetchColumn();
        $approve();

        $this->ok($this->svc->edit($me, $pid, null, null, null, $this->said([$h => ' surcoat '])));
        $this->assertSame([], $this->pendingIn($pid));
        $this->assertSame(0, $unread($h));

        $this->ok($this->svc->edit($me, $pid, null, null, null, $this->said([$o => 'belt'])));
        $this->assertSame([$o], $this->pendingIn($pid));
        $this->assertSame([0, 1], [$unread($h), $unread($o)]);

        $approve();
        $this->ok($this->svc->edit($this->id($c['officer']), $pid, null, null, null, $this->said([$h => 'tabard'])));
        $this->assertSame([$h], $this->pendingIn($pid));
        $this->assertSame([1, 0], [$unread($h), $unread($o)]);

        // The owner's own note is part of what the others approved.
        $approve();
        $this->ok($this->svc->edit($me, $pid, null, null, null, $this->said([$me => 'all of it'])));
        $this->assertSame($this->ids($c['helper'], $c['outsider']), $this->pendingIn($pid));
        $this->assertContains($me, $this->tagged($pid));
        $this->assertSame([1, 1], [$unread($h), $unread($o)]);

        // Someone who may act for the artisan does not ask them.
        $admin = $this->person('admin');
        $this->fx->insertGlobalAdmin($this->id($admin));
        $approve();
        $this->makeLegend($c['helper']);
        $this->ok($this->svc->edit($this->id($admin), $pid, null, null, null, $this->said([$h => 'hood'])));
        $this->assertSame([], $this->pendingIn($pid));
    }

    public function testAwardPhotosDefaultTheirNotesFromTheCourtRecord(): void
    {
        $c     = $this->cast();
        $award = $this->award($c);
        $court = $this->fx->createCourt(['kingdom_id' => $this->k, 'park_id' => $this->p, 'status' => 'complete']);
        $line  = $this->fx->createAward($court, $this->id($c['recipient']), [
            'status'           => 'given',
            'scroll_maker_id'  => $this->id($c['maker']),
            'regalia_maker_id' => $this->id($c['maker']),
        ]);
        $pdo = $this->fx->pdo();
        $pdo->exec('UPDATE ' . DB_PREFIX . "court_award SET award_id = $award WHERE court_award_id = $line");
        foreach ([[$c['maker'], 'gilding'], [$c['helper'], str_repeat('w', 80)], [$c['author'], '']] as [$who, $what]) {
            $pdo->exec('INSERT INTO ' . DB_PREFIX . "court_award_artisan (court_award_id, mundane_id, contribution)
                        VALUES ($line, " . $this->id($who) . ", '$what')");
        }
        $expected = [
            $this->id($c['maker'])  => 'Scroll, Regalia, gilding',
            $this->id($c['helper']) => str_repeat('w', AwardPhoto::NOTE_MAX),
        ];

        $info = Ork3::$Lib->awardprovenance->award_provenance($award, 0);
        $this->assertSame(
            $expected + [$this->id($c['author']) => ''],
            array_column($info['PhotoArtisans']['Defaults'], 'Note', 'MundaneId')
        );
        $this->assertEquals($expected, $this->notes($this->onAward($c, $award)['PhotoId']));

        $rc  = $this->id($c['recipient']);
        $own = $this->ok($this->svc->addToAward($rc, $award, $this->image(), '', null, $this->said([$this->id($c['maker']) => '', $this->id($c['author']) => 'ink'])));
        $this->assertEquals([$this->id($c['helper']) => $expected[$this->id($c['helper'])], $this->id($c['author']) => 'ink'], $this->notes($own['PhotoId']));
        // A named set brings only the notes it names.
        $this->assertSame([], $this->notes($this->onAward($c, $award, $this->csv($c['maker']))['PhotoId']));
    }

    // ---- hiding ---------------------------------------------------------------

    public function testAnArtisanHidesAndShowsAnyKindOfItemTheSameWay(): void
    {
        $c     = $this->cast();
        $m     = $this->id($c['maker']);
        $award = $this->onAward($c, $this->award($c), $this->csv($c['maker'], $c['helper']))['PhotoId'];
        $rec   = $this->rec($c);
        $onRec = $this->onRec($c, $rec, $this->csv($c['maker'], $c['helper']))['PhotoId'];
        $this->resolve($rec, Player::REC_RESOLUTION_GRANTED, $this->id($c['officer']));
        $own   = $this->direct($c['maker'], $this->csv($c['helper']))['PhotoId'];
        $this->ok($this->svc->approveTag($this->id($c['helper']), $own));

        $before = $this->portfolio($c['maker'], $c['maker']);
        $keys   = array_map('array_keys', $before);
        $this->assertCount(1, array_unique($keys, SORT_REGULAR));
        $this->assertTrue($before[$onRec]['ViewerCanHide']);
        $this->assertFalse($this->portfolio($c['maker'], $c['officer'])[$onRec]['ViewerCanHide']);
        $credit = $this->portfolio($c['helper'])[$onRec]['Artisans'];

        foreach ([$award, $onRec, $own] as $pid) {
            $this->assertSame(['Status' => 0, 'Error' => ''], $this->svc->hide($m, $pid, true));
            $this->assertSame(['Status' => 0, 'Error' => ''], $this->svc->hide($m, $pid, true));
        }
        foreach ([null, $c['outsider'], $c['officer'], $c['author'], $c['maker']] as $viewer) {
            $vid  = $viewer ? $this->id($viewer) : 0;
            $self = $vid === $m;
            $page = $this->folio->page($m, $vid);
            $this->assertSame([], $page['Items']);
            $this->assertSame(0, $page['Total']);
            $this->assertSame($self ? 3 : 0, $page['HiddenCount']);
            $this->assertCount($self ? 3 : 0, $page['Hidden']);
            $this->assertSame(['Total' => 0, 'Latest' => [], 'PendingCount' => 0], $this->folio->summary($m, $vid));
        }
        $hidden = $this->folio->page($m, $m)['Hidden'];
        $this->assertSame([$own, $onRec, $award], array_column($hidden, 'PhotoId'));
        $this->assertSame($keys[$own], array_keys($hidden[0]));
        $this->assertSame($credit, $this->portfolio($c['helper'])[$onRec]['Artisans']);
        $this->assertContains($m, array_column($credit, 'MundaneId'));
        $this->assertSame($this->ids($c['maker'], $c['helper']), $this->tagged($own));

        foreach ([$award, $onRec, $own] as $pid) {
            $this->ok($this->svc->hide($m, $pid, false));
            $this->ok($this->svc->hide($m, $pid, false));
        }
        $this->assertSame([$own, $onRec, $award], array_keys($this->portfolio($c['maker'])));
    }

    public function testOnlyTheArtisanOrALegendsManagerHides(): void
    {
        $c    = $this->cast();
        $pid  = $this->direct($c['maker'], $this->csv($c['helper']))['PhotoId'];
        $m    = $this->id($c['maker']);
        $h    = $this->id($c['helper']);
        foreach (['maker', 'officer', 'outsider'] as $who) {
            foreach ([true, false] as $hide) {
                $this->assertSame(5, $this->svc->hide($this->id($c[$who]), $pid, $hide, $h)['Status'], $who);
            }
        }
        $this->assertSame(5, $this->svc->hide(0, $pid, true)['Status']);
        $this->assertSame(4, $this->svc->hide($this->id($c['outsider']), $pid, true)['Status']);
        $this->assertSame('Photo not found.', $this->svc->hide($m, 999999999, true)['Error']);

        // Hiding a pending tag changes neither its state nor the approval list.
        $this->ok($this->svc->hide($h, $pid, true));
        $this->assertSame([$h], $this->pendingIn($pid));
        $page = $this->folio->page($h, $h);
        $this->assertSame([[$pid], []], [array_column($page['Pending'], 'PhotoId'), $page['Hidden']]);
        $this->assertSame('', $page['Pending'][0]['Note']);
        // Approving says "show it", so it is shown.
        $this->ok($this->svc->approveTag($h, $pid));
        $this->assertSame([], $this->folio->page($h, $h)['Hidden']);
        $this->assertArrayHasKey($pid, $this->portfolio($c['helper']));

        // Removing and adding again starts over.
        $this->ok($this->svc->edit($m, $pid, ''));
        $this->ok($this->svc->edit($m, $pid, $this->csv($c['helper'])));
        $this->ok($this->svc->approveTag($h, $pid));
        $this->assertArrayHasKey($pid, $this->portfolio($c['helper']));

        $this->ok($this->svc->hide($h, $pid, true));
        $this->ok($this->svc->untagMe($h, $pid));
        $this->assertSame('You are not tagged in this photo.', $this->svc->hide($h, $pid, false)['Error']);
        $this->assertSame(0, $this->folio->page($h, $h)['HiddenCount']);

        $king = $this->person('king');
        $this->fx->insertScopedAuth($this->id($king), 0, $this->k, 'edit');
        $this->makeLegend($c['maker']);
        $this->ok($this->svc->hide($this->id($king), $pid, true, $m));
        $this->assertSame([], $this->portfolio($c['maker']));
        $this->assertSame(1, $this->folio->page($m, $this->id($king))['HiddenCount']);
        $this->assertSame(0, $this->folio->page($m, $this->id($c['officer']))['HiddenCount']);
    }

    public function testAnUngrantedRecPhotoCannotBeHiddenOrSeenToBe(): void
    {
        $c   = $this->cast();
        $rec = $this->rec($c);
        $pid = $this->onRec($c, $rec, $this->csv($c['maker'], $c['author']))['PhotoId'];
        $all = function () use ($c, $pid): void {
            foreach (['maker', 'author', 'outsider'] as $who) {
                foreach ([true, false] as $hide) {
                    $this->assertSame(['Status' => 4, 'Error' => 'Photo not found.'], $this->svc->hide($this->id($c[$who]), $pid, $hide), $who);
                }
            }
            $this->assertSame(0, $this->folio->page($this->id($c['maker']), $this->id($c['maker']))['HiddenCount']);
        };
        $all();
        $this->resolve($rec, 'dismissed', $this->id($c['officer']));
        $all();

        // Hidden while granted, then the grant is undone: gone from the hidden list too.
        $this->resolve($rec, Player::REC_RESOLUTION_GRANTED, $this->id($c['officer']));
        $this->ok($this->svc->hide($this->id($c['maker']), $pid, true));
        $this->resolve($rec, Player::REC_RESOLUTION_GRANTED, 0);
        $all();
    }

    // ---- undone grants ------------------------------------------------------------

    public function testRecPhotosFollowTheAwardTheyWereGrantedAs(): void
    {
        $c   = $this->cast();
        $rec = $this->rec($c);
        $pid = $this->onRec($c, $rec, $this->csv($c['maker']))['PhotoId'];
        $by  = $this->id($c['officer']);
        $run = function (string $method, int $awardsId) use ($c): void {
            unset($_SESSION['is_authorized_mundane_id']);
            Ork3::$Lib->player->{$method}([
                'Token'      => $c['officer']['token'],
                'AwardsId'   => $awardsId,
                'Revocation' => 'test',
            ]);
        };

        $award = $this->resolve($rec, Player::REC_RESOLUTION_GRANTED, $by);
        $this->assertArrayHasKey($pid, $this->portfolio($c['maker']));
        $run('RevokeAward', $award);
        $this->assertSame([], $this->portfolio($c['maker']), 'revoked');
        $run('ReactivateAward', $award);
        $this->assertArrayHasKey($pid, $this->portfolio($c['maker']), 'reactivated');
        $run('RemoveAward', $award);
        $this->assertSame([], $this->portfolio($c['maker']), 'deleted');

        $this->resolve($rec, Player::REC_RESOLUTION_GRANTED, $by);
        $this->fx->pdo()->exec('UPDATE ' . DB_PREFIX . "recommendations SET granted_awards_id = 0 WHERE recommendations_id = $rec");
        $this->assertSame([], $this->portfolio($c['maker']), 'no award link');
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

        $call = function (string $method, array $post, string $token) use ($m): array {
            unset($_SESSION['is_authorized_mundane_id']);

            return $m->{$method}(['PhotoId' => $post['PhotoId']] + $post, $token);
        };
        $pid  = $photo['PhotoId'];
        $mine = $c['maker']['token'];
        // Absent fields are left alone; unreadable ones change nothing.
        $same = $this->ok($call('award_photo_edit', ['PhotoId' => $pid], $mine));
        $this->assertSame($photo['Caption'], $same['Caption']);
        foreach ([['Artisans' => ['1']], ['Caption' => ['x']], ['MadeForId' => 'abc'], ['MadeForId' => '-2']] as $bad) {
            $this->assertSame(4, $call('award_photo_edit', ['PhotoId' => $pid] + $bad, $mine)['Status'], json_encode($bad));
        }
        $this->assertSame($this->ids($c['maker'], $c['helper']), $this->tagged($pid));
        $this->assertSame(5, $call('award_photo_edit', ['PhotoId' => $pid, 'Caption' => 'x'], '')['Status']);
        $this->assertSame(5, $call('award_photo_approve_tag', ['PhotoId' => $pid], '')['Status']);
        $this->assertSame(5, $call('award_photo_untag_me', ['PhotoId' => $pid], '')['Status']);
        $this->assertSame(5, $call('award_photo_approve_tag', ['PhotoId' => $pid, 'MundaneId' => $this->id($c['helper'])], $mine)['Status']);
        $this->assertSame(0, $call('award_photo_approve_tag', ['PhotoId' => $pid], $c['helper']['token'])['Status']);
        $this->assertSame(0, $call('award_photo_untag_me', ['PhotoId' => $pid], $c['helper']['token'])['Status']);
        $this->assertSame($this->ids($c['maker']), $this->tagged($pid));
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

    public function testMergeKeepsAnApprovalFromEitherPlayer(): void
    {
        $c     = $this->cast();
        $admin = $this->person('admin');
        $this->fx->insertGlobalAdmin($this->id($admin));
        $from = $c['helper'];
        $to   = $c['outsider'];
        $make = fn (): int => $this->direct($c['maker'], $this->csv($from, $to))['PhotoId'];

        [$neither, $fromYes, $toYes, $declined] = [$make(), $make(), $make(), $make()];
        $this->ok($this->svc->approveTag($this->id($from), $fromYes));
        $this->ok($this->svc->approveTag($this->id($to), $toYes));
        $this->ok($this->svc->approveTag($this->id($to), $declined));
        $this->ok($this->svc->untagMe($this->id($from), $declined));
        // The survivor's own upload tagged the other account: never pending for them.
        $theirs = $this->direct($to, $this->csv($from))['PhotoId'];

        unset($_SESSION['is_authorized_mundane_id']);
        $res = Ork3::$Lib->player->MergePlayer([
            'Token'         => $admin['token'],
            'FromMundaneId' => $this->id($from),
            'ToMundaneId'   => $this->id($to),
        ]);
        $this->assertSame(0, $res['Status'] ?? -1, json_encode($res));

        $this->assertSame($this->ids($to), $this->pendingIn($neither));
        foreach ([$fromYes, $toYes, $theirs] as $pid) {
            $this->assertSame([], $this->pendingIn($pid), (string) $pid);
            $this->assertContains($this->id($to), $this->tagged($pid));
        }
        $this->assertSame($this->ids($c['maker']), $this->tagged($declined));
    }

    public function testMergeKeepsHiddenFromEitherAndANote(): void
    {
        $c     = $this->cast();
        $admin = $this->person('admin');
        $this->fx->insertGlobalAdmin($this->id($admin));
        $from  = $c['helper'];
        $to    = $c['outsider'];
        $f     = $this->id($from);
        $t     = $this->id($to);
        $award = $this->award($c);
        $make  = fn (array $notes): int => $this->ok($this->svc->addToAward(
            $this->id($c['recipient']), $award, $this->image(), '', $this->csv($from, $to), $this->said($notes)
        ))['PhotoId'];
        $a = $make([$f => 'from note']);
        $b = $make([$f => 'from note', $t => 'to note']);
        $this->ok($this->svc->hide($f, $a, true));
        $this->ok($this->svc->hide($t, $b, true));

        unset($_SESSION['is_authorized_mundane_id']);
        $res = Ork3::$Lib->player->MergePlayer(['Token' => $admin['token'], 'FromMundaneId' => $f, 'ToMundaneId' => $t]);
        $this->assertSame(0, $res['Status'] ?? -1, json_encode($res));

        $this->assertSame([$t => 'from note'], $this->notes($a));
        $this->assertSame([$t => 'to note'], $this->notes($b));
        $this->assertSame(2, $this->folio->page($t, $t)['HiddenCount']);
    }

    public function testModelShimPassesNotesAndHide(): void
    {
        $c    = $this->cast();
        $m    = new Model_Award();
        $mine = $c['maker']['token'];
        $me   = $this->id($c['maker']);
        $call = function (string $method, ...$args) use ($m): array {
            unset($_SESSION['is_authorized_mundane_id']);

            return $m->{$method}(...$args);
        };
        $up    = ['error' => UPLOAD_ERR_OK, 'tmp_name' => $this->image()];
        $photo = $this->ok($call('award_photo_upload', ['Kind' => 'portfolio', 'ArtisanNotes' => $this->said([$me => 'cloak'])], $up, $mine));
        $pid   = $photo['PhotoId'];
        $this->assertSame([$me => 'cloak'], $this->notes($pid));
        $this->ok($call('award_photo_edit', ['PhotoId' => $pid, 'ArtisanNotes' => $this->said([$me => 'hood'])], $mine));
        $this->assertSame([$me => 'hood'], $this->notes($pid));
        $this->assertSame(4, $call('award_photo_edit', ['PhotoId' => $pid, 'ArtisanNotes' => ['x']], $mine)['Status']);

        foreach ([null, '', '2', ['1']] as $hide) {
            $this->assertSame(4, $call('award_photo_hide', ['PhotoId' => $pid, 'Hide' => $hide], $mine)['Status']);
        }
        $this->assertSame(5, $call('award_photo_hide', ['PhotoId' => $pid, 'Hide' => '1'], '')['Status']);
        $this->assertSame(0, $call('award_photo_hide', ['PhotoId' => $pid, 'Hide' => '1'], $mine)['Status']);
        $this->assertSame([], $this->portfolio($c['maker']));
        $this->assertSame(0, $call('award_photo_hide', ['PhotoId' => $pid, 'Hide' => '0'], $mine)['Status']);
        $this->assertArrayHasKey($pid, $this->portfolio($c['maker']));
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

    public function testALongMultibyteCaptionSurvivesWhole(): void
    {
        $c       = $this->cast();
        $caption = str_repeat("\u{5146}", AwardPhoto::CAPTION_MAX);
        $pid     = $this->direct($c['maker'])['PhotoId'];
        $photo   = $this->ok($this->svc->edit($this->id($c['maker']), $pid, null, $caption));
        $this->assertSame($caption, $photo['Caption']);
        $this->assertNotFalse(json_encode($photo));
    }
}

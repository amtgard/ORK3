<?php

declare(strict_types=1);

/**
 * Shared fixture for the award photo and Artisan Portfolio integration tests.
 * setUp() calls createPhotoFixture(), checks its own migrations, then
 * useFixturePark(). tearDownPhotoFixture() removes every row and file that
 * belongs to a player in $people.
 */
trait AwardPhotoFixture
{
    private CourtFixture $fx;

    private AwardPhoto $svc;

    private int $k = 0;

    private int $p = 0;

    private int $ka = 0;

    private int $awardId = 0;

    /** @var list<int> every player this test made */
    private array $people = [];

    /** @var list<string> temp files to remove */
    private array $tmp = [];

    private function createPhotoFixture(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Sandbox database not reachable.');
        }
        if (!function_exists('imagecreatetruecolor')) {
            $this->markTestSkipped('GD is not available.');
        }
        $this->fx = CourtFixture::create();
    }

    private function useFixturePark(): void
    {
        $this->k = $this->fx->firstKingdomId();
        $this->p = $this->fx->firstParkId($this->k);
        $ka      = $this->fx->firstKingdomAwardId($this->k);
        if (!$ka || $this->p <= 0) {
            $this->markTestSkipped('No park / kingdomaward in the sandbox kingdom.');
        }
        $this->ka      = (int) $ka['kingdomaward_id'];
        $this->awardId = (int) $ka['award_id'];
        $this->svc     = Ork3::$Lib->awardphoto;
        unset($_SESSION['is_authorized_mundane_id']);
    }

    private function tearDownPhotoFixture(): void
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

    private function award(array $c, int $revoked = 0): int
    {
        return $this->fx->createLedgerAward($this->id($c['recipient']), $this->ka, $this->awardId, 1, '', '', $revoked);
    }

    /** A real JPEG/PNG written to a temp file. */
    private function image(int $w = 400, int $h = 300, string $type = 'jpg', bool $alpha = false): string
    {
        $im = imagecreatetruecolor($w, $h);
        if ($alpha) {
            imagealphablending($im, false);
            imagesavealpha($im, true);
            imagefill($im, 0, 0, imagecolorallocatealpha($im, 10, 20, 30, 60));
        } else {
            imagefill($im, 0, 0, imagecolorallocate($im, 200, 40, 40));
            imagefilledrectangle($im, 0, 0, intdiv($w, 2), intdiv($h, 2), imagecolorallocate($im, 20, 40, 200));
        }
        $path = tempnam(sys_get_temp_dir(), 'aph') . '.' . $type;
        $type === 'png' ? imagepng($im, $path) : imagejpeg($im, $path, 90);
        imagedestroy($im);

        return $this->tmp[] = $path;
    }
}

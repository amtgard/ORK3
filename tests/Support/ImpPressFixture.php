<?php

declare(strict_types=1);

/**
 * Press Kit fixture: the IMP org fixture plus removal of every ork_imp_press*
 * row (and Press Use consent on the fixture's photos) tied to the fixture's
 * kingdoms, parks and players. Call pressCleanup() from tearDown before
 * tearDownFixture(); it ends with impCleanup(). Press tasks add their own
 * helpers here.
 *
 * Helpers: pressShip() makes the Press Kit (and the Planner) shipped;
 * pressLiveRelease() a live public release; pressPhoto() uploads a real
 * library photo through ImpPhoto::create (files under the test DIR_IMP,
 * deleted by pressCleanup); pressKitRow(), pressItem() and pressVersion()
 * insert rows directly; pressPdf(), pressPng() and pressZip() write temp
 * files (a store-only zip fakes DOCX/ODT), removed by pressCleanup.
 */
trait ImpPressFixture
{
    use ImpOrgFixture;

    /** Library photos made by pressPhoto(). @var list<int> */
    private array $pressPhotoIds = [];

    /** file_key values inserted by pressVersion(). @var list<string> */
    private array $pressFileKeys = [];

    /** Temp files made by pressPdf()/pressPng()/pressZip()/pressPhoto(). @var list<string> */
    private array $pressTempFiles = [];

    private int $pressPhotoSeq = 0;

    /**
     * A real library photo at [k,p] uploaded by $uploader through ImpPhoto::create.
     * The uploader needs an IMP role there and IMP must be on (impEnable).
     */
    private function pressPhoto(int $k, int $p, int $uploader, bool $creditRequired = true): int
    {
        $gd = imagecreatetruecolor(24, 16);
        imagefill($gd, 0, 0, imagecolorallocate($gd, 40, 90, 160));
        $f = tempnam(sys_get_temp_dir(), 'imppr');
        imagejpeg($gd, $f, 85);
        imagedestroy($gd);
        $this->pressTempFiles[] = $f;

        $n = ++$this->pressPhotoSeq;
        $photos = new ImpPhoto();
        $photos->setActor($uploader);
        $r = $photos->create($k, $p, [
            'Title' => 'Press fixture photo ' . $n,
            'Description' => '',
            'CreditRequired' => $creditRequired,
            'PhotographerIsUploader' => false,
            'PhotographerCredit' => 'Fixture Lens ' . $n,
            'Attest' => ['permission' => true, 'consent' => true, 'no_minors' => true, 'release' => true],
            'Tags' => [],
        ], $f, 'image/jpeg');
        $this->assertSame(0, (int) $r['Status'], 'pressPhoto: ' . (string) ($r['Error'] ?? ''));
        $id = (int) $r['PhotoId'];
        $this->pressPhotoIds[] = $id;
        return $id;
    }

    /** A kit row for [k,p]; $cols overrides columns by name. */
    private function pressKitRow(int $k, int $p, array $cols = []): void
    {
        $this->pressInsert('imp_press_kit', $cols + [
            'kingdom_id' => $k, 'park_id' => $p, 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /** A kit item at [k,p] (default: a draft team document); $cols overrides columns by name. */
    private function pressItem(int $k, int $p, array $cols): int
    {
        $now = date('Y-m-d H:i:s');
        return $this->pressInsert('imp_press_item', $cols + [
            'kingdom_id' => $k, 'park_id' => $p, 'type' => 'document', 'title' => 'Fixture item',
            'body' => '', 'draft_body' => '', 'created_by' => 0, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    /** A file version row for $itemId (next version_no, a fresh file_key); $cols overrides. */
    private function pressVersion(int $itemId, array $cols): int
    {
        $st = $this->pdo->prepare('SELECT COALESCE(MAX(version_no), 0) + 1 FROM ' . DB_PREFIX . 'imp_press_version WHERE imp_press_item_id = ?');
        $st->execute([$itemId]);
        $row = $cols + [
            'imp_press_item_id' => $itemId, 'version_no' => (int) $st->fetchColumn(), 'file_key' => bin2hex(random_bytes(16)),
            'ext' => 'pdf', 'mime' => 'application/pdf', 'bytes' => 1024, 'uploaded_by' => 0, 'uploaded_at' => date('Y-m-d H:i:s'),
        ];
        $this->pressFileKeys[] = (string) $row['file_key'];
        return $this->pressInsert('imp_press_version', $row);
    }

    /** @param array<string, scalar|null> $cols */
    private function pressInsert(string $table, array $cols): int
    {
        foreach (array_keys($cols) as $c) {
            if (!preg_match('/^[a-z_]+$/', (string) $c)) {
                throw new InvalidArgumentException("Bad column name {$c}");
            }
        }
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . $table . ' (' . implode(', ', array_keys($cols)) . ') VALUES ('
            . implode(', ', array_fill(0, count($cols), '?')) . ')'
        )->execute(array_values($cols));
        return (int) $this->pdo->lastInsertId();
    }

    /** A minimal valid one-page %PDF-1.4 temp file. */
    private function pressPdf(): string
    {
        $objs = [
            "<< /Type /Catalog /Pages 2 0 R >>",
            "<< /Type /Pages /Kids [3 0 R] /Count 1 >>",
            "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 200 200] >>",
        ];
        $out = "%PDF-1.4
";
        $offsets = [];
        foreach ($objs as $i => $o) {
            $offsets[] = strlen($out);
            $out .= ($i + 1) . " 0 obj
{$o}
endobj
";
        }
        $xref = strlen($out);
        $out .= "xref
0 " . (count($objs) + 1) . "
0000000000 65535 f 
";
        foreach ($offsets as $off) {
            $out .= sprintf("%010d 00000 n 
", $off);
        }
        $out .= "trailer
<< /Size " . (count($objs) + 1) . " /Root 1 0 R >>
startxref
{$xref}
%%EOF
";
        return $this->pressTemp($out, 'pdf');
    }

    /** A 32x24 PNG; with $alpha the top-left quarter is transparent. */
    private function pressPng(bool $alpha = true): string
    {
        $gd = imagecreatetruecolor(32, 24);
        imagefill($gd, 0, 0, imagecolorallocate($gd, 200, 40, 40));
        if ($alpha) {
            imagealphablending($gd, false);
            imagesavealpha($gd, true);
            imagefilledrectangle($gd, 0, 0, 15, 11, imagecolorallocatealpha($gd, 0, 0, 0, 127));
        }
        $f = tempnam(sys_get_temp_dir(), 'imppr');
        imagepng($gd, $f);
        imagedestroy($gd);
        $this->pressTempFiles[] = $f;
        return $f;
    }

    /** A store-only (uncompressed) zip of name => bytes, to fake DOCX/ODT or a plain zip. */
    private function pressZip(array $entries): string
    {
        $data = '';
        $central = '';
        foreach ($entries as $name => $bytes) {
            $name = (string) $name;
            $bytes = (string) $bytes;
            $crc = crc32($bytes);
            $len = strlen($bytes);
            $head = pack('vvvvvVVVvv', 20, 0, 0, 0, 0x21, $crc, $len, $len, strlen($name), 0);
            $central .= "PK" . pack('v', 20) . $head . pack('vvvVV', 0, 0, 0, 0, strlen($data)) . $name;
            $data .= "PK" . $head . $name . $bytes;
        }
        $zip = $data . $central . "PK" . pack('vvvvVVv', 0, 0, count($entries), count($entries), strlen($central), strlen($data), 0);
        return $this->pressTemp($zip, 'zip');
    }

    private function pressTemp(string $bytes, string $ext): string
    {
        $f = tempnam(sys_get_temp_dir(), 'imppr');
        $g = $f . '.' . $ext;
        rename($f, $g);
        file_put_contents($g, $bytes);
        $this->pressTempFiles[] = $g;
        return $g;
    }

    private function pressCleanup(): void
    {
        if (!isset($this->pdo)) {
            return;
        }
        $p = DB_PREFIX;
        // -1 for an empty list: 0 is Amtgard and every kingdom-level park_id.
        $ids = static fn (array $list): string => implode(',', array_map('intval', $list ?: [-1]));
        $k = $ids($this->fx['kingdom']);
        $pk = $ids($this->fx['park']);
        $m = $ids($this->fx['mundane']);

        $items = $ids($this->pdo->query(
            "SELECT imp_press_item_id FROM {$p}imp_press_item
              WHERE kingdom_id IN ({$k}) OR park_id IN ({$pk}) OR created_by IN ({$m})"
        )->fetchAll(PDO::FETCH_COLUMN));
        $versionWhere = "imp_press_item_id IN ({$items}) OR uploaded_by IN ({$m})";
        $versions = $ids($this->pdo->query(
            "SELECT imp_press_version_id FROM {$p}imp_press_version WHERE {$versionWhere}"
        )->fetchAll(PDO::FETCH_COLUMN));

        // Stored files of the fixture's versions: DIR_IMP . 'press/{yyyymm}/{file_key}*'.
        $keys = array_merge(
            $this->pressFileKeys,
            $this->pdo->query("SELECT file_key FROM {$p}imp_press_version WHERE {$versionWhere}")->fetchAll(PDO::FETCH_COLUMN)
        );
        $root = defined('DIR_IMP') ? DIR_IMP : DIR_ASSETS . 'imp/';
        foreach (array_unique($keys) as $key) {
            if (preg_match('/^[a-f0-9]{32}$/', (string) $key)) {
                foreach (glob($root . 'press/*/' . $key . '*') ?: [] as $f) {
                    @unlink($f);
                }
            }
        }
        $this->pressFileKeys = [];
        $this->pdo->exec("DELETE FROM {$p}imp_press_version_photo WHERE imp_press_version_id IN ({$versions})");
        $this->pdo->exec("DELETE FROM {$p}imp_press_version WHERE imp_press_version_id IN ({$versions})");
        $this->pdo->exec("DELETE FROM {$p}imp_press_download WHERE imp_press_item_id IN ({$items})");
        $this->pdo->exec(
            "DELETE FROM {$p}imp_press_hide
              WHERE kingdom_id IN ({$k}) OR park_id IN ({$pk}) OR imp_press_item_id IN ({$items}) OR hidden_by IN ({$m})"
        );
        $this->pdo->exec("DELETE FROM {$p}imp_press_item WHERE imp_press_item_id IN ({$items})");
        $this->pdo->exec("DELETE FROM {$p}imp_press_kit WHERE kingdom_id IN ({$k}) OR park_id IN ({$pk})");

        // Consent rows on the fixture's photos, before impCleanup() removes the photos.
        $this->pdo->exec(
            "DELETE FROM {$p}imp_photo_press
              WHERE changed_by IN ({$m})
                 OR imp_photo_id IN (SELECT imp_photo_id FROM {$p}imp_photo
                                      WHERE owner_kingdom_id IN ({$k}) OR owner_park_id IN ({$pk}) OR uploader_id IN ({$m}))"
        );
        $this->pdo->exec("DELETE FROM {$p}danger_audit WHERE method_call LIKE 'Imp::press%' AND by_whom_id IN ({$m})");

        // Library files of photos pressPhoto() uploaded.
        if ($this->pressPhotoIds) {
            $media = new ImpMedia();
            $fileKeys = $this->pdo->query(
                "SELECT imp_photo_id, file_key FROM {$p}imp_photo WHERE imp_photo_id IN (" . $ids($this->pressPhotoIds) . ')'
            )->fetchAll(PDO::FETCH_KEY_PAIR);
            foreach ($fileKeys as $photoId => $key) {
                $media->delete((string) $key, (int) $photoId);
            }
            $this->pdo->exec("DELETE FROM {$p}danger_audit WHERE method_call LIKE 'Imp::%' AND by_whom_id IN ({$m})");
            $this->pressPhotoIds = [];
        }
        foreach ($this->pressTempFiles as $f) {
            @unlink($f);
        }
        $this->pressTempFiles = [];

        $this->impCleanup();
    }

    /** Ship the Press Kit (kit and hidden edit page) and, when $planner, the Planner; undo with ImpSuite::setProviders(null). */
    private function pressShip(bool $planner): void
    {
        $press = new class () extends ImpPress {
            public const SUITE_PAGES = [
                'kit'  => ['label' => 'Kit', 'icon' => 'fa-newspaper', 'route' => 'ImpPress/index'],
                'edit' => ['label' => 'Edit', 'icon' => 'fa-pen', 'route' => 'ImpPress/edit', 'nav' => false],
            ];
        };
        $plan = $planner ? new class () extends ImpPlan {
            public const SUITE_PAGES = [
                'plan' => ['label' => 'Plan', 'icon' => 'fa-calendar-days', 'route' => 'ImpPlan/index'],
            ];
        } : null;
        ImpSuite::setProviders(['planner' => $plan, 'press' => $press, 'print' => null, 'brand' => null]);
    }

    /** A live public press release at kingdom $k. */
    private function pressLiveRelease(int $k): int
    {
        return $this->pressItem($k, 0, [
            'type' => 'release', 'title' => 'Spring war', 'summary' => 'Spring war is coming', 'audience' => 'public',
            'status' => 'live', 'body' => json_encode(['headline' => 'Spring war', 'body' => 'We fought in the park.']),
            'published_at' => date('Y-m-d H:i:s'),
        ]);
    }
}

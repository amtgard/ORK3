<?php

declare(strict_types=1);

/**
 * Brand Guidelines fixture: the IMP org fixture plus removal of every
 * ork_imp_brand* row tied to the fixture's kingdoms, parks and players.
 * Call impBrandCleanup() from tearDown before tearDownFixture(); it ends with
 * impCleanup(). Brand tasks add their own helpers here.
 *
 * Amtgard (0,0) is shared by every test: brandSet(0, 0, ...) and
 * brandEnableAmtgard() remember what they found and impBrandCleanup() puts it
 * back, so a test never leaves an Amtgard brand row or switch behind.
 */
trait ImpBrandFixture
{
    use ImpOrgFixture;

    /** File keys this test stored under DIR_IMP . 'brand/'. @var list<string> */
    private array $brandStoredKeys = [];

    /** Temp files made by tinyPng()/tinyJpeg(). @var list<string> */
    private array $brandTempFiles = [];

    /** The Amtgard brand row as it was before the test touched it (false = untouched, null = absent). */
    private $brandAmtgardRow = false;

    /** Marks created at Amtgard (0,0) by this test. @var list<int> */
    private array $brandAmtgardMarks = [];

    /** true when brandEnableAmtgard() inserted the Amtgard switch row. */
    private bool $brandAmtgardEnabled = false;

    private function impBrandCleanup(): void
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

        $marks = $this->pdo->query(
            "SELECT imp_brand_mark_id FROM {$p}imp_brand_mark
              WHERE kingdom_id IN ({$k}) OR park_id IN ({$pk}) OR created_by IN ({$m})"
        )->fetchAll(PDO::FETCH_COLUMN);
        $mk = $ids(array_merge($marks, $this->brandAmtgardMarks));
        $this->pdo->exec("DELETE FROM {$p}imp_brand_mark_file WHERE imp_brand_mark_id IN ({$mk}) OR created_by IN ({$m})");
        $this->pdo->exec("DELETE FROM {$p}imp_brand_mark WHERE imp_brand_mark_id IN ({$mk})");
        $this->pdo->exec("DELETE FROM {$p}imp_brand_log WHERE kingdom_id IN ({$k}) OR park_id IN ({$pk}) OR actor_id IN ({$m})");
        $this->pdo->exec(
            "DELETE FROM {$p}imp_brand
              WHERE kingdom_id IN ({$k}) OR park_id IN ({$pk}) OR updated_by IN ({$m}) OR public_by IN ({$m})"
        );

        if ($this->brandAmtgardRow !== false) {
            $this->pdo->exec("DELETE FROM {$p}imp_brand WHERE kingdom_id = 0 AND park_id = 0");
            if (is_array($this->brandAmtgardRow)) {
                $row = $this->brandAmtgardRow;
                $cols = array_keys($row);
                $st = $this->pdo->prepare(
                    "INSERT INTO {$p}imp_brand (" . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')'
                );
                $st->execute(array_values($row));
            }
            $this->brandAmtgardRow = false;
        }
        if ($this->brandAmtgardEnabled) {
            $this->pdo->exec("DELETE FROM {$p}imp_enabled WHERE kingdom_id = 0");
            $this->brandAmtgardEnabled = false;
        }
        $this->brandAmtgardMarks = [];

        $root = defined('DIR_IMP') ? DIR_IMP : DIR_ASSETS . 'imp/';
        foreach ($this->brandStoredKeys as $key) {
            foreach (glob($root . 'brand/*/' . $key . '*') ?: [] as $f) {
                @unlink($f);
            }
        }
        $this->brandStoredKeys = [];
        foreach ($this->brandTempFiles as $f) {
            @unlink($f);
        }
        $this->brandTempFiles = [];

        $this->impCleanup();
    }

    /**
     * Direct upsert of a scope's brand row for arranging rungs. $columns are
     * ork_imp_brand columns; arrays are JSON-encoded. Every TEXT NOT NULL JSON
     * column defaults to '[]'. Each call bumps rev and updated_at.
     */
    private function brandSet(int $k, int $p, array $columns): void
    {
        $t = DB_PREFIX . 'imp_brand';
        if ($k === 0 && $p === 0 && $this->brandAmtgardRow === false) {
            $prior = $this->pdo->query("SELECT * FROM {$t} WHERE kingdom_id = 0 AND park_id = 0")->fetch(PDO::FETCH_ASSOC);
            $this->brandAmtgardRow = $prior === false ? null : $prior;
        }
        $vals = [];
        foreach ($columns as $col => $v) {
            if (!preg_match('/^[a-z_]+$/', (string) $col)) {
                throw new InvalidArgumentException('Bad column ' . $col);
            }
            $vals[$col] = is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : (is_bool($v) ? (int) $v : $v);
        }
        $exists = $this->pdo->prepare("SELECT imp_brand_id FROM {$t} WHERE kingdom_id = ? AND park_id = ?");
        $exists->execute([$k, $p]);
        if ($exists->fetchColumn() === false) {
            $insert = ['kingdom_id' => $k, 'park_id' => $p];
            foreach (['palette_json', 'taglines_json', 'hashtags_json', 'handles_json', 'required_json', 'voice_words_json', 'rules_json'] as $json) {
                $insert[$json] = '[]';
            }
            $this->pdo->prepare(
                "INSERT INTO {$t} (" . implode(', ', array_keys($insert)) . ', created_at, updated_at) VALUES ('
                . implode(', ', array_fill(0, count($insert), '?')) . ', NOW(), NOW())'
            )->execute(array_values($insert));
        }
        $set = ['rev = rev + 1', 'updated_at = NOW()'];
        foreach (array_keys($vals) as $col) {
            $set[] = $col . ' = ?';
        }
        $this->pdo->prepare("UPDATE {$t} SET " . implode(', ', $set) . ' WHERE kingdom_id = ? AND park_id = ?')
            ->execute(array_merge(array_values($vals), [$k, $p]));
    }

    /**
     * Direct insert of a mark and its file rows. $cols: ork_imp_brand_mark
     * columns (name, kind, source, internal, status, sort_order, ...). $files:
     * list of file rows ['version' => 'full'|'dark'|'mono', 'ext', 'width',
     * 'height', 'transparent', 'src' => an image path to store under
     * DIR_IMP . 'brand/{Ym}/{key}.{ext}' (optional)]. Returns the mark id.
     */
    private function brandMark(int $k, int $p, array $cols, array $files = []): int
    {
        $px = DB_PREFIX;
        $row = $cols + [
            'kingdom_id' => $k,
            'park_id' => $p,
            'source' => 'upload',
            'name' => 'Test mark',
            'kind' => 'logo',
            'created_by' => $this->fx['mundane'][0] ?? 0,
        ];
        $row['kingdom_id'] = $k;
        $row['park_id'] = $p;
        foreach (array_keys($row) as $col) {
            if (!preg_match('/^[a-z_]+$/', (string) $col)) {
                throw new InvalidArgumentException('Bad column ' . $col);
            }
        }
        $this->pdo->prepare(
            "INSERT INTO {$px}imp_brand_mark (" . implode(', ', array_keys($row)) . ', created_at, updated_at) VALUES ('
            . implode(', ', array_fill(0, count($row), '?')) . ', NOW(), NOW())'
        )->execute(array_map(static fn ($v) => is_bool($v) ? (int) $v : $v, array_values($row)));
        $markId = (int) $this->pdo->lastInsertId();
        if ($k === 0 && $p === 0) {
            $this->brandAmtgardMarks[] = $markId;
        }

        $root = defined('DIR_IMP') ? DIR_IMP : DIR_ASSETS . 'imp/';
        foreach ($files as $f) {
            $key = bin2hex(random_bytes(16));
            $ext = (string) ($f['ext'] ?? 'png');
            if (isset($f['src'])) {
                $dir = $root . 'brand/' . date('Ym') . '/';
                if (!is_dir($dir)) {
                    mkdir($dir, 0775, true);
                }
                copy((string) $f['src'], $dir . $key . '.' . $ext);
                $this->brandStoredKeys[] = $key;
            }
            $this->pdo->prepare(
                "INSERT INTO {$px}imp_brand_mark_file
                 (imp_brand_mark_id, version, file_key, ext, width, height, transparent, bytes, created_by, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())"
            )->execute([
                $markId,
                (string) ($f['version'] ?? 'full'),
                $key,
                $ext,
                (int) ($f['width'] ?? 400),
                (int) ($f['height'] ?? 400),
                (int) ($f['transparent'] ?? 0),
                (int) ($f['bytes'] ?? 1000),
                $row['created_by'],
            ]);
        }
        return $markId;
    }

    /** Turn IMP on for Amtgard for this test only (cleanup removes the row if this added it). */
    private function brandEnableAmtgard(): void
    {
        $st = $this->pdo->query('SELECT 1 FROM ' . DB_PREFIX . 'imp_enabled WHERE kingdom_id = 0');
        if ($st->fetchColumn() === false) {
            $this->impEnable(0);
            $this->brandAmtgardEnabled = true;
        }
    }

    /** A GD-made 32x24 PNG temp file, with a transparent pixel when $alpha. */
    private function tinyPng(bool $alpha): string
    {
        $im = imagecreatetruecolor(32, 24);
        imagealphablending($im, false);
        imagesavealpha($im, true);
        imagefill($im, 0, 0, imagecolorallocatealpha($im, 94, 45, 121, 0));
        if ($alpha) {
            imagesetpixel($im, 0, 0, imagecolorallocatealpha($im, 255, 255, 255, 127));
        }
        $base = $this->brandTempFiles[] = (string) tempnam(sys_get_temp_dir(), 'impbrand');
        $path = $base . '.png';
        imagepng($im, $path);
        imagedestroy($im);
        return $this->brandTempFiles[] = $path;
    }

    /** A GD-made 32x24 JPEG temp file. */
    private function tinyJpeg(): string
    {
        $im = imagecreatetruecolor(32, 24);
        imagefill($im, 0, 0, imagecolorallocate($im, 201, 162, 39));
        $base = $this->brandTempFiles[] = (string) tempnam(sys_get_temp_dir(), 'impbrand');
        $path = $base . '.jpg';
        imagejpeg($im, $path, 90);
        imagedestroy($im);
        return $this->brandTempFiles[] = $path;
    }
}

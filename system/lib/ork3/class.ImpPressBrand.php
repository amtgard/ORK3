<?php

/**
 * IMP Press Kit's adapter to Brand (spec 5.6 "Changes", Rulings R13 and R40):
 * the only Press Kit code that knows the Brand module. Nothing from Brand is
 * copied or stored.
 *
 * It reads Brand only through the two actor-free methods ImpBrand::pressView()
 * and ImpBrand::ownFacts(), never resolve(..., 'member') and never own(), so
 * every answer is the same with no signed-in viewer and with the brand page
 * switched off.
 *
 * Which logos show on a scope's press page:
 *   - the scope's own non-internal marks (its ORK heraldry and uploads);
 *   - each ancestor's uploaded primary mark, only while that ancestor's own
 *     press page is live or its brand page is on; otherwise its ORK heraldry
 *     (full color only: its dark and one-color files are uploads).
 * Usage notes are the non-internal Do and Don't rules plus each shown mark's
 * clear space and minimum size.
 *
 * Logo bytes are served through ImpPress/logo/{token}.{logoKey}.{variant}
 * under the press page's own gate, via ImpBrand::fileRef() and
 * ImpBrandMedia::path(); no URL this class hands out points at ImpBrand/file/.
 */
class ImpPressBrand
{
    public const VERSIONS = ['full', 'dark', 'mono'];
    public const VERSION_LABELS = ['full' => 'Full color', 'dark' => 'For dark grounds', 'mono' => 'One color'];

    private const VERSION_WORDS = ['full' => 'full-color', 'dark' => 'for-dark-grounds', 'mono' => 'one-color'];
    private const KEY_RE = '/^[a-z0-9-]{1,40}$/';
    private const PHOENIX = 'images/clippy_large.png';

    /** Fresh per public call: ImpBrand memoizes builds for the life of its instance. */
    private ?ImpBrand $brand = null;

    /** isLive per ancestor scope within one call. @var array<string, bool> */
    private array $liveMemo = [];

    public function __construct()
    {
    }

    /**
     * Logos, usage notes and the brand facts the press page shows.
     *
     * @return array{Logos: list<array{Key:string, Name:string, From:string, Variants: list<array{Key:string, Label:string, Ext:string, W:int, H:int}>}>,
     *   Usage: list<string>, Accent:string, AboutShort:string, HasOwnMark:bool, Updated:string, BrandPublicRoute:string}
     */
    public function assets(int $k, int $p): array
    {
        $this->fresh();
        $facts = $this->brand->ownFacts($k, $p);
        $sel = $this->select($k, $p);
        if ($sel === null) {
            return [
                'Logos' => [], 'Usage' => [], 'Accent' => ImpBrand::FLOOR_HEX, 'AboutShort' => '',
                'HasOwnMark' => (bool) $facts['HasMark'], 'Updated' => '', 'BrandPublicRoute' => '',
            ];
        }
        $brand = $sel['brand'];
        $self = (string) $brand['scope']['token'];

        $logos = [];
        foreach ($sel['logos'] as $l) {
            $variants = [];
            foreach ($l['versions'] as $v) {
                $f = $l['mark']['versions'][$v];
                $variants[] = ['Key' => $v, 'Label' => self::VERSION_LABELS[$v], 'Ext' => (string) $f['ext'], 'W' => (int) $f['w'], 'H' => (int) $f['h']];
            }
            $logos[] = ['Key' => $l['key'], 'Name' => (string) $l['mark']['name'], 'From' => (string) $l['mark']['from'], 'Variants' => $variants];
        }

        $usage = [];
        foreach ($brand['voice']['rules'] ?? [] as $rule) {
            if (!empty($rule['internal']) || (string) ($rule['text'] ?? '') === '') {
                continue;
            }
            $usage[] = (($rule['kind'] ?? '') === 'dont' ? "Don't: " : 'Do: ') . $rule['text'];
        }
        $notes = [];   // note => the logos it applies to, so a note they share prints once
        foreach ($sel['logos'] as $l) {
            $m = $l['mark'];
            $name = (string) $m['name'];
            $cs = (int) round((float) ($m['clearSpace'] ?? 0) * 100);
            if ($cs > 0) {
                $notes["keep {$cs}% of the mark's height clear on every side."][$name] = $name;
            }
            $small = [];
            if ((float) ($m['minIn'] ?? 0) > 0) {
                $small[] = self::num((float) $m['minIn']) . ' in in print';
            }
            if ((int) ($m['minPx'] ?? 0) > 0) {
                $small[] = (int) $m['minPx'] . ' px on screen';
            }
            if ($small !== []) {
                $notes['smallest size ' . implode(', ', $small) . '.'][$name] = $name;
            }
        }
        foreach ($notes as $note => $names) {
            $all = count($names) > 1 && count($names) === count($sel['logos']);
            $usage[] = ($all ? 'Every logo' : implode(', ', $names)) . ': ' . $note;
        }
        $usage = array_values(array_unique($usage));

        $accent = (string) ($brand['palette'][0]['hex'] ?? '');
        if (preg_match('/^#[0-9a-f]{6}$/i', $accent) !== 1) {
            $accent = ImpBrand::FLOOR_HEX;
        }
        $aboutShort = '';
        foreach ($brand['words']['about'] ?? [] as $a) {
            if (($a['from'] ?? '') === $self) {
                $aboutShort = (string) $a['short'];
                break;
            }
        }
        $updated = (string) ($brand['updated'] ?? '');
        return [
            'Logos' => $logos,
            'Usage' => $usage,
            'Accent' => strtolower($accent),
            'AboutShort' => $aboutShort,
            'HasOwnMark' => (bool) $facts['HasMark'],
            'Updated' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $updated) === 1 ? $updated : '',
            'BrandPublicRoute' => !empty($brand['sources'][$self]['publicOn']) ? 'ImpBrand/public/' . $self : '',
        ];
    }

    /**
     * The file behind one logo variant the scope's press page shows, or null
     * when that logo or variant is not in assets() or the file is missing.
     *
     * @return array{Path:string, Ext:string, Name:string}|null
     */
    public function variant(int $k, int $p, string $logoKey, string $variantKey): ?array
    {
        if (preg_match(self::KEY_RE, $logoKey) !== 1 || !in_array($variantKey, self::VERSIONS, true)) {
            return null;
        }
        $this->fresh();
        $sel = $this->select($k, $p);
        if ($sel === null) {
            return null;
        }
        foreach ($sel['logos'] as $l) {
            if ($l['key'] !== $logoKey || !in_array($variantKey, $l['versions'], true)) {
                continue;
            }
            $m = $l['mark'];
            $file = $this->filePath($m, $variantKey);
            if ($file === null) {
                return null;
            }
            $scope = ImpPressText::slug((string) ($sel['brand']['scope']['fullName'] ?? ''));
            $name = $scope . '-' . ImpPressText::slug((string) $m['name']) . '-' . self::VERSION_WORDS[$variantKey] . '.' . $file['Ext'];
            return ['Path' => $file['Path'], 'Ext' => $file['Ext'], 'Name' => $name];
        }
        return null;
    }

    /**
     * The pressView() brand object after the ancestor rule, its marks limited
     * to the logos assets() shows and every version URL (url, master, thumb)
     * rewritten to ImpPress/logo/{token}.{logoKey}.{variant}. null when
     * pressView() refuses (unknown scope, IMP off). It holds no ImpBrand/file/
     * URL, no internal mark, rule or voice note and no persona.
     */
    public function brandForKit(int $k, int $p): ?array
    {
        $this->fresh();
        $sel = $this->select($k, $p);
        if ($sel === null) {
            return null;
        }
        $brand = $sel['brand'];
        $token = (string) $brand['scope']['token'];
        $marks = [];
        foreach ($sel['logos'] as $l) {
            $m = $l['mark'];
            $versions = [];
            foreach (self::VERSIONS as $v) {
                $f = $m['versions'][$v] ?? null;
                if ($f === null || !in_array($v, $l['versions'], true)) {
                    $versions[$v] = null;
                    continue;
                }
                $url = 'ImpPress/logo/' . $token . '.' . $l['key'] . '.' . $v;
                $versions[$v] = ['url' => $url, 'master' => $url, 'thumb' => $url] + $f;
            }
            $m['versions'] = $versions;
            $marks[] = $m;
        }
        $hasPrimary = false;
        foreach ($marks as $i => $m) {
            if (!empty($m['primary']) && !$hasPrimary) {
                $hasPrimary = true;
            } else {
                $marks[$i]['primary'] = false;
            }
        }
        if (!$hasPrimary && $marks !== []) {
            $marks[0]['primary'] = true;
        }
        $brand['marks'] = $marks;
        $brand['lastChange'] = null;
        // Belt and braces: the press view already strips internal notes and rules.
        $brand['voice']['notes'] = array_values(array_filter($brand['voice']['notes'] ?? [], static fn (array $n) => empty($n['internal'])));
        $brand['voice']['rules'] = array_values(array_filter($brand['voice']['rules'] ?? [], static fn (array $r) => empty($r['internal'])));
        return $brand;
    }

    // -----------------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------------

    private function fresh(): void
    {
        $this->brand = new ImpBrand();
        $this->liveMemo = [];
    }

    /**
     * The press-view brand and the logos it shows after the ancestor rule:
     * ['brand' => array, 'logos' => list<['key', 'mark', 'versions' => list<string>]>]; null when pressView refuses.
     */
    private function select(int $k, int $p): ?array
    {
        $r = $this->brand->pressView($k, $p);
        if ((int) $r['Status'] !== 0 || !isset($r['Brand'])) {
            return null;
        }
        $brand = $r['Brand'];
        $byFrom = [];
        foreach ($brand['marks'] ?? [] as $m) {
            if (!empty($m['internal'])) {
                continue;
            }
            $byFrom[(string) $m['from']][] = $m;
        }

        $logos = [];
        foreach (Ork3::$Lib->impaccess->ancestors($k, $p) as $i => [$ak, $ap]) {
            $token = ImpAccess::scopeToken($ak, $ap);
            $rungMarks = $byFrom[$token] ?? [];
            if ($i === 0) {
                foreach ($rungMarks as $m) {
                    $this->addLogo($logos, $m, self::VERSIONS);
                }
                continue;
            }
            $public = !empty($brand['sources'][$token]['publicOn']) || $this->ancestorLive($ak, $ap);
            $picked = null;
            if ($public) {
                $primaryId = $this->ancestorUploadedPrimary($ak, $ap, $token);
                foreach ($rungMarks as $m) {
                    if ($primaryId !== null && empty($m['linked']) && $m['id'] === $primaryId) {
                        $picked = $m;
                        break;
                    }
                }
            }
            if ($picked !== null) {
                $this->addLogo($logos, $picked, self::VERSIONS);
                continue;
            }
            foreach ($rungMarks as $m) {
                if (!empty($m['linked'])) {
                    $this->addLogo($logos, $m, $public ? self::VERSIONS : ['full']);
                    break;
                }
            }
        }
        return ['brand' => $brand, 'logos' => $logos];
    }

    /** @param list<string> $allowed */
    private function addLogo(array &$logos, array $mark, array $allowed): void
    {
        $key = !empty($mark['linked']) ? 'orkh-' . (string) $mark['from'] : 'mark-' . (int) $mark['id'];
        if (preg_match(self::KEY_RE, $key) !== 1) {
            return;
        }
        $versions = [];
        foreach ($allowed as $v) {
            if (!empty($mark['versions'][$v])) {
                $versions[] = $v;
            }
        }
        if ($versions === []) {
            return;
        }
        $logos[] = ['key' => $key, 'mark' => $mark, 'versions' => $versions];
    }

    private function ancestorLive(int $k, int $p): bool
    {
        return $this->liveMemo[$k . ':' . $p] ??= (new ImpPressKit())->isLive($k, $p);
    }

    /** The id of the ancestor's own resolved primary when it is one of its uploads, else null. */
    private function ancestorUploadedPrimary(int $k, int $p, string $token)
    {
        $r = $this->brand->pressView($k, $p);
        if ((int) $r['Status'] !== 0) {
            return null;
        }
        foreach ($r['Brand']['marks'] ?? [] as $m) {
            if (!empty($m['primary'])) {
                return empty($m['linked']) && empty($m['internal']) && (string) $m['from'] === $token ? $m['id'] : null;
            }
        }
        return null;
    }

    /** ['Path', 'Ext'] of a shown mark's version, or null when the file is missing. */
    private function filePath(array $mark, string $version): ?array
    {
        $f = $mark['versions'][$version] ?? null;
        if ($f === null) {
            return null;
        }
        // The linked ORK heraldry's full-colour image is the ORK's own file.
        if (!empty($mark['linked']) && $version === 'full') {
            $s = ImpAccess::parseScope((string) $mark['from']);
            if ($s === null) {
                return null;
            }
            $ext = (string) $f['ext'] === 'jpg' ? 'jpg' : 'png';
            if ($s['type'] === 'amtgard') {
                $path = DIR_ASSETS . self::PHOENIX;
                $ext = 'png';
            } elseif ($s['type'] === 'kingdom') {
                $path = DIR_KINGDOM_HERALDRY . sprintf('%04d', (int) $s['id']) . '.' . $ext;
            } else {
                $path = DIR_PARK_HERALDRY . sprintf('%05d', (int) $s['id']) . '.' . $ext;
            }
            return is_file($path) ? ['Path' => $path, 'Ext' => $ext] : null;
        }
        // Uploads: the Brand file id is in its own URL; Brand says which stored key it is.
        if (preg_match('#ImpBrand/file/([0-9]+)\.#', (string) ($f['master'] ?? $f['url'] ?? ''), $mm) !== 1) {
            return null;
        }
        $ref = $this->brand->fileRef((int) $mm[1]);
        if ($ref === null) {
            return null;
        }
        $path = Ork3::$Lib->impbrandmedia->path($ref['FileKey'], 'master');
        return $path !== null && is_file($path) ? ['Path' => $path, 'Ext' => (string) $ref['Ext']] : null;
    }

    private static function num(float $n): string
    {
        return rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
    }
}

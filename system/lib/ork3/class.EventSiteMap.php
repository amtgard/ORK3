<?php

/**
 * The event site map: an organiser's picture of the site, with markers on it.
 * This file holds the pure core (keys, marker catalogue, validation, grouping, client shape).
 */
class EventSiteMap extends Ork3
{
    public const MAX_POIS = 150;
    public const LABEL_MAX = 60;
    public const ALIAS_MAX = 40;
    public const ALIASES_MAX = 5;
    public const IMAGE_MAX_BYTES = 2097152;
    public const IMAGE_MAX_EDGE = 2400;
    public const IMAGE_SMALL_EDGE = 1200;
    public const IMAGE_MAX_PIXELS = 40000000;
    public const UPLOAD_BUDGET_BYTES = 921600;

    private const SITE_ICONS = [
        ['key' => 'site-parking', 'fa' => 'fa-square-parking', 'suggest' => 'Parking', 'color' => '#1565c0'],
        ['key' => 'site-restroom', 'fa' => 'fa-restroom', 'suggest' => 'Restrooms', 'color' => '#37474f'],
        ['key' => 'site-firstaid', 'fa' => 'fa-kit-medical', 'suggest' => 'First Aid', 'color' => '#c62828'],
        ['key' => 'site-water', 'fa' => 'fa-faucet-drip', 'suggest' => 'Water', 'color' => '#0277bd'],
        ['key' => 'site-showers', 'fa' => 'fa-shower', 'suggest' => 'Showers', 'color' => '#00838f'],
        ['key' => 'site-camping', 'fa' => 'fa-campground', 'suggest' => 'Camping', 'color' => '#2e7d32'],
        ['key' => 'site-cabins', 'fa' => 'fa-bed', 'suggest' => 'Cabins', 'color' => '#5d4037'],
        ['key' => 'site-fire', 'fa' => 'fa-fire', 'suggest' => 'Fire Pit', 'color' => '#bf360c'],
        ['key' => 'site-kitchen', 'fa' => 'fa-fire-burner', 'suggest' => 'Kitchen', 'color' => '#bf4d00'],
        ['key' => 'site-trash', 'fa' => 'fa-dumpster', 'suggest' => 'Trash', 'color' => '#455a64'],
        ['key' => 'site-gate', 'fa' => 'fa-door-open', 'suggest' => 'Gate', 'color' => '#4e342e'],
        ['key' => 'site-info', 'fa' => 'fa-circle-info', 'suggest' => 'Information', 'color' => '#1565c0'],
        ['key' => 'site-merchants', 'fa' => 'fa-store', 'suggest' => 'Merchants', 'color' => '#6a1b9a'],
        ['key' => 'site-accessible', 'fa' => 'fa-wheelchair', 'suggest' => 'Accessible', 'color' => '#1565c0'],
        ['key' => 'site-archery', 'fa' => 'fa-bullseye', 'suggest' => 'Archery Range', 'color' => '#ad1457'],
    ];

    private const SHAPE_ICONS = [
        ['key' => 'shape-pin', 'fa' => 'fa-location-dot', 'anchor' => 'bottom', 'name' => 'Pin'],
        ['key' => 'shape-pushpin', 'fa' => 'fa-map-pin', 'anchor' => 'bottom', 'name' => 'Push pin'],
        ['key' => 'shape-flag', 'fa' => 'fa-flag', 'anchor' => 'center', 'name' => 'Flag'],
        ['key' => 'shape-circle', 'fa' => 'fa-circle', 'anchor' => 'center', 'name' => 'Circle'],
        ['key' => 'shape-square', 'fa' => 'fa-square', 'anchor' => 'center', 'name' => 'Square'],
        ['key' => 'shape-triangle', 'fa' => 'fa-play fa-rotate-270', 'anchor' => 'center', 'name' => 'Triangle'],
        ['key' => 'shape-diamond', 'fa' => 'fa-diamond', 'anchor' => 'center', 'name' => 'Diamond'],
        ['key' => 'shape-star', 'fa' => 'fa-star', 'anchor' => 'center', 'name' => 'Star'],
    ];

    private const PALETTE = [
        ['key' => 'red', 'hex' => '#c0392b', 'name' => 'Red'],
        ['key' => 'orange', 'hex' => '#bf4d00', 'name' => 'Orange'],
        ['key' => 'gold', 'hex' => '#8a6500', 'name' => 'Gold'],
        ['key' => 'green', 'hex' => '#276749', 'name' => 'Green'],
        ['key' => 'blue', 'hex' => '#1565c0', 'name' => 'Blue'],
        ['key' => 'purple', 'hex' => '#7b1fa2', 'name' => 'Purple'],
        ['key' => 'pink', 'hex' => '#c2185b', 'name' => 'Pink'],
        ['key' => 'slate', 'hex' => '#546e7a', 'name' => 'Slate'],
    ];

    public function __construct()
    {
        parent::__construct();
    }

    /** The normalised form of a place name; two names with the same key are the same place. */
    public static function placeKey(string $text): string
    {
        $s = mb_strtolower($text, 'UTF-8');
        $s = str_replace('&', ' and ', $s);
        $s = str_replace(["'", "\u{2019}", "\u{2018}"], '', $s);
        $s = trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s));
        if (str_starts_with($s, 'the ')) {
            $s = substr($s, 4);
        }

        return $s;
    }

    /** @return array{groups: list<array>, colors: list<array>} */
    public static function markerCatalogue(): array
    {
        $schedule = [];
        foreach (EventPlanning::ScheduleCategories() as $name => $cfg) {
            $schedule[] = [
                'key' => 'cat-' . $cfg['tag'], 'fa' => $cfg['icon'], 'style' => 'badge', 'anchor' => 'center',
                'color' => $cfg['bold'], 'suggest' => '', 'name' => $name,
            ];
        }
        $site = [];
        foreach (self::SITE_ICONS as $i) {
            $site[] = [
                'key' => $i['key'], 'fa' => $i['fa'], 'style' => 'badge', 'anchor' => 'center',
                'color' => $i['color'], 'suggest' => $i['suggest'],
                'name' => $i['key'] === 'site-gate' ? 'Gate or Troll' : $i['suggest'],
            ];
        }
        $shapes = [];
        foreach (self::SHAPE_ICONS as $i) {
            $shapes[] = [
                'key' => $i['key'], 'fa' => $i['fa'], 'style' => 'glyph', 'anchor' => $i['anchor'],
                'color' => '#c0392b', 'suggest' => '', 'name' => $i['name'],
            ];
        }

        return [
            'groups' => [
                ['key' => 'schedule', 'label' => 'Schedule', 'icons' => $schedule],
                ['key' => 'site', 'label' => 'Site', 'icons' => $site],
                ['key' => 'shapes', 'label' => 'Shapes', 'icons' => $shapes],
            ],
            'colors' => self::PALETTE,
        ];
    }

    /** A catalogue icon entry; an unknown key gives the 'shape-pin' entry. */
    public static function iconFor(string $key): array
    {
        $pin = null;
        foreach (self::markerCatalogue()['groups'] as $g) {
            foreach ($g['icons'] as $i) {
                if ($i['key'] === $key) {
                    return $i;
                }
                if ($i['key'] === 'shape-pin') {
                    $pin = $i;
                }
            }
        }

        return $pin;
    }

    public static function isIconKey(string $key): bool
    {
        foreach (self::markerCatalogue()['groups'] as $g) {
            foreach ($g['icons'] as $i) {
                if ($i['key'] === $key) {
                    return true;
                }
            }
        }

        return false;
    }

    public static function isColorKey(string $key): bool
    {
        return $key === '' || self::colorHex($key) !== '';
    }

    public static function colorHex(string $key): string
    {
        foreach (self::PALETTE as $c) {
            if ($c['key'] === $key) {
                return $c['hex'];
            }
        }

        return '';
    }

    /**
     * Group markers into places by label key.
     *
     * @param array<int, array> $pois server Poi shape
     * @return array{Places: list<array>, PlaceKeys: array<string, string>}
     */
    public static function buildPlaces(array $pois): array
    {
        usort($pois, static fn ($a, $b) => (int) $a['Id'] <=> (int) $b['Id']);
        $places = [];
        $aliasSeen = [];
        foreach ($pois as $poi) {
            $key = self::placeKey((string) $poi['Label']);
            if ($key === '') {
                continue;
            }
            if (!isset($places[$key])) {
                $places[$key] = [
                    'Name' => $poi['Label'], 'Key' => $key, 'Aliases' => [],
                    'Icon' => $poi['Icon'], 'Color' => $poi['Color'], 'PoiIds' => [],
                ];
                $aliasSeen[$key] = [$key => true];
            }
            $places[$key]['PoiIds'][] = (int) $poi['Id'];
            foreach ((array) ($poi['Aliases'] ?? []) as $alias) {
                $ak = self::placeKey((string) $alias);
                if ($ak === '' || isset($aliasSeen[$key][$ak])) {
                    continue;
                }
                $aliasSeen[$key][$ak] = true;
                $places[$key]['Aliases'][] = $alias;
            }
        }

        $keys = [];
        foreach ($places as $k => $p) {
            $keys[$k] = $p['Name'];
        }
        $claims = [];
        foreach ($places as $p) {
            foreach ($p['Aliases'] as $alias) {
                $claims[self::placeKey($alias)][$p['Name']] = true;
            }
        }
        foreach ($claims as $ak => $names) {
            if ($ak !== '' && !isset($keys[$ak]) && count($names) === 1) {
                $keys[$ak] = (string) array_key_first($names);
            }
        }
        foreach (array_keys($keys) as $k) {
            if (preg_match('/^[0-9]+( [0-9]+)*$/', (string) $k)) {
                unset($keys[$k]);
            }
        }

        return ['Places' => array_values($places), 'PlaceKeys' => $keys];
    }

    /**
     * Validate and clean the marker fields of a request. Only keys present in $in appear in the result.
     *
     * @return array{0: ?string, 1: array} [error, fields]
     */
    public static function normalizePoiFields(array $in, bool $isAdd): array
    {
        $f = [];
        if ($isAdd || array_key_exists('Label', $in)) {
            $label = self::cleanText($in['Label'] ?? '');
            if ($label === '' || self::placeKey($label) === '') {
                return ['Label: give the place a name.', []];
            }
            if (mb_strlen($label) > self::LABEL_MAX) {
                return ['Label: at most ' . self::LABEL_MAX . ' characters.', []];
            }
            $f['label'] = $label;
        }
        if (array_key_exists('Aliases', $in)) {
            $labelKey = self::placeKey($f['label'] ?? self::cleanText($in['Label'] ?? ''));
            $seen = [$labelKey => true];
            $clean = [];
            foreach ((array) $in['Aliases'] as $alias) {
                if (!is_scalar($alias) && $alias !== null) {
                    return ['Also called: each name must be text.', []];
                }
                $a = self::cleanText($alias);
                if ($a === '') {
                    continue;
                }
                if (mb_strlen($a) > self::ALIAS_MAX) {
                    return ['Also called: each name at most ' . self::ALIAS_MAX . ' characters.', []];
                }
                if (str_contains($a, '|')) {
                    return ['Also called: names cannot contain "|".', []];
                }
                $k = self::placeKey($a);
                if ($k === '' || isset($seen[$k])) {
                    continue;
                }
                $seen[$k] = true;
                $clean[] = $a;
            }
            if (count($clean) > self::ALIASES_MAX) {
                return ['Also called: at most ' . self::ALIASES_MAX . ' names.', []];
            }
            $f['aliases'] = $clean;
        }
        if (array_key_exists('Icon', $in)) {
            if (!is_scalar($in['Icon']) || !self::isIconKey((string) $in['Icon'])) {
                return ['Icon: unknown marker icon.', []];
            }
            $f['icon'] = (string) $in['Icon'];
        }
        if (array_key_exists('Color', $in)) {
            if (!is_scalar($in['Color']) || !self::isColorKey((string) $in['Color'])) {
                return ['Color: unknown colour.', []];
            }
            $f['color'] = (string) $in['Color'];
        }
        foreach (['X' => 'x', 'Y' => 'y'] as $name => $field) {
            if ($isAdd || array_key_exists($name, $in)) {
                $v = $in[$name] ?? null;
                if (!is_numeric($v) || !is_finite((float) $v)) {
                    return [$name . ': must be a number.', []];
                }
                $f[$field] = round(max(0.0, min(100.0, (float) $v)), 3);
            }
        }

        return [null, $f];
    }

    /** Text with control and format characters turned into spaces, then trimmed; non-text gives ''. */
    private static function cleanText(mixed $v): string
    {
        if (!is_scalar($v)) {
            return '';
        }

        return trim((string) preg_replace('/[\p{Cc}\p{Cf}\s]+/u', ' ', (string) $v));
    }

    /**
     * What to do to a photo to undo its EXIF orientation: rotate first (GD imagerotate degrees,
     * counter-clockwise), then flip horizontally.
     *
     * @return array{rotate: int, flip: bool}
     */
    public static function exifOps(int $orientation): array
    {
        $t = [
            1 => [0, false], 2 => [0, true], 3 => [180, false], 4 => [180, true],
            5 => [270, true], 6 => [270, false], 7 => [90, true], 8 => [90, false],
        ];
        [$rotate, $flip] = $t[$orientation] ?? [0, false];

        return ['rotate' => $rotate, 'flip' => $flip];
    }

    public static function limits(): array
    {
        return [
            'pois' => self::MAX_POIS, 'label' => self::LABEL_MAX, 'aliases' => self::ALIASES_MAX,
            'alias' => self::ALIAS_MAX, 'uploadBytes' => self::UPLOAD_BUDGET_BYTES, 'maxEdge' => self::IMAGE_MAX_EDGE,
        ];
    }

    public static function clientPoi(array $poi): array
    {
        return [
            'id' => (int) $poi['Id'],
            'label' => (string) $poi['Label'],
            'aliases' => array_values((array) $poi['Aliases']),
            'icon' => (string) $poi['Icon'],
            'color' => (string) $poi['Color'],
            'x' => (float) $poi['X'],
            'y' => (float) $poi['Y'],
            'version' => (string) $poi['Version'],
        ];
    }

    /** forOccurrence() result -> the #esm-data shape. */
    public static function clientData(array $siteMap, bool $canEdit): array
    {
        $map = null;
        if (!empty($siteMap['Map'])) {
            $m = $siteMap['Map'];
            $map = [
                'url' => (string) $m['Url'],
                'smallUrl' => isset($m['SmallUrl']) ? (string) $m['SmallUrl'] : null,
                'width' => (int) $m['Width'],
                'height' => (int) $m['Height'],
                'version' => (string) $m['Version'],
            ];
        }

        return [
            'canEdit' => $canEdit,
            'map' => $map,
            'pois' => array_map([self::class, 'clientPoi'], array_values($siteMap['Pois'] ?? [])),
            'catalogue' => self::markerCatalogue(),
            'limits' => self::limits(),
        ];
    }
}

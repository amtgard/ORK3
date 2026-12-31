<?php

/**
 * The event site map: an organiser's picture of the site, with markers on it.
 * This file holds the pure core (keys, marker catalogue, validation, grouping, client shape).
 */
class EventSiteMap extends Ork3
{
    /** Shown only for server faults (disk, directory); refusals about the picture itself use their own messages. */
    private const SAVE_FAULT = 'The site map could not be saved. Please try again, and tell an administrator if it keeps happening.';

    public const MAX_POIS = 150;
    public const LABEL_MAX = 60;
    public const ALIAS_MAX = 40;
    public const ALIASES_MAX = 5;
    public const IMAGE_MAX_BYTES = 2097152;
    public const IMAGE_MAX_EDGE = 2400;
    public const IMAGE_SMALL_EDGE = 1200;
    public const IMAGE_MAX_PIXELS = 24000000;
    public const UPLOAD_BUDGET_BYTES = 921600;
    /** Most past maps offered to "Use a past event's map" (applied after the map filter). */
    protected const COPY_SOURCES_LIMIT = 50;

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
            if (!is_array($in['Aliases']) || !array_is_list($in['Aliases'])) {
                return ['Also called: invalid.', []];
            }
            $labelKey = self::placeKey($f['label'] ?? self::cleanText($in['Label'] ?? ''));
            $seen = [$labelKey => true];
            $clean = [];
            foreach ($in['Aliases'] as $alias) {
                if (!is_string($alias)) {
                    return ['Also called: invalid.', []];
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

    // ---- The picture: upload, replace, remove, read ------------------------------------

    /**
     * Store (or replace) the occurrence's map picture.
     * Request: Token, EventId, EventCalendarDetailId, Image (base64), Markers 'keep'|'clear', and
     * optionally what the caller saw: Seen (the map's Version, '' for no map) and SeenMarkers
     * (marker ids; read with 'clear' only). When another picture, or a marker the caller never
     * saw, is there now, nothing is saved and the reply is Conflict with the current SiteMap.
     */
    public function SetImage($request): array
    {
        [$error, $uid, $eventId, $detailId] = $this->authorizeWrite((array) $request);
        if ($error !== null) {
            return $error;
        }
        $markers = $request['Markers'] ?? 'keep';
        if ($markers !== 'keep' && $markers !== 'clear') {
            return InvalidParameter('Markers must be keep or clear');
        }
        $this->seenVersion = is_string($request['Seen'] ?? null) ? trim($request['Seen']) : null;
        $this->seenMarkers = $markers === 'clear' && is_array($request['SeenMarkers'] ?? null)
            ? array_map('intval', array_filter($request['SeenMarkers'], 'is_numeric')) : null;

        // 1. Bytes present and at most 2 MB (checked on the base64 text first, so a huge body is never decoded).
        $b64 = is_string($request['Image'] ?? null) ? $request['Image'] : '';
        if ($b64 === '') {
            return InvalidParameter('No image was sent.');
        }
        if (strlen($b64) > (int) ceil(self::IMAGE_MAX_BYTES * 4 / 3) + 8) {
            return InvalidParameter('That image is too large (max 2 MB).');
        }
        $bytes = base64_decode($b64, true);
        if ($bytes === false || $bytes === '') {
            return InvalidParameter('No image was sent.');
        }
        if (strlen($bytes) > self::IMAGE_MAX_BYTES) {
            return InvalidParameter('That image is too large (max 2 MB).');
        }

        $tmp = tempnam(sys_get_temp_dir(), 'esm');
        if ($tmp === false) {
            return ProcessingError(self::SAVE_FAULT);
        }
        $written = [];
        $im = null;
        try {
            if (@file_put_contents($tmp, $bytes) !== strlen($bytes)) {
                error_log('EventSiteMap::SetImage could not write the upload to ' . $tmp);

                return ProcessingError(self::SAVE_FAULT);
            }
            unset($bytes);

            // 2. JPEG or PNG by magic bytes.
            $type = @exif_imagetype($tmp);
            if ($type !== IMAGETYPE_JPEG && $type !== IMAGETYPE_PNG) {
                return InvalidParameter('Only JPEG and PNG images are supported.');
            }
            // 3. The header's pixel count, before GD decodes anything.
            $size = @getimagesize($tmp);
            if ($size === false || (int) $size[0] < 1 || (int) $size[1] < 1) {
                return InvalidParameter('That image could not be read.');
            }
            if ((int) $size[0] * (int) $size[1] > self::IMAGE_MAX_PIXELS
                || !self::decodeFitsInMemory((int) $size[0], (int) $size[1], self::memoryLimitBytes((string) ini_get('memory_limit')), memory_get_usage())) {
                return InvalidParameter('That image has too many pixels (max 24 megapixels).');
            }

            // 4. Decode; undo a JPEG's EXIF orientation.
            $isPng = $type === IMAGETYPE_PNG;
            $im = $isPng ? @imagecreatefrompng($tmp) : @imagecreatefromjpeg($tmp);
            if ($im === false) {
                $im = null;
                return InvalidParameter('That image could not be read.');
            }
            if ($isPng) {
                imagepalettetotruecolor($im);
            } else {
                $exif = @exif_read_data($tmp);
                $ops = self::exifOps((int) (is_array($exif) ? ($exif['Orientation'] ?? 1) : 1));
                if ($ops['rotate'] !== 0) {
                    $rot = imagerotate($im, (float) $ops['rotate'], 0);
                    if ($rot === false) {
                        return InvalidParameter('That image could not be read.');
                    }
                    $im = $rot;
                }
                if ($ops['flip']) {
                    imageflip($im, IMG_FLIP_HORIZONTAL);
                }
            }

            // 5. Longest edge at most 2400; never enlarge.
            $im = $this->scaleToEdge($im, self::IMAGE_MAX_EDGE);
            if ($im === null) {
                return InvalidParameter('That image could not be read.');
            }
            $w = imagesx($im);
            $h = imagesy($im);

            // 6. New files under a new token; the previous map stays untouched until the commit.
            $dir = $this->imageDir();
            if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                error_log('EventSiteMap::SetImage could not create ' . $dir);

                return ProcessingError(self::SAVE_FAULT);
            }
            $token = bin2hex(random_bytes(8));
            $ext = $isPng ? 'png' : 'jpg';

            $master = $dir . $this->fileName($detailId, $token, $ext, false);
            $written[] = $master;
            if (!$this->saveImage($im, $master, $isPng, 88)) {
                error_log('EventSiteMap::SetImage could not write ' . $master);

                return ProcessingError(self::SAVE_FAULT);
            }
            if (max($w, $h) > self::IMAGE_SMALL_EDGE) {
                $small = $this->scaleToEdge($im, self::IMAGE_SMALL_EDGE);
                $smallPath = $dir . $this->fileName($detailId, $token, $ext, true);
                $written[] = $smallPath;
                if ($small === null) {
                    return InvalidParameter('That image could not be read.');
                }
                if (!$this->saveImage($small, $smallPath, $isPng, 82)) {
                    error_log('EventSiteMap::SetImage could not write ' . $smallPath);

                    return ProcessingError(self::SAVE_FAULT);
                }
            }

            // 7. One transaction: the row, and the markers when asked.
            if (!$this->writeMapRow($detailId, $ext, $token, $w, $h, $uid, $markers === 'clear')) {
                if ($this->staleReplace) {
                    return ['Status' => Success(), 'Conflict' => true, 'SiteMap' => $this->forOccurrence($detailId)];
                }
                return ProcessingError(self::SAVE_FAULT);
            }
            $written = [];
            $this->bustEventMode($detailId); // before the old files go, so no fresh load is sent their URL

            // 8. After the commit, the files of the token the row held inside the write transaction
            //    (read FOR UPDATE, so two racing replaces each remove the other's token, never leaving an orphan).
            if ($this->replacedToken !== null && $this->replacedToken !== $token) {
                $this->unlinkToken($detailId, $this->replacedToken);
                // 'picture', not 'token': the audit log blanks any key of that name.
                Ork3::$Lib->dangeraudit->audit(
                    'EventSiteMap::SetImage',
                    ['EventCalendarDetailId' => $detailId, 'by_whom_id' => $uid, 'Markers' => $markers],
                    'Event',
                    $eventId,
                    ['picture' => $this->replacedToken, 'markers' => $this->replacedMarkers],
                    ['picture' => $token, 'markers' => $markers === 'clear' ? 0 : $this->replacedMarkers]
                );
            }

            return ['Status' => Success(), 'SiteMap' => $this->forOccurrence($detailId)];
        } finally {
            if ($im !== null) {
                unset($im);
            }
            @unlink($tmp);
            foreach ($written as $f) {
                @unlink($f);
            }
        }
    }

    /** Remove the occurrence's map, its markers and its files. Idempotent. */
    public function RemoveMap($request): array
    {
        [$error, $uid, $eventId, $detailId] = $this->authorizeWrite((array) $request);
        if ($error !== null) {
            return $error;
        }
        try {
            $old = $this->readRow($detailId);
        } catch (RuntimeException $e) {
            return ProcessingError('The site map could not be removed.');
        }
        if ($old === null) {
            return ['Status' => Success()];
        }
        // The picture to unlink is the one held under the lock: a replace may have landed since the read above.
        $this->beginTrans();
        $held = $this->lockMapToken($detailId);
        $markerIds = $held === false ? null : $this->markerIds($detailId);
        $this->db->Clear();
        if ($markerIds === null
            || !$this->db->ExecuteChecked('DELETE FROM ' . DB_PREFIX . 'event_sitemap WHERE event_calendardetail_id = ' . $detailId)) {
            $this->db->RollbackTrans();

            return ProcessingError('The site map could not be removed.');
        }
        if (!$this->db->CommitTrans()) {
            return ProcessingError('The site map could not be removed.');
        }
        if ($held === null) {
            return ['Status' => Success()]; // someone else removed it first
        }
        $this->bustEventMode($detailId);
        $this->unlinkToken($detailId, $held);
        Ork3::$Lib->dangeraudit->audit(
            'EventSiteMap::RemoveMap',
            ['EventCalendarDetailId' => $detailId, 'by_whom_id' => $uid],
            'Event',
            $eventId,
            ['picture' => $held, 'markers' => count($markerIds)],
            null
        );

        return ['Status' => Success()];
    }

    /** The server shape of an occurrence that has no map. */
    public static function emptySiteMap(): array
    {
        return ['Map' => null, 'Pois' => [], 'Places' => [], 'PlaceKeys' => []];
    }

    /** The occurrence's map and markers in the server shape. */
    public function forOccurrence(int $detailId): array
    {
        $empty = self::emptySiteMap();
        try {
            $row = $this->readRow($detailId);
        } catch (RuntimeException $e) {
            return $empty; // display only: a failed read shows no map, and nothing is written from it
        }
        if ($row === null) {
            return $empty;
        }
        $name = fn (bool $small): string => $this->imageBaseUrl() . $this->fileName($detailId, $row['token'], $row['ext'], $small);
        $edge = max($row['width'], $row['height']);
        $map = [
            'Url' => $name(false),
            'SmallUrl' => $edge > self::IMAGE_SMALL_EDGE ? $name(true) : null,
            'Width' => $row['width'],
            'Height' => $row['height'],
            'Version' => $row['modified'],
        ];

        $pois = [];
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT event_sitemap_poi_id, label, aliases, icon, color, x_pct, y_pct, modified
             FROM ' . DB_PREFIX . 'event_sitemap_poi WHERE event_calendardetail_id = ' . $detailId . '
             ORDER BY event_sitemap_poi_id'
        );
        while ($rs && $rs->Next()) {
            $pois[] = [
                'Id' => (int) $rs->event_sitemap_poi_id,
                'Label' => (string) $rs->label,
                'Aliases' => array_values(array_filter(explode('|', (string) $rs->aliases), static fn ($a) => trim($a) !== '')),
                'Icon' => (string) $rs->icon,
                'Color' => (string) $rs->color,
                'X' => (float) $rs->x_pct,
                'Y' => (float) $rs->y_pct,
                'Version' => (string) $rs->modified,
            ];
        }
        $grouped = self::buildPlaces($pois);

        return ['Map' => $map, 'Pois' => $pois, 'Places' => $grouped['Places'], 'PlaceKeys' => $grouped['PlaceKeys']];
    }

    // ---- Markers -------------------------------------------------------------------------

    /**
     * Add or update one marker (spec 6.4). Request: Token, EventId, EventCalendarDetailId, then
     * ClientKey (add) or Id and Seen (update), and any of Label, Aliases, Icon, Color, X, Y.
     */
    public function SavePoi($request): array
    {
        $request = (array) $request;
        [$error, $uid, , $detailId] = $this->authorizeWrite($request);
        if ($error !== null) {
            return $error;
        }
        $isAdd = empty($request['Id']);
        $clientKey = '';
        if ($isAdd) {
            $clientKey = is_string($request['ClientKey'] ?? null) ? $request['ClientKey'] : '';
            if (!preg_match('/^[A-Za-z0-9_-]{16,32}$/D', $clientKey)) {
                return InvalidParameter('ClientKey: invalid.');
            }
        }
        $in = [];
        foreach (['Label', 'Aliases', 'Icon', 'Color', 'X', 'Y'] as $k) {
            if (array_key_exists($k, $request)) {
                $in[$k] = $request[$k];
            }
        }
        // The alias check needs the label's own key, so an update that sends no Label borrows the stored one.
        $borrowedLabel = false;
        if (!$isAdd && !array_key_exists('Label', $in) && array_key_exists('Aliases', $in)) {
            $stored = $this->readPoi((int) $request['Id'], $detailId, false);
            if ($stored !== null) {
                $in['Label'] = $stored['Label'];
                $borrowedLabel = true;
            }
            $this->afterLabelBorrowed((int) $request['Id']);
        }
        [$vError, $fields] = self::normalizePoiFields($in, $isAdd);
        if ($vError !== null) {
            return InvalidParameter($vError);
        }

        $this->beginTrans();
        try {
            [$result, $commit] = $isAdd
                ? $this->addPoiLocked($detailId, $uid, $clientKey, $fields)
                : $this->updatePoiLocked($detailId, (int) $request['Id'], $fields, $request['Seen'] ?? null, $borrowedLabel ? $in : null);
        } catch (Throwable $e) {
            $this->db->RollbackTrans();
            throw $e;
        }
        if (!$commit) {
            $this->db->RollbackTrans();

            return $result;
        }
        if (!$this->db->CommitTrans()) {
            return ProcessingError('The marker could not be saved.');
        }
        $this->bustEventMode($detailId);

        return $result;
    }

    /** Remove a marker. Schedule text is left as written; InUse says how many items named the place. */
    public function RemovePoi($request): array
    {
        $request = (array) $request;
        [$error, , , $detailId] = $this->authorizeWrite($request);
        if ($error !== null) {
            return $error;
        }
        $id = (int) ($request['Id'] ?? 0);
        if (!valid_id($id)) {
            return InvalidParameter('Id: invalid.');
        }
        $poi = $this->readPoi($id, $detailId, false);
        if ($poi === null) {
            return ['Status' => Success(), 'InUse' => 0];
        }
        $this->db->Clear();
        if (!$this->db->ExecuteChecked(
            'DELETE FROM ' . DB_PREFIX . 'event_sitemap_poi WHERE event_sitemap_poi_id = ' . $id . ' AND event_calendardetail_id = ' . $detailId
        )) {
            return ProcessingError('The marker could not be removed.');
        }
        $this->bustEventMode($detailId);
        $labelKey = self::placeKey($poi['Label']);
        $others = $this->labelsOfOthers($detailId, $id);
        if ($others === null) {
            return ['Status' => Success(), 'InUse' => 0]; // the marker is gone; the in-use count is only a hint
        }
        foreach ($others as $label) {
            if (self::placeKey($label) === $labelKey) {
                return ['Status' => Success(), 'InUse' => 0]; // another marker still names the place
            }
        }
        $keys = [$labelKey => true];
        foreach ($poi['Aliases'] as $alias) {
            $keys[self::placeKey($alias)] = true;
        }
        unset($keys['']);
        $inUse = 0;
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT location FROM ' . DB_PREFIX . 'event_schedule WHERE event_calendardetail_id = ' . $detailId
        );
        while ($rs && $rs->Next()) {
            if (isset($keys[self::placeKey((string) $rs->location)])) {
                $inUse++;
            }
        }

        return ['Status' => Success(), 'InUse' => $inUse];
    }

    /** Test seam: runs between borrowing the stored label for validation and taking the row lock. */
    protected function afterLabelBorrowed(int $poiId): void
    {
    }

    /** Test seam over EventPlanning::relabelScheduleLocation. */
    protected function relabel(int $detailId, string $fromLabel, string $toLabel): ?int
    {
        return (new EventPlanning())->relabelScheduleLocation($detailId, $fromLabel, $toLabel);
    }

    /** @return array{0: array, 1: bool} [reply, commit] */
    private function addPoiLocked(int $detailId, int $uid, string $clientKey, array $fields): array
    {
        $existing = $this->readPoiByKey($detailId, $clientKey);
        if ($existing !== null) {
            return [['Status' => Success(), 'Poi' => $existing, 'Relabeled' => 0], false];
        }
        $this->db->Clear();
        $lock = $this->db->DataSet(
            'SELECT event_calendardetail_id FROM ' . DB_PREFIX . 'event_sitemap
             WHERE event_calendardetail_id = ' . $detailId . ' FOR UPDATE'
        );
        if (!$lock || !$lock->Next()) {
            return [InvalidParameter('Upload a site map first.'), false];
        }
        $this->db->Clear();
        $cnt = $this->db->DataSet(
            'SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'event_sitemap_poi WHERE event_calendardetail_id = ' . $detailId
        );
        if (!$cnt || (isset($cnt->__ERROR[0][1]) && $cnt->__ERROR[0][1] !== '00000') || !$cnt->Next()) {
            return [ProcessingError('The marker could not be saved.'), false];
        }
        if ((int) $cnt->n >= self::MAX_POIS) {
            return [InvalidParameter('A site map can hold at most ' . self::MAX_POIS . ' markers.'), false];
        }
        // Fail closed: a count that did not run must not skip the cap.
        $this->db->Clear();
        $this->db->label = (string) $fields['label'];
        $this->db->aliases = implode('|', $fields['aliases'] ?? []);
        $this->db->icon = (string) ($fields['icon'] ?? 'shape-pin');
        $this->db->color = (string) ($fields['color'] ?? '');
        $this->db->x_pct = number_format((float) $fields['x'], 3, '.', '');
        $this->db->y_pct = number_format((float) $fields['y'], 3, '.', '');
        $this->db->client_key = $clientKey;
        $this->db->ExecuteChecked(
            'INSERT INTO ' . DB_PREFIX . 'event_sitemap_poi
               (event_calendardetail_id, label, aliases, icon, color, x_pct, y_pct, client_key, created_by)
             VALUES (' . $detailId . ', :label, :aliases, :icon, :color, :x_pct, :y_pct, :client_key, ' . $uid . ')'
        );
        // A failed insert is a duplicate key (a racing resend) as often as not: the read-back answers both.
        $poi = $this->readPoiByKey($detailId, $clientKey);
        if ($poi === null) {
            return [ProcessingError('The marker could not be saved.'), false];
        }

        return [['Status' => Success(), 'Poi' => $poi, 'Relabeled' => 0], true];
    }

    /** @return array{0: array, 1: bool} [reply, commit] */
    private function updatePoiLocked(int $detailId, int $id, array $fields, mixed $seen, ?array $borrowedInput = null): array
    {
        $stored = $this->readPoi($id, $detailId, true);
        if ($stored === null) {
            return [['Status' => Success(), 'Gone' => true], false];
        }
        if ($seen !== null && $seen !== '' && trim((string) $seen) !== $stored['Version']) {
            return [['Status' => Success(), 'Conflict' => true, 'Poi' => $stored], false];
        }
        if ($borrowedInput !== null) {
            // The label was only borrowed to check the aliases; re-check against the locked row and never write it.
            $borrowedInput['Label'] = $stored['Label'];
            [$vError, $again] = self::normalizePoiFields($borrowedInput, false);
            if ($vError !== null) {
                return [InvalidParameter($vError), false];
            }
            $fields = $again;
            unset($fields['label']);
        }
        $renamed = isset($fields['label']) && $fields['label'] !== $stored['Label'];
        if (isset($fields['label']) && !$renamed) {
            unset($fields['label']);
        }
        if ($renamed && !isset($fields['aliases'])) {
            $newKey = self::placeKey($fields['label']);
            $kept = array_values(array_filter($stored['Aliases'], static fn ($a) => self::placeKey($a) !== $newKey));
            if (count($kept) !== count($stored['Aliases'])) {
                $fields['aliases'] = $kept;
            }
        }
        $sets = [];
        $this->db->Clear();
        if (isset($fields['label'])) {
            $this->db->label = $fields['label'];
            $sets[] = 'label = :label';
        }
        if (isset($fields['aliases'])) {
            $this->db->aliases = implode('|', $fields['aliases']);
            $sets[] = 'aliases = :aliases';
        }
        if (isset($fields['icon'])) {
            $this->db->icon = $fields['icon'];
            $sets[] = 'icon = :icon';
        }
        if (isset($fields['color'])) {
            $this->db->color = $fields['color'];
            $sets[] = 'color = :color';
        }
        foreach (['x', 'y'] as $axis) {
            if (isset($fields[$axis])) {
                $this->db->{$axis . '_pct'} = number_format((float) $fields[$axis], 3, '.', '');
                $sets[] = $axis . '_pct = :' . $axis . '_pct';
            }
        }
        $sets[] = 'modified = GREATEST(NOW(), modified + INTERVAL 1 SECOND)';
        if (!$this->db->ExecuteChecked(
            'UPDATE ' . DB_PREFIX . 'event_sitemap_poi SET ' . implode(', ', $sets) . '
             WHERE event_sitemap_poi_id = ' . $id . ' AND event_calendardetail_id = ' . $detailId
        )) {
            return [ProcessingError('The marker could not be saved.'), false];
        }
        $relabeled = 0;
        if ($renamed) {
            $oldKey = self::placeKey($stored['Label']);
            $shared = false;
            $others = $this->labelsOfOthers($detailId, $id);
            if ($others === null) {
                return [ProcessingError('The place could not be renamed.'), false];
            }
            foreach ($others as $label) {
                if (self::placeKey($label) === $oldKey) {
                    $shared = true;
                    break;
                }
            }
            if (!$shared) {
                $n = $this->relabel($detailId, $stored['Label'], $fields['label']);
                if ($n === null) {
                    return [ProcessingError('The place could not be renamed.'), false];
                }
                $relabeled = $n;
            }
        }
        $poi = $this->readPoi($id, $detailId, false);
        if ($poi === null) {
            return [ProcessingError('The marker could not be saved.'), false];
        }

        return [['Status' => Success(), 'Poi' => $poi, 'Relabeled' => $relabeled], true];
    }

    /** @return ?list<string> labels of the occurrence's markers other than $exceptId; null when the read failed */
    protected function labelsOfOthers(int $detailId, int $exceptId): ?array
    {
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT label FROM ' . DB_PREFIX . 'event_sitemap_poi
             WHERE event_calendardetail_id = ' . $detailId . ' AND event_sitemap_poi_id <> ' . $exceptId
        );
        if (!$rs || (isset($rs->__ERROR[0][1]) && $rs->__ERROR[0][1] !== '00000')) {
            return null;
        }
        $out = [];
        while ($rs->Next()) {
            $out[] = (string) $rs->label;
        }

        return $out;
    }

    private function poiSelect(): string
    {
        return 'SELECT event_sitemap_poi_id, label, aliases, icon, color, x_pct, y_pct, modified FROM ' . DB_PREFIX . 'event_sitemap_poi';
    }

    private function readPoiByKey(int $detailId, string $clientKey): ?array
    {
        $this->db->Clear();
        $this->db->client_key = $clientKey;
        $rs = $this->db->DataSet(
            $this->poiSelect() . ' WHERE event_calendardetail_id = ' . $detailId . ' AND client_key = :client_key'
        );

        return ($rs && $rs->Next()) ? $this->poiFromRow($rs) : null;
    }

    private function readPoi(int $id, int $detailId, bool $forUpdate): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $this->db->Clear();
        $rs = $this->db->DataSet(
            $this->poiSelect() . ' WHERE event_sitemap_poi_id = ' . $id . ' AND event_calendardetail_id = ' . $detailId
            . ($forUpdate ? ' FOR UPDATE' : '')
        );

        return ($rs && $rs->Next()) ? $this->poiFromRow($rs) : null;
    }

    private function poiFromRow(object $rs): array
    {
        return [
            'Id' => (int) $rs->event_sitemap_poi_id,
            'Label' => (string) $rs->label,
            'Aliases' => array_values(array_filter(explode('|', (string) $rs->aliases), static fn ($a) => trim($a) !== '')),
            'Icon' => (string) $rs->icon,
            'Color' => (string) $rs->color,
            'X' => (float) $rs->x_pct,
            'Y' => (float) $rs->y_pct,
            'Version' => (string) $rs->modified,
        ];
    }

    /** Delete every file of the given occurrences' maps (whatever their token). */
    public function unlinkFilesForDetails(array $detailIds): void
    {
        foreach ($detailIds as $id) {
            $id = (int) $id;
            if ($id <= 0) {
                continue;
            }
            foreach (glob($this->imageDir() . sprintf('%06d-*', $id)) ?: [] as $f) {
                @unlink($f);
            }
        }
    }

    /**
     * Past published occurrences with a map that the caller may start this one from, within
     * the destination's scope (see mapCopySources; the source needs no edit authority of its
     * own, as a published event's map is public). Request: Token, EventId, EventCalendarDetailId (the destination).
     *
     * @return array{Status: array|int, Sources?: list<array{EventId: int, EventCalendarDetailId: int, Name: string, ParkName: string, StartDate: string, ItemCount: int, MarkerCount: int, SameEvent: bool}>}
     */
    public function ListMapCopySources($request): array
    {
        [$error, , $eventId, $detailId] = $this->authorizeWrite((array) $request);
        if ($error !== null) {
            return $error;
        }
        $sources = $this->mapCopySources($eventId, $detailId);
        if ($sources === null) {
            return ProcessingError('The past events could not be listed.');
        }

        return ['Status' => Success(), 'Sources' => $sources];
    }

    /**
     * Start this occurrence's map from another's: the picture and the markers, as new files
     * with a new token. The source must be one ListMapCopySources offers this caller for this
     * occurrence (computed here, never taken from the client). Request: Token, EventId,
     * EventCalendarDetailId (the destination), SourceDetailId.
     *
     * @return array{Status: array|int, SiteMap?: array}
     */
    public function CopyMapFrom($request): array
    {
        [$error, $uid, $eventId, $detailId] = $this->authorizeWrite((array) $request);
        if ($error !== null) {
            return $error;
        }
        $raw = $request['SourceDetailId'] ?? null;
        $sourceId = (is_int($raw) || (is_string($raw) && preg_match('/^[1-9][0-9]{0,9}$/', $raw))) ? (int) $raw : 0;
        if (!valid_id($sourceId)) {
            return InvalidParameter('Invalid source.');
        }
        $sources = $this->mapCopySources($eventId, $detailId);
        if ($sources === null) {
            return ProcessingError('The past events could not be listed.');
        }
        if (!in_array($sourceId, array_column($sources, 'EventCalendarDetailId'), true)) {
            return NoAuthorization();
        }
        try {
            if ($this->readRow($detailId) !== null) {
                return InvalidParameter('This event already has a site map.');
            }
            if (!$this->copyToOccurrence($sourceId, $detailId, $uid)) {
                return $this->readRow($detailId) !== null
                    ? InvalidParameter('This event already has a site map.')
                    : ProcessingError('The site map could not be copied.');
            }
        } catch (RuntimeException $e) {
            return ProcessingError('The site map could not be copied.');
        }
        $this->bustEventMode($detailId);
        Ork3::$Lib->dangeraudit->audit(
            'EventSiteMap::CopyMapFrom',
            ['EventCalendarDetailId' => $detailId, 'by_whom_id' => $uid, 'SourceDetailId' => $sourceId],
            'Event',
            $eventId,
            null,
            null
        );

        return ['Status' => Success(), 'SiteMap' => $this->forOccurrence($detailId)];
    }

    /**
     * Past published occurrences that have a map and sit in the destination's scope: for a
     * kingdom-level event, every event of the kingdom (any park, or none); for a park event,
     * that park's events plus the kingdom-level events of its kingdom. Newest first, capped
     * after the map join. Null when they cannot be read.
     *
     * @return ?list<array<string, mixed>>
     */
    private function mapCopySources(int $eventId, int $detailId): ?array
    {
        $this->db->Clear();
        $ev = $this->db->DataSet(
            'SELECT kingdom_id, park_id FROM ' . DB_PREFIX . 'event WHERE event_id = ' . $eventId . ' LIMIT 1'
        );
        if (!$ev || (isset($ev->__ERROR[0][1]) && $ev->__ERROR[0][1] !== '00000')) {
            return null;
        }
        if (!$ev->Next()) {
            return [];
        }
        $kingdomId = (int) $ev->kingdom_id;
        $parkId = (int) $ev->park_id;
        if ($parkId > 0) {
            $scope = '(e.park_id = ' . $parkId . ' OR (e.kingdom_id = ' . $kingdomId . ' AND (e.park_id IS NULL OR e.park_id = 0)))';
        } elseif ($kingdomId > 0) {
            $scope = 'e.kingdom_id = ' . $kingdomId;
        } else {
            return [];
        }

        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT cd.event_id, cd.event_calendardetail_id, cd.event_start, e.name, p.name AS park_name,
                    (SELECT COUNT(*) FROM ' . DB_PREFIX . 'event_schedule s
                     WHERE s.event_calendardetail_id = cd.event_calendardetail_id) AS item_count,
                    (SELECT COUNT(*) FROM ' . DB_PREFIX . 'event_sitemap_poi m
                     WHERE m.event_calendardetail_id = cd.event_calendardetail_id) AS marker_count
             FROM ' . DB_PREFIX . 'event_sitemap sm
             JOIN ' . DB_PREFIX . 'event_calendardetail cd ON cd.event_calendardetail_id = sm.event_calendardetail_id
             JOIN ' . DB_PREFIX . 'event e ON e.event_id = cd.event_id
             LEFT JOIN ' . DB_PREFIX . 'park p ON p.park_id = e.park_id
             WHERE ' . $scope . "
               AND e.status = 'published'
               AND cd.event_start < NOW()
               AND cd.event_calendardetail_id != " . $detailId . '
             ORDER BY cd.event_start DESC, cd.event_calendardetail_id DESC
             LIMIT ' . (int) static::COPY_SOURCES_LIMIT
        );
        if (!$rs || (isset($rs->__ERROR[0][1]) && $rs->__ERROR[0][1] !== '00000')) {
            return null;
        }
        $out = [];
        while ($rs->Next()) {
            $out[] = [
                'EventId' => (int) $rs->event_id,
                'EventCalendarDetailId' => (int) $rs->event_calendardetail_id,
                'Name' => (string) $rs->name,
                'ParkName' => (string) ($rs->park_name ?? ''),
                'StartDate' => substr((string) $rs->event_start, 0, 10),
                'ItemCount' => (int) $rs->item_count,
                'MarkerCount' => (int) $rs->marker_count,
                'SameEvent' => (int) $rs->event_id === $eventId,
            ];
        }

        return $out;
    }

    /**
     * Copy one occurrence's map and markers to another that has none (a copied event).
     * True with nothing copied when the source has no map; false when the destination already
     * has one, or on failure (the copied files are then removed). The copy gets a new token and
     * its own files, so deleting either occurrence never touches the other.
     */
    public function copyToOccurrence(int $srcDetailId, int $dstDetailId, int $actorId): bool
    {
        try {
            $src = $this->readRow($srcDetailId);
            if ($src === null) {
                return true;
            }
            if ($this->readRow($dstDetailId) !== null) {
                return false;
            }
        } catch (RuntimeException $e) {
            return false; // a failed read is not "no map": report the copy as failed
        }
        if (!preg_match('/^[0-9a-f]{16}$/', $src['token']) || !preg_match('/^[a-z]{3,4}$/', $src['ext'])) {
            return false;
        }

        $dir = $this->imageDir();
        $token = bin2hex(random_bytes(8));
        $written = [];
        $ok = true;
        foreach ([false, true] as $small) {
            $from = $dir . $this->fileName($srcDetailId, $src['token'], $src['ext'], $small);
            if (!is_file($from)) {
                if (!$small) {
                    $ok = false;
                }
                continue;
            }
            $to = $dir . $this->fileName($dstDetailId, $token, $src['ext'], $small);
            if (!@copy($from, $to)) {
                $ok = false;
                break;
            }
            $written[] = $to;
        }

        if ($ok) {
            $ok = $this->insertCopiedRows($srcDetailId, $dstDetailId, $src, $token, $actorId);
        }
        if (!$ok) {
            foreach ($written as $f) {
                @unlink($f);
            }
        }

        return $ok;
    }

    /** The map row and its markers (client_key NULL: a copy is not a resend), in one transaction. */
    private function insertCopiedRows(int $srcDetailId, int $dstDetailId, array $src, string $token, int $actorId): bool
    {
        $this->beginTrans();
        $this->db->Clear();
        $this->db->ext = $src['ext'];
        $this->db->token = $token;
        $ok = $this->db->ExecuteChecked(
            'INSERT INTO ' . DB_PREFIX . 'event_sitemap (event_calendardetail_id, ext, token, width, height, uploaded_by)
             VALUES (' . $dstDetailId . ', :ext, :token, ' . (int) $src['width'] . ', ' . (int) $src['height'] . ', ' . $actorId . ')'
        );
        if ($ok) {
            $this->db->Clear();
            $ok = $this->db->ExecuteChecked(
                'INSERT INTO ' . DB_PREFIX . 'event_sitemap_poi
                   (event_calendardetail_id, label, aliases, icon, color, x_pct, y_pct, client_key, created_by)
                 SELECT ' . $dstDetailId . ', label, aliases, icon, color, x_pct, y_pct, NULL, ' . $actorId . '
                   FROM ' . DB_PREFIX . 'event_sitemap_poi WHERE event_calendardetail_id = ' . $srcDetailId
            );
        }
        if (!$ok) {
            $this->db->RollbackTrans();

            return false;
        }

        return (bool) $this->db->CommitTrans();
    }

    /** @return array{0: ?array, 1: int, 2: int, 3: int} [error, actor id, event id, detail id] */
    protected function authorizeWrite(array $request): array
    {
        $uid = (int) Ork3::$Lib->authorization->IsAuthorized((string) ($request['Token'] ?? ''));
        if ($uid <= 0) {
            return [BadToken(), 0, 0, 0];
        }
        $eventId = (int) ($request['EventId'] ?? 0);
        $detailId = (int) ($request['EventCalendarDetailId'] ?? 0);
        if (!valid_id($eventId) || !valid_id($detailId)) {
            return [InvalidParameter('Invalid event or detail id'), $uid, 0, 0];
        }
        $planning = new EventPlanning();
        $belongs = $planning->AssertDetailBelongsToEvent(['EventId' => $eventId, 'EventCalendarDetailId' => $detailId]);
        if (empty($belongs['Belongs'])) {
            return [InvalidParameter('Detail does not belong to event'), $uid, $eventId, $detailId];
        }
        if (!$planning->CanManageEventDetail($uid, $eventId, $detailId, 'schedule')) {
            return [NoAuthorization(), $uid, $eventId, $detailId];
        }

        return [null, $uid, $eventId, $detailId];
    }

    /** The token the row held when the last writeMapRow replaced it (read under lock); null when there was no row. */
    protected ?string $replacedToken = null;
    /** Markers the map had when the last writeMapRow replaced its picture. */
    private int $replacedMarkers = 0;
    /** What SetImage's caller saw (see its doc); null when it did not say. */
    private ?string $seenVersion = null;
    private ?array $seenMarkers = null;
    /** The last writeMapRow saved nothing because the map had moved on from what the caller saw. */
    private bool $staleReplace = false;

    /** Event Mode's cached copies carry the picture's URL and the markers. */
    private function bustEventMode(int $detailId): void
    {
        (new EventMode())->bust_shared_for_detail($detailId);
    }

    /**
     * Lock the occurrence's map for this transaction. The parent row is locked first: two first
     * uploads have no map row to queue on, and the loser would never learn whose file it replaced.
     *
     * @return string|false|null the picture's token; null when there is no map; false when the read failed
     */
    private function lockMapToken(int $detailId): string|false|null
    {
        foreach (['event_calendardetail_id' => 'event_calendardetail', 'token' => 'event_sitemap'] as $col => $table) {
            $this->db->Clear();
            $rs = $this->db->DataSet(
                'SELECT ' . $col . ' FROM ' . DB_PREFIX . $table . ' WHERE event_calendardetail_id = ' . $detailId . ' FOR UPDATE'
            );
            if (!$rs || (isset($rs->__ERROR[0][1]) && $rs->__ERROR[0][1] !== '00000')) {
                return false;
            }
        }

        return $rs->Next() ? (string) $rs->token : null;
    }

    /** @return ?list<int> the occurrence's marker ids; null when they could not be read */
    private function markerIds(int $detailId): ?array
    {
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT event_sitemap_poi_id FROM ' . DB_PREFIX . 'event_sitemap_poi WHERE event_calendardetail_id = ' . $detailId
        );
        if (!$rs || (isset($rs->__ERROR[0][1]) && $rs->__ERROR[0][1] !== '00000')) {
            return null;
        }
        $ids = [];
        while ($rs->Next()) {
            $ids[] = (int) $rs->event_sitemap_poi_id;
        }

        return $ids;
    }

    /** Insert or update the map row (and clear markers) in one transaction. Test seam. */
    protected function writeMapRow(int $detailId, string $ext, string $token, int $w, int $h, int $uid, bool $clearMarkers): bool
    {
        $this->replacedToken = null;
        $this->staleReplace = false;
        $this->beginTrans();
        $held = $this->lockMapToken($detailId);
        $markerIds = $held === false ? null : $this->markerIds($detailId);
        if ($markerIds === null) {
            $this->db->RollbackTrans();

            return false;
        }
        try {
            $this->staleReplace = ($this->seenVersion !== null && $this->seenVersion !== (string) ($this->readRow($detailId)['modified'] ?? ''))
                || ($this->seenMarkers !== null && array_diff($markerIds, $this->seenMarkers) !== []);
        } catch (RuntimeException $e) {
            $this->db->RollbackTrans();

            return false;
        }
        if ($this->staleReplace) {
            $this->db->RollbackTrans();

            return false;
        }
        $this->db->Clear();
        $this->db->ext = $ext;
        $this->db->token = $token;
        $ok = $this->db->ExecuteChecked(
            'INSERT INTO ' . DB_PREFIX . 'event_sitemap (event_calendardetail_id, ext, token, width, height, uploaded_by)
             VALUES (' . $detailId . ', :ext, :token, ' . $w . ', ' . $h . ', ' . $uid . ')
             ON DUPLICATE KEY UPDATE ext = VALUES(ext), token = VALUES(token), width = VALUES(width),
               height = VALUES(height), uploaded_by = VALUES(uploaded_by),
               modified = GREATEST(NOW(), modified + INTERVAL 1 SECOND)'
        );
        if ($ok && $clearMarkers) {
            $this->db->Clear();
            $ok = $this->db->ExecuteChecked(
                'DELETE FROM ' . DB_PREFIX . 'event_sitemap_poi WHERE event_calendardetail_id = ' . $detailId
            );
        }
        if (!$ok) {
            $this->db->RollbackTrans();

            return false;
        }

        if (!$this->db->CommitTrans()) {
            return false;
        }
        $this->replacedToken = $held;
        $this->replacedMarkers = count($markerIds);

        return true;
    }

    /** memory_limit text ('256M', '1G', '512K', '-1', plain bytes) as bytes; -1 for unlimited or unreadable. */
    public static function memoryLimitBytes(string $limit): int
    {
        $limit = trim($limit);
        if (!preg_match('/^([0-9]+)\s*([kmg]?)b?$/i', $limit, $m)) {
            return -1;
        }
        $n = (int) $m[1];
        if ($n === 0 && $limit !== '' && $m[1] === '0') {
            return -1; // 0 is not a real limit
        }
        $mult = ['' => 1, 'k' => 1024, 'm' => 1048576, 'g' => 1073741824][strtolower($m[2])];

        return $n * $mult;
    }

    /**
     * Whether decoding a $w x $h image fits: GD truecolor is 4 bytes a pixel and the decode, the
     * EXIF rotate copy and the scaled copy can all be alive at once (3 x), plus a small constant.
     * $limit is memoryLimitBytes() (-1 = unlimited, always fits).
     */
    public static function decodeFitsInMemory(int $w, int $h, int $limit, int $used): bool
    {
        if ($limit < 0) {
            return true;
        }

        return $w * $h * 4 * 3 + 8388608 <= $limit - $used;
    }

    protected function imageDir(): string
    {
        return defined('DIR_EVENT_SITEMAP') ? DIR_EVENT_SITEMAP : DIR_ASSETS . 'event-sitemap/';
    }

    protected function imageBaseUrl(): string
    {
        return defined('HTTP_EVENT_SITEMAP') ? HTTP_EVENT_SITEMAP : HTTP_ASSETS . 'event-sitemap/';
    }

    /** Same as EventPlanning::beginReadCommittedTrans. */
    private function beginTrans(): void
    {
        if (!$this->db->InTrans()) {
            $this->db->Clear();
            $this->db->ExecuteChecked('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        }
        $this->db->BeginTrans();
    }

    private function fileName(int $detailId, string $token, string $ext, bool $small): string
    {
        return sprintf('%06d-%s%s.%s', $detailId, $token, $small ? '-s' : '', $ext);
    }

    /**
     * Null when the occurrence has no map. A failed read throws RuntimeException, so it is never mistaken for "no map".
     *
     * @return ?array{ext: string, token: string, width: int, height: int, modified: string}
     */
    protected function readRow(int $detailId): ?array
    {
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT ext, token, width, height, modified FROM ' . DB_PREFIX . 'event_sitemap
             WHERE event_calendardetail_id = ' . $detailId
        );
        if (!$rs || (isset($rs->__ERROR[0][1]) && $rs->__ERROR[0][1] !== '00000')) {
            throw new RuntimeException('site map read failed');
        }
        if (!$rs->Next()) {
            return null;
        }

        return [
            'ext' => (string) $rs->ext,
            'token' => (string) $rs->token,
            'width' => (int) $rs->width,
            'height' => (int) $rs->height,
            'modified' => (string) $rs->modified,
        ];
    }

    private function unlinkToken(int $detailId, string $token): void
    {
        if (!preg_match('/^[0-9a-f]{16}$/', $token)) {
            return;
        }
        foreach (glob($this->imageDir() . sprintf('%06d-%s*', $detailId, $token)) ?: [] as $f) {
            @unlink($f);
        }
    }

    /** $im scaled so its longest edge is at most $edge (a copy when scaled; $im itself otherwise). */
    private function scaleToEdge(GdImage $im, int $edge): ?GdImage
    {
        $w = imagesx($im);
        $h = imagesy($im);
        if (max($w, $h) <= $edge) {
            return $im;
        }
        $ratio = $edge / max($w, $h);
        $nw = max(1, (int) round($w * $ratio));
        $nh = max(1, (int) round($h * $ratio));
        $out = imagescale($im, $nw, $nh, IMG_BILINEAR_FIXED);

        return $out === false ? null : $out;
    }

    protected function saveImage(GdImage $im, string $path, bool $png, int $jpegQuality): bool
    {
        if ($png) {
            imagealphablending($im, false);
            imagesavealpha($im, true);

            return @imagepng($im, $path, 6);
        }

        return @imagejpeg($im, $path, $jpegQuality);
    }
}

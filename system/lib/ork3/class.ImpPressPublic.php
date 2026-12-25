<?php

require_once __DIR__ . '/imp_db.php';

/**
 * IMP Press Kit: what the press and players may read and download
 * (presskit-design 4.3, 4.7, 4.8, 5.8; spec 5.6, 7.10).
 *
 * Nothing here needs an actor: every method takes the viewer ($uid, 0 for
 * signed out) as an argument, and the public page runs with no signed-in
 * viewer and with the brand page switched off (Plan Ruling P18).
 *
 * Who sees what (4.3), always with IMP on at the item's own scope:
 *   - Public (no session): live, audience public, no block.
 *   - Players (any session): live, audience players or public, no block.
 *   - Team (ImpPress::canViewTeam): any status but deleted. A press photo's
 *     bytes are still refused to everyone while the library photo is not active.
 * A public file link works whenever its item is public, live and unblocked and
 * its scope has IMP on, even while the press page itself is not live.
 *
 * Every refusal is null (or a Status envelope for downloads()); the controller
 * answers the same bare 404 for all of them. No payload carries a member's
 * name, persona, email or audit data.
 *
 * Inheritance (presskit-design 4.6, S-SHOULD-5): the public page and the
 * Players downloads also carry the live items of every ancestor rung with IMP
 * on that are marked show_below, minus the ones this scope hides
 * (ImpPressKit::hiddenIds), each labelled From = the ancestor's name. A
 * scheduled release (publish_at in the future) is absent until its time:
 * every query here goes through ImpPressText::sqlLive.
 */
class ImpPressPublic
{
    use ImpDb;

    public const BOT_UA = '/bot|crawl|spider|slurp|preview|fetch|monitor|scan|curl|wget|python|java\/|headless|facebookexternalhit|whatsapp|discord|slack|telegram/i';
    public const PHOTO_VARIANTS = ['thumb', 'web', 'hires'];

    private const TEXT_TYPES = ['release', 'statement', 'factsheet'];
    private const FILE_TYPES = ['document', 'graphic'];
    private const OG_DESCRIPTION_MAX = 200;

    /** An event release stays on the press page this long after the event ends (presskit-design §7.1). */

    /** Resolved scopes for the life of one call. @var array<string, array|null> */
    private array $scopeCache = [];

    private ?ImpPress $press = null;

    public function __construct()
    {
        global $DB;
        $this->db = $DB;
    }

    // =======================================================================
    // The public press page
    // =======================================================================

    /**
     * The whole public press page for [k,p], or null when the scope is
     * unknown, IMP is off there or the go-live checklist is not complete.
     */
    public function kit(int $k, int $p): ?array
    {
        $scope = $this->scope($k, $p);
        if ($scope === null || !Ork3::$Lib->impaccess->isEnabled($k, $p)) {
            return null;
        }
        $kitLib = new ImpPressKit();
        if (!$kitLib->isLive($k, $p)) {
            return null;
        }
        $token = (string) $scope['token'];
        $pressBrand = new ImpPressBrand();
        $assets = $pressBrand->assets($k, $p);
        $brand = $pressBrand->brandForKit($k, $p);

        // Brand's About stack, own rung first; rows are {one, short, long, from}.
        $about = [];
        foreach (is_array($brand) ? ($brand['words']['about'] ?? []) : [] as $a) {
            $about[] = [
                'one' => (string) ($a['one'] ?? ''),
                'short' => (string) ($a['short'] ?? ''),
                'long' => (string) ($a['long'] ?? ''),
                'from' => (string) ($a['from'] ?? ''),
            ];
        }
        usort($about, static fn (array $a, array $b) => (int) ($b['from'] === $token) <=> (int) ($a['from'] === $token));

        $logos = [];
        foreach ($assets['Logos'] as $l) {
            $variants = [];
            foreach ($l['Variants'] as $v) {
                $variants[] = $v + ['Url' => 'ImpPress/logo/' . $token . '.' . $l['Key'] . '.' . $v['Key']];
            }
            $logos[] = ['Variants' => $variants] + $l;
        }
        $heraldryUrl = isset($logos[0]['Variants'][0]['Url']) ? (string) $logos[0]['Variants'][0]['Url'] : '';

        $news = [];
        $factsheet = null;
        $photos = [];
        $documents = [];
        $graphics = [];
        $library = new ImpPhoto();
        foreach ($this->publicRows($k, $p) as $r) {
            $id = (int) $r['imp_press_item_id'];
            $type = (string) $r['type'];
            $from = $this->fromName($r, $k, $p);
            $body = ImpPressText::decodeBody((string) $r['body']);
            $updated = substr((string) ($r['published_at'] ?? '') !== '' ? (string) $r['published_at'] : (string) $r['updated_at'], 0, 10);
            if ($type === 'release' || $type === 'statement') {
                $date = $type === 'release' ? (string) ($body['date'] ?? '') : '';
                if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
                    $date = $updated;
                }
                $news[] = [
                    'ItemId' => $id, 'Type' => $type, 'Title' => (string) $r['title'], 'Summary' => (string) $r['summary'],
                    'Date' => $date, 'Url' => 'ImpPress/read/' . $id, 'From' => $from,
                    '_sort' => $date . ' ' . (string) ($r['published_at'] ?? '') . ' ' . sprintf('%010d', $id),
                ];
            } elseif ($type === 'factsheet') {
                // Own fact sheet first; an inherited one only when there is none of our own.
                if ($factsheet === null || ($factsheet['From'] !== '' && $from === '')) {
                    $facts = is_array($body['facts'] ?? null) ? $body['facts'] : null;
                    $factsheet = [
                        'ItemId' => $id,
                        'Title' => (string) $r['title'],
                        'Summary' => (string) $r['summary'],
                        'Url' => 'ImpPress/read/' . $id,
                        'Paragraphs' => ImpPressText::paragraphs((string) ($body['body'] ?? '')),
                        'Facts' => $facts === null ? null : [
                            'AsOf' => (string) ($facts['as_of'] ?? ''),
                            'Lines' => array_values(array_filter(array_map(
                                static fn ($l) => is_array($l) ? ['key' => (string) ($l['key'] ?? ''), 'text' => (string) ($l['text'] ?? '')] : null,
                                is_array($facts['lines'] ?? null) ? $facts['lines'] : []
                            ))),
                        ],
                        'Updated' => $updated,
                        'From' => $from,
                    ];
                }
            } elseif ($type === 'photo') {
                // The tile shows only while photoFor() would serve its bytes: the library
                // photo active and visible from the item's own scope (a park transfer can
                // reject the share that placed it there).
                if ((string) ($r['ph_status'] ?? '') !== 'active'
                    || !$library->isVisible((int) $r['imp_photo_id'], (int) $r['kingdom_id'], (int) $r['park_id'])) {
                    continue;
                }
                $credit = (string) ($r['ph_credit'] ?? '');
                $w = (int) ($r['ph_width'] ?? 0);
                $h = (int) ($r['ph_height'] ?? 0);
                [$ww, $wh] = self::fit($w, $h, ImpMedia::DISPLAY_EDGE);
                $photos[] = [
                    'ItemId' => $id,
                    'Title' => (string) $r['title'],
                    'Caption' => (string) ($body['caption'] ?? ''),
                    'Credit' => $credit,
                    'CreditRequired' => (int) ($r['ph_credit_required'] ?? 0) === 1,
                    'CreditLine' => $credit === '' ? '' : 'Photo: ' . $credit,
                    'Thumb' => 'ImpPress/photo/' . $id . '.thumb',
                    'Web' => ['Url' => 'ImpPress/photo/' . $id . '.web', 'W' => $ww, 'H' => $wh],
                    'Hires' => ['Url' => 'ImpPress/photo/' . $id . '.hires', 'W' => $w, 'H' => $h],
                    'From' => $from,
                ];
            } elseif (in_array($type, self::FILE_TYPES, true)) {
                $row = $this->fileRowOut($r, $from);
                if ($type === 'graphic') {
                    $graphics[] = $row;
                } else {
                    $documents[] = $row;
                }
            }
        }
        usort($news, static fn (array $a, array $b) => strcmp($b['_sort'], $a['_sort']));
        $news = array_map(static function (array $n) {
            unset($n['_sort']);
            return $n;
        }, $news);

        $name = (string) $scope['name'];
        $one = '';
        $short = '';
        foreach ($about as $a) {
            if ($a['from'] === $token) {
                $one = $a['one'];
                $short = $a['short'];
                break;
            }
        }
        $description = $one !== '' ? $one : self::clip($short, self::OG_DESCRIPTION_MAX);

        return [
            'Scope' => self::scopeOut($scope),
            'HeraldryUrl' => $heraldryUrl,
            'Accent' => (string) $assets['Accent'],
            'OneLiner' => $one,
            'Contact' => $kitLib->publicContact($k, $p),
            'Visit' => $this->visit($k, $p, is_array($brand) ? ($brand['words'] ?? []) : []),
            'Parent' => $this->parentPage($k, $p, $kitLib),
            'News' => $news,
            'About' => $about,
            'Logos' => $logos,
            'Usage' => $assets['Usage'],
            'Sections' => [
                'factsheet' => $factsheet,
                'photos' => $photos,
                'documents' => $documents,
                'graphics' => $graphics,
            ],
            'BrandItem' => ['Updated' => (string) $assets['Updated']],
            'BrandPublicRoute' => (string) $assets['BrandPublicRoute'],
            'Brand' => $brand,
            'Og' => [
                'title' => $name . ' — Press kit',
                'description' => $description,
                'url' => ImpSuite::publicUrl('ImpPress/kit/' . $token),
            ] + self::ogImage($photos, $logos),
            'TakedownContact' => self::takedownContact(),
            'PressUseUrl' => 'ImpPress/pressuse',
        ];
    }

    /**
     * "Customize this for your park" (spec 7.6) on kit()'s page for [k,p]:
     * ItemId => the Print Studio route that copies the template a document
     * or graphic was published from, opened at [k,p]. Only for a viewer with
     * a team view of [k,p] (a reporter gets none: they cannot use Print
     * Studio), only for a design that is still an active template readable
     * from [k,p], and only while Print Studio is shipped. One query for the
     * page's source designs, then one summary per distinct design.
     *
     * @param array $kit kit($k, $p)
     * @return array<int, string>
     */
    public function customizeLinks(int $uid, int $k, int $p, array $kit): array
    {
        $token = (string) ($kit['Scope']['token'] ?? '');
        if ($uid <= 0 || $token === '' || !ImpSuite::shipped('print') || !$this->press()->canViewTeam($uid, $k, $p)) {
            return [];
        }
        $ids = [];
        foreach (['documents', 'graphics'] as $sec) {
            foreach (is_array($kit['Sections'][$sec] ?? null) ? $kit['Sections'][$sec] : [] as $row) {
                $id = (int) ($row['ItemId'] ?? 0);
                if ($id > 0) {
                    $ids[$id] = $id;
                }
            }
        }
        if ($ids === []) {
            return [];
        }
        // kit() lists only live, unblocked items of [k,p] and of the rungs that show them
        // below, which is what ImpPress::get() would let the team open from here.
        $rows = $this->rows(
            'SELECT imp_press_item_id, source_design_id FROM ' . DB_PREFIX . "imp_press_item
              WHERE imp_press_item_id IN (" . implode(',', array_map('intval', $ids)) . ")
                AND type IN ('document', 'graphic') AND status <> 'deleted' AND source_design_id > 0"
        );
        $designLib = new ImpDesign();
        $designLib->setActor($uid);
        $designs = [];   // designId => summary|null: one lookup per design, however many items share it
        $byItem = [];
        foreach ($rows as $r) {
            $byItem[(int) $r['imp_press_item_id']] = (int) $r['source_design_id'];
        }
        $out = [];
        foreach ($ids as $id) {
            $designId = $byItem[$id] ?? 0;
            if ($designId <= 0) {
                continue;
            }
            if (!array_key_exists($designId, $designs)) {
                $designs[$designId] = $designLib->summary($designId, $k, $p);
            }
            $design = $designs[$designId];
            if ($design === null || empty($design['IsTemplate']) || (string) $design['Status'] !== 'active') {
                continue;
            }
            $route = ImpSuite::route('print', $token, ['template' => $designId]);
            if ($route !== '') {
                $out[$id] = $route;
            }
        }
        return $out;
    }

    /**
     * One release, statement or fact sheet for the read page; null = 404.
     * Public items for anyone, players items for any signed-in viewer, any
     * non-deleted item for its team. $preview shows the draft and is team-only.
     */
    public function item(int $uid, int $itemId, bool $preview = false): ?array
    {
        $r = $this->itemRow($itemId);
        if ($r === null || !in_array((string) $r['type'], self::TEXT_TYPES, true)) {
            return null;
        }
        [$k, $p] = [(int) $r['kingdom_id'], (int) $r['park_id']];
        $scope = $this->scope($k, $p);
        if ($scope === null || !Ork3::$Lib->impaccess->isEnabled($k, $p)) {
            return null;
        }
        $team = $uid > 0 && $this->press()->canViewTeam($uid, $k, $p);
        $title = (string) $r['title'];
        $summary = (string) $r['summary'];
        if ($preview) {
            if (!$team) {
                return null;
            }
            $draft = ImpPressText::decodeBody((string) $r['draft_body']);
            $body = $draft !== [] ? $draft : ImpPressText::decodeBody((string) $r['body']);
            $title = is_string($body['_title'] ?? null) && $body['_title'] !== '' ? $body['_title'] : $title;
            $summary = is_string($body['_summary'] ?? null) && $body['_summary'] !== '' ? $body['_summary'] : $summary;
        } else {
            $visible = (int) $r['pub_ok'] === 1 || ($uid > 0 && (int) $r['plr_ok'] === 1) || $team;
            if (!$visible) {
                return null;
            }
            $body = ImpPressText::decodeBody((string) $r['body']);
            if ($body === []) {
                return null;   // never published: only the preview shows it
            }
        }
        unset($body['_title'], $body['_summary']);
        $type = (string) $r['type'];
        $token = (string) $scope['token'];

        $kitLib = new ImpPressKit();
        $contact = $kitLib->publicContact($k, $p);
        $aboutShort = (string) ((new ImpPressBrand())->assets($k, $p)['AboutShort'] ?? '');
        $kitUrl = $kitLib->isLive($k, $p) ? 'ImpPress/kit/' . $token : '';

        $paragraphs = ImpPressText::paragraphs((string) ($body['body'] ?? ''));
        if ($type === 'release') {
            $plain = ImpPressText::releasePlain($body + ['headline' => $title], $aboutShort, $contact ?? []);
        } else {
            $plain = implode("\n\n", array_merge([$title], $paragraphs));
        }
        $date = $type === 'release' && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($body['date'] ?? '')) === 1
            ? (string) $body['date']
            : substr((string) ($r['published_at'] ?? '') !== '' ? (string) $r['published_at'] : (string) $r['updated_at'], 0, 10);
        $url = 'ImpPress/read/' . $itemId;

        $out = [
            'Item' => [
                'ItemId' => $itemId,
                'Type' => $type,
                'Title' => $title,
                'Summary' => $summary,
                'Audience' => (string) $r['audience'],
                'Date' => $date,
                'Url' => $url,
            ],
            'Body' => $body,
            'Paragraphs' => $paragraphs,
            'Scope' => self::scopeOut($scope),
            'AboutShort' => $aboutShort,
            'Contact' => $contact,
            'KitUrl' => $kitUrl,
            'Plain' => $plain,
            'IsTeam' => $team,
            'Preview' => $preview,
            'Og' => [
                'title' => $title,
                'description' => self::clip($summary, self::OG_DESCRIPTION_MAX),
                'url' => ImpSuite::publicUrl($url),
            ] + ((int) $r['pub_ok'] === 1 && !$preview ? $this->ogImageAt($k, $p) : []),
        ];
        if ($team) {
            $kitLink = $kitUrl !== '' ? "\n\n" . ImpSuite::publicUrl($kitUrl) : '';
            $out['Email'] = ['Subject' => $title, 'Body' => $plain . $kitLink];
        }
        return $out;
    }

    /**
     * What the read page says when item() is null for something the public
     * could once open: its type and the way back to the press page, nothing
     * else. null for every item that was never public, so its link gives no
     * more away than one that was never there.
     *
     * @return array{Type:string, Scope:array, KitUrl:string}|null
     */
    public function withdrawn(int $itemId): ?array
    {
        $r = $itemId <= 0 ? null : $this->row(
            'SELECT kingdom_id, park_id, type FROM ' . DB_PREFIX . "imp_press_item
              WHERE imp_press_item_id = :id AND type IN ('factsheet', 'release', 'statement')
                AND first_public_at <= UTC_TIMESTAMP()
                AND (show_until IS NULL OR show_until >= DATE(first_public_at))",
            ['id' => $itemId]
        );
        if ($r === null) {
            return null;
        }
        [$k, $p] = [(int) $r['kingdom_id'], (int) $r['park_id']];
        $scope = $this->scope($k, $p);
        if ($scope === null || !Ork3::$Lib->impaccess->isEnabled($k, $p)) {
            return null;
        }
        return [
            'Type' => (string) $r['type'],
            'Scope' => self::scopeOut($scope),
            'KitUrl' => (new ImpPressKit())->isLive($k, $p) ? 'ImpPress/kit/' . (string) $scope['token'] : '',
        ];
    }

    /**
     * Players downloads for [k,p]: the scope's own live, unblocked documents
     * and graphics at audience players or public, and its enabled ancestors'
     * marked show_below that it does not hide. Any signed-in viewer.
     *
     * @return array{Status:int, Error:string, Scope?:array, Items?:list<array>}
     */
    public function downloads(int $uid, int $k, int $p): array
    {
        if ($uid <= 0) {
            return $this->denied('Sign in to see downloads.');
        }
        $scope = $this->scope($k, $p);
        if ($scope === null || !Ork3::$Lib->impaccess->isEnabled($k, $p)) {
            return $this->fail("That group's downloads could not be found.");
        }
        $items = array_map(fn (array $r) => $this->fileRowOut($r, $this->fromName($r, $k, $p)), $this->downloadRows($k, $p));
        return $this->ok(['Scope' => self::scopeOut($scope), 'Items' => $items]);
    }

    /** How many items downloads() would list for a signed-in viewer; 0 while IMP is off. */
    public function downloadsCount(int $k, int $p): int
    {
        if ($this->scope($k, $p) === null || !Ork3::$Lib->impaccess->isEnabled($k, $p)) {
            return 0;
        }
        return count($this->downloadRows($k, $p));
    }

    // =======================================================================
    // Bytes
    // =======================================================================

    /**
     * A document or graphic version's file for $uid, or null. $versionNo 0 =
     * the current version. The current version of a public-visible item goes
     * to anyone, of a players-visible item to any signed-in viewer; anything
     * else (old versions, team items) to the item's team only.
     *
     * @return array{Path:string, Kind:string, Name:string, Bytes:int, ItemId:int, VersionNo:int}|null
     */
    public function fileFor(int $uid, int $itemId, int $versionNo = 0): ?array
    {
        $r = $this->itemRow($itemId);
        if ($r === null || !in_array((string) $r['type'], self::FILE_TYPES, true) || $versionNo < 0) {
            return null;
        }
        [$k, $p] = [(int) $r['kingdom_id'], (int) $r['park_id']];
        $scope = $this->scope($k, $p);
        if ($scope === null || !Ork3::$Lib->impaccess->isEnabled($k, $p)) {
            return null;
        }
        $current = (int) $r['current_version'];
        $n = $versionNo === 0 ? $current : $versionNo;
        if ($n <= 0) {
            return null;
        }
        $v = $this->row(
            'SELECT version_no, file_key, ext, bytes FROM ' . DB_PREFIX . 'imp_press_version
              WHERE imp_press_item_id = :id AND version_no = :n AND deleted_at IS NULL',
            ['id' => $itemId, 'n' => $n]
        );
        if ($v === null) {
            return null;
        }
        $isCurrent = $n === $current;
        $allowed = ($isCurrent && (int) $r['pub_ok'] === 1)
            || ($isCurrent && $uid > 0 && (int) $r['plr_ok'] === 1)
            || ($uid > 0 && $this->press()->canViewTeam($uid, $k, $p));
        if (!$allowed) {
            return null;
        }
        $ext = (string) $v['ext'];
        $kind = self::kindForExt($ext);
        $path = $kind === '' ? null : (new ImpPressMedia())->path((string) $v['file_key'], $ext);
        if ($path === null || !is_file($path)) {
            return null;
        }
        $size = @filesize($path);
        return [
            'Path' => $path,
            'Kind' => $kind,
            'Name' => ImpPressText::downloadName((string) $scope['name'], (string) $r['title'], $n, $ext),
            'Bytes' => $size === false ? (int) $v['bytes'] : (int) $size,
            'ItemId' => $itemId,
            'VersionNo' => $n,
        ];
    }

    /**
     * A press photo's bytes for $uid, or null. The library photo must be
     * active and visible from the item's scope, for everyone. Public-visible
     * items go to anyone, the rest to the item's team. thumb = the stored
     * thumbnail as it is (inline, never counted); web and hires are JPEGs
     * carrying the IPTC credit fields, offered as downloads.
     *
     * $unchanged(path, builtWith), when given, is asked once the photo may be
     * served and before any bytes are built: true (the browser already has
     * them) answers ['Unchanged' => true, 'ItemId' => id] instead.
     *
     * @return array{Bytes:string, Mime:string, Name:string, Inline:bool, ItemId:int}|null
     */
    public function photoFor(int $uid, int $itemId, string $variant, ?callable $unchanged = null): ?array
    {
        if (!in_array($variant, self::PHOTO_VARIANTS, true)) {
            return null;
        }
        $r = $this->itemRow($itemId);
        if ($r === null || (string) $r['type'] !== 'photo' || (string) ($r['ph_status'] ?? '') !== 'active') {
            return null;
        }
        [$k, $p] = [(int) $r['kingdom_id'], (int) $r['park_id']];
        $scope = $this->scope($k, $p);
        $photoId = (int) $r['imp_photo_id'];
        if ($scope === null || !Ork3::$Lib->impaccess->isEnabled($k, $p) || !(new ImpPhoto())->isVisible($photoId, $k, $p)) {
            return null;
        }
        $allowed = (int) $r['pub_ok'] === 1 || ($uid > 0 && $this->press()->canViewTeam($uid, $k, $p));
        if (!$allowed) {
            return null;
        }
        $fileKey = (string) ($r['ph_file_key'] ?? '');
        $media = new ImpMedia();

        if ($variant === 'thumb') {
            $path = $media->path($fileKey, 'thumb');
            if ($path !== null && $unchanged !== null && $unchanged($path, 'thumb')) {
                return ['Unchanged' => true, 'ItemId' => $itemId];
            }
            $bytes = $path === null ? false : @file_get_contents($path);
            if (!is_string($bytes) || $bytes === '') {
                return null;
            }
            $isWebp = substr((string) $path, -5) === '.webp';
            return [
                'Bytes' => $bytes,
                'Mime' => $isWebp ? 'image/webp' : 'image/jpeg',
                'Name' => ImpPressText::photoDownloadName((string) $scope['name'], (string) $r['title'], '', 'thumb'),
                'Inline' => true,
                'ItemId' => $itemId,
            ];
        }

        $credit = (string) ($r['ph_credit'] ?? '');
        $fields = self::iptcFields(
            $credit,
            (int) ($r['ph_credit_required'] ?? 0) === 1,
            (string) ($r['pp_version'] ?? '') !== '' ? (string) $r['pp_version'] : ImpPressConsent::VERSION,
            (string) (ImpPressText::decodeBody((string) $r['body'])['caption'] ?? ''),
            (string) $r['title'],
            (string) $scope['name']
        );
        $pressMedia = new ImpPressMedia();
        $path = $media->path($fileKey, $variant === 'web' ? 'display' : 'master');
        if ($path !== null && $unchanged !== null && $unchanged($path, $variant . serialize($fields))) {
            return ['Unchanged' => true, 'ItemId' => $itemId];
        }
        if ($variant === 'web') {
            $bytes = $path === null ? null : $pressMedia->webJpegWithIptc($path, $fields);
        } else {
            $bytes = $path === null ? null : $pressMedia->jpegWithIptc($path, $fields);
        }
        if ($bytes === null) {
            return null;
        }
        return [
            'Bytes' => $bytes,
            'Mime' => 'image/jpeg',
            'Name' => ImpPressText::photoDownloadName((string) $scope['name'], (string) $r['title'], $credit, $variant),
            'Inline' => false,
            'ItemId' => $itemId,
        ];
    }

    /**
     * One logo variant the scope's press page shows, or null. Allowed while
     * the press page is live, or to a viewer with an IMP role at [k,p].
     *
     * @return array{Path:string, Mime:string, Name:string}|null
     */
    public function logoFor(int $uid, int $k, int $p, string $logoKey, string $variantKey): ?array
    {
        if ($this->scope($k, $p) === null || !Ork3::$Lib->impaccess->isEnabled($k, $p)) {
            return null;
        }
        $allowed = ($uid > 0 && Ork3::$Lib->impaccess->roleFor($uid, $k, $p) !== null) || (new ImpPressKit())->isLive($k, $p);
        if (!$allowed) {
            return null;
        }
        $v = (new ImpPressBrand())->variant($k, $p, $logoKey, $variantKey);
        if ($v === null || !is_file($v['Path'])) {
            return null;
        }
        $ext = strtolower((string) $v['Ext']);
        $mime = match ($ext) {
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'webp' => 'image/webp',
            default => 'application/octet-stream',
        };
        return ['Path' => $v['Path'], 'Mime' => $mime, 'Name' => (string) $v['Name']];
    }

    // =======================================================================
    // A release about an event (S-SHOULD-4): pure
    // =======================================================================

    /**
     * The starter of a release about $event (ImpPressKit::eventPrefill's
     * Event): headline "{Name} comes to {Place}", dateline $today (default
     * today), a first paragraph "{Name} takes place {dates} at {Place}[,
     * {Address}].".
     *
     * @return array{EventId:int, DetailId:int, Name:string, FactStrings:list<string>, Headline:string, Date:string, City:string, Body:string}
     */
    public static function eventRelease(array $event, string $today = ''): array
    {
        $name = trim((string) ($event['Name'] ?? ''));
        $place = trim((string) ($event['Place'] ?? ''));
        $address = trim((string) ($event['Address'] ?? ''));
        $start = (string) ($event['Start'] ?? '');
        $end = (string) ($event['End'] ?? '');
        $where = $place !== '' ? ' at ' . $place . ($address !== '' ? ', ' . $address : '') : '';
        $dates = self::dateRange($start, $end);
        $endTs = strtotime($end) ?: 0;
        $startTs = strtotime($start) ?: 0;
        $last = $endTs > $startTs ? $endTs : $startTs;
        return [
            'EventId' => (int) ($event['EventId'] ?? 0),
            // An event IS an event: the release keeps a link to this occurrence.
            'DetailId' => (int) ($event['DetailId'] ?? 0),
            'Name' => $name,
            // The words that came from the ORK, for the editor's highlight layer.
            'FactStrings' => array_values(array_filter([$name, $place, $address, $dates], static fn (string $x): bool => $x !== '')),
            'Headline' => $place !== '' ? $name . ' comes to ' . $place : $name,
            'Date' => $today !== '' ? $today : date('Y-m-d'),
            'City' => trim((string) ($event['City'] ?? '')),
            'Body' => $name . ' takes place' . ($dates !== '' ? ' ' . $dates : '') . $where . '.',
        ];
    }

    /**
     * "May 1, 2027", "May 1–3, 2027", "May 30 – June 2, 2027",
     * "December 31, 2027 – January 2, 2028"; '' when the start doesn't parse.
     * An end that doesn't parse or is before the start reads as one day.
     */
    public static function dateRange(string $start, string $end): string
    {
        $s = strtotime($start);
        if ($s === false || $s <= 0 || substr($start, 0, 4) === '0000') {
            return '';
        }
        $e = substr($end, 0, 4) === '0000' ? false : strtotime($end);
        if ($e === false || date('Y-m-d', $e) <= date('Y-m-d', $s)) {
            return date('F j, Y', $s);
        }
        if (date('Y', $s) !== date('Y', $e)) {
            return date('F j, Y', $s) . ' – ' . date('F j, Y', $e);
        }
        if (date('n', $s) !== date('n', $e)) {
            return date('F j', $s) . ' – ' . date('F j, Y', $e);
        }
        return date('F j', $s) . '–' . date('j, Y', $e);
    }

    // =======================================================================
    // Counting and contact
    // =======================================================================

    /**
     * Count one download (after access is granted, before bytes are sent):
     * per item, version, day and viewer kind. No IP, user or agent is stored.
     * Skipped for an empty or bot-like user agent. Never throws.
     */
    public function countDownload(int $itemId, int $versionNo, bool $signedIn, string $userAgent): void
    {
        try {
            if ($itemId <= 0 || $versionNo < 0 || trim($userAgent) === '' || preg_match(self::BOT_UA, $userAgent) === 1) {
                return;
            }
            $this->exec(
                'INSERT INTO ' . DB_PREFIX . 'imp_press_download (imp_press_item_id, version_no, day, viewer, n)
                 VALUES (:id, :v, CURDATE(), :viewer, 1)
                 ON DUPLICATE KEY UPDATE n = n + 1',
                ['id' => $itemId, 'v' => $versionNo, 'viewer' => $signedIn ? 'signed' : 'public']
            );
        } catch (\Throwable $e) {
            error_log('ImpPressPublic::countDownload: ' . $e->getMessage());
        }
    }

    /** IMP_TAKEDOWN_CONTACT when it is defined and a valid email, else ''. */
    public static function takedownContact(): string
    {
        if (!defined('IMP_TAKEDOWN_CONTACT')) {
            return '';
        }
        $v = trim((string) constant('IMP_TAKEDOWN_CONTACT'));
        return $v !== '' && filter_var($v, FILTER_VALIDATE_EMAIL) !== false ? $v : '';
    }

    // =======================================================================
    // Internals
    // =======================================================================

    /**
     * A non-deleted item with its library photo, consent version and two
     * flags: pub_ok (public-visible) and plr_ok (players-visible), IMP aside.
     */
    private function itemRow(int $itemId): ?array
    {
        if ($itemId <= 0) {
            return null;
        }
        $px = DB_PREFIX;
        $ok = ImpPressText::sqlLive('i') . ' AND ' . ImpPressText::sqlUnblocked('i');
        return $this->row(
            "SELECT i.*,
                    (i.audience = 'public' AND {$ok}) AS pub_ok,
                    (i.audience IN ('players', 'public') AND {$ok}) AS plr_ok,
                    ph.status AS ph_status, ph.file_key AS ph_file_key, ph.photographer_credit AS ph_credit,
                    ph.credit_required AS ph_credit_required, pp.press_version AS pp_version
               FROM {$px}imp_press_item i
               LEFT JOIN {$px}imp_photo ph ON ph.imp_photo_id = i.imp_photo_id AND i.type = 'photo'
               LEFT JOIN {$px}imp_photo_press pp ON pp.imp_photo_id = i.imp_photo_id AND i.type = 'photo'
              WHERE i.imp_press_item_id = :id AND i.status <> 'deleted'",
            ['id' => $itemId]
        );
    }

    /**
     * The public, live, unblocked items of the scope and those its enabled
     * ancestors show below (not hidden here), newest first, with what the
     * page shows of each.
     */
    private function publicRows(int $k, int $p): array
    {
        $px = DB_PREFIX;
        return $this->rows(
            "SELECT i.imp_press_item_id, i.kingdom_id, i.park_id, i.type, i.title, i.summary, i.body, i.published_at, i.updated_at,
                    i.imp_photo_id, ph.status AS ph_status,
                    ph.photographer_credit AS ph_credit, ph.credit_required AS ph_credit_required,
                    ph.width AS ph_width, ph.height AS ph_height,
                    cv.ext AS cv_ext, cv.bytes AS cv_bytes, cv.uploaded_at AS cv_uploaded_at
               FROM {$px}imp_press_item i
               LEFT JOIN {$px}imp_photo ph ON ph.imp_photo_id = i.imp_photo_id AND i.type = 'photo'
               LEFT JOIN {$px}imp_press_version cv ON cv.imp_press_item_id = i.imp_press_item_id
                     AND cv.version_no = i.current_version AND cv.deleted_at IS NULL
              WHERE " . $this->ladderSql($k, $p) . " AND i.audience = 'public'
                AND " . ImpPressText::sqlLive('i') . ' AND ' . ImpPressText::sqlUnblocked('i') . "
                AND (i.type NOT IN ('document', 'graphic') OR cv.imp_press_version_id IS NOT NULL)
              ORDER BY COALESCE(i.published_at, i.updated_at) DESC, i.imp_press_item_id DESC"
        );
    }

    /** The live, unblocked players/public documents and graphics of the scope and the ones shown below to it. */
    private function downloadRows(int $k, int $p): array
    {
        $px = DB_PREFIX;
        return $this->rows(
            "SELECT i.imp_press_item_id, i.kingdom_id, i.park_id, i.type, i.title, i.summary, i.published_at, i.updated_at,
                    cv.ext AS cv_ext, cv.bytes AS cv_bytes, cv.uploaded_at AS cv_uploaded_at
               FROM {$px}imp_press_item i
               JOIN {$px}imp_press_version cv ON cv.imp_press_item_id = i.imp_press_item_id
                    AND cv.version_no = i.current_version AND cv.deleted_at IS NULL
              WHERE " . $this->ladderSql($k, $p) . " AND i.type IN ('document', 'graphic')
                AND i.audience IN ('players', 'public')
                AND " . ImpPressText::sqlLive('i') . ' AND ' . ImpPressText::sqlUnblocked('i') . '
              ORDER BY COALESCE(cv.uploaded_at, i.updated_at) DESC, i.imp_press_item_id DESC'
        );
    }

    /**
     * Items of [k,p] itself, or of a strict ancestor with IMP on that marks
     * them show_below and that [k,p] does not hide (alias i; ints only).
     */
    private function ladderSql(int $k, int $p): string
    {
        $access = Ork3::$Lib->impaccess;
        $rungs = [];
        foreach (array_slice($access->ancestors($k, $p), 1) as [$ak, $ap]) {
            if ($access->isEnabled((int) $ak, (int) $ap)) {
                $rungs[] = '(' . self::scopeSql('i', (int) $ak, (int) $ap) . ')';
            }
        }
        $own = '(' . self::scopeSql('i', $k, $p) . ')';
        if ($rungs === []) {
            return $own;
        }
        $hidden = array_map('intval', (new ImpPressKit())->hiddenIds($k, $p));
        $notHidden = $hidden === [] ? '' : ' AND i.imp_press_item_id NOT IN (' . implode(',', $hidden) . ')';
        return '(' . $own . ' OR ((' . implode(' OR ', $rungs) . ') AND i.show_below = 1' . $notHidden . '))';
    }

    /** '' for an item of [k,p] itself, else the name of the rung it comes from. */
    private function fromName(array $r, int $k, int $p): string
    {
        $ik = (int) ($r['kingdom_id'] ?? $k);
        $ip = (int) ($r['park_id'] ?? $p);
        $own = $p > 0 ? $ip === $p : ($ik === $k && $ip === 0);
        return $own ? '' : (string) ($this->scope($ik, $ip)['name'] ?? '');
    }

    /** {Name, Url} of the nearest ancestor whose press page is live, or null. */
    private function parentPage(int $k, int $p, ImpPressKit $kitLib): ?array
    {
        $access = Ork3::$Lib->impaccess;
        foreach (array_slice($access->ancestors($k, $p), 1) as [$ak, $ap]) {
            $scope = $this->scope((int) $ak, (int) $ap);
            if ($scope !== null && $access->isEnabled((int) $ak, (int) $ap) && $kitLib->isLive((int) $ak, (int) $ap)) {
                return ['Name' => (string) $scope['name'], 'Url' => 'ImpPress/kit/' . (string) $scope['token']];
            }
        }
        return null;
    }

    /** A document or graphic row as the public page and the downloads list show it. */
    private function fileRowOut(array $r, string $from = ''): array
    {
        $id = (int) $r['imp_press_item_id'];
        $at = (string) ($r['cv_uploaded_at'] ?? '');
        if ($at === '') {
            $at = (string) $r['updated_at'];
        }
        return [
            'ItemId' => $id,
            'Type' => (string) $r['type'],
            'Title' => (string) $r['title'],
            'Summary' => (string) $r['summary'],
            'Ext' => (string) ($r['cv_ext'] ?? ''),
            'Bytes' => (int) ($r['cv_bytes'] ?? 0),
            'Updated' => substr($at, 0, 10),
            'Url' => 'ImpPress/file/' . $id,
            'From' => $from,
        ];
    }

    /**
     * The picture of a link card, with its real size: the first photo whose
     * credit is not required (a card has no room to print one), else the
     * scope's first logo. [] leaves the site's own card picture.
     */
    private static function ogImage(array $photos, array $logos): array
    {
        foreach ($photos as $ph) {
            if (empty($ph['CreditRequired'])) {
                return [
                    'image' => ImpSuite::publicUrl((string) $ph['Web']['Url']),
                    'image:width' => (int) $ph['Web']['W'] ?: '',
                    'image:height' => (int) $ph['Web']['H'] ?: '',
                    'card' => 'summary_large_image',
                ];
            }
        }
        $v = $logos[0]['Variants'][0] ?? null;
        return $v === null || (string) ($v['Url'] ?? '') === '' ? [] : [
            'image' => ImpSuite::publicUrl((string) $v['Url']),
            'image:width' => (int) ($v['W'] ?? 0) ?: '',
            'image:height' => (int) ($v['H'] ?? 0) ?: '',
        ];
    }

    /** ogImage() of [k,p]'s press page, for a page about one of its items; [] while that page is not live. */
    private function ogImageAt(int $k, int $p): array
    {
        $kit = $this->kit($k, $p);
        return $kit === null ? [] : array_diff_key($kit['Og'], ['title' => 1, 'description' => 1, 'url' => 1]);
    }

    /**
     * How to find the group: a park's days with their place and map, then the
     * website and accounts Brand holds for this scope, and its ORK page.
     * Everything here is already public on the park's ORK profile.
     *
     * @param array $words the press-view brand's words
     * @return array{Days: list<array{When:string, What:string, Online:bool, Place:string, MapUrl:string}>, Links: list<array{Label:string, Text:string, Url:string}>}
     */
    private function visit(int $k, int $p, array $words): array
    {
        $links = [];
        $add = static function (string $label, string $text, string $url) use (&$links): void {
            if (preg_match('#^https?://[^\s"<>]+$#i', $url) === 1) {
                $links[] = ['Label' => $label, 'Text' => $text, 'Url' => $url];
            }
        };
        $site = trim((string) ($words['website'] ?? ''));
        $add('Website', (string) preg_replace('#^https?://(www\.)?|/$#i', '', $site), $site);
        foreach ($words['handles'] ?? [] as $h) {
            $handle = trim((string) ($h['handle'] ?? ''));
            $label = (string) ($h['label'] ?? '');
            $add($label, $handle !== '' ? $handle : $label, trim((string) ($h['url'] ?? '')));
        }
        if ($k > 0 || $p > 0) {
            $add('ORK', 'Our page on the ORK', ImpSuite::publicUrl($p > 0 ? 'Park/profile/' . $p : 'Kingdom/profile/' . $k));
        }
        return ['Days' => $p > 0 ? $this->visitDays($p) : [], 'Links' => $links];
    }

    private function visitDays(int $p): array
    {
        $px = DB_PREFIX;
        $park = $this->row("SELECT address, city, province FROM {$px}park WHERE park_id = :p", ['p' => $p]) ?? [];
        $days = [];
        foreach ($this->rows(
            "SELECT recurrence, week_of_month, week_day, month_day, week_interval, time, purpose, online, address, city, province
               FROM {$px}parkday WHERE park_id = :p
              ORDER BY online, purpose <> 'park-day', FIELD(week_day, 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'), time",
            ['p' => $p]
        ) as $d) {
            $when = self::parkDayWhen($d);
            if ($when === '') {
                continue;
            }
            $online = (int) $d['online'] === 1;
            $place = $online ? '' : (self::placeOf($d) ?: self::placeOf($park));
            $days[] = [
                'When' => $when,
                'What' => ['fighter-practice' => 'Fighter practice', 'arts-day' => 'Arts and sciences', 'other' => 'Gathering'][(string) $d['purpose']] ?? 'Park day',
                'Online' => $online,
                'Place' => $place,
                'MapUrl' => $place === '' ? '' : 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($place),
            ];
        }
        return $days;
    }

    /** The street address when there is one (it already names its city), else "City, Province". */
    private static function placeOf(array $r): string
    {
        $address = trim((string) ($r['address'] ?? ''));
        $city = trim((string) ($r['city'] ?? ''));
        if ($address !== '' && ($city === '' || stripos($address, $city) !== false)) {
            return $address;
        }
        return implode(', ', array_filter([$address, $city, trim((string) ($r['province'] ?? ''))], 'strlen'));
    }

    /** "Every Sunday at 1:00 PM" from a parkday row; '' when the row names no day. */
    public static function parkDayWhen(array $d): string
    {
        $nth = static fn (int $n): string => $n . (in_array($n % 100, [11, 12, 13], true) ? 'th' : (['th', 'st', 'nd', 'rd'][$n % 10] ?? 'th'));
        $day = (string) ($d['week_day'] ?? 'None');
        $day = $day === 'None' ? '' : $day;
        $weeks = (int) ($d['week_interval'] ?? 0);
        $of = (int) ($d['week_of_month'] ?? 0);
        $date = (int) ($d['month_day'] ?? 0);
        $when = match ((string) ($d['recurrence'] ?? '')) {
            'monthly' => $date > 0 ? 'The ' . $nth($date) . ' of every month' : '',
            'week-of-month' => $day !== '' && $of > 0 ? 'The ' . $nth($of) . ' ' . $day . ' of every month' : '',
            'every-x-weeks' => $day === '' ? '' : ($weeks > 2 ? 'Every ' . $weeks . ' weeks on ' . $day : ($weeks === 2 ? 'Every other ' . $day : 'Every ' . $day)),
            default => $day === '' ? '' : 'Every ' . $day,
        };
        $t = substr((string) ($d['time'] ?? ''), 0, 5);
        $ts = $t === '' || $t === '00:00' ? false : strtotime('2000-01-01 ' . $t);
        return $when === '' || $ts === false ? $when : $when . ' at ' . date('g:i A', $ts);
    }

    /** The IPTC fields of a press photo download (presskit-design 4.7). */
    private static function iptcFields(string $credit, bool $creditRequired, string $pressVersion, string $caption, string $title, string $scopeName): array
    {
        $fields = [];
        if ($credit !== '') {
            $fields['2#080'] = $credit;
            $fields['2#110'] = 'Photo: ' . $credit;
            $fields['2#116'] = '© ' . $credit . '. Press use under Amtgard Press Use ' . $pressVersion . '; credit '
                . ($creditRequired ? 'required.' : 'requested.');
        }
        if ($caption !== '') {
            $fields['2#120'] = $caption;
        }
        if ($title !== '') {
            $fields['2#105'] = $title;
        }
        if ($scopeName !== '') {
            $fields['2#115'] = $scopeName;
        }
        return $fields;
    }

    /** The ImpPressMedia kind for a stored extension, or ''. */
    private static function kindForExt(string $ext): string
    {
        foreach (ImpPressMedia::KINDS as $kind => [$e]) {
            if ($e === $ext) {
                return $kind;
            }
        }
        return '';
    }

    /** [w, h] fitted inside a square of $edge (never enlarged). */
    private static function fit(int $w, int $h, int $edge): array
    {
        if ($w <= 0 || $h <= 0 || max($w, $h) <= $edge) {
            return [max(0, $w), max(0, $h)];
        }
        $s = $edge / max($w, $h);
        return [max(1, (int) round($w * $s)), max(1, (int) round($h * $s))];
    }

    private static function scopeOut(array $scope): array
    {
        return [
            'kingdom_id' => (int) $scope['kingdom_id'],
            'park_id' => (int) $scope['park_id'],
            'name' => (string) $scope['name'],
            'token' => (string) $scope['token'],
        ];
    }

    /** One ImpPress per instance, for canViewTeam (which needs no actor). */
    private function press(): ImpPress
    {
        return $this->press ??= new ImpPress();
    }

    /** The resolved scope (kingdom_id, park_id, name, token) or null when [k,p] names no real scope. */
    private function scope(int $k, int $p): ?array
    {
        $key = $k . ':' . $p;
        if (!array_key_exists($key, $this->scopeCache)) {
            $s = ($k < 0 || $p < 0) ? null : Ork3::$Lib->impaccess->resolveScope(ImpAccess::scopeToken($k, $p));
            $this->scopeCache[$key] = ($s !== null && (int) $s['kingdom_id'] === $k) ? $s : null;
        }
        return $this->scopeCache[$key];
    }

    /** "{a}.park_id = p" for a park, "{a}.kingdom_id = k AND {a}.park_id = 0" otherwise. Ints only. */
    private static function scopeSql(string $alias, int $k, int $p): string
    {
        $a = preg_replace('/[^a-z_]/', '', $alias);
        return $p > 0 ? "{$a}.park_id = " . (int) $p : "{$a}.kingdom_id = " . (int) $k . " AND {$a}.park_id = 0";
    }

    private static function clip(string $s, int $max): string
    {
        return mb_strlen($s, 'UTF-8') > $max ? rtrim(mb_substr($s, 0, $max - 1, 'UTF-8')) . '…' : $s;
    }
}

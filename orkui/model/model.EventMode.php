<?php

require_once DIR_ORK3 . 'class.EventMode.php';
require_once DIR_MODEL . 'model.Event.php';
require_once DIR_MODEL . 'model.Attendance.php';
require_once DIR_MODEL . 'model.Player.php';

/**
 * Event Mode payload builder (BUILD_PLAN §2.1, T4).
 *
 * Shared part (same for every viewer, cached 30s for published events) and the personal
 * part (Me, Others; never cached). Every row is whitelisted key by key: nothing from a
 * DB row reaches the browser unless it is named here.
 */
class Model_EventMode extends Model
{
    private const DIET_COLUMNS = [
        'DietVegetarian' => 'Vegetarian', 'DietVegan' => 'Vegan', 'DietHalal' => 'Halal',
        'DietKosher' => 'Kosher', 'DietKeto' => 'Keto', 'DietPaleo' => 'Paleo',
    ];
    private const RESTRICT_COLUMNS = [
        'RestrictDairy' => 'No dairy', 'RestrictEggs' => 'No eggs', 'RestrictFish' => 'No fish',
        'RestrictHoney' => 'No honey', 'RestrictPoultry' => 'No poultry', 'RestrictBeef' => 'No beef',
        'RestrictPork' => 'No pork', 'RestrictShellfish' => 'No shellfish',
    ];
    private const ALLERGEN_COLUMNS = [
        'AllergenMilk' => 'Milk', 'AllergenEggs' => 'Eggs', 'AllergenFish' => 'Fish',
        'AllergenShellfish' => 'Shellfish', 'AllergenTreenuts' => 'Tree nuts', 'AllergenPeanuts' => 'Peanuts',
        'AllergenWheat' => 'Wheat', 'AllergenSoy' => 'Soy', 'AllergenSesame' => 'Sesame',
        'AllergenGarlic' => 'Garlic', 'AllergenGluten' => 'Gluten', 'AllergenOnion' => 'Onion',
        'AllergenMushroom' => 'Mushroom', 'AllergenCorn' => 'Corn', 'AllergenCoconut' => 'Coconut',
        'AllergenCocoa' => 'Cocoa', 'AllergenNightshades' => 'Nightshades',
    ];

    private $evModel;
    private $attModel;
    private $playerModel;

    public function __construct()
    {
        parent::__construct();
        $this->evModel = new Model_Event();
        $this->attModel = new Model_Attendance();
        $this->playerModel = new Model_Player();
    }

    /** @return array{Result:string,Payload:?array} */
    public function get_payload(int $eventId, int $detailId, int $uid, string $token): array
    {
        $shared = $this->get_shared($eventId, $detailId, $token);
        if (($shared['Result'] ?? '') !== 'ok') {
            return ['Result' => (string)($shared['Result'] ?? 'not_found'), 'Payload' => null];
        }
        unset($shared['Result']);
        $personal = $this->get_personal($eventId, $detailId, $uid, $token, $shared);
        return ['Result' => 'ok', 'Payload' => $shared + $personal];
    }

    /** Shared payload part (with Rev) plus 'Result' => 'ok', or ['Result' => 'refused'|'not_found']. */
    public function get_shared(int $eventId, int $detailId, string $token): array
    {
        $cache = Ork3::$Lib->ghettocache;
        $key = $cache->key([$eventId, $detailId]);
        $hit = $cache->get('EventMode.shared', $key, EventMode::SHARED_CACHE_TTL);
        if (is_array($hit) && isset($hit['Rev'])) {
            // DESIGN §0 C7: a cached copy never outlives a publish -> draft flip.
            if ($this->EventMode->GetEventStatus($eventId) === 'published') {
                return ['Result' => 'ok'] + $hit;
            }
            $cache->bust('EventMode.shared', $key);
        }

        $occ = $this->evModel->get_occurrence_page_data($eventId, $detailId, 0, 0, 0, false, $token);
        if (!is_array($occ)) {
            $status = $this->EventMode->GetEventStatus($eventId);
            if ($status === null) {
                return ['Result' => 'not_found'];
            }
            return ['Result' => $status === 'published' ? 'not_found' : 'refused'];
        }

        $cd = $this->attModel->get_eventdetail_info($detailId);
        $infoRows = $this->attModel->get_event_info($eventId, true);
        $info = is_array($infoRows) ? ($infoRows[0] ?? []) : [];
        if (!is_array($cd) || (int)($cd['EventId'] ?? 0) !== $eventId || empty($info['EventId'])) {
            return ['Result' => 'not_found'];
        }
        $evStatus = (string)($occ['EventStatus'] ?? 'published');

        $staffList = is_array($occ['StaffList'] ?? null) ? $occ['StaffList'] : [];
        $staffIds = [];
        $staff = [];
        foreach ($staffList as $s) {
            $staffIds[(int)$s['MundaneId']] = true;
            $staff[] = [
                'MundaneId' => (int)$s['MundaneId'],
                'Persona' => (string)($s['Persona'] ?? ''),
                'RoleName' => (string)($s['RoleName'] ?? ''),
                'LeadCategories' => array_values(array_map('strval', (array)($s['LeadCategories'] ?? []))),
            ];
        }

        $allCats = EventPlanning::ScheduleCategories();
        $usedCats = [];
        $schedule = [];
        foreach ((array)($occ['ScheduleList'] ?? []) as $it) {
            $leads = [];
            foreach ((array)($it['Leads'] ?? []) as $l) {
                $leads[] = ['MundaneId' => (int)$l['MundaneId'], 'Persona' => (string)($l['Persona'] ?? '')];
            }
            $cat = (string)($it['Category'] ?? '');
            $cat2 = (string)($it['SecondaryCategory'] ?? '');
            foreach ([$cat, $cat2] as $c) {
                if ($c !== '' && isset($allCats[$c])) {
                    $usedCats[$c] = true;
                }
            }
            $schedule[] = [
                'EventScheduleId' => (int)$it['EventScheduleId'],
                'Title' => (string)($it['Title'] ?? ''),
                'StartTime' => $this->naive($it['StartTime'] ?? ''),
                'EndTime' => $this->naive($it['EndTime'] ?? ''),
                'Location' => (string)($it['Location'] ?? ''),
                'Description' => (string)($it['Description'] ?? ''),
                'Category' => $cat,
                'SecondaryCategory' => $cat2,
                'Menu' => (string)($it['Menu'] ?? ''),
                'Cost' => isset($it['Cost']) ? (float)$it['Cost'] : 0.0,
                'Dietary' => (string)($it['Dietary'] ?? ''),
                'Allergens' => (string)($it['Allergens'] ?? ''),
                'Leads' => $leads,
            ];
        }
        $categories = [];
        foreach (array_keys($usedCats) as $c) {
            $d = $allCats[$c];
            $categories[$c] = [
                'Icon' => (string)($d['icon'] ?? 'fa-calendar'),
                'Color' => (string)($d['color'] ?? ''),
                'Bg' => (string)($d['bg'] ?? ''),
                'ColorDark' => (string)($d['colorDark'] ?? ''),
                'BgDark' => (string)($d['bgDark'] ?? ''),
                'Bold' => (string)($d['bold'] ?? ''),
            ];
        }

        $fees = [];
        foreach ((array)($occ['EventFees'] ?? []) as $f) {
            $fees[] = ['AdmissionType' => (string)($f['AdmissionType'] ?? ''), 'Cost' => (float)($f['Cost'] ?? 0)];
        }
        $links = [];
        foreach ((array)($occ['ExternalLinks'] ?? []) as $l) {
            $url = $this->http_url($l['Url'] ?? '');
            if ($url === '') {
                continue;
            }
            $icon = (string)($l['Icon'] ?? '');
            $links[] = [
                'Title' => (string)($l['Title'] ?? ''),
                'Url' => $url,
                'Icon' => preg_match('/^fa-[a-z0-9-]+$/', $icon) ? $icon : 'fa-link',
            ];
        }

        $rsvp = $this->evModel->get_rsvp_count($detailId);
        $roster = [];
        foreach ($this->EventMode->GetRoster(['EventCalendarDetailId' => $detailId]) as $r) {
            $roster[] = [
                'MundaneId' => (int)$r['MundaneId'],
                'Persona' => (string)$r['Persona'],
                'ParkAbbr' => (string)$r['ParkAbbr'],
                'ParkName' => (string)$r['ParkName'],
                'KingdomAbbr' => (string)$r['KingdomAbbr'],
                'ClassName' => (string)$r['ClassName'],
                'LastDate' => (string)$r['LastDate'],
                'Online' => (bool)$r['Online'],
                'IsStaff' => isset($staffIds[(int)$r['MundaneId']]),
            ];
        }

        $atPark = is_array($occ['AtPark'] ?? null) ? $occ['AtPark'] : [];
        $description = rawurldecode((string)($cd['Description'] ?? ''));

        $shared = [
            'Event' => [
                'EventId' => $eventId,
                'DetailId' => $detailId,
                'Name' => (string)($info['Name'] ?? ''),
                'EventType' => (string)($cd['EventType'] ?? ''),
                'Status' => $evStatus,
                'Start' => $this->naive($cd['EventStart'] ?? ''),
                'End' => $this->naive($cd['EventEnd'] ?? ''),
                'Price' => (float)($cd['Price'] ?? 0),
                'DescriptionHtml' => $description === '' ? '' : ork_markdown_safe($description),
                'HeraldryUrl' => $this->heraldry_url($eventId, !empty($info['HasHeraldry'])),
                'BannerUrl' => !empty($info['HasBanner']) ? $this->banner_url($eventId) : '',
                'BannerOffsetX' => isset($info['BannerOffsetX']) ? max(0, min(100, (int)$info['BannerOffsetX'])) : 50,
                'BannerOffsetY' => isset($info['BannerOffsetY']) ? max(0, min(100, (int)$info['BannerOffsetY'])) : 50,
                'Url' => $this->http_url($cd['Url'] ?? ''),
                'UrlName' => (string)($cd['UrlName'] ?? ''),
                'Kingdom' => ['Id' => (int)($info['KingdomId'] ?? 0), 'Name' => (string)($info['KingdomName'] ?? '')],
                'Park' => ['Id' => (int)($info['ParkId'] ?? 0), 'Name' => (string)($info['ParkName'] ?? '')],
                'DetailUrl' => UIR . 'Event/detail/' . $eventId . '/' . $detailId,
                'ModeUrl' => UIR . 'EventMode/index/' . $eventId . '/' . $detailId,
            ],
            'Venue' => [
                'AtParkName' => (string)($atPark['Name'] ?? ''),
                'Address' => (string)($cd['Address'] ?? ''),
                'City' => (string)($cd['City'] ?? ''),
                'Province' => (string)($cd['Province'] ?? ''),
                'PostalCode' => (string)($cd['PostalCode'] ?? ''),
                'Country' => (string)($cd['Country'] ?? ''),
                'MapLink' => $this->map_link($cd['Location'] ?? null),
                'MapUrl' => $this->http_url($cd['MapUrl'] ?? ''),
                'MapUrlName' => (string)($cd['MapUrlName'] ?? ''),
            ],
            'Schedule' => $schedule,
            'Categories' => $categories === [] ? new stdClass() : $categories,
            'Staff' => $staff,
            'Fees' => $fees,
            'Links' => $links,
            'Counts' => [
                'Going' => (int)$rsvp['going'],
                'Interested' => (int)$rsvp['interested'],
                'Here' => count($roster),
            ],
            'Roster' => $roster,
            'Weather' => null,
        ];
        $shared = ['Rev' => substr(sha1(json_encode($shared, JSON_INVALID_UTF8_SUBSTITUTE)), 0, 16)] + $shared;

        if ($evStatus === 'published') {
            $cache->cache('EventMode.shared', $key, $shared);
        }
        return ['Result' => 'ok'] + $shared;
    }

    /** @return array{Me:array,Others:array} */
    public function get_personal(int $eventId, int $detailId, int $uid, string $token, array $shared): array
    {
        $vs = $this->EventMode->GetViewerStatus(['MundaneId' => $uid, 'EventCalendarDetailId' => $detailId]);
        $rsvp = $this->evModel->get_rsvp($detailId, $uid);

        $isStaff = false;
        $role = '';
        foreach ((array)($shared['Staff'] ?? []) as $s) {
            if ((int)$s['MundaneId'] === $uid) {
                $isStaff = true;
                $role = (string)$s['RoleName'];
                break;
            }
        }

        // StaffCaps is only reported for the viewer, so ask again with the viewer's id and token.
        $occ = $this->evModel->get_occurrence_page_data($eventId, $detailId, $uid, 0, 0, false, $token);
        $caps = is_array($occ['StaffCaps'] ?? null) ? $occ['StaffCaps'] : [];

        $others = [];
        $now = date('Y-m-d H:i');
        foreach ($this->prompt_candidates($uid) as $c) {
            if ((int)$c['DetailId'] === $detailId) {
                continue;
            }
            $start = $this->naive($c['Start'] ?? '');
            $end = $this->naive($c['End'] ?? '');
            if (!EventMode::IsRunning($start, $end, $now)) {
                continue;
            }
            $others[] = [
                'EventId' => (int)$c['EventId'],
                'DetailId' => (int)$c['DetailId'],
                'Name' => (string)$c['Name'],
                'Start' => $start,
                'End' => $end,
                'Reason' => !empty($c['SignedIn']) ? 'signed_in' : 'rsvp',
            ];
        }

        return [
            'Me' => [
                'MundaneId' => $uid,
                'Persona' => (string)$vs['Persona'],
                'ParkAbbr' => (string)$vs['ParkAbbr'],
                'KingdomAbbr' => (string)$vs['KingdomAbbr'],
                'Rsvp' => is_string($rsvp) ? $rsvp : '',
                'SignedIn' => (bool)$vs['SignedIn'],
                'SignedInDates' => array_values($vs['SignedInDates']),
                'ClassName' => (string)$vs['ClassName'],
                'Waivered' => (bool)$vs['Waivered'],
                'IsStaff' => $isStaff,
                'StaffRole' => $role,
                'CanManage' => !empty($caps['CanManage']),
                'Dietary' => $this->dietary($uid),
            ],
            'Others' => $others,
        ];
    }

    /** Prompt candidates for the base controller (T6). */
    public function prompt_candidates(int $uid): array
    {
        return $this->EventMode->GetActiveOccurrencesForPlayer(['MundaneId' => $uid]);
    }

    /**
     * Logged-out preview card for require_login (DESIGN §12.7). Published events only;
     * anything else returns null so a draft's name never leaks to a visitor.
     */
    public function link_preview(int $eventId, int $detailId): ?array
    {
        if ($this->EventMode->GetEventStatus($eventId) !== 'published') {
            return null;
        }
        $infoRows = $this->attModel->get_event_info($eventId, false);
        $info = is_array($infoRows) ? ($infoRows[0] ?? []) : [];
        $cd = $detailId > 0 ? $this->attModel->get_eventdetail_info($detailId) : null;
        if (empty($info['EventId']) || !is_array($cd) || (int)($cd['EventId'] ?? 0) !== $eventId) {
            return null;
        }
        $start = $this->naive($cd['EventStart'] ?? '');
        $end = $this->naive($cd['EventEnd'] ?? '');
        $dates = '';
        if ($start !== '') {
            $dates = date('D j M Y', strtotime($start));
            if ($end !== '' && substr($end, 0, 10) !== substr($start, 0, 10)) {
                $dates .= ' – ' . date('D j M Y', strtotime($end));
            }
        }
        $where = trim(implode(', ', array_filter([(string)($cd['City'] ?? ''), (string)($cd['Province'] ?? '')])));
        $name = (string)($info['Name'] ?? 'Event');
        $img = $this->heraldry_url($eventId, !empty($info['HasHeraldry']));
        $og = [
            'title' => $name . ' – Event Mode',
            'url' => UIR . 'EventMode/index/' . $eventId . '/' . $detailId,
            'description' => trim($dates . ($where !== '' ? ' · ' . $where : '')),
        ];
        if ($img !== '') {
            $og['image'] = $img;
        }
        return [
            'og' => $og,
            'kicker' => 'Event Mode',
            'heading' => $name,
            'lines' => [$dates, $where],
            'image' => $img,
            'button' => 'Log in to enter Event Mode',
        ];
    }

    private function dietary(int $uid): array
    {
        $row = $this->playerModel->get_dietary_preferences($uid);
        $out = ['IsAnonymous' => true, 'NoRestrictions' => false, 'Labels' => []];
        if (!is_array($row)) {
            return $out;
        }
        $out['IsAnonymous'] = !empty($row['IsAnonymous']);
        $out['NoRestrictions'] = !empty($row['NoRestrictions']);
        $labels = [];
        foreach (self::DIET_COLUMNS as $k => $label) {
            if (!empty($row[$k])) {
                $labels[] = $label;
            }
        }
        foreach (self::RESTRICT_COLUMNS as $k => $label) {
            if (!empty($row[$k])) {
                $labels[] = $label;
            }
        }
        foreach (self::ALLERGEN_COLUMNS as $k => $label) {
            $lvl = (int)($row[$k] ?? 0);
            if ($lvl >= 1) {
                $labels[] = $label . ' (' . ($lvl >= 2 ? 'severe' : 'mild') . ')';
            }
        }
        $out['Labels'] = $labels;
        return $out;
    }

    /** 'Y-m-d H:i:s' (or zero date) -> 'Y-m-d H:i'; '' when unusable. */
    private function naive($v): string
    {
        $v = (string)$v;
        if (!preg_match('/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2})/', $v, $m) || $m[1] === '0000-00-00') {
            return '';
        }
        return $m[1] . ' ' . $m[2];
    }

    private function http_url($u): string
    {
        $u = trim((string)$u);
        return preg_match('~^https?://~i', $u) ? $u : '';
    }

    /** Same logic as Controller_Event::detail (MapLink): first point of the stored geocode JSON. */
    private function map_link(?string $locationJson): string
    {
        if (empty($locationJson)) {
            return '';
        }
        $loc = json_decode(stripslashes($locationJson));
        if (!$loc) {
            return '';
        }
        $pt = isset($loc->location) ? $loc->location : ($loc->bounds->northeast ?? null);
        if (!$pt || !isset($pt->lat, $pt->lng) || !is_numeric($pt->lat) || !is_numeric($pt->lng)) {
            return '';
        }
        return 'https://maps.google.com/maps?q=@' . $pt->lat . ',' . $pt->lng;
    }

    /** Same resolution as Eventnew_index.tpl (heraldry). */
    private function heraldry_url(int $eventId, bool $has): string
    {
        if (!$has) {
            return '';
        }
        $file = Common::resolve_image_ext(DIR_EVENT_HERALDRY, sprintf('%05d', $eventId));
        if ($file === '' || !file_exists(DIR_EVENT_HERALDRY . $file)) {
            return '';
        }
        return HTTP_EVENT_HERALDRY . $file . '?v=' . filemtime(DIR_EVENT_HERALDRY . $file);
    }

    /** Same resolution as Eventnew_index.tpl (banner). */
    private function banner_url(int $eventId): string
    {
        $file = Common::resolve_image_ext(DIR_EVENT_BANNER, sprintf('%05d', $eventId));
        if ($file === '' || !file_exists(DIR_EVENT_BANNER . $file)) {
            return '';
        }
        return HTTP_EVENT_BANNER . $file . '?v=' . filemtime(DIR_EVENT_BANNER . $file);
    }
}

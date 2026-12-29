<?php

class Controller_Kingdom extends Controller
{
    // Data endpoints that must NOT repaint the visitor's navigation context.
    // The kingdom profile page background-fetches several of these for each
    // child principality (Kingdomnew_index.tpl ~line 2660), and the last async
    // response to land was silently re-pointing session->kingdom_id at a
    // principality — breadcrumbs and every session-scoped report (attendance
    // explorer, knights list) then showed the principality instead of the
    // kingdom the visitor was on. All of these take an explicit id argument
    // and never read the session context they were overwriting.
    private static $CONTEXT_FREE_METHODS = array(
        'park_monthly_json', 'park_averages_json', 'players_json',
        'events_more', 'recommendations_panel', 'ics',
    );

    public function __construct($call = null, $id = null)
    {
        parent::__construct($call, $id);
        $id = preg_replace('/[^0-9]/', '', $id);

        if (in_array($this->method, self::$CONTEXT_FREE_METHODS, true)) {
            return;
        }

        if ($id != $this->session->kingdom_id) {
            unset($this->session->kingdom_id);
            unset($this->session->kingdom_name);
            unset($this->session->park_name);
            unset($this->session->park_id);
        }

        $this->data['kingdom_id'] = $id;
        $this->session->kingdom_id = $id;

        if (!isset($this->session->kingdom_name)) {
            $this->session->kingdom_name = $this->Kingdom->get_kingdom_name($id);
        }
        $this->data['kingdom_name'] = $this->session->kingdom_name;
        $this->data[ 'page_title' ] = $this->session->kingdom_name;

        unset($this->session->park_id);
        unset($this->session->park_name);
        $_uid = isset($this->session->user_id) ? (int)$this->session->user_id : 0;
        if ($_uid > 0 && $this->Authorization->has_authority($_uid, AUTH_KINGDOM, (int)$id, AUTH_EDIT)) {
            $this->data['menu']['admin'] = array( 'url' => UIR.'Admin/kingdom/'.$this->session->kingdom_id, 'display' => 'Admin Panel <i class="fas fa-cog"></i>', 'no-crumb' => 'no-crumb' );
            $this->data['menulist']['admin'] = array(
                    array( 'url' => UIR.'Admin/kingdom/'.$this->session->kingdom_id, 'display' => 'Kingdom' )
                );
        }
        $this->data['menu']['kingdom'] = array( 'url' => UIR.'Kingdom/profile/'.$this->session->kingdom_id, 'display' => $this->session->kingdom_name );
        unset($this->data['menu']['park']);
    }

    public function index($kingdom_id = null)
    {
        $kingdom_id = preg_replace('/[^0-9]/', '', $kingdom_id);
        $this->load_model('Reports');
        $this->data['park_summary'] = $this->Kingdom->get_park_summary($kingdom_id);
        $this->data['principalities'] = $this->Kingdom->get_principalities($kingdom_id);
        $this->data['event_summary'] = $this->Kingdom->get_kingdom_events($kingdom_id);
        $this->data['kingdom_info'] = $this->Kingdom->get_kingdom_shortinfo($kingdom_id);
        $this->data['kingdom_officers'] = $this->Kingdom->get_officers_bundle($kingdom_id, $this->session->token);
        $this->data['IsPrinz'] = $this->data['kingdom_info']['Info']['KingdomInfo']['IsPrincipality'];
        // [TOURNAMENTS HIDDEN] $this->data['kingdom_tournaments'] = [];
    }

    public function park_monthly_json($kingdom_id = null)
    {
        session_write_close(); // release session lock so navigation is not blocked
        $kingdom_id = preg_replace('/[^0-9]/', '', $kingdom_id);
        $summary = $this->Report->GetKingdomParkMonthlyAverages(['KingdomId' => $kingdom_id]);
        $result = array();
        foreach ((array)($summary['KingdomParkMonthlySummary'] ?? []) as $park) {
            $result[$park['ParkId']] = $park['MonthlyCount'];
        }
        header('Content-Type: application/json');
        echo json_encode($result);
        exit();
    }

    public function park_averages_json($kingdom_id = null)
    {
        session_write_close(); // release session lock so navigation is not blocked
        $kingdom_id = preg_replace('/[^0-9]/', '', $kingdom_id);
        $kid     = (int)$kingdom_id;
        $uid     = (int)($this->session->user_id ?? 0);
        $isAdmin = $uid > 0 && $this->Authorization->has_authority($uid, AUTH_KINGDOM, $kid, AUTH_EDIT);
        // In-Person / Online / All (default All): informational only, never the kingdom setting.
        $type    = isset($_GET['AttendanceType']) && is_string($_GET['AttendanceType']) ? $_GET['AttendanceType'] : 'all';
        $this->load_model('KingdomProfile');
        $result = $this->KingdomProfile->extended_park_averages($kid, $isAdmin, $type);
        header('Content-Type: application/json');
        echo json_encode($result);
        exit();
    }

    public function events_more($kingdom_id = null)
    {
        $kingdom_id = preg_replace('/[^0-9]/', '', $kingdom_id);
        $window = isset($_GET['window']) ? (int)$_GET['window'] : 1;
        $this->load_model('KingdomProfile');
        $payload = $this->KingdomProfile->paginated_events((int)$kingdom_id, $window);
        header('Content-Type: application/json');
        echo json_encode($payload);
        exit();
    }

    // Lazy-loaded body of the kingdom profile Recommendations tab. Called by JS
    // the first time the tab is activated; returns raw HTML for the tab's inner
    // container (NOT a full page). Auth+visibility rules mirror profile().
    public function recommendations_panel($kingdom_id = null)
    {
        session_write_close();
        $kingdom_id = (int)preg_replace('/[^0-9]/', '', (string)$kingdom_id);
        // Partial requires a kingdom id (JS loads Kingdom/recommendations_panel/{id}).
        // Mirror profile()'s missing-id behavior: redirect home rather than 400.
        if ($kingdom_id <= 0) {
            header('Location: ' . UIR);
            exit;
        }
        $this->load_model('Reports');

        $uid = isset($this->session->user_id) ? (int)$this->session->user_id : 0;
        $isOrkAdmin = $uid > 0 && $this->Authorization->has_authority($uid, AUTH_ADMIN, 0, AUTH_ADMIN);
        $canManageKingdom = $isOrkAdmin
            || ($uid > 0 && $this->Authorization->has_authority($uid, AUTH_KINGDOM, $kingdom_id, AUTH_CREATE));

        $knConfigs  = Common::get_configs($kingdom_id, CFG_KINGDOM);
        $recsPublic = isset($knConfigs['AwardRecsPublic'])
            ? (bool)(int)$knConfigs['AwardRecsPublic']['Value']
            : true;

        // Signed-out viewers get the tab body that says to log in, whatever the
        // kingdom's setting (RecommendationVisibility::listAccess). The lists
        // themselves are never sent to a visitor without a session.
        $access = RecommendationVisibility::listAccess($uid, $recsPublic, $canManageKingdom);
        $AwardRecommendations = [];
        if ($access === 'all') {
            $recs = $this->Reports->recommended_awards(['KingdomId' => $kingdom_id, 'ParkId' => 0, 'PlayerId' => 0, 'RequestedBy' => $uid, 'Token' => $this->session->token]);
            $AwardRecommendations = is_array($recs) ? $recs : [];
        } elseif ($access === 'own') {
            $recs = $this->Reports->recommended_awards(['KingdomId' => $kingdom_id, 'ParkId' => 0, 'PlayerId' => 0, 'RequestedBy' => $uid, 'Token' => $this->session->token]);
            $allRecs = is_array($recs) ? $recs : [];
            $AwardRecommendations = array_values(array_filter($allRecs, function ($r) use ($uid) {
                return (int)$r['RecommendedById'] === $uid;
            }));
        }

        // Variables the partial template expects in scope:
        $IsLoggedIn        = $uid > 0;
        $RecsLoginRequired = $access === 'login';
        $CanManageKingdom  = $canManageKingdom;
        // An empty list here may only mean the viewer isn't allowed to see it.
        $RecsHiddenBySetting = !$recsPublic && !$canManageKingdom;
        $kingdom_name     = $this->Kingdom->get_kingdom_name($kingdom_id);

        // "My Circles" filter: the viewer's peerage voting circle, as a set of award_ids.
        // Empty for non-peers (the button is then not rendered).
        $this->load_model('Player');
        $ViewerCircleAwardIds = $uid > 0 ? $this->Player->get_circle_award_ids($uid) : array();
        $ViewerHasCircle      = !empty($ViewerCircleAwardIds);
        // "passed to local" badge: officers of the kingdom or of the rec's park only.
        $PassLocalParks = $canManageKingdom ? null : $this->Player->passed_to_local_visible_parks($uid, $kingdom_id, $AwardRecommendations);

        header('Content-Type: text/html; charset=utf-8');
        header('X-Recs-Count: ' . count($AwardRecommendations)); // JS uses this for the tab badge
        include DIR_TEMPLATE . 'revised-frontend/Kingdomnew_recommendations_panel.tpl';
        exit();
    }

    public function players_json($kingdom_id = null)
    {
        session_write_close(); // release session lock so navigation is not blocked
        $kingdom_id = preg_replace('/[^0-9]/', '', $kingdom_id);
        $this->load_model('KingdomProfile');
        $payload = $this->KingdomProfile->players_roster((int)$kingdom_id);
        header('Content-Type: application/json');
        echo json_encode($payload);
        exit();
    }

    public function map($kingdom_id = null)
    {
        // Always provide Parks for Kingdom_map.tpl; missing kingdom / empty result
        // used to leave Parks unset/null and array_filter TypeError'd (HTTP 500).
        $this->data['Parks'] = ['Parks' => []];
        if (valid_id($kingdom_id)) {
            $kingdom_details = $this->Kingdom->get_kingdom_details($kingdom_id);
            if (is_array($kingdom_details['KingdomInfo'] ?? null)
                && isset($kingdom_details['KingdomInfo']['KingdomName'])) {
                $this->data['page_title'] = $kingdom_details['KingdomInfo']['KingdomName'] . " Map";
            }

            $all_parks = $this->Kingdom->get_parks($kingdom_id);
            $park_list = is_array($all_parks['Parks'] ?? null) ? $all_parks['Parks'] : [];
            if (!is_array($all_parks)) {
                $all_parks = [];
            }
            $all_parks['Parks'] = array_values(array_filter(
                $park_list,
                static function ($park) {
                    return is_array($park) && ($park['Active'] ?? '') == 'Active';
                }
            ));
            $this->data['Parks'] = $all_parks;
        }
    }

    public function profile($kingdom_id = null)
    {
        // Same-slug kingdom-original ladders, so the rank pickers can say when the
        // recipient already holds the equivalent ladder in another kingdom.
        // Informational only -- see Award::pseudoLadderSiblings().
        $this->load_model('Award');
        $this->data['PseudoLadderSiblings'] = $this->Award->pseudo_ladder_siblings();
        $this->template = '../revised-frontend/Kingdomnew_index.tpl';
        $kingdom_id = preg_replace('/[^0-9]/', '', $kingdom_id);
        if (!valid_id($kingdom_id)) {
            header('Location: ' . UIR);
            exit;
        }
        $this->load_model('Award');
        $this->load_model('Court');
        $this->load_model('Reports');
        $this->load_model('Pronoun');
        $this->load_model('Recap');
        $this->data['week_recap'] = $this->Recap->get();

        $this->data['menu']['kingdom'] = [
            'url'     => UIR . 'Kingdom/profile/' . $kingdom_id,
            'display' => $this->session->kingdom_name,
        ];

        $this->data['park_summary']        = $this->Kingdom->get_park_summary($kingdom_id);
        $this->data['principalities']      = $this->Kingdom->get_principalities($kingdom_id);
        $this->data['kingdom_info']        = $this->Kingdom->get_kingdom_shortinfo($kingdom_id);
        if (empty($this->data['kingdom_info']['Info']['KingdomInfo']['KingdomId'])) {
            header('Location: ' . UIR);
            exit;
        }

        // Link-preview card: kingdom heraldry over the site logo when it
        // exists (Ken's call).
        $_ogKi = $this->data['kingdom_info']['Info']['KingdomInfo'];
        $og = array(
            'title'       => (string)($_ogKi['KingdomName'] ?? 'Amtgard Kingdom'),
            'url'         => UIR . 'Kingdom/profile/' . (int)$kingdom_id,
            'description' => (string)($_ogKi['KingdomName'] ?? '') . ' — an Amtgard LARP '
                . (!empty($_ogKi['IsPrincipality']) ? 'principality' : 'kingdom')
                . ': parks, players, events and awards on the ORK.',
        );
        if (!empty($_ogKi['HasHeraldry']) && !empty($this->data['kingdom_info']['HeraldryUrl']['Url'])) {
            $og['image'] = (string)$this->data['kingdom_info']['HeraldryUrl']['Url'];
            $og['image:width'] = '';
            $og['image:height'] = '';
        }
        $this->data['og'] = $og;

        $this->data['kingdom_officers']    = $this->Kingdom->get_officers_bundle($kingdom_id, $this->session->token);
        $this->data['IsPrinz']             = $this->data['kingdom_info']['Info']['KingdomInfo']['IsPrincipality'];

        $parentKingdomId = (int)($this->data['kingdom_info']['Info']['KingdomInfo']['ParentKingdomId'] ?? 0);
        $this->data['ParentKingdomId']   = $parentKingdomId;
        $this->data['ParentKingdomName'] = $parentKingdomId > 0 ? $this->Kingdom->get_kingdom_name($parentKingdomId) : '';

        $this->data['AwardOptions']        = $this->Award->fetch_award_option_list($kingdom_id, 'Awards');
        $this->data['OfficerOptions']      = $this->Award->fetch_award_option_list($kingdom_id, 'Officers');
        $this->data['CustomTitleAliasOptions'] = $this->Award->fetch_custom_title_alias_options();
        $preloadOfficers = [];
        foreach ($this->data['kingdom_officers']['Officers'] ?? [] as $o) {
            if (in_array($o['OfficerRole'], ['Monarch', 'Regent']) && (int)$o['MundaneId'] > 0) {
                $preloadOfficers[] = ['MundaneId' => $o['MundaneId'], 'Persona' => $o['Persona'], 'Role' => $o['OfficerRole']];
            }
        }
        $this->data['PreloadOfficers']     = $preloadOfficers;
        // [TOURNAMENTS HIDDEN] $this->data['kingdom_tournaments'] = [];

        $rawParks = $this->Kingdom->get_parks($kingdom_id);
        $this->data['map_parks'] = is_array($rawParks['Parks'])
            ? array_values(array_filter($rawParks['Parks'], function ($p) {
                return $p['Active'] == 'Active';
            }))
            : [];

        // Whether this kingdom has active child principalities (and is not itself one).
        // Drives the admin 'Include Principality in Statistics' toggle visibility.
        $this->data['HasChildPrincipalities'] = (empty($this->data['IsPrinz'])
            && is_array($this->data['principalities']['Principalities'] ?? null)
            && count($this->data['principalities']['Principalities']) > 0);

        // Child-principality parks for the Parks tab (tile/list) and the kingdom map.
        // Only when this kingdom is NOT itself a principality; both keys always set.
        $this->data['principality_parks'] = [];
        $this->data['prinz_map_parks']    = [];
        if (empty($this->data['IsPrinz']) && is_array($this->data['principalities']['Principalities'] ?? null)) {
            foreach ($this->data['principalities']['Principalities'] as $pr) {
                $prId = (int)($pr['KingdomId'] ?? 0);
                if ($prId <= 0) {
                    continue;
                }
                $prName = $pr['Name'] ?? '';

                $prSummary = $this->Kingdom->get_park_summary($prId);
                $prParks   = is_array($prSummary['KingdomParkAveragesSummary'] ?? null)
                    ? $prSummary['KingdomParkAveragesSummary']
                    : [];
                if (!empty($prParks)) {
                    $this->data['principality_parks'][] = [
                        'KingdomId' => $prId,
                        'Name'      => $prName,
                        'parks'     => $prParks,
                    ];
                }

                $prRawParks = $this->Kingdom->get_parks($prId);
                $prMapParks = is_array($prRawParks['Parks'] ?? null)
                    ? array_values(array_filter($prRawParks['Parks'], function ($p) {
                        return $p['Active'] == 'Active';
                    }))
                    : [];
                if (!empty($prMapParks)) {
                    $this->data['prinz_map_parks'][] = [
                        'KingdomId' => $prId,
                        'Name'      => $prName,
                        'parks'     => $prMapParks,
                    ];
                }
            }
        }

        // Hero/tab 'Parks (N)' count: roll up family park count when the stats flag is on
        // (main parks + principality parks already gathered above). Falls back to the
        // kingdom's own park count otherwise. Does NOT merge principality parks into the tiles.
        $ownParkCount = is_array($this->data['park_summary']['KingdomParkAveragesSummary'] ?? null)
            ? count($this->data['park_summary']['KingdomParkAveragesSummary'])
            : 0;
        if (!empty($this->data['HasChildPrincipalities']) && $this->Kingdom->stats_includes_principalities($kingdom_id)) {
            $prinzParkCount = 0;
            foreach ($this->data['principality_parks'] as $prGroup) {
                $prinzParkCount += is_array($prGroup['parks'] ?? null) ? count($prGroup['parks']) : 0;
            }
            $this->data['StatsParkCount'] = $ownParkCount + $prinzParkCount;
        } else {
            $this->data['StatsParkCount'] = $ownParkCount;
        }
        // Fold the chapter count into the search snippet / link card now that
        // it is known — makes each kingdom's description distinct and useful.
        if (!empty($this->data['StatsParkCount']) && !empty($this->data['og']['description'])) {
            $this->data['og']['description'] = rtrim($this->data['og']['description'], '.')
                . ', with ' . (int)$this->data['StatsParkCount']
                . ' active chapter' . ($this->data['StatsParkCount'] == 1 ? '' : 's') . '.';
        }

        $this->data['park_edit_lookup'] = [];
        if (is_array($rawParks['Parks'])) {
            foreach ($rawParks['Parks'] as $p) {
                $this->data['park_edit_lookup'][(int)$p['ParkId']] = [
                    'ParkId'       => (int)$p['ParkId'],
                    'Name'         => $p['Name'],
                    'Abbreviation' => $p['Abbreviation'] ?? '',
                    'ParkTitleId'  => (int)($p['ParkTitleId'] ?? 0),
                    'Active'       => $p['Active'],
                ];
            }
        }

        $this->load_model('KingdomProfile');
        $this->load_model('QualTest');
        $kid = (int)$kingdom_id;
        $kn_uid = isset($this->session->user_id) ? (int)$this->session->user_id : 0;
        $kn_isAdmin = ($kn_uid > 0) ? $this->Authorization->has_authority($kn_uid, AUTH_ADMIN, 0, AUTH_CREATE) : false;
        $eventBundle = $this->KingdomProfile->profile_event_bundle($kid, $kn_uid, $kn_isAdmin);
        $this->data['event_summary']        = $eventBundle['event_summary'];
        $this->data['knEventMapLocations']  = $eventBundle['knEventMapLocations'];
        $this->data['knEventMapNoLocCount'] = $eventBundle['knEventMapNoLocCount'];
        $this->data['HasMoreEvents']        = $eventBundle['HasMoreEvents'];
        $this->data['kingdom_park_days']    = $this->KingdomProfile->park_days($kid);

        $uid = $kn_uid;
        $this->data['IsLoggedIn']       = $uid > 0;
        $this->data['CurrentUserId']    = $uid;

        // Pin the logged-in user's home park to the first slot in the parks list
        $this->data['UserParkId'] = $uid > 0 ? $this->KingdomProfile->user_home_park_id($uid) : 0;
        $this->data['CanEditKingdom']   = $uid > 0
            && $this->Authorization->has_authority($uid, AUTH_KINGDOM, (int)$kingdom_id, AUTH_EDIT);
        $this->data['knCanManageBanner'] = $this->data['CanEditKingdom'];
        $this->data['CanManageKingdom'] = $uid > 0
            && $this->Authorization->has_authority($uid, AUTH_KINGDOM, (int)$kingdom_id, AUTH_CREATE);
        // The Scrolls links ask Scrollery's own issuing gate (AUTH_EDIT), the one
        // Scrollery/create and /bulk enforce, not CanManageKingdom's AUTH_CREATE.
        $this->load_model('Scrollery');
        $this->data['CanIssueScrolls'] = $uid > 0 && $this->Scrollery->may_issue_for($uid, 'kingdom', (int)$kingdom_id);
        // Bonus Credits button + modal: kingdom EDIT hands credits out, CREATE
        // also defines them, and a named manager does both with no kingdom row.
        $this->load_model('BonusCredit');
        $this->data['CanBonusCredits'] = $uid > 0 && $this->BonusCredit->can_grant_in_kingdom($uid, (int)$kingdom_id);
        // Park creation is GLOBAL ADMIN ONLY, by design -- see Park::CreatePark,
        // which checks HasAuthority(AUTH_ADMIN, 0, AUTH_CREATE). This affordance
        // must mirror that check exactly; gating it on kingdom authority showed
        // monarchy an Add Park button whose submit the service always refused.
        $this->data['CanAddPark'] = $uid > 0
            && $this->Authorization->has_authority($uid, AUTH_ADMIN, 0, AUTH_CREATE);
        $this->data['IsOrkAdmin'] = $uid > 0
            && $this->Authorization->has_authority($uid, AUTH_ADMIN, 0, AUTH_ADMIN);

        // Park-level officers (within this kingdom) need the calendar-item edit
        // modal rendered too so they can edit park-level calendar items via the
        // kingdom calendar view. Without this, clicking Edit closes the view
        // overlay and nothing opens (getElementById('kn-event-modal') is null).
        // Create buttons elsewhere on the page stay gated by CanManageKingdom.
        $this->data['CanManageAnyParkInKingdom'] = false;
        if ($uid > 0 && !$this->data['CanManageKingdom']) {
            $this->data['CanManageAnyParkInKingdom'] = $this->KingdomProfile->has_park_create_auth($uid, (int)$kingdom_id);
        }

        // Qualification Tests module: gate the Tests management UI.
        $this->data['CanManageTests'] = $uid > 0 && $this->QualTest->can_manage($uid, (int)$kingdom_id);

        // Kingdom-level configs are read in two places below (QualTest toggles
        // and AwardRecsPublic). Fetch once here — before the qual-tests branch
        // was merged with master this was assigned lower down, which left the
        // QualTest reads reaching for an undefined variable and always
        // resolving to false.
        $knConfigs  = Common::get_configs($kingdom_id, CFG_KINGDOM);

        // Qualification Tests config toggles (per-kingdom enable of reeve/corpora tests).
        $this->data['QualTestReeveEnabled'] = isset($knConfigs['QualTestReeveEnabled'])
            ? (bool)(int)$knConfigs['QualTestReeveEnabled']['Value']
            : false;
        $this->data['QualTestCorporaEnabled'] = isset($knConfigs['QualTestCorporaEnabled'])
            ? (bool)(int)$knConfigs['QualTestCorporaEnabled']['Value']
            : false;

        // Gate the "Voting Eligible" Players-nav link by whether this kingdom has
        // voting rules defined. Single source of truth lives in
        // Model_Reports::supported_voting_kingdom_ids() — don't hardcode the list here.
        $this->data['ShowVotingEligibleLink'] = in_array(
            (int)$kingdom_id,
            $this->Reports->supported_voting_kingdom_ids()
        );

        $recsPublic = isset($knConfigs['AwardRecsPublic'])
            ? (bool)(int)$knConfigs['AwardRecsPublic']['Value']
            : true;
        $this->data['AwardRecsPublic'] = $recsPublic;

        // Recommendations tab visibility is a permissions decision; the rows themselves
        // are lazy-loaded by JS calling Controller_Kingdom::recommendations_panel().
        // Inlining the rows here was rendering thousands of <tr>s and stalling the
        // browser's DOMContentLoaded for 1+ second on busy kingdoms.
        // The tab always renders; what its body lists is decided per viewer by
        // RecommendationVisibility::listAccess (signed out: a log-in notice and
        // no count, like the player profile).
        $this->data['AwardRecommendations'] = [];
        $this->data['AwardRecommendationsCount'] = 0;
        $this->data['ShowRecsTab'] = true;
        $canManageKingdom = (bool)($this->data['CanManageKingdom'] ?? false);
        $access = RecommendationVisibility::listAccess($uid, $recsPublic, $canManageKingdom);
        if ($access === 'all') {
            $this->data['AwardRecommendationsCount'] = $this->Reports->recommended_awards_count(['KingdomId' => $kingdom_id, 'Token' => $this->session->token]);
        } elseif ($access === 'own') {
            // Logged-in non-admin on a private-recs kingdom — the tab lists only
            // their own recs, and when they have none it says why it is empty
            // and still offers the Recommend button. Cheap COUNT query, no row
            // hydration.
            $n = $this->Reports->recommended_awards_count(['KingdomId' => $kingdom_id, 'RecommendedBy' => $uid, 'Token' => $this->session->token]);
            $this->data['AwardRecommendationsCount'] = $n;
        }

        $this->data['PlayerCount'] = $this->KingdomProfile->player_count((int)$kingdom_id);

        $this->data['ParkTitleId_options'] = [];
        $this->data['AdminInfo']           = [];
        $this->data['AdminConfig']         = [];
        $this->data['AdminParkTitles']     = [];
        $this->data['AdminAwards']         = [];
        if ($this->data['CanManageKingdom']) {
            $kd = $this->Kingdom->get_kingdom_details($kingdom_id);
            foreach ($kd['ParkTitles'] ?? [] as $pt) {
                $this->data['ParkTitleId_options'][$pt['ParkTitleId']] = $pt['Title'];
            }

            $parentKingdomId   = (int)($kd['KingdomInfo']['ParentKingdomId'] ?? 0);
            $parentKingdomName = '';
            if ($parentKingdomId > 0) {
                $parentKingdomName = $this->Kingdom->get_kingdom_name($parentKingdomId);
            }
            $this->data['AdminInfo'] = [
                'Name'             => $kd['KingdomInfo']['KingdomName']  ?? '',
                'Abbreviation'     => $kd['KingdomInfo']['Abbreviation'] ?? '',
                'Description'      => $kd['KingdomInfo']['Description']  ?? '',
                'Url'              => $kd['KingdomInfo']['Url']          ?? '',
                'IsPrincipality'   => !empty($kd['KingdomInfo']['IsPrincipality']),
                'ParentKingdomId'  => $parentKingdomId,
                'ParentKingdomName' => $parentKingdomName,
                'Active'           => $kd['KingdomInfo']['Active'] ?? 'Active',
            ];

            $adminConfig = [];
            $hasChildPrinz = !empty($this->data['HasChildPrincipalities']);
            foreach ($kd['KingdomConfiguration'] ?? [] as $cfg) {
                if (empty($cfg['UserSetting'])) {
                    continue;
                }
                // Only surface the principality-stats toggle for kingdoms that have principalities.
                if (($cfg['Key'] ?? '') === 'IncludePrincipalityInStatistics' && !$hasChildPrinz) {
                    continue;
                }
                // CountOnlineAttendance only affects Voting Eligibility — hide it where there are no voting rules.
                if (($cfg['Key'] ?? '') === 'CountOnlineAttendance' && empty($this->data['ShowVotingEligibleLink'])) {
                    continue;
                }
                $adminConfig[] = $cfg;
            }
            $this->data['AdminConfig']     = $adminConfig;
            $this->data['AdminParkTitles'] = array_values($kd['ParkTitles'] ?? []);

            $rawAwards   = $kd['Awards']['Awards'] ?? [];
            $adminAwards = [];
            foreach ($rawAwards as $kawId => $aw) {
                $adminAwards[] = [
                    'KingdomAwardId'   => (int)$kawId,
                    'KingdomAwardName' => $aw['KingdomAwardName']  ?? '',
                    'AwardId'          => (int)($aw['AwardId']     ?? 0),
                    'AwardName'        => $aw['AwardName']         ?? '',
                    'IsLadder'         => (int)($aw['IsLadder']    ?? 0),
                    'ReignLimit'       => (int)($aw['ReignLimit']  ?? 0),
                    'MonthLimit'       => (int)($aw['MonthLimit']  ?? 0),
                    'IsTitle'          => (int)($aw['IsTitle']     ?? 0),
                    'TitleClass'       => (int)($aw['TitleClass']  ?? 0),
                ];
            }
            $this->data['AdminAwards'] = $adminAwards;

            // System awards list for Add Award Alias dropdown
            $sysAwardResult = $this->Award->GetAwardList(['IsLadder' => null, 'IsTitle' => null, 'OfficerRole' => 'Awards']);
            $sysAwards = [];
            if (($sysAwardResult['Status']['Status'] ?? 1) == 0) {
                foreach ($sysAwardResult['Awards'] as $sa) {
                    $sysAwards[] = ['AwardId' => (int)$sa['AwardId'], 'Name' => $sa['AwardName'] ?? $sa['KingdomAwardName']];
                }
                usort($sysAwards, function ($a, $b) {
                    return strcasecmp($a['Name'], $b['Name']);
                });
            }
            $this->data['SystemAwards'] = $sysAwards;
        }

        $this->load_model('Authorization');
        $this->data['CallerIsOrkAdmin']    = $uid > 0 && $this->Authorization->has_authority((int) $uid, AUTH_ADMIN, 0, AUTH_EDIT);
        $this->data['CanManageCourt']      = $uid > 0 && $this->Court->can_manage($uid, (int)$kingdom_id, 0);
        $this->load_model('Player');
        // Offered to any officer in the kingdom (its own or any of its parks'); the modal
        // re-checks against each picked recipient (KingdomAjax monarchyonlyeligible).
        $this->data['CanMonarchyOnlyRec']  = $uid > 0 && $this->Player->monarchy_only_eligible_in_kingdom($uid, (int)$kingdom_id);
        $this->data['CourtList']           = [];
        $this->data['CourtUpcomingEvents'] = [];
        if ($this->data['CanManageCourt']) {
            $this->data['CourtList']           = $this->Court->get_court_list((int)$kingdom_id, 0);
            $this->data['CourtUpcomingEvents'] = $this->Court->get_upcoming_events((int)$kingdom_id);
        }

        // Regalia coordinators panel (Admin modal). Never inside a read snapshot:
        // the Regalia domain's access checks may write.
        $this->load_model('Regalia');
        $regalia = $this->regaliaPanel($uid, (int)$kingdom_id);
        $this->data['CanManageRegalia']    = $regalia['CanManage'];
        $this->data['RegaliaCoordinators'] = $regalia['Coordinators'];
        $this->data['CanRegaliaDesk']      = $this->regaliaDeskEntry($uid, (int)$kingdom_id);

        $this->data['PronounList']          = $this->Pronoun->fetch_pronoun_list();
        $this->data['PronounOptionsCreate'] = $this->Pronoun->fetch_pronoun_option_list(null);
        $this->data['IcsUrl'] = self::ics_feed_url((int)$kingdom_id);
    }

    /** Show the Regalia Desk link? A failed regalia read hides it. */
    private function regaliaDeskEntry(int $uid, int $kingdomId): bool
    {
        try {
            return $uid > 0 && $this->Regalia->desk_can_open($uid, 'kingdom', $kingdomId);
        } catch (Throwable $e) {
            error_log('Kingdom profile: regalia desk check failed (' . get_class($e) . ')');
            return false;
        }
    }

    /**
     * The regalia coordinator panel: shown, with the coordinators' personas,
     * only to someone who may appoint and remove them for this kingdom. A
     * failed regalia read hides the panel; it never breaks the kingdom page.
     *
     * @return array{CanManage: bool, Coordinators: list<array<string, mixed>>}
     */
    private function regaliaPanel(int $uid, int $kingdomId): array
    {
        $hidden = ['CanManage' => false, 'Coordinators' => []];
        if ($uid <= 0) {
            return $hidden;
        }
        try {
            $coordinators = $this->Regalia->coordinators($uid, $kingdomId);

            return $coordinators === null ? $hidden : ['CanManage' => true, 'Coordinators' => $coordinators];
        } catch (Throwable $e) {
            error_log('Kingdom profile: regalia coordinator panel failed (' . get_class($e) . ')');

            return $hidden;
        }
    }

    // ------------------------------------------------------------------ ICS Feed

    /**
     * Canonical public URL for a kingdom's calendar subscription feed.
     *
     * Served from a clean path (/ics/kingdom/{id}.ics) rather than the ?Route=
     * front controller so the CDN/WAF can exempt automated calendar fetchers
     * from the browser challenge with a simple URI-path match. Requires the
     * matching rewrite in nginx.ork3.config; the ?Route= form still works for
     * anyone already subscribed to it.
     */
    private static function ics_feed_url(int $kingdom_id): string
    {
        // HTTP_UI_REMOTE ends in 'orkui/'; the feed is served from the site root.
        return preg_replace('#orkui/$#', '', HTTP_UI_REMOTE) . 'ics/kingdom/' . $kingdom_id . '.ics';
    }

    public function ics($kingdom_id = null)
    {
        $kingdom_id = preg_replace('/[^0-9]/', '', $kingdom_id);
        $kid = (int)$kingdom_id;
        $knName = $this->Kingdom->get_kingdom_name($kid);
        if (empty($knName)) {
            $knName = 'Kingdom';
        }
        $this->load_model('KingdomProfile');
        $icsBody = $this->KingdomProfile->export_ics($kid, $knName);
        $safeName = preg_replace('/[^a-z0-9]/i', '-', $knName);
        header('Content-Type: text/calendar; charset=utf-8');
        // inline, not attachment: this URL is subscribed to, not downloaded.
        header('Content-Disposition: inline; filename="' . $safeName . '-events.ics"');
        header('Cache-Control: no-cache, must-revalidate');
        echo $icsBody;
        exit();
    }

}

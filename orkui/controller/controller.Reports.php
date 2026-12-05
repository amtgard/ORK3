<?php

class Controller_Reports extends Controller
{
    public function __construct($call = null, $method = null)
    {
        parent::__construct($call, $method);
        // Reports reachable without logging in. 'courts' and 'court' were here and
        // were not meant to be (2026-10-13, Ken): a court report names every
        // recipient of every honour at a court, which is members' business, and
        // leaving it open also let crawlers walk it.
        $public_reports = [
            'roster',
            'kingdom_officer_directory',
            'knights_and_masters',
            'knights_list',
            'masters_list',
            'attendance',
            'event_attendance',
            'suspended',
            // Checks login itself and answers JSON status:5 (a redirect would break fetch()).
            'population_explorer_json',
            // Download: answers plain-text 401/403 itself (a redirect would be a poor download).
            'population_explorer_export',
            // Same reason as population_explorer_json: fetch() cannot follow a redirect
            // to a login page and still parse JSON, so this answers status:5 itself.
            // The PAGE (award_explorer) is NOT listed, so it redirects to Login like
            // every other gated report -- which is the whole point of gating it.
            'award_explorer_json',
            // Same fetch() reason: answers status:5 itself when logged out.
            'ladder_new_players',
        ];
        if (!isset($this->session->user_id) && !in_array($this->method, $public_reports)) {
            header('Location: ' . UIR . 'Login');
            exit;
        }
        $back_url = UIR . 'Reports';
        if (isset($this->session->park_id) && valid_id($this->session->park_id)) {
            $back_url = UIR . 'Park/profile/' . (int)$this->session->park_id . '&tab=reports';
        } elseif (isset($this->session->kingdom_id) && valid_id($this->session->kingdom_id)) {
            $back_url = UIR . 'Kingdom/profile/' . (int)$this->session->kingdom_id . '&tab=reports';
        }
        $this->data['menu']['reports'] = array( 'url' => $back_url, 'display' => 'Reports' );
        $this->data[ 'no_index' ] = true;
        header('X-Robots-Tag: noindex, nofollow');
    }

    public function index($action = null)
    {
        if (valid_id($this->session->park_id)) {
            header('Location: ' . UIR . 'Park/profile/' . (int)$this->session->park_id . '&tab=reports');
            exit;
        } elseif (valid_id($this->session->kingdom_id)) {
            header('Location: ' . UIR . 'Kingdom/profile/' . (int)$this->session->kingdom_id . '&tab=reports');
            exit;
        } else {
            header('Location: ' . UIR);
            exit;
        }
        exit;
    }

    public function parkheraldry($kingdom_id = null)
    {
        $this->template = 'Reports_heraldry.tpl';
        $this->data['Blank'] = HERALDRY_PARK_DEFAULT;
        $this->data['HeraldryType'] = 'Park';
        $this->data['Heraldry'] = $this->Reports->get_heraldry_report(array(
                                        'Type' => 'Park',
                                        'KingdomId' => $kingdom_id
                                    ));
        $this->data['page_title'] = "Park Heraldry";
    }

    public function orkremental($action = null)
    {
        $this->template = 'Reports_orkremental.tpl';
        $this->data['page_title'] = "ORKremental";
    }

    public function kingdomheraldry($request = null)
    {
        $this->template = 'Reports_heraldry.tpl';
        $this->data['Blank'] = HERALDRY_KINGDOM_DEFAULT;
        $this->data['HeraldryType'] = 'Kingdom';
        $this->data['Heraldry'] = $this->Reports->get_heraldry_report(array(
                                        'Type' => 'Kingdom'
                                    ));
        $this->data['page_title'] = "Kingdom Heraldry";
    }

    public function playerheraldry($kingdom_id = null)
    {
        $_uid = isset($this->session->user_id) ? (int)$this->session->user_id : 0;
        $_isOrkAdmin = $_uid > 0 && $this->Authorization->has_authority($_uid, AUTH_ADMIN, 0, AUTH_ADMIN);
        if (!$_isOrkAdmin && !valid_id($kingdom_id) && !valid_id($this->request->ParkId)) {
            header('Location: ' . UIR);
            exit;
        }
        $this->template = 'Reports_heraldry.tpl';
        $this->data['Blank'] = HERALDRY_PLAYER_DEFAULT;
        $this->data['HeraldryType'] = 'Mundane';
        $this->data['Heraldry'] = $this->Reports->get_heraldry_report(array(
                                        'Type' => 'Mundane',
                                        'KingdomId' => $kingdom_id,
                                        'ParkId' => $this->request->ParkId
                                    ));
        $this->data['page_title'] = "Player Heraldry";
    }

    public function unitheraldry($request = null)
    {
        $this->template = 'Reports_heraldry.tpl';
        $this->data['Blank'] = HERALDRY_UNIT_DEFAULT;
        $this->data['HeraldryType'] = 'Unit';
        $this->data['Heraldry'] = $this->Reports->get_heraldry_report(array(
                                        'Type' => 'Unit'
                                    ));
        $this->data['page_title'] = "Unit Heraldry";
    }

    public function eventheraldry($kingdom_id = null)
    {
        $_uid = isset($this->session->user_id) ? (int)$this->session->user_id : 0;
        $_isOrkAdmin = $_uid > 0 && $this->Authorization->has_authority($_uid, AUTH_ADMIN, 0, AUTH_ADMIN);
        if (!$_isOrkAdmin && !valid_id($kingdom_id)) {
            header('Location: ' . UIR);
            exit;
        }
        $this->template = 'Reports_heraldry.tpl';
        $this->data['Blank'] = HERALDRY_EVENT_DEFAULT;
        $this->data['HeraldryType'] = 'Event';
        $this->data['Heraldry'] = $this->Reports->get_heraldry_report(array(
                                        'Type' => 'Event',
                                        'KingdomId' => $kingdom_id
                                    ));
        $this->data['page_title'] = "Event Heraldry";
    }

    public function guilds($param = null)
    {
        $_uid = isset($this->session->user_id) ? (int)$this->session->user_id : 0;
        $_isOrkAdmin = $_uid > 0 && $this->Authorization->has_authority($_uid, AUTH_ADMIN, 0, AUTH_ADMIN);
        if (!$_isOrkAdmin && (!isset($this->request->KingdomId) && !isset($this->request->ParkId))) {
            header('Location: ' . UIR);
            exit;
        }
        if (isset($this->request->KingdomId)) {
            $type = 'Kingdom';
            $id = $this->request->KingdomId;
        }
        if (isset($this->request->ParkId)) {
            $type = 'Park';
            $id = $this->request->ParkId;
        }
        $this->data['Guilds'] = $this->Reports->guilds(array('KingdomId' => 'Kingdom' == $type ? $id : 0, 'ParkId' => 'Park' == $type ? $id : 0, 'ReportFromDate' => date('Y-m-d'), 'PerMonths' => 1, 'Periods' => 6, 'MinimumAttendanceRequirement' => 1));
    }

    public function player_awards($params = null)
    {
        $this->data[ 'page_title' ] = "All Awards";
        if (isset($this->request->KingdomId)) {
            $type = 'Kingdom';
            $id = $this->request->KingdomId;
            $this->data[ 'page_title' ] = "Kingdom Awards";
        }
        if (isset($this->request->ParkId)) {
            $type = 'Park';
            $id = $this->request->ParkId;
            $this->data[ 'page_title' ] = "Park Awards";
        }
        if (isset($this->request->Ladder)) {
            $ladder = (int)$this->request->Ladder;
        }
        $global = empty($type);
        $uid = isset($this->session->user_id) ? (int)$this->session->user_id : 0;
        $isOrkAdmin = $uid && $this->Authorization->has_authority($uid, AUTH_ADMIN, 0, AUTH_ADMIN);
        if ($global && !$isOrkAdmin && (!isset($ladder) || $ladder < 7)) {
            $ladder = 7;
        }
        $this->data['LadderMinimum'] = $ladder ?? null;
        $this->data['IsOrkAdmin'] = $isOrkAdmin;
        $this->template = 'Reports_playerawards.tpl';
        $this->data['Awards'] = $this->Reports->kingdom_awards(array('KingdomId' => 'Kingdom' == $type ? $id : 0, 'ParkId' => 'Park' == $type ? $id : 0, 'IncludeKnights' => 1, 'IncludeMasters' => 1, 'IncludeLadder' => 1, 'LadderMinimum' => $ladder));
    }

    // Resolve the Kingdom/Park scope + date window shared by the full report and its
    // lazy per-tab section loads. Enforces the same admin-only rule for an unscoped
    // report and returns [type, id, scope-array, dateFrom, dateTo, isAllTime].
    private function _tournament_report_scope()
    {
        $type = '';
        $id = 0;
        if (isset($this->request->KingdomId)) {
            $type = 'Kingdom';
            $id = (int)$this->request->KingdomId;
        }
        if (isset($this->request->ParkId)) {
            $type = 'Park';
            $id = (int)$this->request->ParkId;
        }

        // Require a Kingdom or Park scope: an unscoped/AllTime report fans placement
        // resolution across every bracket in the program and is admin-only.
        $_uid = isset($this->session->user_id) ? (int)$this->session->user_id : 0;
        $_isOrkAdmin = $_uid > 0 && Ork3::$Lib->authorization->HasAuthority($_uid, AUTH_ADMIN, 0, AUTH_ADMIN);
        if ($type === '' && !$_isOrkAdmin) {
            header('Location: ' . UIR);
            exit;
        }

        $dateFrom = isset($this->request->DateFrom) ? preg_replace('/[^0-9-]/', '', $this->request->DateFrom) : '';
        $dateTo   = isset($this->request->DateTo) ? preg_replace('/[^0-9-]/', '', $this->request->DateTo) : '';
        // Default to the last six months on a fresh load, open-ended so upcoming
        // tournaments are included. An explicit AllTime flag (set by the "All time"
        // link) opts out so the full history can be shown.
        $isAllTime = isset($this->request->AllTime);
        if (!$isAllTime && $dateFrom === '' && $dateTo === '') {
            $dateFrom = date('Y-m-d', strtotime('-6 months'));
        }

        $scope = [
            'KingdomId' => $type === 'Kingdom' ? $id : 0,
            'ParkId'    => $type === 'Park' ? $id : 0,
            'DateFrom'  => $dateFrom,
            'DateTo'    => $dateTo,
        ];
        return [$type, $id, $scope, $dateFrom, $dateTo, $isAllTime];
    }

    public function tournaments($params = null)
    {
        $this->data['page_title'] = "Tournament Report";
        [$type, $id, $scope, $dateFrom, $dateTo, $isAllTime] = $this->_tournament_report_scope();
        if ($type === 'Kingdom') {
            $this->data['page_title'] = "Kingdom Tournament Report";
        } elseif ($type === 'Park') {
            $this->data['page_title'] = "Park Tournament Report";
        }

        $this->data['ScopeType']    = strtolower($type);
        $this->data['ScopeId']      = $id;
        // Scope chip (name + profile link) for the rp- report header.
        $scopeName = '';
        $scopeIcon = 'fa-globe';
        $scopeLink = '';
        if ($type === 'Kingdom') {
            $this->load_model('Kingdom');
            $scopeName = $this->Kingdom->get_kingdom_name($id);
            $scopeIcon = 'fa-flag';
            $scopeLink = UIR . 'Kingdom/profile/' . $id;
        } elseif ($type === 'Park') {
            $this->load_model('Park');
            $scopeName = $this->Park->get_park_name($id);
            $scopeIcon = 'fa-tree';
            $scopeLink = UIR . 'Park/profile/' . $id;
        }
        $this->data['ScopeName'] = $scopeName;
        $this->data['ScopeIcon'] = $scopeIcon;
        $this->data['ScopeLink'] = $scopeLink;
        $this->data['DateFrom']  = $dateFrom;
        $this->data['DateTo']    = $dateTo;
        $this->data['IsAllTime'] = $isAllTime;
        // Only the Overview tab renders on first paint. The Tournaments / Fighters /
        // Awards / Parks / Team-Champions bodies load lazily via tournament_section()
        // on first activation, so their (heavier) queries are deferred until requested.
        $this->data['ProgramStats'] = $this->Reports->tournament_program_stats($scope);
        // Team-Champions tab visibility is part of first paint, so probe once here; the
        // result is GhettoCache-memoized, so the lazy body fetch reuses it (no recompute).
        $this->data['HasTeamChampions'] = !empty($this->Reports->team_champions($scope)['Detail'] ?? []);
        $this->template = 'Reports_tournaments.tpl';
    }

    // Renders ONE tab body of the tournament report for lazy client-side loading. Reuses
    // the exact TournamentReport methods + partial as the full page so output is identical.
    public function tournament_section($params = null)
    {
        [$type, $id, $scope, $dateFrom, $dateTo, $isAllTime] = $this->_tournament_report_scope();
        $section = isset($this->request->Section) ? preg_replace('/[^a-z]/', '', strtolower($this->request->Section)) : '';

        $this->data['ScopeType'] = strtolower($type);
        $this->data['ScopeId']   = $id;
        $this->data['DateFrom']  = $dateFrom;
        $this->data['DateTo']    = $dateTo;

        switch ($section) {
            case 'overview':
                $this->data['ProgramStats'] = $this->Reports->tournament_program_stats($scope);
                break;
            case 'tournaments':
                $this->data['TournamentList'] = $this->Reports->tournament_list($scope);
                break;
            case 'fighters':
                $this->data['Leaderboard'] = $this->Reports->tournament_fighter_leaderboard($scope);
                break;
            case 'awards':
                // Reuse the leaderboard rather than letting the candidates method recompute it.
                $board = $this->Reports->tournament_fighter_leaderboard($scope);
                $this->data['AwardCandidates'] = $this->Reports->tournament_award_candidates($scope, $board);
                break;
            case 'parks':
                $this->data['ParkComparison'] = $type === 'Kingdom'
                    ? $this->Reports->tournament_park_comparison(['KingdomId' => $id, 'DateFrom' => $dateFrom, 'DateTo' => $dateTo])
                    : ['Parks' => []];
                break;
            case 'teams':
                $this->data['TeamChampions'] = $this->Reports->team_champions($scope)['Detail'] ?? [];
                break;
            default:
                header('HTTP/1.1 400 Bad Request');
                exit;
        }

        $this->data['Section'] = $section;
        $partial = DIR_TEMPLATE . $this->settings->theme . '/Reports_tournaments_section.tpl';
        ob_start();
        extract($this->data);
        include $partial;
        echo ob_get_clean();
        exit;
    }

    public function custom_awards($params = null)
    {
        $this->data['page_title'] = "Custom Awards";
        if (isset($this->request->KingdomId)) {
            $type = 'Kingdom';
            $id = $this->request->KingdomId;
            $this->data['page_title'] = "Kingdom Custom Awards";
        }
        if (isset($this->request->ParkId)) {
            $type = 'Park';
            $id = $this->request->ParkId;
            $this->data['page_title'] = "Park Custom Awards";
        }
        $this->template = 'Reports_customawards.tpl';
        $this->data['Awards']      = $this->Reports->custom_awards(array('KingdomId' => 'Kingdom' == $type ? $id : 0, 'ParkId' => 'Park' == $type ? $id : 0));
        $this->data['report_type'] = $type ?? null;
        $this->data['report_id']   = $id   ?? null;
        $this->data['scope_name']  = $this->_resolve_scope_name($type ?? null, $id ?? null);
    }

    public function player_award_recommendations($params = null)
    {
        $_uid = isset($this->session->user_id) ? (int)$this->session->user_id : 0;
        if (isset($this->request->KingdomId)) {
            $type = 'Kingdom';
            $id = $this->request->KingdomId;
        }
        if (isset($this->request->ParkId)) {
            $type = 'Park';
            $id = $this->request->ParkId;
        }
        $_scopeKingdomId = ($type ?? '') === 'Park'
            ? $this->Reports->get_park_kingdom_id((int)($id ?? 0))
            : (int)($id ?? 0);
        $_knConfigs  = Common::get_configs($_scopeKingdomId, CFG_KINGDOM);
        $_recsPublic = isset($_knConfigs['AwardRecsPublic'])
            ? (bool)(int)$_knConfigs['AwardRecsPublic']['Value']
            : true;
        $_isOrkAdmin    = $_uid > 0 && $this->Authorization->has_authority($_uid, AUTH_ADMIN, 0, AUTH_ADMIN);
        $_isKingdomUser = $_uid > 0 && $_scopeKingdomId > 0
            && $this->Authorization->has_authority($_uid, AUTH_KINGDOM, $_scopeKingdomId, AUTH_CREATE);
        $_canAccess = $_isOrkAdmin || $_isKingdomUser || ($_recsPublic && $_uid > 0);
        if (!$_canAccess) {
            header('Location: ' . UIR);
            exit;
        }
        if (isset($this->request->Ladder)) {
            $ladder = $this->request->Ladder;
        }
        $this->template = 'Reports_playerawardrecommendations.tpl';
        $this->data['AwardRecommendations'] = $this->Reports->recommended_awards(array('KingdomId' => 'Kingdom' == $type ? $id : 0, 'ParkId' => 'Park' == $type ? $id : 0, 'IncludeKnights' => 1, 'IncludeMasters' => 1, 'IncludeLadder' => 1, 'LadderMinimum' => $ladder, 'Token' => $this->session->token));
        $this->data['ScopeType'] = ($type === 'Park') ? 'park' : (($type === 'Kingdom') ? 'kingdom' : '');
        $this->data['CanDeleteRecommendation'] = $this->award_rec_can_delete($_uid);
        $this->data[ 'page_title' ] = "Award Recommendations";
    }

    public function class_masters($params = null)
    {
        $this->data[ 'page_title' ] = "Kingdom Wide Class Masters/Paragons";
        if (isset($this->request->KingdomId) && valid_id($this->request->KingdomId)) {
            $type = 'Kingdom';
            $id = $this->request->KingdomId;
            $this->data[ 'page_title' ] = "Kingdom Class Masters/Paragons";
        }
        if (isset($this->request->ParkId)) {
            $type = 'Park';
            $id = $this->request->ParkId;
            $this->data[ 'page_title' ] = "Park Class Masters/Paragons";
        }
        $this->template = 'Reports_classmasters.tpl';
        $this->data['Awards'] = $this->Reports->class_masters(array('KingdomId' => 'Kingdom' == $type ? $id : 0, 'ParkId' => 'Park' == $type ? $id : 0));
        $this->data['report_type'] = $type ?? null;
        $this->data['report_id']   = $id   ?? null;
        $this->data['scope_name']  = $this->_resolve_scope_name($type ?? null, $id ?? null);
        if (($type ?? null) === 'Park') {
            $this->data['menu']['reports']['url'] = UIR . 'Park/profile/' . (int)$id . '&tab=reports';
        } elseif (($type ?? null) === 'Kingdom') {
            $this->data['menu']['reports']['url'] = UIR . 'Kingdom/profile/' . (int)$id . '&tab=reports';
        }
    }

    public function courts($params = null)
    {
        $kingdom_id = isset($this->request->KingdomId) ? (int)$this->request->KingdomId : 0;
        $park_id    = isset($this->request->ParkId) ? (int)$this->request->ParkId : 0;

        $from  = (isset($this->request->From)  && preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->request->From))
            ? $this->request->From : date('Y-m-d', strtotime('-6 months'));
        $until = (isset($this->request->Until) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->request->Until))
            ? $this->request->Until : date('Y-m-d');

        if (!valid_id($kingdom_id) && !valid_id($park_id)) {
            header('Location: ' . UIR);
            exit;
        }

        $this->load_model('Court');
        $scope         = $this->Court->get_court_report_scope($kingdom_id, $park_id);
        $location_name = $scope['Name'];
        $kingdom_id    = $scope['KingdomId'];

        $this->template = 'Reports_courts.tpl';
        $this->data['Courts']       = $this->Court->get_court_report_list($kingdom_id, $park_id, $from, $until);
        $this->data['ScopeType']    = $park_id > 0 ? 'park' : 'kingdom';
        $this->data['KingdomId']    = $kingdom_id;
        $this->data['ParkId']       = $park_id;
        $this->data['From']         = $from;
        $this->data['Until']        = $until;
        $this->data['LocationName'] = $location_name;
        $this->data['page_title']   = 'Court Report';

        if ($park_id > 0) {
            $this->data['menu']['reports']['url'] = UIR . 'Park/profile/' . (int)$park_id . '&tab=reports';
        } else {
            $this->data['menu']['reports']['url'] = UIR . 'Kingdom/profile/' . (int)$kingdom_id . '&tab=reports';
        }
    }

    public function court($params = null)
    {
        $court_id = isset($this->request->CourtId) ? (int)$this->request->CourtId : 0;
        if (!valid_id($court_id)) {
            header('Location: ' . UIR);
            exit;
        }

        $this->load_model('Court');
        $report = $this->Court->get_court_report_detail($court_id);
        if (!$report) {
            header('Location: ' . UIR);
            exit;
        }

        $kingdom_id = isset($this->request->KingdomId) ? (int)$this->request->KingdomId : 0;
        $park_id    = isset($this->request->ParkId) ? (int)$this->request->ParkId : 0;
        $from       = (isset($this->request->From)  && preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->request->From)) ? $this->request->From : '';
        $until      = (isset($this->request->Until) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->request->Until)) ? $this->request->Until : '';
        if (!$kingdom_id && !$park_id) {
            $kingdom_id = $report['Court']['KingdomId'];
            $park_id = $report['Court']['ParkId'];
        }
        if (!valid_id($kingdom_id) && !valid_id($park_id)) {
            header('Location: ' . UIR);
            exit;
        }

        $back = UIR . 'Reports/courts&' . ($park_id > 0 ? 'ParkId=' . $park_id : 'KingdomId=' . $kingdom_id);
        if ($park_id > 0 && $kingdom_id) {
            $back .= '&KingdomId=' . $kingdom_id;
        }
        if ($from) {
            $back .= '&From='  . $from;
        }
        if ($until) {
            $back .= '&Until=' . $until;
        }

        $this->template = 'Reports_court.tpl';
        $this->data['Court']      = $report['Court'];
        $this->data['Awards']     = $report['Awards'];
        $this->data['BackUrl']    = $back;
        $this->data['page_title'] = 'Court Report — ' . $report['Court']['Name'];
        $this->data['menu']['reports']['url'] = $back;
    }

    public function _kam($params, $template, $knights, $masters)
    {
        if (isset($this->request->KingdomId)) {
            $type = 'Kingdom';
            $id = $this->request->KingdomId;
        }
        if (isset($this->request->ParkId)) {
            $type = 'Park';
            $id = $this->request->ParkId;
        }
        $this->template = $template;
        $this->data['Awards'] = $this->Reports->kingdom_awards(array('KingdomId' => 'Kingdom' == $type ? $id : 0, 'ParkId' => 'Park' == $type ? $id : 0, 'IncludeKnights' => $knights, 'IncludeMasters' => $masters));
    }

    public function masters_list($params = null)
    {
        $this->_kam($params, 'Reports_kam.tpl', 0, 1);
        $this->data[ 'page_title' ] = "Masters List";
    }

    public function knights_list($params = null)
    {
        $this->_kam($params, 'Reports_kam.tpl', 1, 0);
        $this->data[ 'page_title' ] = "Knights List";
    }

    public function knights_and_masters($params = null)
    {
        $this->_kam($params, 'Reports_kam.tpl', 1, 1);
        $this->data[ 'page_title' ] = "Knights & Masters List";
    }

    public function attendance($params)
    {
        $params = explode('/', $params);
        $type = 'Park';
        $id = 1;
        $period = 'Week';
        $num_periods = 1;
        $from_date = null;
        if (count($params) > 0) {
            $type = $params[0];
        }
        if (count($params) > 1) {
            $id = $params[1];
        }
        if (count($params) > 2) {
            $period = $params[2];
        }
        if (count($params) > 3) {
            $num_periods = $params[3];
        }
        if (count($params) > 4 && preg_match('/^\d{4}-\d{2}-\d{2}$/', $params[4])) {
            $from_date = $params[4];
        }
        // Heavy = reads a kingdom's (or the whole game's) entire sign-in history.
        // A park's or an event's history is small; those stay as they were.
        $whole_game = !in_array($type, ['Kingdom', 'Principality', 'Park', 'Event'], true);
        $heavy = $whole_game || ($period === 'All' && !in_array($type, ['Park', 'Event'], true));
        $route = 'Reports/attendance/' . implode('/', array_map('rawurlencode', $params));
        $back = (isset($this->data['menu']['reports']['url'])) ? $this->data['menu']['reports']['url'] : UIR . 'Reports';
        $heavy_key = null;
        if ($heavy) {
            // The link to these is only shown to signed-in players; the address
            // itself was open to anyone, crawlers included.
            if (!isset($this->session->user_id)) {
                header('Location: ' . UIR . 'Login/login&return=' . rawurlencode($route));
                exit;
            }
            // Let this player's other tabs keep working while the report builds:
            // PHP runs one request per session at a time until the session is released.
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            $heavy_key = implode('|', [$type, $id, $period, $num_periods, $from_date ?? '']);
            $built = $this->Reports->heavy_report_cached($heavy_key);
            if (!is_array($built) && !$this->Reports->heavy_report_begin($heavy_key)) {
                // Someone (often the same player, clicking twice) is already
                // building this exact report. Do not start a second copy.
                $this->_attendance_notice('building', $route, $back);
                return;
            }
        }
        if (!isset($built) || !is_array($built)) {
            $built = [
                'attendance_summary' => $this->Reports->get_attendance_summary($type, $id, $period, $num_periods, $from_date),
                'attendance_periodical' => $this->Reports->get_periodical_summary($type, $id, $period, $num_periods, 'week', $from_date),
                'distinct_stats' => $this->Reports->get_distinct_player_stats($type, $id, $period, $num_periods, $from_date),
                'monthly_chart_data' => $this->Reports->get_monthly_chart_data($type, $id, $period, $num_periods, $from_date),
            ];
            $timed_out = $this->Reports->attendance_timed_out();
            if ($heavy_key !== null) {
                $this->Reports->heavy_report_finish($heavy_key, $timed_out ? null : $built);
            }
            if ($timed_out) {
                $this->_attendance_notice('timeout', $route, $back);
                return;
            }
        }
        $this->data['attendance_summary'] = $built['attendance_summary'];
        $this->data['attendance_periodical'] = $built['attendance_periodical'];
        $this->data['distinct_stats'] = $built['distinct_stats'];
        $this->data['monthly_chart_data'] = $built['monthly_chart_data'];
        $this->data['Type'] = $type;
        $this->data['AttendancePeriod'] = $period;
        $this->data['AttendanceNumPeriods'] = (int)$num_periods;
        $this->data['AttendanceFromDate'] = $from_date ?? date('Y-m-d');
        $this->data['AttendanceId'] = $id;
        if ($type === 'Park' || $type === 'Kingdom') {
            $this->data['AttendanceDates'] = $this->Reports->get_attendance_dates($type, $id);
        }
    }

    /**
     * Show a short notice in place of the attendance report: 'building' when
     * another request is already building the same report (the page retries by
     * itself), 'timeout' when the database ended the report for running too long.
     */
    private function _attendance_notice(string $kind, string $route, string $back): void
    {
        $this->template = 'Reports_attendance_notice.tpl';
        $this->data['NoticeKind'] = $kind;
        $this->data['NoticeRetryUrl'] = UIR . $route;
        $this->data['NoticeBackUrl'] = $back;
    }

    private function kingdom_config($type)
    {
        $this->load_model('Kingdom');
        switch ($type) {
            case 'Kingdom':
                $kingdom_config = $this->Kingdom->get_kingdom_details($this->request->id);
                break;
            case 'Park':
                $this->load_model('Park');
                $park_info = $this->Park->get_park_info($this->request->id);
                $kingdom_config = $this->Kingdom->get_kingdom_details($park_info['ParkInfo']['KingdomId']);
                break;
        }
        return $kingdom_config;
    }

    public function active($type = null)
    {
        $_uid = isset($this->session->user_id) ? (int)$this->session->user_id : 0;
        $_isOrkAdmin = $_uid > 0 && $this->Authorization->has_authority($_uid, AUTH_ADMIN, 0, AUTH_ADMIN);
        if (!$_isOrkAdmin && (!in_array($type, array('Kingdom', 'Park')) || !valid_id($this->request->id))) {
            header('Location: ' . UIR);
            exit;
        }
        $kingdom_config = $this->kingdom_config($type);
        $this->data['page_title'] = "Active Player Roster";
        $this->data['active_players'] = $this->Reports->active_players(
            $type,
            $this->request->id,
            null,
            null,
            $kingdom_config['KingdomConfiguration']['AttendanceWeeklyMinimum']['Value'],
            $kingdom_config['KingdomConfiguration']['AttendanceCreditMinimum']['Value'],
            false,
            null,
            $kingdom_config['KingdomConfiguration']['AttendanceDailyMinimum']['Value'],
            $kingdom_config['KingdomConfiguration']['MonthlyCreditMaximum']['Value']
        );
        $this->data['report_type'] = $type;
        $this->data['report_id']   = $this->request->id ?? null;
        $this->data['scope_name']  = $this->_resolve_scope_name($type, $this->request->id);
        $this->data['kingdom_att_weekly']  = $kingdom_config['KingdomConfiguration']['AttendanceWeeklyMinimum']['Value'] ?? null;
        $this->data['kingdom_att_daily']   = $kingdom_config['KingdomConfiguration']['AttendanceDailyMinimum']['Value']  ?? null;
        $this->data['kingdom_att_credits'] = $kingdom_config['KingdomConfiguration']['AttendanceCreditMinimum']['Value'] ?? null;
        $this->data['kingdom_monthly_max'] = $kingdom_config['KingdomConfiguration']['MonthlyCreditMaximum']['Value']    ?? null;
        if ($type === 'Park') {
            $this->data['menu']['reports']['url'] = UIR . 'Park/profile/' . (int)$this->request->id . '&tab=reports';
        } elseif ($type === 'Kingdom') {
            $this->data['menu']['reports']['url'] = UIR . 'Kingdom/profile/' . (int)$this->request->id . '&tab=reports';
        }
    }

    public function active_waivered_duespaid($type = null)
    {
        if (!$type || !valid_id($this->request->id)) {
            header('Location: ' . $this->data['menu']['reports']['url']);
            exit;
        }
        $this->_peerage_waivered_duespaid(null, $type);
        $this->data['page_title']     = "Active Waivered Dues Paid";
        $this->data['activewaivered'] = true;
    }

    public function active_duespaid($type = null)
    {
        if (!$type || !valid_id($this->request->id)) {
            header('Location: ' . $this->data['menu']['reports']['url']);
            exit;
        }
        $this->_peerage_waivered_duespaid(null, $type, true, null);
        $this->data['page_title'] = "Active Dues Paid";
    }

    public function knights($type = null)
    {
        $this->_peerage_waivered_duespaid('Knight', $type, true, null);
        $this->template = 'Reports_knights.tpl';
        $this->data['page_title'] = "Active Knights";
    }

    public function masters($type = null)
    {
        $_uid = isset($this->session->user_id) ? (int)$this->session->user_id : 0;
        $_isOrkAdmin = $_uid > 0 && $this->Authorization->has_authority($_uid, AUTH_ADMIN, 0, AUTH_ADMIN);
        if (!$_isOrkAdmin && (!in_array($type, array('Kingdom', 'Park')) || !valid_id($this->request->id))) {
            header('Location: ' . UIR);
            exit;
        }
        $this->_peerage_waivered_duespaid('Master', $type, true, null);
        $this->template = 'Reports_masters.tpl';
        $this->data['page_title'] = "Active Masters";
    }

    // Resolves the human-readable scope name from the request's type+id. The
    // alternative (deriving scope from the first result row) is wrong: the
    // Active Players SQL filters players by attendance kingdom but selects each
    // player's home kingdom for the name column, so the first row's KingdomName
    // can be anywhere.
    private function _resolve_scope_name($type, $id)
    {
        if (!valid_id($id)) {
            return '';
        }
        if ($type === 'Kingdom') {
            $this->load_model('Kingdom');
            return $this->Kingdom->get_kingdom_name((int)$id);
        }
        if ($type === 'Park') {
            $this->load_model('Park');
            return $this->Park->get_park_name((int)$id);
        }
        return '';
    }

    private function _peerage_waivered_duespaid($peerage, $type = null, $dues = true, $waivered = true)
    {
        $kingdom_config = $this->kingdom_config($type);
        $this->data['activewaivereduespaid'] = true;
        $this->template = 'Reports_active.tpl';
        $this->data['active_players'] = $this->Reports->active_players(
            $type,
            $this->request->id,
            null,
            null,
            $kingdom_config['KingdomConfiguration']['AttendanceWeeklyMinimum']['Value'],
            $kingdom_config['KingdomConfiguration']['AttendanceCreditMinimum']['Value'],
            $dues,
            $waivered,
            $kingdom_config['KingdomConfiguration']['AttendanceDailyMinimum']['Value'],
            $kingdom_config['KingdomConfiguration']['MonthlyCreditMaximum']['Value'],
            $peerage
        );
        $this->data['report_type'] = $type;
        $this->data['report_id']   = $this->request->id ?? null;
        $this->data['scope_name']  = $this->_resolve_scope_name($type, $this->request->id);
        $this->data['kingdom_att_weekly']  = $kingdom_config['KingdomConfiguration']['AttendanceWeeklyMinimum']['Value']  ?? null;
        $this->data['kingdom_att_daily']   = $kingdom_config['KingdomConfiguration']['AttendanceDailyMinimum']['Value']   ?? null;
        $this->data['kingdom_att_credits'] = $kingdom_config['KingdomConfiguration']['AttendanceCreditMinimum']['Value']  ?? null;
        $this->data['kingdom_monthly_max'] = $kingdom_config['KingdomConfiguration']['MonthlyCreditMaximum']['Value']     ?? null;
        if ($type === 'Park') {
            $this->data['menu']['reports']['url'] = UIR . 'Park/profile/' . (int)$this->request->id . '&tab=reports';
        } elseif ($type === 'Kingdom') {
            $this->data['menu']['reports']['url'] = UIR . 'Kingdom/profile/' . (int)$this->request->id . '&tab=reports';
        }
    }

    public function roster($type = null)
    {
        $_uid = isset($this->session->user_id) ? (int)$this->session->user_id : 0;
        $_isOrkAdmin = $_uid > 0 && $this->Authorization->has_authority($_uid, AUTH_ADMIN, 0, AUTH_ADMIN);
        if (!$_isOrkAdmin && (!in_array($type, array('Kingdom', 'Park')) || !valid_id($this->request->id))) {
            header('Location: ' . UIR);
            exit;
        }
        $this->data['roster'] = $this->Reports->player_roster($type, $this->request->id, null, 0, 0, 1);
        $this->data['page_title'] = "Player Roster";
        $this->data['CanViewMundane'] = $this->roster_can_view_mundane($type);
    }

    /**
     * Whether the viewer may see the Mundane (real name) column on the roster
     * family of reports: ORK admins, or anyone with edit authority over the
     * kingdom or park being reported on. Shared by roster(), waivered(),
     * unwaivered(), duespaid() and suspended(), which all render
     * Reports_roster.tpl.
     */
    private function roster_can_view_mundane($type): bool
    {
        $_uid = isset($this->session->user_id) ? (int)$this->session->user_id : 0;
        if ($_uid <= 0) {
            return false;
        }
        if ($this->Authorization->has_authority($_uid, AUTH_ADMIN, 0, AUTH_ADMIN)) {
            return true;
        }
        if (!in_array($type, array('Kingdom', 'Park'), true) || !valid_id($this->request->id)) {
            return false;
        }
        $_authType = $type === 'Kingdom' ? AUTH_KINGDOM : AUTH_PARK;
        return (bool) $this->Authorization->has_authority($_uid, $_authType, (int)$this->request->id, AUTH_EDIT);
    }

    public function reeve($type = null)
    {
        $this->template = 'Reports_reeve.tpl';
        if ($type == 'Kingdom') {
            $kingdom_id = valid_id($this->request->id) ? (int)$this->request->id : null;
            $park_id    = null;
        } elseif ($type == 'Park') {
            $kingdom_id = null;
            $park_id    = valid_id($this->request->id) ? (int)$this->request->id : null;
        } else {
            $kingdom_id = valid_id($this->request->KingdomId) ? (int)$this->request->KingdomId : null;
            $park_id    = valid_id($this->request->ParkId) ? (int)$this->request->ParkId : null;
        }
        $this->data['reeve_qualified'] = $this->Reports->reeve_qualified($kingdom_id, $park_id);
        $this->data['ScopeType']       = $park_id ? 'park' : ($kingdom_id ? 'kingdom' : '');
        $this->data['ScopeId']         = $park_id ?: $kingdom_id;
        $this->data['ScopeName']       = $this->_resolve_scope_name($park_id ? 'Park' : 'Kingdom', $park_id ?: $kingdom_id);
        $this->data['page_title']      = "Reeve Qualified";
    }

    public function corpora($type = null)
    {
        $this->template = 'Reports_corpora.tpl';
        if ($type == 'Kingdom') {
            $kingdom_id = valid_id($this->request->id) ? (int)$this->request->id : null;
            $park_id    = null;
        } elseif ($type == 'Park') {
            $kingdom_id = null;
            $park_id    = valid_id($this->request->id) ? (int)$this->request->id : null;
        } else {
            $kingdom_id = valid_id($this->request->KingdomId) ? (int)$this->request->KingdomId : null;
            $park_id    = valid_id($this->request->ParkId) ? (int)$this->request->ParkId : null;
        }
        $this->data['corpora_qualified'] = $this->Reports->corpora_qualified($kingdom_id, $park_id);
        $this->data['ScopeType']         = $park_id ? 'park' : ($kingdom_id ? 'kingdom' : '');
        $this->data['ScopeId']           = $park_id ?: $kingdom_id;
        $this->data['page_title']        = "Corpora Qualified";
    }

    public function reeve_test_results($type = null)
    {
        $this->_test_results($type, 'reeve', "Reeve's Test", 'fa-gavel', "Reeve's Test Results");
    }

    public function corpora_test_results($type = null)
    {
        $this->_test_results($type, 'corpora', 'Corpora Test', 'fa-book', 'Corpora Test Results');
    }

    private function _test_results($type, $test_type, $test_label, $test_icon, $page_title)
    {
        $this->template = 'Reports_test_results.tpl';
        $this->load_model('QualTest');
        $kingdom_id = ($type == 'Kingdom' && valid_id($this->request->id)) ? (int)$this->request->id : null;
        if (!$kingdom_id) {
            $this->data['Error'] = 'Invalid kingdom.';
            return;
        }
        $uid = isset($this->session->user_id) ? (int)$this->session->user_id : 0;
        if (!$uid || !$this->QualTest->can_manage($uid, $kingdom_id)) {
            $this->data['Error'] = 'You do not have permission to view this report.';
            $this->data['page_title'] = 'Access Denied';
            return;
        }
        $this->data['results']      = $this->QualTest->test_results($kingdom_id, $test_type);
        $this->data['stats']        = $this->QualTest->report_stats($kingdom_id, $test_type);
        $this->data['ScopeType']    = 'kingdom';
        $this->data['ScopeId']      = $kingdom_id;
        $this->data['TestType']     = $test_type;
        $this->data['test_label']   = $test_label;
        $this->data['test_icon']    = $test_icon;
        $this->data['KingdomName']  = $this->QualTest->kingdom_name($kingdom_id);
        $this->data['page_title']   = $page_title;
    }

    public function inactive($type = null)
    {
        $_uid = isset($this->session->user_id) ? (int)$this->session->user_id : 0;
        $_isOrkAdmin = $_uid > 0 && $this->Authorization->has_authority($_uid, AUTH_ADMIN, 0, AUTH_ADMIN);
        if (!$_isOrkAdmin && (!in_array($type, array('Kingdom', 'Park')) || !valid_id($this->request->id))) {
            header('Location: ' . UIR);
            exit;
        }
        $this->template = 'Reports_inactive.tpl';
        $this->data['roster']     = $this->Reports->player_roster($type, $this->request->id, null, 0, 0, 0);
        $this->data['ScopeType']  = ($type === 'Park') ? 'park' : (($type === 'Kingdom') ? 'kingdom' : '');
        $this->data['ScopeId']    = valid_id($this->request->id) ? (int)$this->request->id : null;
        $this->data['page_title'] = "Inactive Player Roster";
    }

    public function waivered($type = null)
    {
        $_uid = isset($this->session->user_id) ? (int)$this->session->user_id : 0;
        $_isOrkAdmin = $_uid > 0 && $this->Authorization->has_authority($_uid, AUTH_ADMIN, 0, AUTH_ADMIN);
        if (!$_isOrkAdmin && (!in_array($type, array('Kingdom', 'Park')) || !valid_id($this->request->id))) {
            header('Location: ' . UIR);
            exit;
        }
        $this->template = 'Reports_roster.tpl';
        $this->data['roster'] = $this->Reports->player_roster($type, $this->request->id, 1);
        $this->data['page_title'] = "Waivered Player Roster";
        $this->data['CanViewMundane'] = $this->roster_can_view_mundane($type);
    }

    public function unwaivered($type = null)
    {
        $_uid = isset($this->session->user_id) ? (int)$this->session->user_id : 0;
        $_isOrkAdmin = $_uid > 0 && $this->Authorization->has_authority($_uid, AUTH_ADMIN, 0, AUTH_ADMIN);
        if (!$_isOrkAdmin && (!in_array($type, array('Kingdom', 'Park')) || !valid_id($this->request->id))) {
            header('Location: ' . UIR);
            exit;
        }
        $this->template = 'Reports_roster.tpl';
        $this->data['roster'] = $this->Reports->player_roster($type, $this->request->id, 0);
        $this->data['page_title'] = "Unwaivered Player Roster";
        $this->data['CanViewMundane'] = $this->roster_can_view_mundane($type);
    }

    /* Old broken dues functionality */
    public function duespaid($type = null)
    {
        if (!in_array($type, array('Kingdom', 'Park')) || !valid_id($this->request->id)) {
            header('Location: ' . UIR);
            exit;
        }
        $this->template = 'Reports_roster.tpl';
        $this->data['show_duespaid'] = 1;
        $this->data['roster'] = $this->Reports->player_roster($type, $this->request->id, null, 1, 0, 2);
        $this->data['CanViewMundane'] = $this->roster_can_view_mundane($type);
    }

    /* New Cooler Dues functionality */
    public function dues($type = null)
    {
        if (!in_array($type, array('Kingdom', 'Park')) || !valid_id($this->request->id)) {
            header('Location: ' . UIR);
            exit;
        }
        // TODO: totally dupe and change up this template
        $this->template = 'Reports_dues.tpl';
        $this->data['roster'] = $this->Reports->dues_paid_list($type, $this->request->id);
        $this->data['page_title'] = "Dues Paid List";

    }

    public function suspended($type = null)
    {
        $this->template = 'Reports_roster.tpl';
        $this->data['show_suspension'] = 1;
        $this->data['roster']     = $this->Reports->player_roster($type, $this->request->id, null, null, null, 2, 1);
        $this->data['ScopeType']  = ($type === 'Park') ? 'park' : (($type === 'Kingdom') ? 'kingdom' : '');
        $this->data['ScopeId']    = valid_id($this->request->id) ? (int)$this->request->id : null;
        if ($type === 'Park' && valid_id($this->request->id)) {
            $this->load_model('Park');
            $this->data['ScopeName'] = $this->Park->get_park_name($this->request->id);
        } elseif ($type === 'Kingdom' && valid_id($this->request->id)) {
            $this->load_model('Kingdom');
            $this->data['ScopeName'] = $this->Kingdom->get_kingdom_name($this->request->id);
        }
        $this->data['page_title'] = "Suspended Player Roster";
        $this->data['CanViewMundane'] = $this->roster_can_view_mundane($type);
        $auth = $this->roster_suspension_remove_auth(
            $this->data['roster'],
            $this->data['ScopeType'],
            $this->data['ScopeId']
        );
        $this->data['RosterCanRemoveAny'] = $auth['canRemoveAny'];
        $this->data['RosterCanRemoveMap'] = $auth['canRemoveMap'];
    }

    public function voting_eligible($type = null)
    {
        $_uid = isset($this->session->user_id) ? (int)$this->session->user_id : 0;
        $_isOrkAdmin = $_uid > 0 && $this->Authorization->has_authority($_uid, AUTH_ADMIN, 0, AUTH_ADMIN);
        if (!$_isOrkAdmin && (!in_array($type, ['Kingdom', 'Park']) || !valid_id($this->request->id))) {
            header('Location: ' . UIR);
            exit;
        }

        $this->data['page_title']  = 'Voting Eligible Players';
        $this->data['report_type'] = $type;
        $this->data['report_id']   = $this->request->id ?? null;
        $this->template = 'Reports_voting_eligible.tpl';

        // Resolve kingdom_id for the supported-kingdoms gate
        $kingdom_config = $this->kingdom_config($type);
        $kingdom_id = (int)($kingdom_config['KingdomInfo']['KingdomId'] ?? 0);

        if (!in_array($kingdom_id, $this->Reports->supported_voting_kingdom_ids())) {
            $this->data['NotSupported'] = true;
            return;
        }

        $result = $this->Reports->get_voting_eligible($type, $this->request->id);
        $this->data['Players']               = $result['Players'] ?? [];
        $this->data['AttendanceRequired']    = $result['AttendanceRequired'];
        $this->data['MonthsWindow']          = $result['MonthsWindow'];
        $this->data['MinMembershipMonths']   = $result['MinMembershipMonths'] ?? 0;
        $this->data['ProvinceMode']        = $result['ProvinceMode']        ?? false;
        $this->data['AttendanceMode']      = $result['AttendanceMode']      ?? 'weeks';
        $this->data['WeekOffset']             = $result['WeekOffset']             ?? 0;
        $this->data['KingdomEventBonus']      = $result['KingdomEventBonus']      ?? false;
        $this->data['ActiveKnightThreshold']  = $result['ActiveKnightThreshold']  ?? 0;
        $this->data['ActiveMemberThreshold']  = $result['ActiveMemberThreshold']  ?? 0;
        $this->data['ExcludeOnline']          = $result['ExcludeOnline']          ?? false;
        $this->data['HomeParkOnly']           = $result['HomeParkOnly']           ?? false;
        $this->data['DaysWindow']             = $result['DaysWindow']             ?? 0;
        $this->data['MinAge']                 = $result['MinAge']                 ?? 0;
        $this->data['MinDistinctMonths']  = $result['MinDistinctMonths']  ?? 0;
        $this->data['DuesHomeParkOnly']   = $result['DuesHomeParkOnly']   ?? false;
        $this->data['OfficeCountsAsDues'] = $result['OfficeCountsAsDues'] ?? false;
        $this->data['RequireKingdomEvent'] = $result['RequireKingdomEvent'] ?? false;
        $this->data['StartDate']              = $result['StartDate']              ?? '';
        $this->data['DisplayStartDate']       = $result['DisplayStartDate']       ?? '';
        $this->data['AllKingdoms']            = $result['AllKingdoms']            ?? false;
        $this->data['MaxCreditsPerEvent']     = $result['MaxCreditsPerEvent']     ?? 0;
        $this->data['MaxOutsideKingdomCredits'] = $result['MaxOutsideKingdomCredits'] ?? 0;
        $this->data['MembershipMode']         = $result['MembershipMode']         ?? '';
        $this->data['ShowEventCount']         = $result['ShowEventCount']         ?? false;
        $this->data['ExcludeEvents']          = $result['ExcludeEvents']          ?? false;
        $this->data['WaiverAgeMonths']        = $result['WaiverAgeMonths']        ?? 0;

        if ($type === 'Park') {
            $this->data['menu']['reports']['url'] = UIR . 'Park/profile/' . (int)$this->request->id . '&tab=reports';
        } elseif ($type === 'Kingdom') {
            $this->data['menu']['reports']['url'] = UIR . 'Kingdom/profile/' . (int)$this->request->id . '&tab=reports';
        }
    }

    /**
     * Generate all expected period labels between two rounded dates.
     */
    private function _generatePeriodLabels($start, $end, $period)
    {
        $labels = array();
        $st = strtotime($start);
        $et = strtotime($end);
        if (!$st || !$et) {
            return $labels;
        }

        switch ($period) {
            case 'Weekly':
                // ISO weeks: start on Monday
                $cur = $st;
                while ($cur <= $et) {
                    $labels[] = date('Y', $cur) . '-W' . str_pad(date('W', $cur), 2, '0', STR_PAD_LEFT);
                    $cur = strtotime('+1 week', $cur);
                }
                break;
            case 'Monthly':
                $cur = $st;
                while ($cur <= $et) {
                    $labels[] = date('Y-m', $cur);
                    $cur = strtotime('+1 month', $cur);
                }
                break;
            case 'Quarterly':
                $cur = $st;
                while ($cur <= $et) {
                    $q = ceil(date('n', $cur) / 3);
                    $labels[] = date('Y', $cur) . '-Q' . $q;
                    $cur = strtotime('+3 months', $cur);
                }
                break;
            case 'Annually':
                $cur = $st;
                while ($cur <= $et) {
                    $labels[] = date('Y', $cur);
                    $cur = strtotime('+1 year', $cur);
                }
                break;
        }
        return $labels;
    }

    /**
     * Round a start date down to the beginning of its period.
     * Round an end date up to the end of its period.
     * Ensures full periods are always included in results.
     */
    private function _roundDateRange($start, $end, $period)
    {
        $st = strtotime($start);
        $et = strtotime($end);
        if (!$st || !$et) {
            return array($start, $end);
        }

        switch ($period) {
            case 'Weekly':
                // ISO week: Monday start. Round start down to Monday, end up to Sunday.
                $dow_start = date('N', $st); // 1=Mon, 7=Sun
                $st = strtotime('-' . ($dow_start - 1) . ' days', $st);
                $dow_end = date('N', $et);
                $et = strtotime('+' . (7 - $dow_end) . ' days', $et);
                break;
            case 'Monthly':
                $st = strtotime(date('Y-m-01', $st));
                $et = strtotime(date('Y-m-t', $et));
                break;
            case 'Quarterly':
                $q_start = ceil(date('n', $st) / 3);
                $q_start_month = ($q_start - 1) * 3 + 1;
                $st = strtotime(date('Y', $st) . '-' . str_pad($q_start_month, 2, '0', STR_PAD_LEFT) . '-01');
                $q_end = ceil(date('n', $et) / 3);
                $q_end_month = $q_end * 3;
                $et = strtotime(date('Y', $et) . '-' . str_pad($q_end_month, 2, '0', STR_PAD_LEFT) . '-01');
                $et = strtotime(date('Y-m-t', $et)); // last day of quarter-end month
                break;
            case 'Annually':
                $st = strtotime(date('Y', $st) . '-01-01');
                $et = strtotime(date('Y', $et) . '-12-31');
                break;
        }

        return array(date('Y-m-d', $st), date('Y-m-d', $et));
    }

    public function new_player_attendance($params = null)
    {
        if (empty($this->session->user_id)) {
            header('Location: ' . UIR . 'Login/login/Reports/new_player_attendance');
            exit;
        }
        $this->template = 'Reports_newplayerattendance.tpl';
        $this->data['page_title'] = "New Player Attendance";

        $kingdom_id = $this->session->kingdom_id;
        if (!valid_id($kingdom_id)) {
            $this->data['no_kingdom'] = true;
            return;
        }

        $this->data['kingdom_id'] = $kingdom_id;
        $parks = $this->Reports->get_kingdom_parks($kingdom_id);
        if (is_array($parks)) {
            usort($parks, function ($a, $b) {
                return strcasecmp($a['Name'], $b['Name']);
            });
        }
        $this->data['parks'] = $parks;

        // Only run report on form submission.
        if (!isset($this->request->RunReport)) {
            return;
        }

        $park_id         = intval($this->request->ParkId);
        $show_details    = !empty($this->request->ShowPlayerDetails);
        $start_date      = isset($this->request->StartDate) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->request->StartDate)
                            ? $this->request->StartDate : date('Y-m-d', strtotime('-3 months'));
        $end_date        = isset($this->request->EndDate) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->request->EndDate)
                            ? $this->request->EndDate : date('Y-m-d');

        // In-Person / Online / All; passed through unchanged, the domain normalizes it.
        $attendance_type = is_string($this->request->AttendanceType ?? null) ? $this->request->AttendanceType : 'all';

        $form = array(
            'KingdomId'         => $kingdom_id,
            'ParkId'            => $park_id,
            'StartDate'         => $start_date,
            'EndDate'           => $end_date,
            'ShowPlayerDetails' => $show_details ? 1 : 0,
            'AttendanceType'    => $attendance_type
        );
        $this->data['form'] = $form;

        $result = $this->Reports->new_player_attendance(array(
            'KingdomId'            => $kingdom_id,
            'ParkId'               => $park_id,
            'StartDate'            => $start_date,
            'EndDate'              => $end_date,
            'IncludePlayerDetails' => $show_details,
            'AttendanceType'       => $attendance_type
        ));

        if (is_array($result)) {
            $this->data['summary']        = $result['Summary'];
            $this->data['player_details'] = $result['PlayerDetails'];
        }
    }

    public function park_attendance_explorer($params = null)
    {
        if (empty($this->session->user_id)) {
            header('Location: ' . UIR . 'Login/login/Reports/park_attendance_explorer');
            exit;
        }
        $this->template = 'Reports_parkattendanceexplorer.tpl';
        $this->data['page_title'] = "Park Attendance Explorer";

        $kingdom_id = $this->session->kingdom_id;
        if (!valid_id($kingdom_id)) {
            $this->data['no_kingdom'] = true;
            return;
        }

        $this->data['kingdom_id'] = $kingdom_id;
        $parks = $this->Reports->get_kingdom_parks($kingdom_id);
        if (is_array($parks)) {
            usort($parks, function ($a, $b) {
                return strcasecmp($a['Name'], $b['Name']);
            });
        }
        $this->data['parks'] = $parks;

        // Only run report on form submission
        if (!isset($this->request->RunReport)) {
            return;
        }

        $park_id = intval($this->request->ParkId);
        $period = $this->request->Period;
        if (!in_array($period, array('Weekly', 'Monthly', 'Quarterly', 'Annually'))) {
            $period = 'Monthly';
        }

        // Round dates to encompass full periods
        list($rounded_start, $rounded_end) = $this->_roundDateRange(
            $this->request->StartDate,
            $this->request->EndDate,
            $period
        );

        $form = array(
            'KingdomId' => $kingdom_id,
            'StartDate' => $this->request->StartDate,
            'EndDate' => $this->request->EndDate,
            'Period' => $period,
            'MinimumSignIns' => intval($this->request->MinimumSignIns),
            'ParkId' => $park_id,
            'AvgByUniques' => isset($this->request->AvgByUniques) ? 1 : 0,
            'LocalPlayersOnly' => isset($this->request->LocalPlayersOnly) ? 1 : 0,
            'GridView' => isset($this->request->GridView) ? 1 : 0,
            // In-Person / Online / All; passed through unchanged, the domain normalizes it.
            'AttendanceType' => is_string($this->request->AttendanceType ?? null) ? $this->request->AttendanceType : 'all'
        );
        $this->data['form'] = $form;

        if ($park_id > 0) {
            // Single Park mode — player-by-period pivot table
            $result = $this->Reports->park_attendance_single_park(array(
                'KingdomId' => $kingdom_id,
                'ParkId' => $park_id,
                'StartDate' => $rounded_start,
                'EndDate' => $rounded_end,
                'Period' => $period,
                'MinimumSignIns' => $form['MinimumSignIns'],
                'LocalPlayersOnly' => $form['LocalPlayersOnly'],
                'AttendanceType' => $form['AttendanceType']
            ));
            $this->data['mode'] = 'single_park';

            if (is_array($result)) {
                $pivoted = array();
                // Pre-generate all expected period columns from the date range
                $all_periods = $this->_generatePeriodLabels($rounded_start, $rounded_end, $period);
                foreach ($result as $row) {
                    if (empty($row['PeriodLabel']) || empty($row['Persona'])) {
                        continue;
                    }
                    $mid = $row['MundaneId'];
                    if (!isset($pivoted[$mid])) {
                        $pivoted[$mid] = array(
                            'MundaneId' => $row['MundaneId'],
                            'Persona' => $row['Persona'],
                            'Waivered' => $row['Waivered'],
                            'DuesPaid' => $row['DuesPaid'],
                            'Periods' => array(),
                            'Total' => 0
                        );
                    }
                    $pivoted[$mid]['Periods'][$row['PeriodLabel']] = $row['SignInCount'];
                    $pivoted[$mid]['Total'] += $row['SignInCount'];
                }
                $this->data['all_periods'] = $all_periods;
                // Sort players by persona
                usort($pivoted, function ($a, $b) {
                    return strcasecmp($a['Persona'], $b['Persona']);
                });
                $this->data['players'] = $pivoted;
            }
        } else {
            // All Parks mode — one row per park per period
            $result = $this->Reports->park_attendance_all_parks(array(
                'KingdomId' => $kingdom_id,
                'StartDate' => $rounded_start,
                'EndDate' => $rounded_end,
                'Period' => $period,
                'LocalPlayersOnly' => $form['LocalPlayersOnly'],
                'AttendanceType' => $form['AttendanceType']
            ));
            $this->data['mode'] = 'all_parks';
            // Full ordered period list so the grid shows empty periods (as 0) in order.
            $this->data['all_periods'] = $this->_generatePeriodLabels($rounded_start, $rounded_end, $period);

            if (is_array($result)) {
                $attendance = $result['Attendance'];
                $kingdom_summary = $result['Summary'];
                $this->data['attendance'] = $attendance;

                // Compute kingdom summary row; UniquePlayers/UniqueMembers come from the
                // server-side distinct query to avoid double-counting cross-park visitors.
                $summary = array(
                    'TotalSignins' => 0,
                    'UniquePlayers' => (int)($kingdom_summary['UniquePlayers'] ?? 0),
                    'UniqueMembers' => (int)($kingdom_summary['UniqueMembers'] ?? 0),
                    'Members2Plus' => 0,
                    'Members3Plus' => 0,
                    'Members4Plus' => 0,
                    'WeeksInPeriod' => 0,
                    'MonthsInPeriod' => 0,
                    'RowCount' => count($attendance)
                );
                foreach ($attendance as $row) {
                    $summary['TotalSignins'] += $row['TotalSignins'];
                    $summary['Members2Plus'] += $row['Members2Plus'];
                    $summary['Members3Plus'] += $row['Members3Plus'];
                    $summary['Members4Plus'] += $row['Members4Plus'];
                    if ($row['WeeksInPeriod'] > $summary['WeeksInPeriod']) {
                        $summary['WeeksInPeriod'] = $row['WeeksInPeriod'];
                    }
                    if ($row['MonthsInPeriod'] > $summary['MonthsInPeriod']) {
                        $summary['MonthsInPeriod'] = $row['MonthsInPeriod'];
                    }
                }
                $this->data['summary'] = $summary;
            }
        }
    }

    public function kingdom_officer_directory($params = null)
    {
        $kingdom_id = valid_id($this->request->KingdomId) ? (int)$this->request->KingdomId : null;
        $result     = $this->Reports->kingdom_officer_directory($kingdom_id);
        $this->template                    = 'Reports_kingdomofficerdirectory.tpl';
        $this->data['page_title']          = $kingdom_id ? 'Park Officer Directory' : 'Kingdom Officer Directory';
        $this->data['OfficerDirectory']    = $result['Rows'];
        $this->data['OfficerDirectoryMode'] = $result['Mode'];
        $this->data['OfficerDirectoryKingdomId'] = $kingdom_id;
        $this->data['OfficerDirectoryPrincipalities'] = $result['Principalities'] ?? [];
        $uid = isset($this->session->user_id) ? (int)$this->session->user_id : 0;
        $this->data['IsOrkAdmin'] = $uid && $this->Authorization->has_authority($uid, AUTH_ADMIN, 0, AUTH_ADMIN);
    }

    public function event_attendance($params = null)
    {
        $this->template = 'Reports_eventattendance.tpl';
        $this->data['page_title'] = 'Event Attendance Report';

        $parts = explode('/', $params ?? '');
        $type  = $parts[0] ?? null;
        $id    = isset($parts[1]) ? (int)$parts[1] : 0;

        if (!in_array($type, array('Kingdom', 'Park')) || !valid_id($id)) {
            header('Location: ' . UIR);
            exit;
        }

        $this->data['report_type'] = $type;
        $this->data['report_id']   = $id;

        unset($this->data['menu']['kingdom'], $this->data['menu']['park'], $this->data['menu']['reports']);
        if ($type === 'Park') {
            $this->load_model('Park');
            $scopeName = $this->Park->get_park_name($id) ?: 'Park';
            $this->data['menu']['park']    = array('url' => UIR . 'Park/profile/' . $id,                  'display' => $scopeName);
            $this->data['menu']['reports'] = array('url' => UIR . 'Park/profile/' . $id . '&tab=reports', 'display' => 'Reports');
            $this->data['page_title'] = 'Park Event Attendance';
        } else {
            $this->load_model('Kingdom');
            $scopeName = $this->Kingdom->get_kingdom_name($id) ?: 'Kingdom';
            $this->data['menu']['kingdom'] = array('url' => UIR . 'Kingdom/profile/' . $id,                  'display' => $scopeName);
            $this->data['menu']['reports'] = array('url' => UIR . 'Kingdom/profile/' . $id . '&tab=reports', 'display' => 'Reports');
            $this->data['page_title'] = 'Kingdom Event Attendance';
        }

        $this->data['events'] = $this->Reports->event_attendance(array(
            'KingdomId' => $type === 'Kingdom' ? $id : 0,
            'ParkId'    => $type === 'Park' ? $id : 0,
        ));
        $this->data['filter'] = isset($this->request->filter) ? trim($this->request->filter) : '';
    }

    public function beltline_explorer($params = null)
    {
        $this->template = 'Reports_beltlineexplorer.tpl';
        $this->data['page_title'] = 'Beltline Explorer';

        $kingdom_id = null;
        if (isset($this->request->KingdomId) && valid_id($this->request->KingdomId)) {
            $kingdom_id = (int)$this->request->KingdomId;
        } elseif (isset($this->session->kingdom_id) && valid_id($this->session->kingdom_id)) {
            $kingdom_id = (int)$this->session->kingdom_id;
        }

        $this->data['kingdom_id'] = $kingdom_id;

        if (!valid_id($kingdom_id)) {
            $this->data['no_kingdom'] = true;
            return;
        }

        $this->data['menu']['reports']['url'] = UIR . 'Kingdom/profile/' . $kingdom_id . '&tab=reports';

        $result = $this->Reports->beltline_data(array('KingdomId' => $kingdom_id));
        $this->data['BeltlineRelationships'] = $result['Relationships'];
        $this->data['Knights'] = $result['Knights'];
        $this->data['AllKnightIds'] = $result['AllKnightIds'] ?? array();
        $this->data['KnightTypes']  = $result['KnightTypes']  ?? array();
    }


    // ---------------------------------------------------------------- Award Explorer

    public function award_explorer($params = null)
    {
        $this->template = 'Reports_awardexplorer.tpl';
        $this->data['page_title'] = 'Award Explorer';

        $this->data['ae_link_param'] = AwardExplorer::LINK_PARAM;
        $this->data['ae_registry'] = [];
        $this->data['ae_initial'] = null;
        $this->data['ae_link_error'] = null;
        $this->data['ae_default_months'] = AwardExplorer::DEFAULT_WINDOW_MONTHS;
        $this->data['ae_logged_out'] = false;
        $this->data['ae_load_error'] = false;

        // Opening scope, same courtesy as Population Explorer: arriving from a
        // kingdom or park page starts you filtered to it. Unlike that report this
        // is a STARTING FILTER, not a boundary -- the whole point here is to be
        // able to look at everything, so the rule can be removed like any other.
        $scope = ['Type' => null, 'Id' => 0, 'Name' => ''];
        if (isset($this->request->ParkId) && valid_id($this->request->ParkId)) {
            $scope['Type'] = 'Park';
            $scope['Id'] = (int)$this->request->ParkId;
        } elseif (isset($this->request->KingdomId) && valid_id($this->request->KingdomId)) {
            $scope['Type'] = 'Kingdom';
            $scope['Id'] = (int)$this->request->KingdomId;
        } elseif (isset($this->session->park_id) && valid_id($this->session->park_id)) {
            $scope['Type'] = 'Park';
            $scope['Id'] = (int)$this->session->park_id;
        } elseif (isset($this->session->kingdom_id) && valid_id($this->session->kingdom_id)) {
            $scope['Type'] = 'Kingdom';
            $scope['Id'] = (int)$this->session->kingdom_id;
        }
        $this->data['ae_scope'] = $scope;

        // Login gate. Award data is public, but 397k rows behind a filter builder is
        // what a crawler would walk, so the page itself needs a session.
        $token = isset($this->session->token) ? (string)$this->session->token : '';
        if ($this->Reports->award_authorize($token) !== null) {
            $this->data['ae_logged_out'] = true;
            return;
        }

        $registry = $this->Reports->award_registry($token);
        if (!$registry) {
            $this->data['ae_load_error'] = true;
            return;
        }
        // The SQL builders are closures; they are the server's business and cannot
        // be JSON-encoded. Publish labels, groups, types and operands only.
        foreach ($registry['criteria'] as $id => &$def) {
            unset($def['sql']);
        }
        unset($def);
        $this->data['ae_registry'] = $registry;

        if ($scope['Type'] !== null) {
            $scope['Name'] = (string)$this->Reports->award_scope_name($scope['Type'], $scope['Id']);
            // An id that names nothing is not an error worth a banner: drop the
            // opening filter and show everything, which is the report's default.
            if ($scope['Name'] === '') {
                $scope = ['Type' => null, 'Id' => 0, 'Name' => ''];
            }
            $this->data['ae_scope'] = $scope;
            $this->data['menu']['reports']['url'] = UIR
                . ($scope['Type'] === 'Park' ? 'Park' : 'Kingdom') . '/profile/' . $scope['Id'] . '&tab=reports';
        }

        $link = $this->request->{AwardExplorer::LINK_PARAM} ?? null;
        if (is_string($link) && $link !== '') {
            $decoded = $this->_ae_decode_link($link);
            if ($decoded === null) {
                $this->data['ae_link_error'] = 'That shared link could not be read. Starting from an empty filter.';
            } else {
                $this->data['ae_initial'] = $decoded;
            }
        }
    }

    /**
     * Share link: base64url of the JSON state. Size-capped before decoding, because
     * the cost of a hostile link must not scale with its length.
     */
    private function _ae_decode_link(string $link): ?array
    {
        if (strlen($link) > AwardExplorer::MAX_LINK_BYTES) {
            return null;
        }
        $json = base64_decode(strtr($link, '-_', '+/'), true);
        if ($json === false || $json === '' || strlen($json) > AwardExplorer::MAX_LINK_BYTES) {
            return null;
        }
        $state = json_decode($json, true);
        if (!is_array($state)) {
            return null;
        }
        return $state;
    }

    public function award_explorer_json()
    {
        header('Content-Type: application/json');
        $pre = $this->_pe_preflight();
        if ($pre !== null) {
            if ($pre[0] !== 401) {
                http_response_code($pre[0]); // 401 stays 200 + status 5: the JS reads the body
            }
            echo json_encode(['status' => $pre[1], 'error' => $pre[2]]);
            exit;
        }
        $token = $this->_pe_release_session();
        $body = json_decode((string)file_get_contents('php://input'), true);
        if (!is_array($body)) {
            echo json_encode(['status' => 1, 'error' => 'Invalid request body']);
            exit;
        }
        $r = $this->Reports->award_run([
            'Token'           => $token,
            'Tree'            => is_array($body['Tree'] ?? null) ? $body['Tree'] : [],
            'Columns'         => is_array($body['Columns'] ?? null) ? $body['Columns'] : [],
            'Search'          => is_string($body['Search'] ?? null) ? $body['Search'] : '',
            'IncludeRevoked'  => !empty($body['IncludeRevoked']),
            'IncludeStripped' => !empty($body['IncludeStripped']),
            'Limit'           => (int)($body['Limit'] ?? 200),
            'Offset'          => (int)($body['Offset'] ?? 0),
            'WithTotal'       => !empty($body['WithTotal']),
        ]);
        if ((int)($r['Status']['Status'] ?? 1) !== 0) {
            echo json_encode($this->_ae_json_error($r));
            exit;
        }
        echo json_encode([
            'status'     => 0,
            'columns'    => $r['Columns'] ?? [],
            'rows'       => $r['Rows'] ?? [],
            'has_more'   => !empty($r['HasMore']),
            'total'      => $r['Total'],
            'elapsed_ms' => (int)($r['ElapsedMs'] ?? 0),
        ]);
        exit;
    }

    /** Map a domain failure onto the JSON shape, keeping the HTTP code meaningful. */
    private function _ae_json_error(array $r): array
    {
        $msg = (string)($r['Status']['Message'] ?? 'The awards could not be read.');
        if (!empty($r['Timeout'])) {
            http_response_code(503);
        } elseif (!empty($r['Busy'])) {
            http_response_code(429);
            header('Retry-After: ' . self::PE_BUSY_RETRY_AFTER);
        }
        $out = ['status' => 1, 'error' => $msg];
        if (isset($r['Path'])) {
            $out['path'] = $r['Path'];
        }
        return $out;
    }

    public function population_explorer($params = null)
    {
        $this->template = 'Reports_populationexplorer.tpl';
        $this->data['page_title'] = 'Population Explorer';

        $type = null;
        $id = 0;
        if (isset($this->request->ParkId) && valid_id($this->request->ParkId)) {
            $type = 'Park';
            $id = (int)$this->request->ParkId;
        } elseif (isset($this->request->KingdomId) && valid_id($this->request->KingdomId)) {
            $type = 'Kingdom';
            $id = (int)$this->request->KingdomId;
        } elseif (isset($this->session->park_id) && valid_id($this->session->park_id)) {
            $type = 'Park';
            $id = (int)$this->session->park_id;
        } elseif (isset($this->session->kingdom_id) && valid_id($this->session->kingdom_id)) {
            $type = 'Kingdom';
            $id = (int)$this->session->kingdom_id;
        }

        $this->data['pe_scope_type'] = $type;
        $this->data['pe_scope_id'] = $id;
        $this->data['pe_scope_name'] = '';
        $this->data['pe_registry'] = [];
        $this->data['pe_initial'] = null;
        $this->data['pe_link_error'] = null;
        $this->data['pe_link_param'] = PopulationExplorer::LINK_PARAM;
        $this->data['pe_no_scope'] = true;
        $this->data['pe_bad_scope'] = false;
        $this->data['pe_load_error'] = false;

        if ($type === null) {
            return;
        }

        $this->data['menu']['reports']['url'] = UIR . ($type === 'Park' ? 'Park' : 'Kingdom') . '/profile/' . $id . '&tab=reports';

        // Authorize BEFORE building the registry: PublicRegistry does not check access.
        // Any logged-in viewer may explore any existing kingdom or park.
        $token = isset($this->session->token) ? (string)$this->session->token : '';
        $denied = $this->Reports->population_authorize($token, $type, $id);
        if ($denied !== null) {
            $status = (int)($denied['Status'] ?? 0);
            if ($status === ServiceErrorIds::SecureTokenFailure) {
                header('Location: ' . UIR . 'Login'); // expired session, same as logged out
                exit;
            }
            if ($status === ServiceErrorIds::ProcessingError) {
                $this->data['pe_load_error'] = true;
                return;
            }
            $this->data['pe_bad_scope'] = true; // no such kingdom or park
            return;
        }

        $this->data['pe_no_scope'] = false;
        $this->data['pe_scope_name'] = $this->_resolve_scope_name($type, $id);
        $this->_pe_scope_breadcrumb($type, $id, $this->data['pe_scope_name']);
        $this->data['pe_registry'] = $this->Reports->population_registry($token, $type, $id);
        if (empty($this->data['pe_registry']['criteria'])) {
            $this->data['pe_load_error'] = true; // authorized, but the options could not be read
            return;
        }

        $link = $this->request->{PopulationExplorer::LINK_PARAM} ?? null;
        if (is_string($link) && $link !== '') {
            $d = $this->Reports->population_decode_link($link, $token, $type, $id);
            if ($d['ok']) {
                $this->data['pe_initial'] = $d['state'];
            } else {
                $this->data['pe_link_error'] = $d['error'];
            }
        }
    }

    /**
     * Breadcrumb follows the report's scope, not the session's kingdom/park (the base
     * Controller seeds those from the session). Same approach as event_attendance.
     */
    private function _pe_scope_breadcrumb($type, $id, $scopeName)
    {
        $reportsUrl = $this->data['menu']['reports']['url'];
        unset($this->data['menu']['kingdom'], $this->data['menu']['park'], $this->data['menu']['reports']);
        if ($type === 'Park') {
            $info = $this->Park->get_park_info($id); // Park model is loaded by _resolve_scope_name
            $kid = (int)($info['ParkInfo']['KingdomId'] ?? 0);
            $kname = (string)($info['KingdomInfo']['KingdomName'] ?? '');
            if (valid_id($kid) && $kname !== '') {
                $this->data['menu']['kingdom'] = ['url' => UIR . 'Kingdom/profile/' . $kid, 'display' => $kname];
            }
            $this->data['menu']['park'] = ['url' => UIR . 'Park/profile/' . (int)$id, 'display' => $scopeName !== '' ? $scopeName : 'Park'];
        } else {
            $this->data['menu']['kingdom'] = ['url' => UIR . 'Kingdom/profile/' . (int)$id, 'display' => $scopeName !== '' ? $scopeName : 'Kingdom'];
        }
        $this->data['menu']['reports'] = ['url' => $reportsUrl, 'display' => 'Reports'];
    }

    public function population_explorer_json()
    {
        header('Content-Type: application/json');
        $pre = $this->_pe_preflight();
        if ($pre !== null) {
            if ($pre[0] !== 401) {
                http_response_code($pre[0]); // 401 stays 200 + status 5: the JS reads the body
            }
            echo json_encode(['status' => $pre[1], 'error' => $pre[2]]);
            exit;
        }
        $token = $this->_pe_release_session();
        $body = json_decode((string)file_get_contents('php://input'), true);
        if (!is_array($body)) {
            echo json_encode(['status' => 1, 'error' => 'Invalid request body']);
            exit;
        }
        $r = $this->Reports->population_run([
            'Token'     => $token,
            'ScopeType' => is_string($body['ScopeType'] ?? null) ? $body['ScopeType'] : '',
            'ScopeId'   => (int)($body['ScopeId'] ?? 0),
            'Tree'      => is_array($body['Tree'] ?? null) ? $body['Tree'] : [],
            'Columns'   => is_array($body['Columns'] ?? null) ? $body['Columns'] : [],
            // In-Person / Online / All; the domain normalizes it (anything unknown is All).
            'AttendanceType' => is_string($body['AttendanceType'] ?? null) ? $body['AttendanceType'] : 'all',
        ]);
        if ((int)($r['Status']['Status'] ?? 1) !== 0) {
            echo json_encode($this->_pe_json_error($r));
            exit;
        }
        echo json_encode([
            'status'     => 0,
            'columns'    => $r['Columns'] ?? [],
            'rows'       => $r['Rows'] ?? [], // persona is already unslashed by the domain
            'total'      => (int)($r['Total'] ?? 0),
            'scope_total' => (int)($r['ScopeTotal'] ?? 0),
            'truncated'  => !empty($r['Truncated']),
            'elapsed_ms' => (int)($r['ElapsedMs'] ?? 0),
        ]);
        exit;
    }

    public function population_explorer_export()
    {
        $fail = function (int $code, string $msg, array $headers = []) {
            http_response_code($code);
            header('Content-Type: text/plain; charset=utf-8');
            foreach ($headers as $h => $v) {
                header($h . ': ' . $v);
            }
            echo $msg;
            exit;
        };
        $pre = $this->_pe_preflight();
        if ($pre !== null) {
            if ($pre[0] === 405) {
                header('Allow: POST');
            }
            $fail($pre[0], $pre[0] === 401 ? 'Not logged in. Log in and run the report again.' : $pre[2]);
        }
        $token = $this->_pe_release_session();
        $body = json_decode(is_string($_POST['payload'] ?? null) ? $_POST['payload'] : '', true);
        if (!is_array($body)) {
            $fail(400, 'Invalid export request.');
        }
        $r = $this->Reports->population_export([
            'Token'     => $token,
            'ScopeType' => is_string($body['ScopeType'] ?? null) ? $body['ScopeType'] : '',
            'ScopeId'   => (int)($body['ScopeId'] ?? 0),
            'Tree'      => is_array($body['Tree'] ?? null) ? $body['Tree'] : [],
            'Columns'   => is_array($body['Columns'] ?? null) ? $body['Columns'] : [],
            // In-Person / Online / All; the domain normalizes it (anything unknown is All).
            'AttendanceType' => is_string($body['AttendanceType'] ?? null) ? $body['AttendanceType'] : 'all',
        ]);
        $path = is_string($r['Path'] ?? null) ? $r['Path'] : '';
        if ($path !== '') {
            // Delete the temp file however this request ends (client abort, fatal, exit).
            register_shutdown_function(static function () use ($path) {
                if (is_file($path)) {
                    @unlink($path);
                }
            });
        }
        if ((int)($r['Status']['Status'] ?? 1) !== 0 || $path === '' || !is_file($path)) {
            $failure = $this->_pe_export_failure($r);
            $fail($failure[0], $failure[1], $failure[2] ?? []);
        }
        $name = preg_replace('/[^A-Za-z0-9._-]/', '', (string)($r['Filename'] ?? 'population-explorer.xlsx'));
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: private, no-store');
        ignore_user_abort(true); // a client abort must not stop the script before the unlink
        readfile($path);
        @unlink($path);
        exit;
    }

    /**
     * Shared guard for the Population Explorer POST endpoints.
     *
     * @return array{0:int,1:int,2:string}|null [HTTP code, JSON status, message], or null to proceed
     */
    private function _pe_preflight(): ?array
    {
        if (!isset($this->session->user_id) || !isset($this->session->token)) {
            return [401, 5, 'Not logged in'];
        }
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            return [405, 1, 'POST required'];
        }
        if (!$this->_pe_same_origin($_SERVER)) {
            return [403, 1, 'Cross-site request refused.'];
        }
        return null;
    }

    /**
     * Read what the Population Explorer endpoints need from the PHP session, then
     * release its lock. A run can take up to ~30 s; while the session is open, every
     * other page in that browser waits on the session file. Neither endpoint writes
     * session values after this point. (IsAuthorized still caches the player id in
     * $_SESSION for the rest of this request; that cache is rebuilt on every request,
     * so not saving it changes nothing.) A second run from the same browser then
     * reaches the per-player run lock and is refused at once as "busy".
     */
    private function _pe_release_session(): string
    {
        $token = (string)$this->session->token;
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        return $token;
    }

    /**
     * Same-origin check: refuse a browser request that says it is cross-site
     * (Sec-Fetch-Site) or whose Origin host differs from Host. Requests that send
     * neither header (older browsers, curl) are allowed.
     */
    private function _pe_same_origin(array $server): bool
    {
        if (strtolower(trim((string)($server['HTTP_SEC_FETCH_SITE'] ?? ''))) === 'cross-site') {
            return false;
        }
        $origin = trim((string)($server['HTTP_ORIGIN'] ?? ''));
        if ($origin === '') {
            return true;
        }
        $host = parse_url($origin, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return false; // "null" (sandboxed / file://) or garbage
        }
        $port = parse_url($origin, PHP_URL_PORT);
        $originHost = strtolower($host . ($port ? ':' . $port : ''));
        return $originHost === strtolower(trim((string)($server['HTTP_HOST'] ?? '')));
    }

    /** JSON error payload for a failed Run: Detail alone when set; expired session = status 5. */
    private function _pe_json_error(array $r): array
    {
        $st = (int)($r['Status']['Status'] ?? 1);
        if ($st === ServiceErrorIds::SecureTokenFailure) {
            return ['status' => 5, 'error' => 'Not logged in'];
        }
        $detail = trim((string)($r['Status']['Detail'] ?? ''));
        $out = ['status' => $st === 0 ? 1 : $st, 'error' => $detail !== '' ? $detail : (string)($r['Status']['Error'] ?? 'Error')];
        if (isset($r['RulePath'])) {
            $out['rule_path'] = $r['RulePath'];
        }
        if (!empty($r['TimedOut'])) {
            $out['timeout'] = true;
        }
        if (!empty($r['Busy'])) {
            $out['busy'] = true;
        }
        return $out;
    }

    /** Seconds a refused (busy) export asks the client to wait before retrying. */
    private const PE_BUSY_RETRY_AFTER = 5;

    /**
     * @return array{0:int,1:string,2?:array<string,string>} HTTP code, plain-text
     *         message and any extra response headers for a failed export
     */
    private function _pe_export_failure(array $r): array
    {
        $st = (int)($r['Status']['Status'] ?? 1);
        $detail = trim((string)($r['Status']['Detail'] ?? ''));
        if ($st === ServiceErrorIds::SecureTokenFailure) {
            return [401, 'Your session has expired. Log in and run the report again.'];
        }
        if (!empty($r['TimedOut'])) {
            return [503, PopulationExplorer::TIMEOUT_MESSAGE];
        }
        if (!empty($r['Busy'])) {
            return [429, PopulationExplorer::BUSY_MESSAGE, ['Retry-After' => (string)self::PE_BUSY_RETRY_AFTER]];
        }
        if ($st === ServiceErrorIds::InvalidParameter) {
            return [400, 'The export could not be created: ' . ($detail !== '' ? $detail : 'check the filter and try again.')];
        }
        return [500, 'The export could not be created. Please try again.'];
    }

    public function ladder_grid($params = null)
    {
        $_uid = isset($this->session->user_id) ? (int)$this->session->user_id : 0;
        if (!isset($this->request->KingdomId) && !isset($this->request->ParkId)) {
            header('Location: ' . UIR);
            exit;
        }

        $kingdom_id = 0;
        $park_id    = 0;
        $type       = null;
        $id         = null;

        if (isset($this->request->KingdomId)) {
            $kingdom_id = (int)$this->request->KingdomId;
            $type = 'Kingdom';
            $id   = $kingdom_id;
        }
        if (isset($this->request->ParkId)) {
            $park_id = (int)$this->request->ParkId;
            $type = 'Park';
            $id   = $park_id;
        }

        $this->template = 'Reports_laddergrid.tpl';
        $this->data['report_type'] = $type;
        $this->data['report_id']   = $id;
        // As the URL gave them: New Players must ask with the grid's own request shape.
        $this->data['grid_kingdom_id'] = $kingdom_id;
        $this->data['grid_park_id']    = $park_id;

        $assembly = $this->Reports->ladder_award_grid($type, $kingdom_id, $park_id);
        $scopeName = $assembly['ScopeName'] ?? '';
        $this->data['page_title'] = ($scopeName ?: ($type === 'Park' ? 'Park' : 'Kingdom')) . ' Ladder Awards Grid';
        $this->data['scope_name'] = $scopeName;

        if ($type === 'Park') {
            $this->data['menu']['reports']['url'] = UIR . 'Park/profile/' . $park_id . '&tab=reports';
        } elseif ($type === 'Kingdom') {
            $this->data['menu']['reports']['url'] = UIR . 'Kingdom/profile/' . $kingdom_id . '&tab=reports';
        }
        // Kingdom and park crumbs follow the grid's scope, not the session's. A park
        // grid's ScopeName is "Kingdom — Park", so the park crumb takes the bare name.
        $this->load_model('Park');
        $this->_pe_scope_breadcrumb($type, $id, $type === 'Park' ? (string)$this->Park->get_park_name($park_id) : $scopeName);

        $this->data['LadderAwards'] = $assembly['LadderAwards'] ?? [];
        $this->data['GridRows'] = $assembly['GridRows'] ?? [];
        $this->data['SmartCourt'] = $this->smart_court_config($_uid, $park_id, $assembly);
    }

    /**
     * Smart Court config for the page's scope, or null for a viewer without court
     * authority there. Nothing here holds recommendations: those load through
     * CourtAjax/smart_grid_state. A park's kingdom comes from the park, because the
     * URL may carry any KingdomId beside a ParkId.
     */
    private function smart_court_config(int $uid, int $park_id, array $assembly): ?array
    {
        $kingdom_id = (int)($assembly['KingdomId'] ?? 0);
        if ($uid <= 0 || $kingdom_id <= 0) {
            return null;
        }
        $this->load_model('Court');
        if ($park_id > 0) {
            $kingdom_id = (int)$this->Court->get_park_kingdom_id($park_id);
        }
        if (!$this->Court->can_manage($uid, $kingdom_id, $park_id)) {
            return null;
        }

        $courts = [];
        foreach ($this->Court->get_court_list($kingdom_id, $park_id, false) as $court) {
            if ($court['Status'] !== 'complete') {
                $courts[] = [
                    'CourtId'    => $court['CourtId'],
                    'Name'       => $court['Name'],
                    'CourtDate'  => $court['CourtDate'],
                    'Status'     => $court['Status'],
                    'AwardCount' => $court['AwardCount'],
                ];
            }
        }
        $columns = $this->Court->get_smart_grid_columns($kingdom_id, $assembly['LadderAwards'] ?? []);

        return [
            'KingdomId'    => $kingdom_id,
            'ParkId'       => $park_id,
            'Uid'          => $uid,
            'ColumnAwards' => $columns['ColumnAwards'],
            'KaToColumn'   => $columns['KaToColumn'],
            'Courts'       => $courts,
            'Events'       => $this->Court->get_upcoming_events($kingdom_id),
        ];
    }

    /**
     * New Players box data for the Smart Planning Grid: JSON, status 0 + players,
     * or status 5 when logged out.
     */
    public function ladder_new_players()
    {
        header('Content-Type: application/json');
        if (!isset($this->session->user_id) || !isset($this->session->token)) {
            echo json_encode(['status' => 5, 'error' => 'Not logged in']);
            exit;
        }
        $kingdom_id = (int)$this->request->KingdomId;
        $park_id    = (int)$this->request->ParkId;
        if (!valid_id($kingdom_id) && !valid_id($park_id)) {
            echo json_encode(['status' => 1, 'error' => 'Invalid parameters']);
            exit;
        }
        $players = $this->Reports->ladder_grid_new_players($kingdom_id, $park_id);
        echo json_encode(['status' => 0, 'players' => $players]);
        exit;
    }

    public function park_distance_matrix($type = null)
    {
        $this->template = 'Reports_parkdistancematrix.tpl';
        $this->data['page_title'] = "Park Distance Matrix";

        $kingdom_id = intval($this->request->KingdomId ?: $this->session->kingdom_id);
        if (!valid_id($kingdom_id)) {
            $this->data['error'] = "No kingdom specified.";
            return;
        }

        $result = $this->Reports->park_distance_matrix(array('KingdomId' => $kingdom_id));
        $this->data['parks']      = $result['Parks'];
        $this->data['matrix']     = $result['Matrix'];
        $this->data['kingdom_id'] = $kingdom_id;
    }

    public function closest_parks($type = null)
    {
        $this->template = 'Reports_closestparks.tpl';
        $this->data['page_title'] = "Closest Parks";

        $park_id = intval($this->request->ParkId);
        if (!valid_id($park_id)) {
            $this->data['error'] = "No park specified.";
            return;
        }

        $result = $this->Reports->closest_parks(array('ParkId' => $park_id));
        $this->data['parks']       = $result['Parks'];
        $this->data['origin_park'] = $result['OriginPark'];
        $this->data['park_id']     = $park_id;
    }

    public function player_status_reconciliation($type = null)
    {
        $_uid = isset($this->session->user_id) ? (int)$this->session->user_id : 0;
        $_isOrkAdmin = $_uid > 0 && $this->Authorization->has_authority($_uid, AUTH_ADMIN, 0, AUTH_ADMIN);
        if (!$_isOrkAdmin && (!in_array($type, array('Kingdom', 'Park')) || !valid_id($this->request->id))) {
            header('Location: ' . UIR);
            exit;
        }

        $this->template = 'Reports_player_status_reconciliation.tpl';
        $this->data['page_title'] = 'Player Status Reconciliation';
        $this->data['report_type'] = $type;
        $this->data['report_id']   = $this->request->id ?? null;
        $this->data['reconciliation'] = $this->Reports->player_status_reconciliation($type, $this->request->id);
        $this->data['user_token'] = $this->session->token ?? '';

        // Check if current user can edit players in this scope
        $can_edit = false;
        if ($_isOrkAdmin) {
            $can_edit = true;
        } elseif ($type === 'Park' && valid_id($this->request->id)) {
            $can_edit = $this->Authorization->has_authority($_uid, AUTH_PARK, $this->request->id, AUTH_CREATE);
        } elseif ($type === 'Kingdom' && valid_id($this->request->id)) {
            $can_edit = $this->Authorization->has_authority($_uid, AUTH_KINGDOM, $this->request->id, AUTH_EDIT);
        }
        $this->data['can_edit'] = $can_edit;

        if ($type === 'Park') {
            $this->data['menu']['reports']['url'] = UIR . 'Park/profile/' . (int)$this->request->id . '&tab=reports';
        } elseif ($type === 'Kingdom') {
            $this->data['menu']['reports']['url'] = UIR . 'Kingdom/profile/' . (int)$this->request->id . '&tab=reports';
        }
    }

    public function set_player_active_json()
    {
        header('Content-Type: application/json');
        if (!isset($this->session->user_id) || !isset($this->session->token)) {
            echo json_encode(['status' => 5, 'error' => 'Not logged in']);
            exit;
        }
        $mundane_id = (int)($_POST['MundaneId'] ?? 0);
        $active     = (int)($_POST['Active'] ?? -1);
        if (!valid_id($mundane_id) || !in_array($active, [0, 1])) {
            echo json_encode(['status' => 1, 'error' => 'Invalid parameters']);
            exit;
        }
        $r = $this->Reports->set_player_active_status($this->session->token, $mundane_id, $active);
        if ($r['Status'] == 0) {
            echo json_encode(['status' => 0]);
        } else {
            echo json_encode(['status' => $r['Status'], 'error' => rtrim(($r['Error'] ?? 'Error') . ': ' . ($r['Detail'] ?? ''), ': ')]);
        }
        exit;
    }

    public function release_utilization($params = null)
    {
        $_uid = isset($this->session->user_id) ? (int)$this->session->user_id : 0;
        $_isOrkAdmin = $_uid > 0 && $this->Authorization->has_authority($_uid, AUTH_ADMIN, 0, AUTH_ADMIN);
        if (!$_isOrkAdmin) {
            header('Location: ' . UIR);
            exit;
        }

        $result = $this->Reports->ReleaseFeatureUtilization();
        $this->data['Report'] = $result;
        $this->data['page_title'] = 'Release Feature Utilization';
        $this->template = 'Reports_release_utilization.tpl';
    }

    private function award_rec_can_delete(int $uid): bool
    {
        if ($uid <= 0) {
            return false;
        }
        if ($this->Authorization->has_authority($uid, AUTH_ADMIN, 0, AUTH_ADMIN)) {
            return true;
        }
        if (isset($this->session->park_id) && $this->Authorization->has_authority($uid, AUTH_PARK, (int)$this->session->park_id, AUTH_EDIT)) {
            return true;
        }
        if (isset($this->session->kingdom_id) && $this->Authorization->has_authority($uid, AUTH_KINGDOM, (int)$this->session->kingdom_id, AUTH_EDIT)) {
            return true;
        }

        return false;
    }

    private function roster_suspension_remove_auth(array $roster, ?string $scopeType, $scopeId): array
    {
        $_canRemoveAny = false;
        $_canRemoveMap = [];
        $_uid = isset($this->session->user_id) ? (int)$this->session->user_id : 0;
        if ($_uid <= 0 || !is_array($roster)) {
            return ['canRemoveAny' => $_canRemoveAny, 'canRemoveMap' => $_canRemoveMap];
        }
        if ($this->Authorization->has_authority($_uid, AUTH_ADMIN, 0, AUTH_ADMIN)) {
            $_canRemoveAny = true;
            foreach ($roster as $player) {
                $_canRemoveMap[(int)$player['MundaneId']] = true;
            }

            return ['canRemoveAny' => $_canRemoveAny, 'canRemoveMap' => $_canRemoveMap];
        }
        $_scopeKingdomAuth = $scopeType === 'kingdom' && valid_id($scopeId)
            && $this->Authorization->has_authority($_uid, AUTH_KINGDOM, (int)$scopeId, AUTH_EDIT);
        foreach ($roster as $player) {
            $mid = (int)$player['MundaneId'];
            $can = $_scopeKingdomAuth
                || $this->Authorization->has_authority($_uid, AUTH_KINGDOM, (int)$player['KingdomId'], AUTH_EDIT);
            $_canRemoveMap[$mid] = $can;
            if ($can) {
                $_canRemoveAny = true;
            }
        }

        return ['canRemoveAny' => $_canRemoveAny, 'canRemoveMap' => $_canRemoveMap];
    }

}

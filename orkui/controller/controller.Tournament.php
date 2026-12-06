<?php

class Controller_Tournament extends Controller
{
    public function __construct($call = null, $id = null)
    {
        parent::__construct($call, $id);

        $this->load_model('Park');
        $this->load_model('Kingdom');

        if (isset($this->session->park_id)) {
            $park_info = $this->Park->get_park_info($this->session->park_id);
            $this->session->park_name = $park_info['ParkInfo']['ParkName'];
            $this->data['menu']['park'] = array( 'url' => UIR.'Park/index/'.$this->session->park_id, 'display' => $this->session->park_name );
        }

        if (isset($park_info)) {
            $this->session->kingdom_id   = $park_info['KingdomInfo']['KingdomId'];
            $this->session->kingdom_name = $park_info['KingdomInfo']['KingdomName'];
            $this->data['menu']['kingdom'] = array( 'url' => UIR.'Kingdom/profile/'.$this->session->kingdom_id, 'display' => $this->session->kingdom_name );
        }
        $this->data['kingdom_id'] = $this->session->kingdom_id ?? null;
        $this->data['park_id'] = $this->session->park_id ?? null;
        $this->data['kingdom_name'] = $this->session->kingdom_name ?? null;

        if (isset($this->request->park_name)) {
            $this->session->park_name = $this->request->park_name;
        }
        $this->data['park_name'] = $this->session->park_name;

        $_uid = isset($this->session->user_id) ? (int)$this->session->user_id : 0;
        $this->load_model('Authorization');
        if ($_uid > 0 && $this->Authorization->has_authority($_uid, AUTH_PARK, (int)$this->session->park_id, AUTH_EDIT)) {
            $this->data['menu']['admin'] = array( 'url' => UIR.'Admin/park/'.$this->session->park_id, 'display' => 'Admin Panel <i class="fas fa-cog"></i>', 'no-crumb' => 'no-crumb' );
            $this->data['menulist']['admin'] = array(
                    array( 'url' => UIR.'Tournament/profile/'.$id, 'display' => 'Tournament' ),
                    array( 'url' => UIR.'Admin/park/'.$this->session->park_id, 'display' => 'Park' ),
                    array( 'url' => UIR.'Admin/kingdom/'.$this->session->kingdom_id, 'display' => 'Kingdom' )
                );
        }
        //$this->data['menu']['event'] = array( 'url' => UIR.'Park/index/'.$this->session->park_id, 'display' => $this->session->park_name );
    }

    /** Page error text for a failed service result: Error, plus Detail when there is one. */
    private function resultError($r): string
    {
        $detail = trim((string)($r['Detail'] ?? ''));
        return $r['Error'] . (strlen($detail) ? ':<p>' . $r['Detail'] : '');
    }

    public function worksheet($tournament_id)
    {
        $tournament_id = (int)preg_replace('/[^0-9]/', '', $tournament_id ?? '');
        if (!valid_id($tournament_id)) {
            header('Location: ' . UIR . 'Tournament/create');
            exit;
        }
        if (strlen($this->request->Action) > 0) {
            $this->request->save('Tournament_worksheet', true);
            if (!isset($this->session->user_id)) {
                header('Location: '.UIR.'Login/login/Tournament/worksheet');
                exit;
            } else {
                $r = null;
                switch ($this->request->Action) {
                    case 'addbracket':
                        $r = $this->Tournament->add_bracket(array(
                                'Token' => $this->session->token,
                                'TournamentId' => $tournament_id,
                                'Style' => $this->request->Tournament_worksheet->Style,
                                'StyleNote' => $this->request->Tournament_worksheet->StyleNote,
                                'Method' => $this->request->Tournament_worksheet->Method,
                                'Rings' => $this->request->Tournament_worksheet->Rings,
                                'Participants' => $this->request->Tournament_worksheet->Participants,
                                'Seeding' => $this->request->Tournament_worksheet->Seeding,
                            ));
                        break;
                }
                if (isset($r)) {
                    if ($r['Status'] == 0) {
                        $this->request->clear('Tournament_worksheet');
                    } elseif ($r['Status'] == 5) {
                        // Reached only from inside the logged-in branch: Status 5 is
                        // NoAuthorization, reported rather than disguised as a logout.
                        $this->no_authorization('Tournament/worksheet/' . $tournament_id);
                    } else {
                        $this->data['Error'] = $this->resultError($r);
                    }
                }
            }
        }
        $this->data['tournament_id'] = $tournament_id;
        $this->data['brackets'] = $this->Tournament->get_brackets($tournament_id);
    }

    public function create($post = null)
    {
        if (strlen($post) > 0) {
            $this->request->save('Tournament_create', true);
            if (!isset($this->session->user_id)) {
                header('Location: '.UIR.'Login/login/Tournament/create');
                exit;
            } else {
                $r = null;
                switch ($post) {
                    case 'create':
                        $r = $this->Tournament->create_tournament(array(
                                'Token' => $this->session->token,
                                'KingdomId' => $this->request->Tournament_create->KingdomId,
                                'ParkId' => $this->request->Tournament_create->ParkId,
                                'EventCalendarDetailId' => $this->request->Tournament_create->EventCalendarDetailId,
                                'Name' => $this->request->Tournament_create->Name,
                                'Description' => $this->request->Tournament_create->Description,
                                'Url' => $this->request->Tournament_create->Url,
                                'When' => $this->request->Tournament_create->When,
                            ));
                        break;
                }
                if (isset($r)) {
                    if ($r['Status'] == 0) {
                        $this->request->clear('Tournament_create');
                    } elseif ($r['Status'] == 5) {
                        // Status 5 here is "no authority / no kingdom-or-park scope" — the user
                        // is already authenticated (the logged-out case is guarded above), so
                        // surface an inline error and fall through to re-render the form.
                        $this->data['Error'] = 'You do not have authority to create a tournament here, or no kingdom or park was specified.';
                    } else {
                        $this->data['Error'] = $this->resultError($r);
                    }
                }
            }
        }
        $this->data['KingdomId'] = $this->request->KingdomId;
        $this->data['ParkId'] = $this->request->ParkId;
        $this->data['EventCalendarDetailId'] = $this->request->EventCalendarDetailId;
        if ($this->request->exists('Tournament_create')) {
            $this->data['Tournament_create'] = $this->request->Tournament_create->Request;
            $this->data['KingdomId'] = $this->request->Tournament_create->KingdomId;
            $this->data['ParkId'] = $this->request->Tournament_create->ParkId;
            $this->data['EventCalendarDetailId'] = $this->request->Tournament_create->EventCalendarDetailId;
        }
        $this->data['Tournaments'] = $this->Tournament->get_tournies(array(
                'KingdomId' => $this->data['KingdomId'],
                'ParkId' =>  $this->data['ParkId'],
                'EventCalendarDetailId' =>  $this->data['EventCalendarDetailId']
            ));
    }

    public function profile($tournament_id)
    {
        $this->template = '../revised-frontend/Tournametnew_index.tpl';
        $tournament_id  = (int)preg_replace('/[^0-9]/', '', $tournament_id ?? '');

        if (!valid_id($tournament_id)) {
            header('Location: ' . UIR . 'Tournament/create');
            exit;
        }

        // Fetch tournament record via TournamentReport (accepts TournamentId filter)
        $tr         = $this->Tournament->get_tournies(['TournamentId' => $tournament_id]);
        $tournament = $tr['Tournaments'][0] ?? null;
        if (!$tournament) {
            header('Location: ' . UIR . 'Tournament/create');
            exit;
        }
        $this->data['tournament'] = $tournament;

        // Effective kingdom for scoping player searches (tournament > park > event).
        $this->data['SearchKingdomId'] = $this->Tournament->get_search_kingdom_id($tournament);

        // Build formatted event label for Edit modal pre-fill
        $this->data['tournament_event_label'] = '';
        if (valid_id($tournament['EventCalendarDetailId'])) {
            $_elr = $this->Tournament->get_tournament_event_label($tournament_id);
            $this->data['tournament_event_label'] = $_elr['Detail'] ?? ($tournament['EventName'] ?? '');
        }

        // The viewer's permissions come from the domain, so the page offers exactly what
        // the manage and result-entry endpoints will accept.
        $_uid    = isset($this->session->user_id) ? (int)$this->session->user_id : 0;
        $_access = [];
        if ($_uid > 0 && isset($this->session->token)) {
            $_va     = $this->Tournament->get_viewer_access([
                'Token'        => $this->session->token,
                'TournamentId' => $tournament_id,
            ]);
            $_access = $_va['Detail'] ?? [];
        }
        $canManage        = !empty($_access['CanManage']);
        $canRecordResult  = !empty($_access['CanRecordResult']);
        $isOrganizerReeve = (($_access['Role'] ?? null) === 'organizer');
        $isBracketRunner  = (($_access['Role'] ?? null) === 'bracket_runner');

        $this->data['CanManageTournament'] = $canManage;
        $this->data['IsOrganizerReeve']    = $isOrganizerReeve;
        $this->data['IsBracketRunner']     = $isBracketRunner;
        $this->data['CanManageReeves']     = $canManage; // edit-auth OR organizer reeve
        $this->data['CanDeleteTournament'] = !empty($_access['CanDelete']); // kingdom/park/event edit only
        $this->data['CanRecordResult']     = $canRecordResult;
        $this->data['CanRecommend']        = !empty($_access['CanRecommend']);
        $this->data['LoggedIn']            = isset($this->session->user_id);

        // Reeve list for initial server render (only meaningful for managers)
        $this->data['Reeves'] = [];
        if ($canManage && isset($this->session->token)) {
            $_reeves = $this->Tournament->get_reeves([
                'Token'        => $this->session->token,
                'TournamentId' => $tournament_id,
            ]);
            $this->data['Reeves'] = $_reeves['Detail'] ?? [];
        }

        // Load brackets
        $bracketsResult = $this->Tournament->get_brackets($tournament_id);
        $brackets       = $bracketsResult['Detail'] ?? [];
        $this->data['brackets'] = $brackets;

        // Spectator state: any bracket currently 'active'; a spectator is a non-staff
        // viewer of a live tournament (cannot record results, has an active bracket).
        $hasActiveBracket = false;
        foreach ($brackets as $_b) {
            if (($_b['Status'] ?? '') === 'active') {
                $hasActiveBracket = true;
                break;
            }
        }
        $this->data['HasActiveBracket'] = $hasActiveBracket;
        $this->data['Spectator']        = (!$canRecordResult && $hasActiveBracket);

        // Load all participants and matches for the tournament in one query each,
        // then partition by bracket_id in PHP (avoids 2N per-bracket round-trips).
        $allParts = $this->Tournament->get_participants(['TournamentId' => $tournament_id]);
        $allMtchs = $this->Tournament->get_matches(['TournamentId' => $tournament_id]);
        $partsByBracket = [];
        foreach (($allParts['Detail'] ?? []) as $_p) {
            $partsByBracket[(int)$_p['BracketId']][] = $_p;
        }
        $mtchsByBracket = [];
        foreach (($allMtchs['Detail'] ?? []) as $_m) {
            $mtchsByBracket[(int)$_m['BracketId']][] = $_m;
        }

        // Load per-bracket participants and matches
        $bracketData  = [];
        $totalMatches = 0;
        foreach ($brackets as $b) {
            $bid   = (int)$b['BracketId'];
            // For team brackets, use a per-bracket fetch so GetParticipants can
            // de-duplicate by participant_id and attach IsTeam + Members[].
            if (($b['Participants'] ?? 'individual') === 'team') {
                $_teamParts = $this->Tournament->get_participants(['BracketId' => $bid, 'TournamentId' => $tournament_id, 'BracketType' => 'team']);
                $pList = $_teamParts['Detail'] ?? [];
            } else {
                $pList = $partsByBracket[$bid] ?? [];
            }
            $mList = $mtchsByBracket[$bid] ?? [];
            $bracketData[$bid] = [
                'Bracket'      => $b,
                'Participants' => $pList,
                'Matches'      => $mList,
            ];
            $totalMatches += count($mList);
        }
        // Hydrate PointStandings for Points-method brackets (must run BEFORE
        // bracketData is copied into $this->data — PHP arrays are by-value).
        foreach ($brackets as $b) {
            $bid = (int)$b['BracketId'];
            if (($b['Method'] ?? '') === 'points') {
                $_ps = $this->Tournament->get_point_standings(['BracketId' => $bid]);
                $bracketData[$bid]['PointStandings'] = ($_ps['Status'] == 0) ? $_ps['Detail'] : [];
            }
        }
        $this->data['bracket_data']      = $bracketData;
        $this->data['draw_seed_orders']  = $this->Tournament->get_seed_orders()['Detail'] ?? [];
        $this->data['TotalBrackets']     = count($brackets);
        $this->data['TotalMatches']      = $totalMatches;

        // Tournament-level registrants (roster: registered, with their bracket assignments)
        $_regs = $this->Tournament->get_registrants(['TournamentId' => $tournament_id]);
        $this->data['registrants'] = ($_regs['Status'] == 0) ? ($_regs['Detail'] ?? []) : [];

        // Standings, points config (bypasses TournamentReport cache), leaderboard and
        // distinct-people counts, built from the rows already loaded above.
        $_ts = $this->Tournament->get_tournament_standings([
            'TournamentId' => $tournament_id,
            'Brackets'     => $brackets,
            'Matches'      => $allMtchs['Detail'] ?? [],
            'Participants' => $allParts['Detail'] ?? [],
            'Registrants'  => $this->data['registrants'],
            'WithCounts'   => true,
        ]);
        $_standings    = ($_ts['Status'] == 0) ? $_ts['Detail'] : [];
        $standingsData = $_standings['Standings'] ?? [];
        $this->data['standings_data']   = $standingsData;
        $this->data['standings_points'] = $_standings['Points'] ?? [5,4,3,2,1,0,0,0];
        $this->data['leaderboard']      = $_standings['Leaderboard'] ?? null;
        // Header stat + Participants tab label reflect the registered roster; the
        // bracket-ASSIGNED count is kept for any per-bracket use.
        $this->data['TotalParticipants']    = $_standings['ParticipantCount'] ?? 0;
        $this->data['TotalBracketAssigned'] = $_standings['BracketAssignedCount'] ?? 0;

        // Elimination placements (same resolver as the Tournament Report podium) for
        // completed single/double brackets — standings Points/Losses can't tell the
        // runner-up from the 3rd-place winner.
        $placementsData = [];
        foreach ($brackets as $b) {
            $bid = (int)$b['BracketId'];
            if (!empty($standingsData[$bid]) && in_array($b['Status'] ?? '', ['complete', 'finalized'], true)
                && in_array($b['Method'] ?? '', ['single', 'double'], true)) {
                $_pl = $this->Tournament->get_bracket_placements($bid);
                $placementsData[$bid] = $_pl['Placements'] ?? [];
            }
        }
        $this->data['placements_data'] = $placementsData;

        // Tournament-level registered teams (Teams sub-tab roster)
        $_rt = $this->Tournament->get_registered_teams(['TournamentId' => $tournament_id]);
        $this->data['registered_teams'] = ($_rt['Status'] == 0) ? ($_rt['Detail'] ?? []) : [];

        // Breadcrumb / nav menu — built from the tournament alone. The constructors seed
        // kingdom/park crumbs from the VIEWER's session park; drop those so a kingdom-level
        // tournament doesn't show the viewer's home park. Re-added in kingdom > park order.
        unset($this->data['menu']['kingdom'], $this->data['menu']['park'], $this->data['menu']['tournament']);
        $_crumbKid   = (int)($tournament['KingdomId'] ?? 0);
        $_crumbKname = $tournament['KingdomName'] ?? '';
        if (!valid_id($_crumbKid) && valid_id($tournament['ParkId'])) {
            // Park-only tournament: take the kingdom from its park.
            $_cpi        = $this->Park->get_park_info((int)$tournament['ParkId']);
            $_crumbKid   = (int)($_cpi['KingdomInfo']['KingdomId'] ?? 0);
            $_crumbKname = $_cpi['KingdomInfo']['KingdomName'] ?? '';
        }
        if (valid_id($_crumbKid)) {
            $this->data['menu']['kingdom'] = [
                'url'     => UIR . 'Kingdom/profile/' . $_crumbKid,
                'display' => $_crumbKname,
            ];
        }
        if (valid_id($tournament['ParkId'])) {
            $this->data['menu']['park'] = [
                'url'     => UIR . 'Park/profile/' . $tournament['ParkId'],
                'display' => $tournament['ParkName'],
            ];
        }
        $this->data['menu']['tournament'] = [
            'url'     => UIR . 'Tournament/profile/' . $tournament_id,
            'display' => $tournament['Name'],
        ];
    }

    public function export($tournament_id)
    {
        $tournament_id = (int)preg_replace('/[^0-9]/', '', $tournament_id ?? '');
        if (!valid_id($tournament_id)) {
            http_response_code(404);
            echo 'Tournament not found.';
            exit;
        }

        // Require an authenticated session: the export endpoint is ID-enumerable,
        // so gate it behind login rather than serving results to anonymous callers.
        if (!isset($this->session->user_id) || (int)$this->session->user_id <= 0) {
            header('Location: ' . UIR . 'Login/login/Tournament/export/' . $tournament_id);
            exit;
        }

        $res   = $this->Tournament->export_workbook($tournament_id);
        $path  = $res['Path'] ?? null;
        $fname = $res['Filename'] ?? 'tournament-results.xlsx';

        if (!$path || !file_exists($path)) {
            http_response_code(500);
            echo 'Unable to generate export.';
            exit;
        }

        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $fname . '"');
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: no-cache, must-revalidate');
        readfile($path);
        @unlink($path);
        exit;
    }

}

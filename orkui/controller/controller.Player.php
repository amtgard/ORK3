<?php

class Controller_Player extends Controller
{
    public function __construct($call = null, $id = null)
    {
        parent::__construct($call, $id);

        $this->load_model('Park');
        $this->load_model('Pronoun');
        $this->load_model('Award');
        $this->load_model('Reports');
        $params = explode('/', $id);
        $id = (int) $params[0];

        $this->data['Player'] = $this->Player->fetch_player($id);

        $park_info = $this->Park->get_park_info($this->data['Player']['ParkId']);
        if (!empty($park_info['ParkInfo']['ParkId'])) {
            $this->session->park_name = $park_info['ParkInfo']['ParkName'];
            $this->session->park_id = $park_info['ParkInfo']['ParkId'];
            $this->session->kingdom_id = $park_info['KingdomInfo']['KingdomId'];
            $this->session->kingdom_name = $park_info['KingdomInfo']['KingdomName'];
        }
        $_uid = isset($this->session->user_id) ? (int)$this->session->user_id : 0;
        if ($_uid > 0 && $this->Authorization->has_authority($_uid, AUTH_PARK, (int)$this->session->park_id, AUTH_EDIT)) {
            $this->data['menu']['admin'] = array( 'url' => UIR.'Admin/player/'.$id, 'display' => 'Admin Panel <i class="fas fa-cog"></i>', 'no-crumb' => 'no-crumb' );
        }
        $this->data['menulist']['admin'] = array(
                array( 'url' => UIR.'Admin/player/'.$id, 'display' => 'Player' ),
                array( 'url' => UIR.'Admin/park/'.$this->session->park_id, 'display' => 'Park' ),
                array( 'url' => UIR.'Admin/kingdom/'.$this->session->kingdom_id, 'display' => 'Kingdom' )
            );
        if (valid_id($this->session->kingdom_id)) {
            $this->data['menu']['kingdom'] = array( 'url' => UIR.'Kingdom/profile/'.$this->session->kingdom_id, 'display' => $this->session->kingdom_name );
            $this->data['menu']['park'] = array( 'url' => UIR.'Park/profile/'.$this->session->park_id, 'display' => $this->session->park_name );
        } else {
            unset($this->data['menu']['kingdom']);
            unset($this->data['menu']['park']);
        }
        $this->data['menu']['player'] = array( 'url' => UIR."Player/$call/$id", 'display' => htmlspecialchars((string)($this->data['Player']['Persona'] ?? ''), ENT_QUOTES) );
        $this->data['page_title'] = htmlspecialchars((string)($this->data['Player']['Persona'] ?? ''), ENT_QUOTES);

    }

    public function index($id = null)
    {
        if (!valid_id($id)) {
            header('Location: ' . UIR);
            exit;
        }

        $this->load_model('Unit');
        $this->load_model('Event');

        $params = explode('/', $id);
        $id = $params[0];
        // The legacy page is for a living player; a Legend's page is the memorial.
        $this->load_model('Legend');
        if ($this->Legend->is_legend((int)$id)) {
            header('Location: ' . UIR . 'Player/profile/' . (int)$id);
            exit;
        }
        $action = '';
        $roastbeef = '';
        if (count($params) > 1) {
            $action = $params[1];
        }
        if (count($params) > 2) {
            $roastbeef = $params[2];
        }

        $uid = isset($this->session->user_id) ? (int)$this->session->user_id : 0;

        if ($uid > 0 && $uid === (int)$id && isset($this->request->cancel_rsvp_detail_id)) {
            $this->Event->toggle_rsvp((int)$this->request->cancel_rsvp_detail_id, $uid);
            header('Location: ' . UIR . 'Player/profile/' . $id);
            exit;
        }

        if (strlen($action) > 0) {
            $this->request->save('Player_index', true);
            $r = array('Status' => 0);
            if (!isset($this->session->user_id)) {
                header('Location: '.UIR."Login/login/Player/profile/$id");
                exit;
            } else {
                switch ($action) {
                    case 'updateclasses':
                        $class_update = array();
                        if (is_array($this->request->Reconciled)) {
                            foreach ($this->request->Reconciled as $class_id => $qty) {
                                $class_update[] = array( 'ClassId' => $class_id, 'Quantity' => $qty );
                            }
                            $this->Player->update_class_reconciliation(array( 'Token' => $this->session->token, 'MundaneId' => $id, 'Reconcile' => $class_update ));
                        }
                        break;
                    case 'update':
                        $pi_imdata = '';
                        if ($_FILES['Heraldry']['size'] > 0 && Common::supported_mime_types($_FILES['Heraldry']['type'])) {
                            if (move_uploaded_file($_FILES['Heraldry']['tmp_name'], DIR_TMP . sprintf("h_%06d", $id))) {
                                $h_im = file_get_contents(DIR_TMP . sprintf("h_%06d", $id));
                                $h_imdata = base64_encode($h_im);
                            }
                        }
                        if ($_FILES['Waiver']['size'] > 0 && Common::supported_mime_types($_FILES['Waiver']['type'])) {
                            if (move_uploaded_file($_FILES['Waiver']['tmp_name'], DIR_TMP . sprintf("w_%06d", $id))) {
                                $w_im = file_get_contents(DIR_TMP . sprintf("w_%06d", $id));
                                $w_imdata = base64_encode($w_im);
                            }
                        }
                        $r = $this->Player->update_player(array(
                                'MundaneId' => $id,
                                'GiveName' =>  $this->request->Player_index->GivenName,
                                'Surname' =>  $this->request->Player_index->Surname,
                                'Persona' =>  $this->request->Player_index->Persona,
                                'PronounId' =>  $this->request->Player_index->PronounId,
                                'UserName' =>  $this->request->Player_index->UserName,
                                'Password' =>  $this->request->Player_index->Password == $this->request->Player_index->PasswordAgain ? $this->request->Player_index->Password : null,
                                'Email' =>  $this->request->Player_index->Email,
                                'Restricted' =>  $this->request->Player_index->Restricted == 'Restricted' ? 1 : 0,
                                'Active' =>  $this->request->Player_index->Active == 'Active' ? 1 : 0,
                                'HasImage' => strlen($pi_imdata),
                                'Image' => strlen($pi_imdata) > 0 ? $pi_imdata : null,
                                'ImageMimeType' => strlen($pi_imdata) > 0 ? $_FILES['PlayerImage']['type'] : '',
                                'Heraldry' => strlen($h_imdata) > 0 ? $h_imdata : null,
                                'HeraldryMimeType' => strlen($h_imdata) > 0 ? $_FILES['Heraldry']['type'] : '',
                                'Waivered' => strlen($w_imdata),
                                'Waiver' => strlen($w_imdata) > 0 ? $w_imdata : null,
                                'WaiverMimeType' => strlen($w_imdata) > 0 ? $_FILES['Waiver']['type'] : '',
                                'Token' => $this->session->token
                            ));
                        if ($this->request->Player_index->Password != $this->request->Player_index->PasswordAgain) {
                            $this->data['Error'] = 'Passwords do not match.';
                        }
                        break;
                    case 'addaward':
                        $r = $this->Player->add_player_award(array(
                                'Token' => $this->session->token,
                                'RecipientId' => $id,
                                'AwardId' => $this->request->Player_index->AwardId,
                                'CustomName' => $this->request->Player_index->CustomName ?? '',
                                'AliasAwardId' => $this->request->Player_index->AliasAwardId ?? 0,
                                'Rank' => $this->request->Player_index->Rank,
                                'Date' => $this->request->Player_index->Date,
                                'GivenById' => $this->request->Player_index->MundaneId,
                                'Note' => $this->request->Player_index->Note,
                                'ParkId' => valid_id($this->request->Player_index->ParkId) ? $this->request->Player_index->ParkId : 0,
                                'KingdomId' => valid_id($this->request->Player_index->KingdomId) ? $this->request->Player_index->KingdomId : 0,
                                'EventId' => valid_id($this->request->Player_index->EventId) ? $this->request->Player_index->EventId : 0
                            ));
                        break;
                    case 'deleteaward':
                        $r = $this->Player->delete_player_award(array(
                                'Token' => $this->session->token,
                                'AwardsId' => $roastbeef,
                                'RecipientId' => $id
                            ));
                        break;
                    case 'updateaward':
                        $r = $this->Player->update_player_award(array(
                                'Token' => $this->session->token,
                                'AwardsId' => $roastbeef,
                                'RecipientId' => $id,
                                'AwardId' => $this->request->Player_index->AwardId,
                                'CustomName' => $this->request->Player_index->CustomName ?? '',
                                'AliasAwardId' => $this->request->Player_index->AliasAwardId ?? 0,
                                'Rank' => $this->request->Player_index->Rank,
                                'Date' => $this->request->Player_index->Date,
                                'GivenById' => $this->request->Player_index->MundaneId,
                                'Note' => $this->request->Player_index->Note,
                                'ParkId' => valid_id($this->request->Player_index->ParkId) ? $this->request->Player_index->ParkId : 0,
                                'KingdomId' => valid_id($this->request->Player_index->KingdomId) ? $this->request->Player_index->KingdomId : 0,
                                'EventId' => valid_id($this->request->Player_index->EventId) ? $this->request->Player_index->EventId : 0
                            ));
                        break;
                    case 'addrecommendation':
                        $r = $this->Player->add_player_recommendation(array(
                                'Token' => $this->session->token,
                                'MundaneId' => $id,
                                'KingdomAwardId' => $this->request->Player_index->KingdomAwardId,
                                'Rank' => $this->request->Player_index->Rank,
                                'GivenById' => $this->request->Player_index->MundaneId,
                                'Reason' => $this->request->Player_index->Reason,
                                'MonarchyOnly' => !empty($this->request->Player_index->MonarchyOnly) ? 1 : 0,
                                'FromProfile' => 1
                            ));
                        break;
                    case 'deleterecommendation':
                        $r = $this->Player->delete_player_recommendation(array(
                                'Token' => $this->session->token,
                                'RecommendationsId' => $roastbeef,
                                'RequestedBy' => $this->session->user_id
                            ));
                        break;
                }
                if ($r['Status'] == 0) {
                    if ($r['Detail']) {
                        $this->data['Message'] = $r['Detail'];
                    } else {
                        $this->data['Message'] = 'Player has been updated.';
                    }
                    $this->request->clear('Player_index');
                } elseif ($r['Status'] == 5) {
                    $this->no_authorization("Player/profile/$id");
                } else {
                    $this->data['Error'] = trim($r['Detail']) === '' ? $r['Error'] : ($r['Error'].':<p>'.$r['Detail']);
                }
            }
        }

        if ($this->request->exists('Player_index')) {
            $this->data['Player_index'] = $this->request->Player_index->Request;
        }
        $this->data['LoggedIn'] = isset($this->session->user_id);
        $this->data['KingdomId'] = $this->session->kingdom_id;
        $this->data['AwardOptions'] = $this->Award->fetch_award_option_list($this->session->kingdom_id, 'Awards');
        $this->data['OfficerOptions'] = $this->Award->fetch_award_option_list($this->session->kingdom_id, 'Officers');
        $this->data['Player'] = $this->Player->fetch_player($id);
        if (empty($this->data['Player']['MundaneId'])) {
            header('Location: ' . UIR);
            exit;
        }
        $this->data['Player']['LastSignInDate']   = $this->Player->get_latest_attendance_date($id);
        $this->data['Player']['PlayerSinceDate']  = $this->Player->get_earliest_attendance_date($id);
        // Fallback Park Member Since to earliest attendance at the member park
        // when the mundane record has no stored date (legacy imports, older accounts).
        $_pms = $this->data['Player']['ParkMemberSince'] ?? null;
        if (empty($_pms) || $_pms === '0000-00-00') {
            $_memberParkId = (int)($this->data['Player']['ParkId'] ?? 0);
            if ($_memberParkId > 0) {
                $_fallback = $this->Player->get_earliest_park_attendance_date($id, $_memberParkId);
                if (!empty($_fallback)) {
                    $this->data['Player']['ParkMemberSince'] = $_fallback;
                }
            }
        }
        $this->data['PronounOptions'] = $this->Pronoun->fetch_pronoun_option_list($this->data['Player']['PronounId']);
        $this->data['PronounList']    = $this->Pronoun->fetch_pronoun_list();
        $this->data['Details'] = $this->Player->fetch_player_details($id);
        $this->data['Notes'] = $this->Player->get_notes($id);
        $this->data['Dues'] = $this->Player->get_dues($id, 1, true);
        $this->data['AllDues'] = $this->Player->get_dues($id, 0, false);
        $this->data['Units'] = $this->Unit->get_unit_list(array( 'MundaneId' => $id, 'IncludeCompanies' => 1, 'IncludeHouseHolds' => 1, 'IncludeEvents' => 1, 'ActiveOnly' => 1, 'Lightweight' => 1 ));
        $this->data['menu']['player'] = array( 'url' => UIR."Player/profile/$id", 'display' => htmlspecialchars((string)($this->data['Player']['Persona'] ?? ''), ENT_QUOTES) );
        // A Legend is editable by kingdom officers and ORK admins only (Legend::blocksEdit).
        $this->load_model('Legend');
        $canEdit    = $uid > 0 && $this->Authorization->has_authority($uid, AUTH_PARK, (int)($this->data['Player']['ParkId'] ?? 0), AUTH_EDIT)
            && !$this->Legend->blocks_edit($uid, (int)$id);
        $this->data['canDeleteRecommendation'] = $this->award_rec_can_delete($uid, AUTH_EDIT);
        if ($canEdit) {
            $this->data['menu']['admin'] = array( 'url' => UIR."Admin/player/$id", 'display' => 'Admin Panel <i class="fas fa-cog"></i>', 'no-crumb' => 'no-crumb' );
        }
        $knConfigs  = Common::get_configs($this->session->kingdom_id, CFG_KINGDOM);
        $recsPublic = isset($knConfigs['AwardRecsPublic']) ? (bool)(int)$knConfigs['AwardRecsPublic']['Value'] : true;
        $this->data['ShowRecsTab']          = $recsPublic || $canEdit;
        $this->data['AwardRecommendations'] = [];
        if ($this->data['ShowRecsTab'] || $uid > 0) {
            $recs = $this->Reports->recommended_awards(array('PlayerId' => $id, 'KingdomId' => 0, 'ParkId' => 0, 'IncludeKnights' => 1, 'IncludeMasters' => 1, 'IncludeLadder' => 1, 'LadderMinimum' => 0, 'Token' => $this->session->token));
            $this->data['AwardRecommendations'] = is_array($recs) ? $recs : [];
        }

        // Preload Kingdom and Park Monarch/Regent for GivenBy autocomplete
        $this->load_model('Kingdom');
        $preloadOfficers = array();
        $kingdomOfficers = $this->Kingdom->get_officers($this->session->kingdom_id, $this->session->token);
        if (is_array($kingdomOfficers)) {
            foreach ($kingdomOfficers as $officer) {
                if (in_array($officer['OfficerRole'], array('Monarch', 'Regent')) && $officer['MundaneId'] > 0) {
                    $preloadOfficers[] = array('MundaneId' => $officer['MundaneId'], 'Persona' => $officer['Persona'], 'Role' => 'Kingdom ' . $officer['OfficerRole']);
                }
            }
        }
        $parkId = $this->data['Player']['ParkId'];
        if (valid_id($parkId)) {
            $parkOfficers = $this->Park->get_officers($parkId, $this->session->token);
            if (is_array($parkOfficers)) {
                foreach ($parkOfficers as $officer) {
                    if (in_array($officer['OfficerRole'], array('Monarch', 'Regent')) && $officer['MundaneId'] > 0) {
                        $preloadOfficers[] = array('MundaneId' => $officer['MundaneId'], 'Persona' => $officer['Persona'], 'Role' => 'Park ' . $officer['OfficerRole']);
                    }
                }
            }
        }
        $this->data['PreloadOfficers'] = $preloadOfficers;

        $this->data['UpcomingRsvps'] = $this->Event->get_upcoming_rsvps((int)$id);
        $this->data['IsOwnProfile'] = $uid === (int)$id;

    }

    public function profile($id = null)
    {
        // Same-slug kingdom-original ladders, so the rank pickers can say when the
        // recipient already holds the equivalent ladder in another kingdom.
        // Informational only -- see Award::pseudoLadderSiblings().
        $this->load_model('Award');
        $this->data['PseudoLadderSiblings'] = $this->Award->pseudo_ladder_siblings();
        $this->template = '../revised-frontend/Playernew_index.tpl';
        $this->load_model('QualTest');

        $params    = explode('/', $id ?? '');
        $id        = (int) $params[0];

        if (!$id) {
            header('Location: ' . UIR);
            exit;
        }

        $this->load_model('Unit');
        $this->load_model('Kingdom');
        $this->load_model('Event');
        $action    = $params[1] ?? '';
        $roastbeef = $params[2] ?? '';
        // Missing row → bail rather than render a mostly-blank profile with
        // sub-fields synthesized from queries against a nonexistent id. Same
        // guard as index() at the top of this file.
        $this->data['Player'] = $this->Player->fetch_player($id);
        if (empty($this->data['Player']['MundaneId'])) {
            header('Location: ' . UIR);
            exit;
        }

        // Link-preview card: persona, home chapter, bio snippet, and heraldry
        // (photo fallback). Bio and images are already public on the profile
        // and Google already quotes the bio in search snippets — Ken's call
        // 2026-08-23: match that in embeds, revisit on community pushback.
        $_ogPark = $this->Park->get_park_info((int)($this->data['Player']['ParkId'] ?? 0));
        $_ogWhere = trim(implode(', ', array_filter(array(
            (string)($_ogPark['ParkInfo']['ParkName'] ?? ''),
            (string)($_ogPark['KingdomInfo']['KingdomName'] ?? ''),
        ))));
        $_ogBio = trim(preg_replace('/[#*_>`]+/', ' ', strip_tags(html_entity_decode((string)($this->data['Player']['AboutPersona'] ?? '')))));
        if ($_ogBio !== '') {
            $_ogBio = function_exists('mb_substr') ? mb_substr($_ogBio, 0, 180) : substr($_ogBio, 0, 180);
        }
        $_ogDesc = ($_ogWhere !== '' ? $_ogWhere : 'Amtgard player profile on the ORK')
            . ($_ogBio !== '' ? ' — ' . $_ogBio : '');
        $og = array(
            'title'       => (string)($this->data['Player']['Persona'] ?? 'Amtgard Player'),
            'url'         => UIR . 'Player/profile/' . (int)$id,
            'description' => $_ogDesc,
        );
        // Profile photo first (Ken's call — the card should show the person,
        // matching the profile hero), heraldry as fallback. Blank the default
        // image dimensions — they describe the site logo, not this image.
        if (!empty($this->data['Player']['HasImage']) && !empty($this->data['Player']['Image'])) {
            $og['image'] = (string)$this->data['Player']['Image'];
        } elseif (!empty($this->data['Player']['HasHeraldry']) && !empty($this->data['Player']['Heraldry'])) {
            $og['image'] = (string)$this->data['Player']['Heraldry'];
        }
        if (isset($og['image'])) {
            $og['image:width'] = '';
            $og['image:height'] = '';
        }
        $this->data['og'] = $og;

        $uid = isset($this->session->user_id) ? (int)$this->session->user_id : 0;

        // My Amtgard dashboard notifications (own profile only). Load the snapshot for
        // this render (unread highlight intact), then mark read so the next visit is clean.
        $this->data['Notifications'] = [];
        if ($uid > 0 && $uid === (int)$id) {
            $this->load_model('Notification');
            $this->data['Notifications'] = $this->Notification->get_for_user($uid, 20);
            $this->Notification->mark_all_read($uid);
        }

        if ($uid > 0 && $uid === (int)$id && isset($this->request->cancel_rsvp_detail_id)) {
            $this->Event->toggle_rsvp((int)$this->request->cancel_rsvp_detail_id, $uid);
            header('Location: ' . UIR . 'Player/profile/' . $id);
            exit;
        }

        $this->data['menu']['kingdom'] = ['url' => UIR . 'Kingdom/profile/' . $this->session->kingdom_id, 'display' => $this->session->kingdom_name];
        $this->data['menu']['park']    = ['url' => UIR . 'Park/profile/'    . $this->session->park_id,    'display' => $this->session->park_name];

        if (strlen($action) > 0) {
            $this->request->save('Player_profile', true);
            $r = ['Status' => 0];
            if (!isset($this->session->user_id)) {
                header('Location: ' . UIR . "Login/login/Player/profile/$id");
                exit;
            } else {
                switch ($action) {
                    case 'addrecommendation':
                        $r = $this->Player->add_player_recommendation([
                            'Token'          => $this->session->token,
                            'MundaneId'      => $id,
                            'KingdomAwardId' => $this->request->Player_profile->KingdomAwardId,
                            'Rank'           => $this->request->Player_profile->Rank,
                            'Reason'         => $this->request->Player_profile->Reason,
                            'Anonymous'      => !empty($this->request->Player_profile->Anonymous) ? 1 : 0,
                            'MonarchyOnly'   => !empty($this->request->Player_profile->MonarchyOnly) ? 1 : 0,
                            'FromProfile'    => 1,
                        ]);
                        $this->request->clear('Player_profile');
                        if ($r['Status'] == 0) {
                            header('Location: ' . UIR . "Player/profile/{$id}");
                            exit;
                        } elseif ($r['Status'] == 5) {
                            // This case always ends the request with a redirect, so
                            // carry the authorization message back on the query string
                            // rather than setting an Error on a page never rendered.
                            $_authmsg = $this->no_authorization("Player/profile/$id");
                            header('Location: ' . UIR . "Player/profile/{$id}&rec_error=" . urlencode($_authmsg));
                            exit;
                        } else {
                            $msg = urlencode(!empty($r['Detail']) ? $r['Detail'] : $r['Error']);
                            header('Location: ' . UIR . "Player/profile/{$id}&rec_error={$msg}");
                            exit;
                        }
                        exit;
                    case 'deleterecommendation':
                        $r = $this->Player->delete_player_recommendation([
                            'Token'             => $this->session->token,
                            'RecommendationsId' => $roastbeef,
                            'RequestedBy'       => $this->session->user_id,
                        ]);
                        $this->request->clear('Player_profile');
                        if ($r['Status'] == 5) {
                            $_authmsg = $this->no_authorization("Player/profile/$id");
                            header('Location: ' . UIR . "Player/profile/{$id}&rec_error=" . urlencode($_authmsg));
                            exit;
                        } else {
                            header('Location: ' . UIR . "Player/profile/{$id}");
                            exit;
                        }
                        exit;
                    case 'quitunit':
                        $r = $this->Unit->retire_unit_member([
                            'UnitMundaneId' => $roastbeef,
                            'UnitId'        => 0,
                            'Token'         => $this->session->token,
                        ]);
                        break;
                }
                if ($r['Status'] == 0) {
                    $this->data['Message'] = $r['Detail'] ?: 'Updated successfully.';
                    $this->request->clear('Player_profile');
                } elseif ($r['Status'] == 5) {
                    $this->no_authorization("Player/profile/$id");
                } else {
                    $this->data['Error'] = $r['Error'] . ': ' . $r['Detail'];
                }
            }
        }

        $this->data['LoggedIn']      = isset($this->session->user_id);
        $this->data['KingdomId']     = $this->session->kingdom_id;
        $this->data['AwardOptions']  = $this->Award->fetch_award_option_list($this->session->kingdom_id, 'Awards');
        $this->data['OfficerOptions'] = $this->Award->fetch_award_option_list($this->session->kingdom_id, 'Officers');
        $this->data['Player']['LastSignInDate']  = $this->Player->get_latest_attendance_date($id);
        $this->data['Player']['PlayerSinceDate'] = $this->Player->get_earliest_attendance_date($id);

        // Custom Title alias dropdown data
        $this->data['CustomAwardId'] = 94;
        $this->data['CustomTitleAwardId'] = $this->Player->get_custom_title_award_id();
        $this->data['CustomTitleAliasOptions'] = $this->Award->fetch_custom_title_alias_options();
        $this->data['PronounOptions'] = $this->Pronoun->fetch_pronoun_option_list($this->data['Player']['PronounId']);
        $this->data['PronounList']    = $this->Pronoun->fetch_pronoun_list();
        $this->data['Details']       = $this->Player->fetch_player_details($id);
        $this->data['Notes']         = [];  // loaded via AJAX on Notes tab click
        // Count-only check so the Notes tab visibility (and the infobox copy)
        // can be accurate on initial PHP render without fetching note bodies.
        $this->data['HasNotes']      = $this->Player->has_notes($id);
        $this->data['Dues']          = $this->Player->get_dues($id, 1, true);
        $this->data['AllDues']       = [];  // loaded via AJAX when dues modal opens
        $this->data['Units']         = $this->Unit->get_unit_list(['MundaneId' => $id, 'IncludeCompanies' => 1, 'IncludeHouseHolds' => 1, 'IncludeEvents' => 1, 'ActiveOnly' => 1, 'Lightweight' => 1]);
        // A Legend is editable by kingdom officers and ORK admins only (Legend::blocksEdit);
        // a park officer keeps what they could read, so canViewAdmin is separate.
        $this->load_model('Legend');
        $playerParkId = (int)($this->data['Player']['ParkId'] ?? 0);
        $playerKingdomId = (int)($this->data['Player']['KingdomId'] ?? 0);
        $legendView = $this->Legend->profile_view($uid, (int)$id, $playerParkId);
        $canEdit    = $legendView['CanEditAdmin'];
        $canView    = $legendView['CanViewAdmin'];
        if ($legendView['IsLegend'] && !$canEdit) {
            unset($this->data['menu']['admin']);
        }
        $this->data['canEditAdmin']    = $canEdit;
        $this->data['canViewAdmin']    = $canView;
        // In-person account recovery (QR). The domain refuses own profile, Legends and unauthorised viewers.
        $this->load_model('AccountRecovery');
        $this->data['canIssueRecovery'] = $uid > 0 && $canEdit && $this->AccountRecovery->may_issue($uid, (int)$id);
        $this->data['canEditAwards']   = $legendView['CanEditAwards'];
        $this->data['IsLegend']        = $legendView['IsLegend'];
        $this->data['LegendYear']      = (int)($this->data['Player']['LegendYear'] ?? 0);
        $this->data['CanManageLegend'] = $legendView['CanManageLegend'];
        $this->data['LegendMarkedBy']  = $legendView['MarkedBy'];
        $this->data['LegendMarkedOn']  = $legendView['MarkedOn'];
        $this->data['LegendWallOpen']  = $legendView['WallOpen'];
        $this->data['Memories']        = $legendView['Memories'];
        $this->data['MemoryCount']     = $legendView['MemoryCount'];
        $this->data['RemovedMemories'] = $legendView['RemovedMemories'];
        $this->data['LegendMinYear']        = $legendView['MinYear'];
        $this->data['LegendMaxMemoryChars'] = $legendView['MaxMemoryChars'];
        // Who a memory will be credited to, shown on the Share a Memory form.
        $this->data['ViewerPersona']   = ($legendView['IsLegend'] && $uid > 0) ? (string)($this->Player->fetch_player($uid)['Persona'] ?? '') : '';
        $this->data['canDeleteRecommendation'] = $this->award_rec_can_delete($uid, AUTH_CREATE);
        $this->data['pnCanManageBanner'] = !$this->Legend->blocks_edit($uid, (int)$id) && (($uid === (int)$id)
            || $canEdit
            || ($playerKingdomId > 0 && $uid > 0 && $this->Authorization->has_authority($uid, AUTH_KINGDOM, $playerKingdomId, AUTH_EDIT))
            || ($uid > 0 && $this->Authorization->has_authority($uid, AUTH_ADMIN, 0, AUTH_ADMIN)));
        $this->data['canManageAwards'] = $uid > 0 && $this->Authorization->has_authority($uid, AUTH_PARK, $playerParkId, AUTH_CREATE);
        // CanPrintScroll arrives from Model_Player knowing only the row (art, not
        // revoked). The profile's View/Print buttons show on that flag alone, for any
        // viewer, so narrow it to the render route's own gate (Scroll::PrintPermission:
        // where each award was GIVEN, or the recipient themselves). Runs for every
        // viewer: an anonymous one is cleared to false without a query.
        if (is_array($this->data['Details']['Awards'] ?? null)) {
            $this->load_model('Scrollery');
            $this->data['Details']['Awards'] = $this->Scrollery->flag_viewer_printable_awards($this->data['Details']['Awards'], $uid);
            // The Customize link (Scrollery's composer, prefilled from the award) needs
            // issuing rights as well, so it is stamped separately and only where both hold.
            $this->data['Details']['Awards'] = $this->Scrollery->flag_viewer_customizable_awards($this->data['Details']['Awards'], $uid);
        }
        $this->data['CanMonarchyOnlyRec'] = $uid > 0 && $this->Player->monarchy_only_level($uid, $playerKingdomId, $playerParkId) > 0;
        $this->data['ShowRecsTab']          = $this->Player->profile_recs_visible($uid, $playerKingdomId, $playerParkId);
        $this->data['ShowRecsTabLoggedIn']  = $uid > 0;
        $this->data['AwardRecommendations'] = [];  // loaded via AJAX on Recommendations tab click

        // Voting eligibility badge loaded via AJAX after page render (PlayerAjax/voting_eligible)

        $this->data['OfficerRoles'] = $this->Player->get_officer_roles($id);

        $this->data['RevokedAwards'] = [];
        $this->data['RevokedTitles'] = [];
        if ($canView) {
            $revoked = $this->Player->get_revoked_awards($id);
            $this->data['RevokedAwards'] = $revoked['RevokedAwards'] ?? [];
            $this->data['RevokedTitles'] = $revoked['RevokedTitles'] ?? [];
        }

        $displayGrants = $this->Player->get_display_grants($id);
        $this->data['IsOrkAdmin']       = $displayGrants['IsOrkAdmin'];
        $this->data['ViewerIsOrkAdmin'] = $uid > 0 && $this->Authorization->has_authority($uid, AUTH_ADMIN, null, null);
        $this->data['AdminGrants'] = $displayGrants['AdminGrants'];

        // Attendance loaded async — counts start at 0 and are updated via AJAX
        $this->data['Stats'] = [
            'TotalAttendance'   => 0,
            'TotalAwards'       => 0,
            'TotalTitles'       => 0,
            'HighestClassLevel' => $this->Player->get_highest_class_level($id),
            'LastPlayedClass'   => '',
        ];
        if (is_array($this->data['Details']['Awards'])) {
            foreach ($this->data['Details']['Awards'] as $a) {
                if (in_array($a['OfficerRole'], ['none', null]) && $a['IsTitle'] != 1) {
                    $this->data['Stats']['TotalAwards']++;
                } else {
                    $this->data['Stats']['TotalTitles']++;
                }
            }
        }

        $preloadOfficers = [];
        $kingdomOfficers = $this->Kingdom->get_officers($this->session->kingdom_id, $this->session->token);
        if (is_array($kingdomOfficers)) {
            foreach ($kingdomOfficers as $officer) {
                if (in_array($officer['OfficerRole'], ['Monarch', 'Regent']) && $officer['MundaneId'] > 0) {
                    $preloadOfficers[] = ['MundaneId' => $officer['MundaneId'], 'Persona' => $officer['Persona'], 'Role' => 'Kingdom ' . $officer['OfficerRole']];
                }
            }
        }
        $parkId = $this->data['Player']['ParkId'];
        if (valid_id($parkId)) {
            $parkOfficers = $this->Park->get_officers($parkId, $this->session->token);
            if (is_array($parkOfficers)) {
                foreach ($parkOfficers as $officer) {
                    if (in_array($officer['OfficerRole'], ['Monarch', 'Regent']) && $officer['MundaneId'] > 0) {
                        $preloadOfficers[] = ['MundaneId' => $officer['MundaneId'], 'Persona' => $officer['Persona'], 'Role' => 'Park ' . $officer['OfficerRole']];
                    }
                }
            }
        }
        $this->data['PreloadOfficers'] = $preloadOfficers;

        $this->data['UpcomingRsvps']   = $this->Event->get_upcoming_rsvps((int)$id);
        $this->data['KingdomEvents']   = ($uid === (int)$id) ? $this->Event->get_kingdom_upcoming_events((int)$this->session->kingdom_id, (int)$id) : [];
        // A Legend has no login, so there is no "own" view of the memorial (and no My Amtgard tab).
        $this->data['IsOwnProfile']    = $uid === (int)$id && !$legendView['IsLegend'];
        $this->data['Player']['ParkName'] = $this->session->park_name;

        // Awards planned on future courts: only for a logged-in viewer who is not looking at
        // their own profile (an officer is not spoiled on a surprise award). The lookup is
        // skipped outright otherwise, and Court filters it to the courts the viewer manages.
        $this->data['PlannedCourtLines'] = [];
        if ($uid > 0 && $uid !== (int)$id) {
            $this->load_model('Court');
            $this->data['PlannedCourtLines'] = $this->Court->get_player_planned_court_lines((int)$id, $uid);
        }

        // Bonus credits (class credits that are not attendance): listed on the
        // Class Levels tab so a credit never reads as an unexplained number.
        // Live ones only; revoked history is kept for a management tool, not
        // shown here. Officers with authority over the player's park may
        // remove one; so may whoever gave it (the template checks per row).
        $this->load_model('BonusCredit');
        $__bcPark = (int)($this->data['Details']['ParkId'] ?? $this->data['Player']['ParkId'] ?? 0);
        $this->data['CanRevokeBonus'] = $uid > 0 && $__bcPark > 0 && $this->BonusCredit->can_grant($uid, $__bcPark);
        // BonusCredit's own Legend gates: blocksEdit on revoke, isLegend on change.
        $this->data['BonusRevokeBlocked'] = $this->Legend->blocks_edit($uid, (int)$id);
        $this->data['BonusEditable']      = !$legendView['IsLegend'];
        $this->data['BonusCredits']   = $this->BonusCredit->for_player((int)$id);
        $this->data['ViewerId']       = (int)$uid;
        // The class picker for editing a credit's class in place.
        $this->load_model('Attendance');
        $this->data['BonusClasses']   = array_map(function ($c) {
            return ['ClassId' => (int)$c['ClassId'], 'ClassName' => (string)$c['Name']];
        }, $this->Attendance->get_classes()['Classes'] ?? []);


        // Beltline peers, associates, and title list (domain aggregate)
        $beltline = $this->Player->get_beltline_for_player($id, $uid);
        $this->data['BeltlinePeers'] = $beltline['Peers'];
        $this->data['BeltlineAssociates'] = $beltline['Associates'];
		if ($uid === (int)$id) {
			// TODO(layering): raw SQL below belongs in the Player domain lib (see merge notes).
			global $DB;
			// === My Beltline: associates I've taken ===
			$DB->Clear();
			$__assocSql = "SELECT ma.awards_id AS AwardsId, ma.mundane_id AS RecipientId, m.persona AS Persona,
				IFNULL(ka.name, a.name) AS TitleName, a.peerage AS Peerage, ma.date AS Date
				FROM ork_awards ma
				JOIN ork_award a ON a.award_id = ma.award_id
				LEFT JOIN ork_kingdomaward ka ON ka.kingdomaward_id = ma.kingdomaward_id
				JOIN ork_mundane m ON m.mundane_id = ma.mundane_id
				WHERE ma.given_by_id = $uid
					AND (a.peerage IN ('Squire','Man-At-Arms','Page','Lords-Page')
						OR LOWER(IFNULL(ka.name, a.name)) LIKE '%woman%at%arms%')
					AND (ma.revoked = 0 OR ma.revoked IS NULL)
				ORDER BY CASE a.peerage
					WHEN 'Squire' THEN 1 WHEN 'Man-At-Arms' THEN 2
					WHEN 'Lords-Page' THEN 3 WHEN 'Page' THEN 4 ELSE 5 END, m.persona ASC";
			$__assocResult = $DB->DataSet($__assocSql);
			$__assocs = [];
			if ($__assocResult) {
				while ($__assocResult->Next()) {
					$__assocs[] = [
						'AwardsId'    => (int)$__assocResult->AwardsId,
						'RecipientId' => (int)$__assocResult->RecipientId,
						'Persona'     => $__assocResult->Persona,
						'TitleName'   => $__assocResult->TitleName,
						'Peerage'     => $__assocResult->Peerage,
						'Date'        => $__assocResult->Date,
					];
				}
			}
			$DB->Clear();
			$this->data['MyAssociates'] = $__assocs;

			// === My Beltline: sponsors who have taken me ===
			$DB->Clear();
			$__sponsorSql = "SELECT ma.awards_id AS AwardsId, ma.given_by_id AS SponsorId, s.persona AS Persona,
				IFNULL(ka.name, a.name) AS TitleName, a.peerage AS Peerage, ma.date AS Date
				FROM ork_awards ma
				JOIN ork_award a ON a.award_id = ma.award_id
				LEFT JOIN ork_kingdomaward ka ON ka.kingdomaward_id = ma.kingdomaward_id
				JOIN ork_mundane s ON s.mundane_id = ma.given_by_id
				WHERE ma.mundane_id = $uid
					AND (a.peerage IN ('Squire','Man-At-Arms','Page','Lords-Page')
						OR LOWER(IFNULL(ka.name, a.name)) LIKE '%woman%at%arms%')
					AND (ma.revoked = 0 OR ma.revoked IS NULL)
				ORDER BY CASE a.peerage
					WHEN 'Squire' THEN 1 WHEN 'Man-At-Arms' THEN 2
					WHEN 'Lords-Page' THEN 3 WHEN 'Page' THEN 4 ELSE 5 END, s.persona ASC";
			$__sponsorResult = $DB->DataSet($__sponsorSql);
			$__sponsors = [];
			if ($__sponsorResult) {
				while ($__sponsorResult->Next()) {
					$__sponsors[] = [
						'AwardsId'  => (int)$__sponsorResult->AwardsId,
						'SponsorId' => (int)$__sponsorResult->SponsorId,
						'Persona'   => $__sponsorResult->Persona,
						'TitleName' => $__sponsorResult->TitleName,
						'Peerage'   => $__sponsorResult->Peerage,
						'Date'      => $__sponsorResult->Date,
					];
				}
			}
			$DB->Clear();
			$this->data['MySponsors'] = $__sponsors;

			// === Title options for Take Associate modal ===
			// Core associate awards: 13 Lord's Page, 14 Man-at-Arms, 15 Page, 16 Squire
			// Ordered for UX: Squire, Man-at-Arms, Page, Lord's Page.
			$__beltTitles = [
				['AwardId' => 16, 'Label' => 'Squire',       'KingdomAwardId' => 0, 'IsAlias' => false, 'ParentLabel' => 'Squire'],
				['AwardId' => 14, 'Label' => 'Man-at-Arms',  'KingdomAwardId' => 0, 'IsAlias' => false, 'ParentLabel' => 'Man-at-Arms'],
				['AwardId' => 15, 'Label' => 'Page',         'KingdomAwardId' => 0, 'IsAlias' => false, 'ParentLabel' => 'Page'],
				['AwardId' => 13, 'Label' => "Lord's Page",  'KingdomAwardId' => 0, 'IsAlias' => false, 'ParentLabel' => "Lord's Page"],
			];
			$__mentorKingdomId = (int)($this->session->kingdom_id ?? 0);
			$__aliasByParent = [16 => [], 14 => [], 15 => [], 13 => []];
			if ($__mentorKingdomId > 0) {
				$DB->Clear();
				$__aliasSql = "SELECT kingdomaward_id, award_id, name
					FROM ork_kingdomaward
					WHERE kingdom_id = {$__mentorKingdomId}
					  AND award_id IN (13, 14, 15, 16)
					ORDER BY name ASC";
				$__aliasRs = $DB->DataSet($__aliasSql);
				if ($__aliasRs) {
					while ($__aliasRs->Next()) {
						$__pid = (int)$__aliasRs->award_id;
						if (!isset($__aliasByParent[$__pid])) continue;
						$__aliasByParent[$__pid][] = [
							'AwardId'        => $__pid,
							'Label'          => $__aliasRs->name,
							'KingdomAwardId' => (int)$__aliasRs->kingdomaward_id,
							'IsAlias'        => true,
							'ParentLabel'    => null, // filled below from the parent
						];
					}
				}
				$DB->Clear();
			}
			$__beltlineTitleOptions = [];
			foreach ($__beltTitles as $__core) {
				$__beltlineTitleOptions[] = $__core;
				foreach ($__aliasByParent[$__core['AwardId']] as $__alias) {
					$__alias['ParentLabel'] = $__core['Label'];
					$__beltlineTitleOptions[] = $__alias;
				}
			}
			$this->data['BeltlineTitleOptions'] = $__beltlineTitleOptions;
		}

        // Feast preferences for the About-tab "Feast Preferences" card.
        // Always loaded — the template gates visibility on Show My Feast
        // Preferences + presence of meaningful data. Cheap single-row read.
        $this->data['FeastPrefs'] = $this->Player->get_dietary_preferences((int)$id);

        // Player titles for the design modal's prefix/suffix dropdowns.
        $this->data['PlayerTitles'] = $beltline['Titles'];

        // ===== Milestones Timeline Data =====
        $__awards = is_array($this->data['Details']['Awards']) ? $this->data['Details']['Awards'] : [];
        $__customMs = $this->Player->get_custom_milestones((int)$id);
        $this->data['Milestones'] = $this->Player->get_player_milestones([
            'MundaneId' => (int)$id,
            'PlayerSinceDate' => $this->data['Player']['PlayerSinceDate'] ?? null,
            'Awards' => $__awards,
            'BeltlinePeers' => $this->data['BeltlinePeers'] ?? [],
            'BeltlineAssociates' => $this->data['BeltlineAssociates'] ?? [],
            'IncludeCustom' => true,
        ]);
        $this->data['CustomMilestones'] = is_array($__customMs) ? $__customMs : [];
        $this->data['MilestoneConfig'] = $this->data['Player']['MilestoneConfig'] ?? '';
        $this->data['LadderProgress'] = $this->Player->get_ladder_progress([
            'MundaneId' => (int)$id,
            'Awards' => $__awards,
        ]);
        $this->data['ClassParagonMap'] = $this->Player->get_class_paragon_map();
        $this->data['ClassLevelThresholds'] = $this->Player->get_class_level_thresholds();
        $this->data['LadderMasterMap'] = $this->Player->get_ladder_master_map();
        $this->data['KnightAwardMap'] = $this->Player->get_knight_award_map();

        $__reconcileHints = $this->Player->get_reconcile_suggestions($__awards);
        $this->data['HasHistoricalLadder'] = !empty($__reconcileHints['HasHistoricalLadder']);
        $this->data['HasHistorical'] = !empty($this->data['canManageAwards']) && $this->data['HasHistoricalLadder'];
        $this->data['HasHistoricalTip'] = $this->data['HasHistoricalLadder'];

        // Collapse the Peers/Associates *display* lists to one row per
        // counterparty, keeping the highest-precedence peerage (the SQL
        // already orders Squire→Page so the first row wins). Run this AFTER
        // milestones are built so the historical "Became Page → Became
        // Squire" progression still surfaces in the timeline.
        $__dedupeByKey = function (array $rows, string $key): array {
            $__seen = [];
            return array_values(array_filter($rows, function ($r) use (&$__seen, $key) {
                if (isset($__seen[$r[$key]])) {
                    return false;
                }
                $__seen[$r[$key]] = true;
                return true;
            }));
        };
        if (!empty($this->data['BeltlinePeers'])) {
            $this->data['BeltlinePeers'] = $__dedupeByKey($this->data['BeltlinePeers'], 'PeerId');
        }
        if (!empty($this->data['BeltlineAssociates'])) {
            $this->data['BeltlineAssociates'] = $__dedupeByKey($this->data['BeltlineAssociates'], 'RecipientId');
        }

        // Qualification test results — use the viewed player's home kingdom, not the session context
        $playerKingdomId    = (int)($this->data['Player']['KingdomId'] ?? $this->session->kingdom_id);
        $playerKnConfigs    = Common::get_configs($playerKingdomId, CFG_KINGDOM);
        $qualReeveEnabled   = isset($playerKnConfigs['QualTestReeveEnabled'])
            ? (bool)(int)$playerKnConfigs['QualTestReeveEnabled']['Value']
            : false;
        $qualCorporaEnabled = isset($playerKnConfigs['QualTestCorporaEnabled'])
            ? (bool)(int)$playerKnConfigs['QualTestCorporaEnabled']['Value']
            : false;

        $this->data['QualTestReeveEnabled']   = $qualReeveEnabled;
        $this->data['QualTestCorporaEnabled'] = $qualCorporaEnabled;
        $this->data['QualKingdomId']          = $playerKingdomId;
        $this->data['QualPlayerId']           = (int)$id;

        // The kingdom switch says the kingdom PARTICIPATES; it does not say a test exists yet.
        // Offering "Take Test" off the switch alone meant a player could accept and immediately
        // be told "Not enough active questions available" — inviting them to do something that
        // cannot be done. A test is takeable only if it is ALSO published with enough questions.
        $this->data['QualTakeable'] = [
            'reeve'   => $qualReeveEnabled   && $this->QualTest->has_takeable_version($playerKingdomId, 'reeve'),
            'corpora' => $qualCorporaEnabled && $this->QualTest->has_takeable_version($playerKingdomId, 'corpora'),
        ];

        if ($qualReeveEnabled || $qualCorporaEnabled) {
            $this->data['QualResults']   = $this->QualTest->player_results((int)$id, $playerKingdomId);
            $this->data['QualCanManage'] = $canEdit || $this->QualTest->can_manage($uid, $playerKingdomId);
            $this->data['QualConfigs']   = [
                'reeve'   => $qualReeveEnabled ? $this->QualTest->config($playerKingdomId, 'reeve') : null,
                'corpora' => $qualCorporaEnabled ? $this->QualTest->config($playerKingdomId, 'corpora') : null,
            ];
        } else {
            $this->data['QualResults']   = [];
            $this->data['QualCanManage'] = false;
            $this->data['QualConfigs']   = ['reeve' => null, 'corpora' => null];
        }
    }


    public function reconcile($id = null)
    {
        $this->template = '../revised-frontend/Playernew_reconcile.tpl';

        $uid = isset($this->session->user_id) ? (int)$this->session->user_id : 0;
        $id  = (int)$id;

        if (!$uid) {
            header('Location: ' . UIR . "Login/login/Player/reconcile/$id");
            exit;
        }

        $this->data['Player']  = $this->Player->fetch_player($id);
        $this->data['Details'] = $this->Player->fetch_player_details($id);
        $this->data['KingdomId'] = $this->session->kingdom_id;
        $this->data['AwardOptions'] = $this->Award->fetch_award_option_list($this->session->kingdom_id, 'Awards');

        $playerParkId = (int)($this->data['Player']['ParkId'] ?? 0);
        $this->load_model('Legend');
        $canEditAdmin = $this->Legend->can_edit_admin($uid, (int)$id, $playerParkId);
        $isOwnProfile = $uid === $id;
        if (!$canEditAdmin && !$isOwnProfile) {
            header('Location: ' . UIR . "Player/profile/$id");
            exit;
        }
        $this->data['canEditAdmin'] = $canEditAdmin;
        // Moving a player is a park CREATE power, not EDIT -- see the park
        // permission help (Admin_permissions.tpl) and Player::MovePlayer, which
        // checks AUTH_CREATE over either end. canEditAdmin is AUTH_EDIT and is
        // too loose to gate the Move Player modal with.
        $this->data['canMovePlayer'] = $uid > 0
            && $this->Authorization->has_authority($uid, AUTH_PARK, $playerParkId, AUTH_CREATE)
            && $this->Legend->may_move($uid, (int)$id);

        $this->load_model('Kingdom');
        $preloadOfficers = [];
        $kingdomOfficers = $this->Kingdom->get_officers($this->session->kingdom_id, $this->session->token);
        if (is_array($kingdomOfficers)) {
            foreach ($kingdomOfficers as $officer) {
                if (in_array($officer['OfficerRole'], ['Monarch', 'Regent', 'Prime Minister']) && $officer['MundaneId'] > 0) {
                    $preloadOfficers[] = ['MundaneId' => $officer['MundaneId'], 'Persona' => $officer['Persona'], 'Role' => 'Kingdom ' . $officer['OfficerRole']];
                }
            }
        }
        if ($playerParkId > 0) {
            $parkOfficers = $this->Park->get_officers($playerParkId, $this->session->token);
            if (is_array($parkOfficers)) {
                foreach ($parkOfficers as $officer) {
                    if (in_array($officer['OfficerRole'], ['Monarch', 'Regent', 'Prime Minister']) && $officer['MundaneId'] > 0) {
                        $preloadOfficers[] = ['MundaneId' => $officer['MundaneId'], 'Persona' => $officer['Persona'], 'Role' => 'Park ' . $officer['OfficerRole']];
                    }
                }
            }
        }
        $this->data['PreloadOfficers'] = $preloadOfficers;

        $awards = is_array($this->data['Details']['Awards'] ?? null) ? $this->data['Details']['Awards'] : [];
        $reconcilePage = $this->Player->get_reconcile_page_data([
            'MundaneId' => $id,
            'KingdomId' => (int)$this->session->kingdom_id,
            'Awards' => $awards,
        ]);
        $this->data['HistoricalAwards'] = $reconcilePage['HistoricalAwards'];
        $this->data['RankSuggestions'] = $reconcilePage['RankSuggestions'];
        $this->data['RealRanksByAwardId'] = $reconcilePage['RealRanksByAwardId'];
        $this->data['AwardIdToKingdomAwardId'] = $reconcilePage['AwardIdToKingdomAwardId'];
        $this->data['AwardTypeCount'] = (int)($reconcilePage['Summary']['AwardTypeCount'] ?? 0);
        $this->data['TotalCount'] = (int)($reconcilePage['Summary']['TotalCount'] ?? 0);
        $this->data['HasHistoricalLadder'] = !empty($reconcilePage['HasHistoricalLadder']);
    }

    private function award_rec_can_delete(int $uid, string $role): bool
    {
        if ($uid <= 0) {
            return false;
        }
        if (isset($this->session->park_id) && $this->Authorization->has_authority($uid, AUTH_PARK, (int)$this->session->park_id, $role)) {
            return true;
        }
        if (isset($this->session->kingdom_id) && $this->Authorization->has_authority($uid, AUTH_KINGDOM, (int)$this->session->kingdom_id, $role)) {
            return true;
        }

        return false;
    }

}

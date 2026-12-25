<?php

class Controller_Admin extends Controller
{
    public function __construct($call = null, $id = null)
    {
        parent::__construct($call, $id);
        $_publicMethods = array('topparks');
        if (!isset($this->session->user_id) && !in_array($call, $_publicMethods)) {
            header('X-Robots-Tag: noindex, nofollow');
            header('Location: '.UIR."Login");
            exit;
        } else {
            $this->load_model('Park');
            $this->load_model('Kingdom');
            $this->data['Call'] = $call;
            $this->data[ 'page_title' ] = "Admin Panel";
        }
    }

    public function index($duh = null)
    {
        $_uid = isset($this->session->user_id) ? (int)$this->session->user_id : 0;
        // A true admin, or a holder of any delegated global.* capability: the ork_admin
        // role exists so the ORK team can hand out one capability at a time, and this
        // dashboard is where those capabilities live. Each tile is then shown only to
        // holders of the key its destination's lib gate checks.
        $_caps = $this->global_capabilities($_uid);
        if (!in_array(true, $_caps, true)) {
            header('Location: ' . UIR);
            exit;
        }
        $this->data['IsOrkAdmin'] = $this->Authorization->has_authority($_uid, AUTH_ADMIN, 0, AUTH_ADMIN);
        $this->data['GlobalCaps'] = $_caps;
        unset($this->session->kingdom_id);
        unset($this->session->kingdom_name);
        unset($this->session->park_name);
        unset($this->session->park_id);
        unset($this->data['menu']['kingdom']);
        unset($this->data['menu']['park']);

        // Admin > Refresh stats: drop the cached hero/trend figures, then reload clean.
        $this->load_model('AdminDashboard');
        if (($this->request->refresh ?? '') === '1') {
            $this->AdminDashboard->bust_dashboard_cache();
            header('Location: ' . UIR . 'Admin');
            exit;
        }

        // Kingdom Overview In-Person / Online / All; the domain normalizes the value.
        $this->load_model('Admin');
        $this->data['AttendanceType'] = is_string($this->request->AttendanceType ?? null) ? $this->request->AttendanceType : 'all';
        $this->data['ActiveKingdomSummary'] = $this->Admin->get_active_kingdoms_summary($this->data['AttendanceType']);
        $this->data['TotalActivePlayers'] = $this->Report->GetDistinctActivePlayerCount(26);

        $dashboard = $this->AdminDashboard->dashboard_stats();
        $this->data['TrendStats'] = $dashboard['TrendStats'];
        $this->data['PrevWeekly'] = $dashboard['PrevWeekly'];
        $this->data['PrevMonthly'] = $dashboard['PrevMonthly'];
        $this->data['StatsAsOf'] = (int) ($dashboard['AsOf'] ?? 0);

        $this->template = '../revised-frontend/Admin_index.tpl';
    }

    /**
     * Admin/guide — the ORK Administrator Guide (docs/admin-guide.md) as a
     * full page with linkable sections. Global admins only, like the panel.
     */
    public function guide($duh = null)
    {
        $uid = (int) ($this->session->user_id ?? 0);
        if (!$this->Authorization->has_authority($uid, AUTH_ADMIN, 0, AUTH_ADMIN)) {
            header('Location: ' . UIR . 'Admin');
            exit;
        }
        $this->data['page_title'] = 'ORK Administrator Guide';

        $path = DIR_BASENAME . 'docs/admin-guide.md';
        if (!is_readable($path)) {
            $this->data['GuideHtml']    = '';
            $this->data['GuideToc']     = [];
            $this->data['GuideUpdated'] = null;
            $this->data['Error']        = 'The guide is missing from this install (docs/admin-guide.md).';
        } else {
            require_once DIR_SYSTEM . 'lib/ork3/class.GuideDoc.php';
            $doc = GuideDoc::render((string) file_get_contents($path));
            $this->data['GuideHtml']    = $doc['html'];
            $this->data['GuideToc']     = $doc['toc'];
            $this->data['GuideUpdated'] = (int) filemtime($path);
        }
        $this->template = '../revised-frontend/Admin_guide.tpl';
    }

    public function mergepark($submit = null)
    {
        if ($submit == 'submit' && valid_id($this->request->FromParkId) && valid_id($this->request->ToParkId)) {
            $this->request->save('Admin_mergepark');
            $r = array('Status' => 0);
            if (!isset($this->session->user_id)) {
                header('Location: '.UIR."Login/login/Admin/mergepark");
                exit;
            } else {
                $r = $this->Park->mergeparks(array(
                        'Token' => $this->session->token,
                        'FromParkId' => $this->request->Admin_mergepark->FromParkId,
                        'ToParkId' => $this->request->Admin_mergepark->ToParkId
                    ));
                if ($r['Status'] == 0) {
                    $this->data['Message'] = 'Parks merged.  <a href="' . UIR . 'Park/profile/' . $this->request->Admin_mergepark->ToParkId . '">View your abomination here.</a>';
                    $this->request->clear('Admin_mergepark');
                } elseif ($r['Status'] == 5) {
                    $this->no_authorization("Admin/mergepark");
                } else {
                    $this->data['Error'] = trim($r['Detail']) === '' ? $r['Error'] : ($r['Error'].':<p>'.$r['Detail']);
                }
            }
        }
    }

    public function mergeunit($submit = null)
    {
        $this->load_model('Unit');
        if ($submit == 'submit' && valid_id($this->request->FromUnitId) && valid_id($this->request->ToUnitId)) {
            $this->request->save('Admin_mergeunit');
            $r = array('Status' => 0);
            if (!isset($this->session->user_id)) {
                header('Location: '.UIR."Login/login/Admin/mergeunit");
                exit;
            } else {
                $r = $this->Unit->merge(array(
                        'Token' => $this->session->token,
                        'FromUnitId' => $this->request->Admin_mergeunit->FromUnitId,
                        'ToUnitId' => $this->request->Admin_mergeunit->ToUnitId
                    ));
                if ($r['Status'] == 0) {
                    $this->data['Message'] = 'Units merged.  <a href="' . UIR . 'Unit/index/' . $this->request->Admin_mergeunit->ToUnitId . '">View your abomination here.</a>';
                    $this->request->clear('Admin_mergeunit');
                } elseif ($r['Status'] == 5) {
                    $this->no_authorization("Admin/mergeunit");
                } else {
                    $this->data['Error'] = trim($r['Detail']) === '' ? $r['Error'] : ($r['Error'].':<p>'.$r['Detail']);
                }
            }
        }
    }

    public function transferpark($kingdom_id = 0)
    {
        $this->data['KingdomName'] = $this->Kingdom->get_kingdom_name($kingdom_id);
        $this->data['KingdomId'] = $kingdom_id;
        if ($this->request->Transfer == 'Transfer') {
            $this->request->save('Admin_transferpark');
            $r = array('Status' => 0);
            if (!isset($this->session->user_id)) {
                header('Location: '.UIR."Login/login/Admin/transferpark/$kingdom_id");
                exit;
            } else {
                $r = $this->Park->TransferPark(array(
                        'Token' => $this->session->token,
                        'ParkId' => $this->request->Admin_transferpark->ParkId,
                        'KingdomId' => $kingdom_id
                    ));
                if ($r['Status'] == 0) {
                    $this->data['Message'] = 'Park transferred to  ' . $this->data['KingdomName'];
                    $this->request->clear('Admin_transferpark');
                } elseif ($r['Status'] == 5) {
                    $this->no_authorization("Admin/transferpark/$kingdom_id");
                } else {
                    $this->data['Error'] = trim($r['Detail']) === '' ? $r['Error'] : ($r['Error'].':<p>'.$r['Detail']);
                }
            }
        }
    }

    public function unit($unit_id)
    {
        unset($this->session->kingdom_id);
        unset($this->session->kingdom_name);
        unset($this->session->park_name);
        unset($this->session->park_id);

        $this->load_model('Unit');
        if (strlen($this->request->Action) > 0) {
            $this->request->save('Admin_unit', true);
            $r = array('Status' => 0);
            if (!isset($this->session->user_id)) {
                header('Location: '.UIR."Login/login/Admin/unit/$unit_id");
                exit;
            } else {
                switch ($this->request->Action) {
                    case 'details':
                        if ($_FILES['Heraldry']['size'] > 0 && Common::supported_mime_types($_FILES['Heraldry']['type'])) {
                            if (move_uploaded_file($_FILES['Heraldry']['tmp_name'], DIR_TMP . sprintf("u_%05d", $unit_id))) {
                                $h_im = file_get_contents(DIR_TMP . sprintf("u_%05d", $unit_id));
                                $h_imdata = base64_encode($h_im);
                            }
                        }
                        $r = $this->Unit->set_unit_details(array(
                                'Token' => $this->session->token,
                                'UnitId' => $unit_id,
                                'Name' => $this->request->Admin_unit->Name,
                                'Description' => $this->request->Admin_unit->Description,
                                'History' => $this->request->Admin_unit->History,
                                'Url' => $this->request->Admin_unit->Url,
                                'Heraldry' => $h_imdata,
                                'HeraldryMimeType' => $_FILES['Heraldry']['type']
                            ));
                        break;
                    case 'giveup':
                        $r = $this->Unit->convert_to_household($unit_id);
                        break;
                    case 'tocompany':
                        $r = $this->Unit->convert_to_company($unit_id);
                        break;
                    case 'addauth':
                        $r = $this->Unit->add_unit_auth(array(
                                'Token' => $this->session->token,
                                'Role' => AUTH_CREATE,
                                'Type' => AUTH_UNIT,
                                'Id' => $unit_id,
                                'MundaneId' => $this->request->Admin_unit->MundaneId
                            ));
                        break;
                    case 'addmember':
                        $r = $this->Unit->add_unit_member(array(
                                'Token' => $this->session->token,
                                'UnitId' => $unit_id,
                                'MundaneId' => $this->request->Admin_unit->MundaneId,
                                'Role' => $this->request->Admin_unit->Role,
                                'Title' => $this->request->Admin_unit->Title,
                                'Active' => 'Active'
                            ));
                        break;
                    case 'editmember':
                        $r = $this->Unit->set_unit_member(array(
                                'Token' => $this->session->token,
                                'UnitMundaneId' => $this->request->Admin_unit->MundaneId,
                                'Role' => $this->request->Admin_unit->Role,
                                'Title' => $this->request->Admin_unit->Title,
                                'Active' => 'Active'
                            ));
                        break;
                    case 'deleteauth':
                        $r = $this->Unit->del_unit_auth(array(
                                'Token' => $this->session->token,
                                'AuthorizationId' => $this->request->Admin_unit->AuthorizationId
                            ));
                        break;
                    case 'retire':
                        $r = $this->Unit->retire_unit_member(array(
                                'Token' => $this->session->token,
                                'UnitMundaneId' => $this->request->Admin_unit->UnitMundaneId,
                                'UnitId' => $unit_id
                            ));
                        break;
                    case 'remove':
                        $r = $this->Unit->remove_unit_member(array(
                                'Token' => $this->session->token,
                                'UnitMundaneId' => $this->request->Admin_unit->UnitMundaneId,
                                'UnitId' => $unit_id
                            ));
                        break;
                }
                if ($r['Status'] == 0) {
                    $this->data['Message'] = 'Award recorded for ' . $this->request->Admin_unit->GivenTo;
                    $this->request->clear('Admin_unit');
                } elseif ($r['Status'] == 5) {
                    //header( 'Location: '.UIR."Login/login/Admin/unit/$unit_id" );
                } else {
                    $this->data['Error'] = trim($r['Detail']) === '' ? $r['Error'] : ($r['Error'].':<p>'.$r['Detail']);
                }
            }
        }

        if ($this->request->exists('Admin_unit')) {
            $this->data['Admin_unit'] = $this->request->Admin_unit->Request;
        }
        $this->data['Unit_heraldryurl'] = $this->Unit->get_heraldry($unit_id);
        $this->data['Unit'] = $this->Unit->get_unit_details($unit_id);
        if ($this->data['LoggedIn']) {
            $this->data['menu']['admin'] = array( 'url' => UIR."Admin/unit/$unit_id", 'display' => 'Admin Panel <i class="fas fa-cog"></i>', 'no-crumb' => 'no-crumb' );
        }
        $this->data['menu']['unit'] = array( 'url' => UIR."Unit/index/$unit_id", 'display' => $this->data['Unit']['Details']['Unit']['Name'] );
    }

    public function editpark($park_id)
    {
        if (strlen($this->request->Action) > 0) {
            $this->request->save('Admin_editpark', true);
            if (!isset($this->session->user_id)) {
                header('Location: '.UIR.'Login/login/Admin/editpark/' . $park_id);
                exit;
            } elseif (isset($this->request->Admin_editpark)) {
                switch ($this->request->Action) {
                    case 'details':
                        if ($_FILES['Heraldry']['size'] > 0 && Common::supported_mime_types($_FILES['Heraldry']['type'])) {
                            if (move_uploaded_file($_FILES['Heraldry']['tmp_name'], DIR_TMP . sprintf("p_%05d", $park_id))) {
                                $h_im = file_get_contents(DIR_TMP . sprintf("p_%05d", $park_id));
                                $h_imdata = base64_encode($h_im);
                            } else {
                                $Status = array(
                                    'Status' => 1000,
                                    'Error' => 'File IO Error',
                                    'Detail' => 'File could not be moved to .../tmp',
                                );
                            }
                        }
                        $Status = $this->Park->SetParkDetails(array(
                                'Token' => $this->session->token,
                                'ParkId' => $park_id,
                                'Heraldry' => strlen($h_imdata) ? $h_imdata : '',
                                'HeraldryMimeType' => strlen($h_imdata) ? $_FILES['Heraldry']['type'] : '',
                                'Url' => $this->request->Admin_editpark->Url,
                                'Address' => $this->request->Admin_editpark->Address,
                                'City' => $this->request->Admin_editpark->City,
                                'Province' => $this->request->Admin_editpark->Province,
                                'PostalCode' => $this->request->Admin_editpark->PostalCode,
                                'MapUrl' => $this->request->Admin_editpark->MapUrl,
                                'Description' => $this->request->Admin_editpark->Description,
                                'Directions' => $this->request->Admin_editpark->Directions
                            ));
                        break;
                    case 'config':
                        $Status = array(
                            'Status' => 1000,
                            'Error' => 'Good Luck',
                            'Detail' => 'Yeah, good luck with that.',
                        );
                        break;
                    case 'addparkday':
                        $Status = $this->Park->add_park_day(array(
                            'Token' => $this->session->token,
                            'ParkId' => $park_id,
                            'Recurrence' => $this->request->Admin_editpark->Recurrence,
                            'WeekDay' => $this->request->Admin_editpark->WeekDay,
                            'WeekOfMonth' => $this->request->Admin_editpark->WeekOfMonth,
                            'MonthDay' => $this->request->Admin_editpark->MonthDay,
                            'Time' => $this->request->Admin_editpark->Time,
                            'Purpose' => $this->request->Admin_editpark->Purpose,
                            'Description' => $this->request->Admin_editpark->Description,
                            'AlternateLocation' => $this->request->Admin_editpark->AlternateLocation == 'on' ? 1 : 0,
                            'Address' => $this->request->Admin_editpark->Address,
                            'City' => $this->request->Admin_editpark->City,
                            'Province' => $this->request->Admin_editpark->Province,
                            'PostalCode' => $this->request->Admin_editpark->PostalCode,
                            'MapUrl' => $this->request->Admin_editpark->MapUrl,
                            'LocationUrl' => $this->request->Admin_editpark->Url,
                        ));
                        break;
                    case 'delete':
                        $Status = $this->Park->delete_park_day(array(
                                'Token' => $this->session->token,
                                'ParkDayId' => $this->request->Admin_editpark->ParkDayId
                            ));
                        break;
                }
                $error = false;
                if ($Status['Status'] == 5) {
                    $this->no_authorization('Admin/editpark/' . $park_id);
                } elseif ($Status['Status'] != 0) {
                    $this->data['Error'] .= '<b>'.$Status['Error'].'</b>:<br />'.$Status['Detail'].'<p />';
                    $error = true;
                }
                if (!$error) {
                    $this->data['Message'] = "Parks have been updated.";
                    $this->request->clear('Admin_editpark');
                }
            }
        }
        if ($this->request->exists('Admin_editpark')) {
            $this->data['Admin_editpark'] = $this->request->Admin_editpark->Request;
        }
        $data = $this->Park->get_park_details($park_id);
        $this->data['ParkId'] = $park_id;
        $this->data['Park_heraldry'] = $data['Heraldry'];
        $this->data['Park_data'] = $data['ParkInfo'];
        $this->data['Park_config'] = $data['ParkConfiguration'];
        $this->data['Park_days'] = $data['ParkDays'];
    }

    public function editparks($kingdom_id)
    {
        $this->load_model('Kingdom');
        $this->template = '../revised-frontend/Admin_editparks.tpl';
        if (strlen($this->request->Action) > 0) {
            $this->request->save('Admin_editparks', true);
            if (!isset($this->session->user_id)) {
                header('Location: '.UIR.'Login/login/Admin/editparks/' . $kingdom_id);
                exit;
            } else {
                $request = array();
                foreach ($this->request->Admin_editparks->ParkTitle as $park_id => $title_id) {
                    $request[] = array(
                            'ParkId' => $park_id,
                            'ParkName' => trim($this->request->Admin_editparks->ParkName[$park_id]),
                            'ParkTitleId' => $title_id,
                            'Abbreviation' => trim($this->request->Admin_editparks->Abbreviation[$park_id]),
                            'Active' => trimlen($this->request->Admin_editparks->Active[$park_id]) > 0 ? 'Active' : 'Retired'
                        );
                }
                $r = $this->Kingdom->update_parks($this->session->token, $request);
                $error = false;
                foreach ($r as $k => $Status) {
                    if ($Status['Status'] == 5) {
                        $this->no_authorization('Admin/editparks/' . $kingdom_id);
                    } elseif ($Status['Status'] != 0) {
                        $this->data['Error'] .= '<b>'.$Status['Error'].'</b>:<br />'.$Status['Detail'].'<p />';
                        $error = true;
                    }
                }
                if (!$error) {
                    $this->data['Message'] = "Parks have been updated.";
                    $this->request->clear('Admin_editparks');
                }
            }
        }
        if ($this->request->exists('Admin_editparks')) {
            $this->data['Admin_editparks'] = $this->request->Admin_editparks->Request;
        }
        $this->data['KingdomId']   = $kingdom_id;
        $this->data['KingdomName'] = $this->Kingdom->get_kingdom_name($kingdom_id);
        $this->data['ParkInfo']    = $this->Kingdom->get_park_info($kingdom_id);
    }

    public function event($p)
    {
        $params = explode('/', $p);
        $event_id = (int) $params[0];
        if (count($params) > 1) {
            $post = $params[1];
        }

        logtrace("index($p)", $params);

        $this->load_model('Event');
        if (strlen($post) > 0) {
            $this->request->save('Admin_event', true);
            $r = array('Status' => 0);
            if (!isset($this->session->user_id)) {
                header('Location: '.UIR."Login/login/Admin/event/$event_id");
                exit;
            } else {
                logtrace("index($p)", $FILES);
                if ($_FILES['Heraldry']['size'] > 0 && Common::supported_mime_types($_FILES['Heraldry']['type'])) {
                    if (move_uploaded_file($_FILES['Heraldry']['tmp_name'], DIR_TMP . sprintf("e_%05d", $event_id))) {
                        $h_im = file_get_contents(DIR_TMP . sprintf("e_%05d", $event_id));
                        $h_imdata = base64_encode($h_im);
                    } else {
                        $Status = array(
                            'Status' => 1000,
                            'Error' => 'File IO Error',
                            'Detail' => 'File could not be moved to .../tmp',
                        );
                    }
                }
                logtrace("index($p)", array($h_im, $h_imdata));
                $edit = array(
                            'Token' => $this->session->token,
                            'EventId' => $event_id,
                            'AtParkId' => $this->request->Admin_event->AtParkId,
                            'Current' => $this->request->Admin_event->Current == 'Yes' ? 1 : 0,
                            'Price' => $this->request->Admin_event->Price,
                            'EventStart' => $this->request->Admin_event->StartDate,
                            'EventEnd' => $this->request->Admin_event->EndDate,
                            'Description' => $this->request->Admin_event->Description,
                            'Heraldry' => strlen($h_imdata) ? $h_imdata : "",
                            'HeraldryMimeType' => $_FILES['Heraldry']['type'],
                            'Url' => $this->request->Admin_event->Url,
                            'UrlName' => $this->request->Admin_event->UrlName,
                            'Address' => $this->request->Admin_event->Address,
                            'Province' => $this->request->Admin_event->State,
                            'PostalCode' => $this->request->Admin_event->Zip,
                            'City' => $this->request->Admin_event->City,
                            'Country' => $this->request->Admin_event->Country,
                            'MapUrl' => $this->request->Admin_event->MapUrl,
                            'MapUrlName' => $this->request->Admin_event->MapUrlName,
                        );
                switch ($post) {
                    case 'update':
                        $r = $this->Event->update_event(
                            $this->session->token,
                            $event_id,
                            $this->request->Admin_event->KingdomId,
                            $this->request->Admin_event->ParkId,
                            $this->request->Admin_event->MundaneId,
                            $this->request->Admin_event->UnitId,
                            $this->request->Admin_event->Name,
                            strlen($h_imdata) ? $h_imdata : "",
                            $_FILES['Heraldry']['type']
                        );
                        break;
                    case 'edit':
                        $edit['EventCalendarDetailId'] = $this->request->Admin_event->EventCalendarDetailId;
                        $r = $this->Event->update_event_detail($edit);
                        break;
                    case 'new':
                        $r = $this->Event->add_event_detail($edit);
                        break;
                    case 'delete':
                        $r = $this->Event->delete_calendar_detail($this->session->token, $this->request->DetailId);
                }
                if ($r['Status'] == 0) {
                    $this->request->clear('Admin_event');
                } elseif ($r['Status'] == 5) {
                    $this->no_authorization("Admin/event/$event_id");
                } else {
                    $this->data['Error'] = trim($r['Detail']) === '' ? $r['Error'] : ($r['Error'].':<p>'.$r['Detail']);
                }
            }
        }

        $this->data['EventDetails'] = $this->Event->get_event_details($event_id);
        if ($this->data['EventDetails']['Status']['Status'] != 0) {
            $this->data['Error'] = $this->data['EventDetails']['Status']['Error'];
        }
        if ($this->request->exists('Admin_event')) {
            $this->data['Admin_event'] = $this->request->Admin_event->Request;
        }
        $this->data['menu']['event'] = array( 'url' => UIR.'Event/index/'.$event_id, 'display' => $this->data['EventDetails']['Name'] );
        if ($this->data['LoggedIn']) {
            $this->data['menu']['admin'] = array( 'url' => UIR.'Admin/event/'.$event_id, 'display' => 'Admin Panel <i class="fas fa-cog"></i>', 'no-crumb' => 'no-crumb' );
        }
    }

    public function manageevent($post = null)
    {
        $this->load_model('Event');
        $this->request->save('Admin_manageevent', true);
        if (strlen($post) > 0) {
            if (!isset($this->session->user_id)) {
                header('Location: '.UIR.'Login/login/Admin/event');
                exit;
            } else {
                $r = $this->Event->create_event(
                    $this->session->token,
                    $this->request->Admin_manageevent->CreateKingdomId,
                    $this->request->Admin_manageevent->CreateParkId,
                    $this->request->Admin_manageevent->CreateMundaneId,
                    $this->request->Admin_manageevent->CreateUnitId,
                    $this->request->Admin_manageevent->CreateEventName
                );
                if ($r['Status'] == 0) {
                    $this->data['Message'] = "You have created a marvelous social revel.\n<p />Let the populace rejoice. ";
                    $this->request->clear('Admin_manageevent');
                } elseif ($r['Status'] == 5) {
                    header('Location: '.UIR.'Login');
                    exit;
                } else {
                    $this->data['Error'] = trim($r['Detail']) === '' ? $r['Error'] : ($r['Error'].':<p>'.$r['Detail']);
                }
            }
        }
        if (valid_id($this->request->UnitId) || valid_id($this->request->Admin_manageevent->CreateUnitId)) {
            $this->load_model('Unit');
            $this->data['CreateUnitId'] = valid_id($this->request->Admin_manageevent->UnitId) ? $this->request->Admin_manageevent->UnitId : $this->request->UnitId;
            if (valid_id($this->data['CreateUnitId'])) {
                $unit = $this->Unit->get_unit($this->data['CreateUnitId']);
                $this->data['menu']['player'] = array( 'url' => UIR."Unit/index/{$this->data['CreateUnitId']}", 'display' => $unit['Unit']['Name'] );
                if ($this->data['LoggedIn']) {
                    $this->data['menu']['admin'] = array( 'url' => UIR."Admin/unit/{$this->data['CreateUnitId']}", 'display' => 'Admin Panel <i class="fas fa-cog"></i>', 'no-crumb' => 'no-crumb' );
                }
            }
        }
        if (valid_id($this->request->MundaneId) || valid_id($this->request->Admin_manageevent->CreateMundaneId)) {
            $this->load_model('Player');
            $this->data['CreateMundaneId'] = valid_id($this->request->Admin_manageevent->MundaneId) ? $this->request->Admin_manageevent->MundaneId : $this->request->MundaneId;
            if (valid_id($this->data['CreateMundaneId'])) {
                $player = $this->Player->fetch_player($this->data['CreateMundaneId']);
                $this->data['menu']['player'] = array( 'url' => UIR."Player/profile/{$this->data['CreateMundaneId']}", 'display' => $player['Persona'] );
                if ($this->data['LoggedIn']) {
                    $this->data['menu']['admin'] = array( 'url' => UIR."Admin/player/{$this->data['CreateMundaneId']}", 'display' => 'Admin Panel <i class="fas fa-cog"></i>', 'no-crumb' => 'no-crumb' );
                }
            }
        }
        if ($this->request->exists('Admin_manageevent')) {
            $this->data['Admin_manageevent'] = $this->request->Admin_manageevent->Request;
        }
    }

    public function createevent($post = null)
    {
        $this->load_model('Event');
        $this->request->save('Admin_event', true);
        if (valid_id($this->request->UnitId) || valid_id($this->request->Admin_event->CreateUnitId)) {
            $this->data['Events_list'] = $this->Event->GetEvents(array('UnitId' => valid_id($this->request->Admin_event->UnitId) ? $this->request->Admin_event->UnitId : $this->request->UnitId, 'LimitTo' => true));
            $this->data['EventIdSelector'] = 'UnitId';
        } elseif (valid_id($this->request->MundaneId) || valid_id($this->request->Admin_event->CreateMundaneId)) {
            $this->data['Events_list'] = $this->Event->GetEvents(array('MundaneId' => valid_id($this->request->Admin_event->MundaneId) ? $this->request->Admin_event->MundaneId : $this->request->MundaneId, 'LimitTo' => true));
            $this->data['EventIdSelector'] = 'MundaneId';
        }
        if (isset($this->session->park_id) && valid_id($this->session->park_id)) {
            $this->data['Events_list'] = $this->Event->GetEvents(array('ParkId' => $this->session->park_id, 'LimitTo' => false));
            $this->data['EventIdSelector'] = 'ParkId';
        } elseif (isset($this->session->kingdom_id) && valid_id($this->session->kingdom_id)) {
            $this->data['Events_list'] = $this->Event->GetEvents(array('KingdomId' => $this->session->kingdom_id, 'LimitTo' => true));
            $this->data['EventIdSelector'] = 'KingdomId';
        } else {
            $this->data['Events_list'] = array();
        }
        if ($this->request->exists('Admin_event')) {
            $this->data['Admin_event'] = $this->request->Admin_event->Request;
        }
    }

    public function authorization($post = null)
    {
        $this->load_model('Authorization');
        $this->load_model('Reports');
        if (strlen($post) > 0) {
            $this->request->save('Admin_authorization', true);
            if (!isset($this->session->user_id)) {
                header('Location: '.UIR.'Login/login/Admin/authorization');
                exit;
            } else {
                switch ($post) {
                    case 'Add':
                        $r = $this->Authorization->add_auth(array(
                                'Token' => $this->session->token,
                                'MundaneId' => $this->request->Admin_authorization->MundaneId,
                                'Type' => $this->request->Admin_authorization->AuthType,
                                'Id' => $this->request->Admin_authorization->Id,
                                'Role' => $this->request->Admin_authorization->AuthRole
                            ));
                        break;
                    case 'Remove':
                        $r = $this->Authorization->del_auth(array(
                                'Token' => $this->session->token,
                                'AuthorizationId' => $this->request->Admin_authorization->AuthorizationId
                            ));
                        break;
                }
                if ($r['Status'] == 0) {
                    $this->data['Message'] = "Authorization modified.";
                    $this->request->clear('Admin_authorization');
                } elseif ($r['Status'] == 5) {
                    header('Location: '.UIR.'Login');
                    exit;
                } else {
                    $this->data['Error'] = trim($r['Detail']) === '' ? $r['Error'] : ($r['Error'].':<p>'.$r['Detail']);
                }
            }
        }
        if ($this->request->exists('Admin_authorization')) {
            $this->data['Admin_authorization'] = $this->request->Admin_authorization->Request;
        }
        $auths = $this->Reports->get_authorization_list('ALL', 0, 'NonOfficers');
        $this->data['NonOfficerAuths'] = $auths['Authorizations'];
        $this->data['DisplayAll'] = true;
        $this->data['AuthTypes'] = array(
                'Park' => 'Park',
                'Kingdom' => 'Kingdom',
                'Event' => 'Event',
                'Unit' => 'Unit',
                'admin' => 'Administrator'
            );
        $this->data['AuthRoles'] = array(
                'create' => 'Create',
                'edit' => 'Edit',
                'admin' => 'Administrator'
            );
    }

    public function permissions($path = null)
    {
        $parts    = explode('/', $path ?? '');
        $type     = in_array($parts[0] ?? '', ['Kingdom', 'Park', 'Event']) ? $parts[0] : null;
        $id       = (int)preg_replace('/[^0-9]/', '', $parts[1] ?? '');
        $detailId = (int)preg_replace('/[^0-9]/', '', $parts[2] ?? '');
        $uid = (int)($this->session->user_id ?? 0);

        // Global ORK view — no type/id provided
        if (!$type || !$id) {
            // global.admin.grant is the key GetGlobalAdminGrants() checks, so its holders
            // may see who holds installation admin. Granting and revoking stay with true
            // all-zero admins (PermCanGrantAdmin): AuthorizationGate refuses anyone else.
            if (!$this->Authorization->has_permission_or_authority($uid, 'global.admin.grant', 'global', 0, AUTH_ADMIN)) {
                header('Location: ' . UIR . 'Admin');
                exit;
            }
            $this->data['PermCanGrantAdmin'] = $this->Authorization->has_authority($uid, AUTH_ADMIN, 0, AUTH_ADMIN);
            $this->load_model('AdminDashboard');
            $this->data['AdminAuths'] = $this->AdminDashboard->global_admin_grants((string) ($this->session->token ?? ''));
            $this->data['Kingdoms'] = $this->AdminDashboard->active_kingdoms_for_permissions();
            $this->template = 'Admin_permissions_global.tpl';
            return;
        }
        // Mirror Admin::permissionsgrid()/roles(): RBAC permission key first, legacy
        // authority row as the fallback (has_permission_or_authority() runs that fallback
        // itself). Gating on has_authority() alone shut an officer who holds *.auth.manage
        // through an RBAC role -- and who can therefore grant and revoke these very
        // permissions through KingdomAjax/ParkAjax/EventAjax addauth/removeauth -- out of
        // the page that shows what those grants do. All three scopes have a registry key,
        // so all three use the same key/scope/tier as the endpoints this page posts to.
        $permKey = $type === 'Kingdom' ? 'kingdom.auth.manage'
            : ($type === 'Park' ? 'park.auth.manage' : 'event.auth.manage');
        if (!$this->Authorization->has_permission_or_authority($uid, $permKey, strtolower($type), $id, AUTH_CREATE)) {
            $backUrl = $type === 'Event'
                ? UIR . 'Event/detail/' . $id . ($detailId ? '/' . $detailId : '')
                : UIR . ($type === 'Kingdom' ? 'Kingdom/profile/' : 'Park/profile/') . $id;
            header('Location: ' . $backUrl);
            exit;
        }

        $this->load_model('Reports');
        $this->template = 'Admin_permissions.tpl';

        if ($type === 'Kingdom') {
            $this->load_model('Kingdom');
            $info = $this->Kingdom->get_kingdom_shortinfo($id);
            $name = $info['Info']['KingdomInfo']['KingdomName'] ?? 'Kingdom ' . $id;
            $url  = UIR . 'Kingdom/profile/' . $id;
        } elseif ($type === 'Park') {
            $this->load_model('Park');
            $info = $this->Park->get_park_details($id);
            $name = $info['ParkInfo']['ParkName'] ?? 'Park ' . $id;
            $url  = UIR . 'Park/profile/' . $id;
        } else { // Event
            $this->load_model('Event');
            $info = $this->Event->get_event_details($id);
            $name = $info['Name'] ?? 'Event ' . $id;
            $url  = UIR . 'Event/detail/' . $id . ($detailId ? '/' . $detailId : '');
        }

        // All grants at this type+id level (officers + non-officers), including modified timestamp
        $this->load_model('AdminDashboard');
        $sessionToken = (string) ($this->session->token ?? '');
        $auths = $this->AdminDashboard->scoped_auths($type, $id, $sessionToken);

        // For kingdom pages: all park-level grants for every park in the kingdom
        $parkAuths = [];
        if ($type === 'Kingdom') {
            $parkAuths = $this->AdminDashboard->kingdom_park_auths($id, $sessionToken);
        }

        // For event pages: show inherited access (creator + park/kingdom grant holders)
        $eventCreator      = null;
        $inheritedParkAuths     = [];
        $inheritedKingdomAuths  = [];
        $inheritedParkName      = '';
        $inheritedKingdomName   = '';
        if ($type === 'Event') {
            $inherited = $this->AdminDashboard->event_inherited_permissions($id, $sessionToken);
            $eventCreator = $inherited['creator'];
            $inheritedParkAuths = $inherited['parkAuths'];
            $inheritedKingdomAuths = $inherited['kingdomAuths'];
            $inheritedParkName = $inherited['parkName'];
            $inheritedKingdomName = $inherited['kingdomName'];
            $evParkId = (int) ($inherited['parkId'] ?? 0);
            $evKingdomId = (int) ($inherited['kingdomId'] ?? 0);
        }

        // Set breadcrumbs from the actual entity, not the logged-in user's session kingdom/park
        unset($this->data['menu']['kingdom'], $this->data['menu']['park']);
        if ($type === 'Kingdom') {
            $this->data['menu']['kingdom'] = ['url' => $url, 'display' => $name];
        } elseif ($type === 'Park') {
            $this->data['menu']['park'] = ['url' => $url, 'display' => $name];
        } elseif ($type === 'Event') {
            if (!empty($evKingdomId)) {
                $this->data['menu']['kingdom'] = ['url' => UIR . 'Kingdom/profile/' . $evKingdomId, 'display' => $inheritedKingdomName];
            }
            if (!empty($evParkId)) {
                $this->data['menu']['park'] = ['url' => UIR . 'Park/profile/' . $evParkId, 'display' => $inheritedParkName];
            }
            $this->data['menu']['event'] = ['url' => $url, 'display' => $name];
        }

        $this->data['PermType']         = $type;
        $this->data['PermId']           = $id;
        $this->data['PermName']         = $name;
        $this->data['PermUrl']          = $url;
        $this->data['PermAuths']        = $auths;
        $this->data['PermParkAuths']    = $parkAuths;
        // Deliberately NOT global.admin.grant: that key is view-only, and
        // AuthorizationGate::GrantScopedAuthorization()/RevokeScopedAuthorization() hand
        // out or take away an admin row only for a true all-zero admin. For Type=admin,
        // HasAuthority() ignores the role, so this is the gate's own check.
        $this->data['PermCanGrantAdmin']      = $this->Authorization->has_authority($uid, AUTH_ADMIN, 0, AUTH_ADMIN);
        $this->data['PermEventCreator']       = $eventCreator;
        $this->data['PermInheritedParkAuths']    = $inheritedParkAuths;
        $this->data['PermInheritedKingdomAuths'] = $inheritedKingdomAuths;
        $this->data['PermInheritedParkName']     = $inheritedParkName;
        $this->data['PermInheritedKingdomName']  = $inheritedKingdomName;
    }

    public function permissionsgrid($path = null)
    {
        $parts = explode('/', $path ?? '');
        $type  = in_array($parts[0] ?? '', ['Kingdom', 'Park']) ? $parts[0] : null;
        $id    = (int)preg_replace('/[^0-9]/', '', $parts[1] ?? '');
        $uid   = (int)($this->session->user_id ?? 0);

        if (!$type || !$id) {
            header('Location: ' . UIR . 'Admin');
            exit;
        }

        // Mirror Admin::roles(), the sibling page that MANAGES exactly this data: RBAC
        // permission key first, legacy authority row as the fallback, global admin spelled
        // out. Gating on has_authority() alone shut an officer who holds *.auth.manage
        // through an RBAC role -- and can therefore grant these permissions -- out of the
        // read-only grid that shows what those grants do. The legacy tier stays AUTH_EDIT:
        // in HasAuthority() a CREATE row satisfies any request while an EDIT row satisfies
        // only AUTH_EDIT, so AUTH_EDIT is the weaker request. This read-only report
        // deliberately accepts it, where roles() -- which writes the same data -- demands
        // AUTH_CREATE.
        $permKey = $type === 'Kingdom' ? 'kingdom.auth.manage' : 'park.auth.manage';
        if (
            !$this->Authorization->has_permission_or_authority($uid, $permKey, strtolower($type), $id, AUTH_EDIT)
            && !$this->Authorization->has_authority($uid, AUTH_ADMIN, 0, AUTH_ADMIN)
        ) {
            header('Location: ' . UIR . 'Admin');
            exit;
        }

        // Breadcrumb context. Without this the theme's nav keeps whatever kingdom the
        // viewer last visited, so the grid for Kingdom 1 rendered under "The Kingdom of
        // Crystal Groves" while its own subtitle said Wetlands. The stale NAME is the
        // subtle half: kingdom_route()/park_route() only refill the name when the session
        // has none, so setting the id alone would relabel the right kingdom with the wrong
        // name. Clearing the cached names first makes each helper take its own direct-link
        // branch and re-read them for the kingdom this page is actually about.
        unset($this->session->kingdom_name);
        if ($type === 'Park') {
            unset($this->session->kingdom_id, $this->session->park_name);
            $this->park_route($id);
        } else {
            $this->kingdom_route($id);
        }

        // Roles are owned by a kingdom, so a park-scoped visit resolves to the park's
        // kingdom -- otherwise the grid would list nothing for half its callers.
        // A park visit is labelled with BOTH names: the park it was reached from and the
        // kingdom that actually owns the roles. Naming only the park read as "these are
        // the roles grantable at my park", which is the one thing the page is not saying.
        $kingdomId = $id;
        $scopeName = '';
        $kingdomName = '';
        if ($type === 'Park') {
            $this->load_model('Park');
            $parkInfo = $this->Park->get_park_info($id);
            $scopeName = (string)($parkInfo['ParkInfo']['ParkName'] ?? '');
            // The park lookup already carries the owning kingdom; a second round trip
            // through KingdomProfile->park_kingdom_id() asked for a value in hand.
            $kingdomId = (int)($parkInfo['ParkInfo']['KingdomId'] ?? 0);
            if ($kingdomId <= 0) {
                header('Location: ' . UIR . 'Admin');
                exit;
            }
        }
        $this->load_model('Kingdom');
        $kingdomInfo = $this->Kingdom->get_kingdom_details($kingdomId);
        $kingdomName = (string)($kingdomInfo['KingdomInfo']['KingdomName'] ?? '');
        if ($type !== 'Park') {
            $scopeName = $kingdomName;
        }

        // This page used to render a 1,238-line hand-written mock-up with no PHP in it:
        // every role column and every check mark was invented, on an auth-gated page a
        // kingdom would reasonably read as a statement about its own roles. It now shows
        // the real registry against this kingdom's real role mappings.
        $this->load_model('RBACService');
        $matrix = $this->RBACService->GetPermissionMatrix($kingdomId);

        $this->data['PgScopeType']  = $type;
        $this->data['PgScopeId']    = $id;
        $this->data['PgScopeName']  = $scopeName;
        $this->data['PgKingdomName'] = $kingdomName;
        $this->data['PgRoles']      = $matrix['Roles'] ?? [];
        $this->data['PgGranted']    = $matrix['Granted'] ?? [];
        $this->data['PgPermissions'] = $this->RBACService->GetAllPermissions();

        $this->template = '../revised-frontend/Admin_permissions_grid.tpl';
    }

    /**
     * Is this player-action request an AJAX call that wants a JSON verdict?
     *
     * Two conditions, both required, both impossible for a browser navigation:
     * a POST, and an explicit Ajax=1 field in the POST BODY (not $_REQUEST --
     * $_GET must never be able to turn a page load into a JSON response, and
     * $_REQUEST merges the two). Request::restore(), the only code path that
     * could ever refill $_POST from a previous request, has no callers.
     *
     * Deliberately not X-Requested-With: jQuery sets that header automatically on
     * every $.ajax()/$.post(), so keying on it would silently convert callers
     * that still expect HTML.
     *
     * @return bool
     */
    private function is_ajax_player_action()
    {
        return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
            && isset($_POST['Ajax'])
            && (string) $_POST['Ajax'] === '1';
    }

    /** An AJAX dues post from someone who may manage dues at the player's park. */
    private function is_dues_keeper_post(int $uid, string $action, int $parkId): bool
    {
        return in_array($action, ['adddues', 'revokedues'], true)
            && $this->is_ajax_player_action()
            && $this->daily_capabilities($uid, 'park', $parkId)['CanManageDues'];
    }

    public function player($id)
    {
        logtrace("player call", $_REQUEST);
        $this->load_model('Player');
        $this->load_model('Award');
        $this->load_model('Unit');
        $this->load_model('Pronoun');

        $params = explode('/', $id);
        $id = (int) $params[0];
        if (count($params) > 1) {
            $action = $params[1];
        }
        if (count($params) > 2) {
            $roastbeef = $params[2];
        }
        if (count($params) > 3) {
            $detail_param = $params[3];
        }

        // Page-level authority gate. This page had none at all: it renders the
        // dues Add form, the Player Details form (Password / Username / Active /
        // Restricted) and live Revoke links against another player's dues, and
        // any visitor -- logged out or a plain non-officer -- was shown the whole
        // administrative surface for any player. The individual POSTs were
        // rejected server-side, so this was exposure and a misleading affordance
        // rather than a breach, but the page should never have rendered.
        //
        // The bare redirect below also had no exit(), so an unauthenticated
        // request received a 302 *and* the entire 136 KB admin page body --
        // given name, surname, email. A browser follows the redirect and hides
        // it; curl gets everything.
        $_uid = isset($this->session->user_id) ? (int)$this->session->user_id : 0;
        if ($_uid <= 0) {
            // An AJAX save must be told WHY. fetch() follows the 302 below to a 200
            // HTML login page, which is indistinguishable from a successful save to
            // anything reading resp.ok.
            if ($this->is_ajax_player_action()) {
                header('Content-Type: application/json');
                echo json_encode(['status' => 5, 'error' => 'Your session has expired. Log in again and retry.']);
                exit;
            }
            header('Location: ' . UIR . "Login/login/Admin/player/$id");
            exit;
        }
        $_target = $this->Player->fetch_player($id);
        $_target_park = (int)($_target['ParkId'] ?? 0);
        $_target_kingdom = (int)($_target['KingdomId'] ?? 0);
        // Self-service exception: the Player-profile modal posts both photo/
        // heraldry changes (Update='Update Media') and account-detail edits —
        // persona, username, email, password, pronoun, name-visibility —
        // (Update='Update Details') HERE. The domain layer authorizes both
        // self-edits itself: SetImage/SetHeraldry for media, and UpdatePlayer
        // for details, which re-checks authority per admin-only field
        // (Active, ParkMemberSince, ReeveQualified/CorporaQualified, dues) so
        // a self-post can only ever touch its own account's own-editable
        // fields. SetWaiver still requires park authority, so the waiver arm
        // of the media form stays officer-only. Without this carve-out the
        // gate 302s a non-officer's own edit, fetch() follows the redirect to
        // a 200, and the modal reports success while nothing was saved —
        // e.g. a password change that "looks" like it took but the old
        // temporary password (and the expiry banner) never goes away.
        $_is_self_post = ($_uid === $id
            && isset($action) && $action === 'update'
            && in_array($this->request->Update, ['Update Media', 'Update Details'], true));
        // A Legend's account and media are editable only by kingdom officers and ORK admins.
        $this->load_model('Legend');
        if ($this->Legend->blocks_edit($_uid, $id)) {
            header('Location: ' . UIR . 'Player/profile/' . $id);
            exit;
        }
        // A Treasurer keeps dues without player.edit. Only the dues modal's own AJAX posts
        // pass, which answer JSON and never render this page; add_dues / revoke_dues make
        // the same check again.
        $_is_dues_post = $this->is_dues_keeper_post($_uid, (string)($action ?? ''), $_target_park);
        // The capability is player.edit, gated the same way KingdomAjax::suspendplayer
        // gates it: the RBAC key first, the legacy authority row as the fallback. Without
        // the key an officer whose only standing is an RBAC grant of player.edit was
        // redirected off the whole page despite holding exactly the capability it needs.
        // The global-admin arm is AUTH_ADMIN against AUTH_ADMIN, matching every other
        // global-admin check in this file -- at AUTH_EDIT an EDIT-tier admin row opened
        // any player's admin console.
        if (!$_is_self_post
            && !$_is_dues_post
            && !$this->Authorization->has_authority($_uid, AUTH_ADMIN, 0, AUTH_ADMIN)
            && !(valid_id($_target_park) && $this->Authorization->has_permission_or_authority($_uid, 'player.edit', 'park', $_target_park, AUTH_EDIT))
            && !(valid_id($_target_kingdom) && $this->Authorization->has_permission_or_authority($_uid, 'player.edit', 'kingdom', $_target_kingdom, AUTH_EDIT))) {
            // Same reason as the logged-out gate: without this an unauthorised
            // officer's Add Award fetch() follows this redirect to the player
            // profile, gets a 200, and the modal reports "Award added!".
            if ($this->is_ajax_player_action()) {
                header('Content-Type: application/json');
                echo json_encode(['status' => 5, 'error' => 'You do not have permission to change this player\'s record.']);
                exit;
            }
            header('Location: ' . UIR . 'Player/profile/' . $id);
            exit;
        }

        $thePlayerDetails = $this->Player->fetch_player_details($id);
        if (strlen($action) > 0) {
            $this->request->save('Admin_player', true);
            $r = array('Status' => 0);
            if (!isset($this->session->user_id)) {
                header('Location: '.UIR."Login/login/Admin/player/$id");
                exit;
            } else {
                switch ($action) {
                    case 'updateclasses':
                        $class_update = array();
                        if (is_array($this->request->Reconciled)) {
                            foreach ($this->request->Reconciled as $class_id => $qty) {
                                if ($thePlayerDetails['Classes'][$class_id]['Reconciled'] != $qty) {
                                    $class_update[] = array( 'ClassId' => $class_id, 'Quantity' => $qty );
                                }
                            }
                            $this->Player->update_class_reconciliation(array( 'Token' => $this->session->token, 'MundaneId' => $id, 'Reconcile' => $class_update ));
                        }
                        break;
                    case 'update':
                        // RemoveDues is officer-only. The self-service carve-out above lets a
                        // player POST their own photo/heraldry with no officer authority; this
                        // branch is not scoped to Update='Update Details', so without the
                        // guard the same request could also revoke the player's own dues.
                        if (!$_is_self_post && $this->request->RemoveDues == 'Revoke Dues') {
                            $this->load_model('Treasury');
                            $this->Treasury->RemoveLastDuesPaid(array(
                                    'MundaneId' => $id,
                                    'Token' => $this->session->token
                                ));
                        }
                        if ($this->request->Update == 'Update Media') {
                            // SetHeraldry/SetWaiver/SetImage/one_shot each returned a status
                            // that was thrown away, so a domain-layer rejection was invisible to
                            // BOTH $r and data['Error'] and the request reported success having
                            // written nothing. Record the FIRST failure so a later successful
                            // file in the same multi-file upload cannot mask an earlier one.
                            $mediaFailure = null;
                            if ($_FILES['Heraldry']['size'] > 0 && !Common::supported_mime_types($_FILES['Heraldry']['type'])) {
                                // Previously skipped in silence: an unsupported type fell through every
                                // arm, wrote nothing, and the request still reported success.
                                $this->data['Error'] = 'Upload Error: that file type is not supported for the heraldry.';
                            }
                            if ($_FILES['Heraldry']['size'] > 0 && Common::supported_mime_types($_FILES['Heraldry']['type'])) {
                                if ((int) $_FILES['Heraldry']['size'] / 1.333 > 465000) {
                                    $this->data['Error'] = 'Image Error: File size is too large.';
                                    $r['Status'] = null;
                                } else {
                                    if (is_dir(DIR_TMP) && is_writable(DIR_TMP)) {
                                        if (move_uploaded_file($_FILES['Heraldry']['tmp_name'], DIR_TMP . sprintf("h_%06d", $id))) {
                                            $h_im = file_get_contents(DIR_TMP . sprintf("h_%06d", $id));
                                            $h_imdata = base64_encode($h_im);
                                            $mediaResult = $this->Player->SetHeraldry(array(
                                                'MundaneId' => $id,
                                                'Heraldry' => strlen($h_imdata) > 0 ? $h_imdata : null,
                                                'HeraldryMimeType' => strlen($h_imdata) > 0 ? $_FILES['Heraldry']['type'] : '',
                                                'Token' => $this->session->token
                                            ));
                                            if ($mediaFailure === null && is_array($mediaResult) && (int) ($mediaResult['Status'] ?? 0) !== 0) {
                                                $mediaFailure = $mediaResult;
                                            }
                                        }
                                    } else {
                                        die('TMP_DIR is not writable.');
                                    }
                                }
                            }
                            if ($_FILES['Waiver']['size'] > 0 && !Common::supported_mime_types($_FILES['Waiver']['type'])) {
                                // Previously skipped in silence: an unsupported type fell through every
                                // arm, wrote nothing, and the request still reported success.
                                $this->data['Error'] = 'Upload Error: that file type is not supported for the waiver.';
                            }
                            if ($_FILES['Waiver']['size'] > 0 && Common::supported_mime_types($_FILES['Waiver']['type'])) {
                                if (move_uploaded_file($_FILES['Waiver']['tmp_name'], DIR_TMP . sprintf("w_%06d", $id))) {
                                    $w_im = file_get_contents(DIR_TMP . sprintf("w_%06d", $id));
                                    $w_imdata = base64_encode($w_im);
                                    $mediaResult = $this->Player->SetWaiver(array(
                                        'MundaneId' => $id,
                                        'HasImage' => strlen($pi_imdata),
                                        'Waivered' => strlen($w_imdata),
                                        'Waiver' => strlen($w_imdata) > 0 ? $w_imdata : null,
                                        'WaiverMimeType' => strlen($w_imdata) > 0 ? $_FILES['Waiver']['type'] : '',
                                        'Token' => $this->session->token
                                    ));
                                    if ($mediaFailure === null && is_array($mediaResult) && (int) ($mediaResult['Status'] ?? 0) !== 0) {
                                        $mediaFailure = $mediaResult;
                                    }
                                }
                            }
                            if ($_FILES['PlayerImage']['size'] > 0 && !Common::supported_mime_types($_FILES['PlayerImage']['type'])) {
                                // Previously skipped in silence: an unsupported type fell through every
                                // arm, wrote nothing, and the request still reported success.
                                $this->data['Error'] = 'Upload Error: that file type is not supported for the player photo.';
                            }
                            if ($_FILES['PlayerImage']['size'] > 0 && Common::supported_mime_types($_FILES['PlayerImage']['type'])) {
                                if ((int) $_FILES['PlayerImage']['size'] * 1.333 > 465000) {
                                    $this->data['Error'] = 'Image Error: File size is too large.';
                                    $r['Status'] = null;
                                } else {
                                    if (move_uploaded_file($_FILES['PlayerImage']['tmp_name'], DIR_TMP . sprintf("pi_%06d", $id))) {
                                        $pi_im = file_get_contents(DIR_TMP . sprintf("pi_%06d", $id));
                                        $pi_imdata = base64_encode($pi_im);
                                        $mediaResult = $this->Player->SetImage(array(
                                            'MundaneId' => $id,
                                            'HasImage' => strlen($pi_imdata),
                                            'Image' => strlen($pi_imdata) > 0 ? $pi_imdata : null,
                                            'ImageMimeType' => strlen($pi_imdata) > 0 ? $_FILES['PlayerImage']['type'] : '',
                                            'Token' => $this->session->token
                                        ));
                                        if ($mediaFailure === null && is_array($mediaResult) && (int) ($mediaResult['Status'] ?? 0) !== 0) {
                                            $mediaFailure = $mediaResult;
                                        }
                                    }
                                }
                            }
                            if ($_FILES['PlayerFace']['size'] > 0 && !Common::supported_mime_types($_FILES['PlayerFace']['type'])) {
                                // Previously skipped in silence: an unsupported type fell through every
                                // arm, wrote nothing, and the request still reported success.
                                $this->data['Error'] = 'Upload Error: that file type is not supported for the profile face image.';
                            }
                            if ($_FILES['PlayerFace']['size'] > 0 && Common::supported_mime_types($_FILES['PlayerFace']['type'])) {
                                if (move_uploaded_file($_FILES['PlayerFace']['tmp_name'], DIR_TMP . sprintf("fi_%06d", $id))) {
                                    $face_im = file_get_contents(DIR_TMP . sprintf("fi_%06d", $id));
                                    $face_imdata = base64_encode($face_im);
                                    $one = $this->Player->one_shot([
                                        'Token' => $this->session->token,
                                        'MundaneId' => $id,
                                        'Base64FaceImage' => $face_imdata
                                        ]);
                                    if ($mediaFailure === null && is_array($one) && (int) ($one['Status'] ?? 0) !== 0) {
                                        $mediaFailure = $one;
                                    }
                                    unlink(DIR_TMP . sprintf("fi_%06d", $id));
                                }
                            }
                            if ($mediaFailure !== null) {
                                // The shared post-switch block turns a non-zero $r['Status'] into
                                // data['Error'], which is what the Ajax envelope reports.
                                $r = $mediaFailure;
                            }
                        }
                        if ($this->request->Update == 'Update Details') {
                            if (valid_id($this->request->Admin_player->DuesSemesters)) {
                                $this->load_model('Treasury');
                                $duespaid = $this->Treasury->DuesPaidToPark(array(
                                    'Token' => $this->session->token,
                                    'MundaneId' => $id,
                                    'TransactionDate' => $this->request->Admin_player->DuesDate,
                                    'Semesters' => $this->request->Admin_player->DuesSemesters
                                ));
                                if ($duespaid['Status'] > 0) {
                                    $this->data['Message'] .= 'Problem adding dues: ' . print_r($duespaid['Detail'], true);
                                }
                            }
                            $r = $this->Player->update_player(array(
                                    'MundaneId' => $id,
                                    'GivenName' =>  html_decode($this->request->Admin_player->GivenName),
                                    'Surname' =>  html_decode($this->request->Admin_player->Surname),
                                    'Persona' =>  html_decode($this->request->Admin_player->Persona),
                                    'PronounId' =>  $this->request->Admin_player->PronounId,
                                    'PronounCustom' =>  $this->request->Admin_player->PronounCustom,
                                    'UserName' =>  html_decode($this->request->Admin_player->UserName),
                                    'Password' =>  $this->request->Admin_player->Password == $this->request->Admin_player->PasswordAgain ? $this->request->Admin_player->Password : null,
                                    'Email' =>  html_decode($this->request->Admin_player->Email),
                                    'Restricted' =>  $this->request->Admin_player->Restricted == 'Restricted' ? 1 : 0,
                                    'BasicFonts' =>  $this->request->Admin_player->BasicFonts == 'BasicFonts' ? 1 : 0,
                                    'DyslexiaFonts' =>  $this->request->Admin_player->DyslexiaFonts == 'DyslexiaFonts' ? 1 : 0,
                                    'Active' =>  $this->request->Admin_player->Active == 'Active' ? 1 : 0,
                                    'ParkMemberSince' => $this->request->Admin_player->ParkMemberSince,
                                    'HasImage' => strlen($pi_imdata),
                                    'Image' => strlen($pi_imdata) > 0 ? $pi_imdata : null,
                                    'ImageMimeType' => strlen($pi_imdata) > 0 ? $_FILES['PlayerImage']['type'] : '',
                                    'Heraldry' => strlen($h_imdata) > 0 ? $h_imdata : null,
                                    'HeraldryMimeType' => strlen($h_imdata) > 0 ? $_FILES['Heraldry']['type'] : '',
                                    'Waivered' => $this->request->Admin_player->Waivered == 'Waivered' || strlen($w_imdata),
                                    'Waiver' => strlen($w_imdata) > 0 ? $w_imdata : null,
                                    'WaiverMimeType' => strlen($w_imdata) > 0 ? $_FILES['Waiver']['type'] : '',
                                    'ReeveQualified' => array_key_exists('ReeveQualified', $_POST) ? (($this->request->Admin_player->ReeveQualified == 1) ? 1 : 0) : null,
                                    'ReeveQualifiedUntil' => array_key_exists('ReeveQualifiedUntil', $_POST) ? (($v = $this->request->Admin_player->ReeveQualifiedUntil) && strlen($v) > 0 && $v !== '0000-00-00' && ($ts = strtotime($v)) && $ts > 0 ? date('Y-m-d', $ts) : null) : null,
                                    'CorporaQualified' => array_key_exists('CorporaQualified', $_POST) ? (($this->request->Admin_player->CorporaQualified == 1) ? 1 : 0) : null,
                                    'CorporaQualifiedUntil' => array_key_exists('CorporaQualifiedUntil', $_POST) ? (($v = $this->request->Admin_player->CorporaQualifiedUntil) && strlen($v) > 0 && $v !== '0000-00-00' && ($ts = strtotime($v)) && $ts > 0 ? date('Y-m-d', $ts) : null) : null,
                                    'Token' => $this->session->token
                                ));
                            if ($this->request->Admin_player->Password != $this->request->Admin_player->PasswordAgain) {
                                $this->data['Error'] = 'Passwords do not match.';
                            }
                        }
                        break;
                    case 'removeheraldry':
                        $this->Player->RemoveHeraldry(['MundaneId' => $id, 'Token' => $this->session->token]);
                        break;
                    case 'removepicture':
                        $this->Player->RemoveImage(['MundaneId' => $id, 'Token' => $this->session->token]);
                        break;
                    case 'addaward':
                        if (!valid_id($id)) {
                            $this->reject_award_grant('You must choose a recipient. Award not added!');
                            break;
                        }
                        if (!valid_id($this->request->Admin_player->KingdomAwardId)) {
                            $this->reject_award_grant('You must choose an award. Award not added!');
                            break;
                        }
                        if (!valid_id($this->request->Admin_player->GivenById)) {
                            $this->reject_award_grant('Who gave this award? Award not added!');
                            break;
                        }
                        // "Where given" is required. Player::AddAward enforces it for
                        // every grant path; this pre-check only gives the kingdom and
                        // park Enter Awards modals (knDoSave / pkDoSave) a friendlier
                        // message.
                        if (!valid_id($this->request->Admin_player->ParkId)
                            && !valid_id($this->request->Admin_player->KingdomId)) {
                            $this->reject_award_grant('Where was this award given? Choose a location from the list. Award not added!');
                            break;
                        }
                        // "Give from rec" forms send the source rec. A Monarchy Only rec's
                        // reason is never a public award note: a tab opened while the rec
                        // was public pre-filled it, so the one publishing gate blanks it
                        // (a rec id that is not about this recipient is ignored). The
                        // header (sent only once the award is saved) lets the form say so
                        // without a dialog.
                        $awardNote    = (string)$this->request->Admin_player->Note;
                        $sourceRec    = (int)($_POST['RecommendationsId'] ?? 0);
                        $noteWithheld = false;
                        if ($sourceRec > 0 && trim($awardNote) !== '') {
                            $gatedNote = $this->Player->publishable_award_note($awardNote, $sourceRec, (int)$id);
                            if ($gatedNote !== $awardNote) {
                                $noteWithheld = true;
                                $awardNote    = $gatedNote;
                            }
                        }
                        $r = $this->Player->add_player_award(array(
                                'Token' => $this->session->token,
                                'RecipientId' => $id,
                                'KingdomAwardId' => $this->request->Admin_player->KingdomAwardId,
                                'CustomName' => $this->request->Admin_player->AwardName,
                                'AliasAwardId' => $this->request->Admin_player->AliasAwardId ?? 0,
                                'Rank' => $this->request->Admin_player->Rank,
                                'ZodiacMonth' => (int) ($this->request->Admin_player->ZodiacMonth ?? 0),
                                'Date' => $this->request->Admin_player->Date,
                                'GivenById' => $this->request->Admin_player->GivenById,
                                'Note' => $awardNote,
                                'ParkId' => valid_id($this->request->Admin_player->ParkId) ? $this->request->Admin_player->ParkId : 0,
                                'KingdomId' => valid_id($this->request->Admin_player->KingdomId) ? $this->request->Admin_player->KingdomId : 0,
                                'EventId' => valid_id($this->request->Admin_player->EventId) ? $this->request->Admin_player->EventId : 0,
                                // The lib closes this rec as GRANTED only when the award
                                // just saved backs it (Player::close_recommendation_as_granted);
                                // the client never claims "granted" itself.
                                'RecommendationsId' => $sourceRec
                            ));
                        // add_player_award returns the FLAT shape: Status 0 = saved.
                        if ($noteWithheld && (int)($r['Status'] ?? 1) === 0 && !headers_sent()) {
                            header('X-Ork-Note-Withheld: 1');
                        }
                        // The page body is a rendered admin page, so knDoSave / pkDoSave
                        // read the rec outcome from headers: Closed 1 = the rec is now
                        // granted; Closed 0 + Error = it was left open, and why.
                        if ($sourceRec > 0 && (int)($r['Status'] ?? 1) === 0 && isset($r['RecClosed']) && !headers_sent()) {
                            header('X-Ork-Rec-Closed: ' . (!empty($r['RecClosed']) ? '1' : '0'));
                            if (!empty($r['RecError'])) {
                                header('X-Ork-Rec-Error: ' . preg_replace('/[^\x20-\x7E]/', ' ', (string)$r['RecError']));
                            }
                        }
                        if ((int)($r['Status'] ?? 1) === 0) {
                            $this->emit_award_grant_followups($r, (int)$id, $sourceRec);
                        }
                        break;
                    case 'deleteaward':
                        $r = $this->Player->delete_player_award(array(
                                'Token' => $this->session->token,
                                'AwardsId' => $roastbeef,
                                'RecipientId' => $id
                            ));
                        break;
                    case 'revokeaward':
                        $r = $this->Player->revoke_player_award(array(
                                'Token' => $this->session->token,
                                'AwardsId' => $roastbeef,
                                'RecipientId' => $id,
                                'Revocation' => $detail_param
                            ));
                        break;
                    case 'revokeallawards':
                        $r = $this->Player->revoke_all_awards(array(
                                'Token' => $this->session->token,
                                'MundaneId' => $id,
                                'Revocation' => $roastbeef
                            ));
                        break;
                    case 'updateaward':
                        // "Where given" is required on an edit too. Player::UpdateAward enforces
                        // it; this pre-check lets the profile's Edit Award dialog, which
                        // never reads the rendered page, see the refusal as a header.
                        if (!valid_id($this->request->Admin_player->ParkId)
                            && !valid_id($this->request->Admin_player->KingdomId)
                            && !valid_id($this->request->Admin_player->EventId)) {
                            $this->reject_award_grant('Where was this award given? Choose a location from the list. Award not saved!');
                            break;
                        }
                        $r = $this->Player->update_player_award(array(
                                'Token' => $this->session->token,
                                'AwardsId' => $roastbeef,
                                'RecipientId' => $id,
                                'AwardId' => $this->request->Admin_player->AwardId,
                                'CustomName' => $this->request->Admin_player->AwardName ?? '',
                                'AliasAwardId' => $this->request->Admin_player->AliasAwardId ?? 0,
                                'Rank' => $this->request->Admin_player->Rank,
                                'ZodiacMonth' => (int) ($this->request->Admin_player->ZodiacMonth ?? 0),
                                'Date' => $this->request->Admin_player->Date,
                                'GivenById' => $this->request->Admin_player->GivenById,
                                'Note' => $this->request->Admin_player->Note,
                                'ParkId' => valid_id($this->request->Admin_player->ParkId) ? $this->request->Admin_player->ParkId : 0,
                                'KingdomId' => valid_id($this->request->Admin_player->KingdomId) ? $this->request->Admin_player->KingdomId : 0,
                                'EventId' => valid_id($this->request->Admin_player->EventId) ? $this->request->Admin_player->EventId : 0
                            ));
                        break;
                    case 'reconcileaward':
                        // "Where given" is required on an edit too. Player::ReconcileAward enforces
                        // it; this pre-check lets the profile's Edit Award dialog, which
                        // never reads the rendered page, see the refusal as a header.
                        if (!valid_id($this->request->Admin_player->ParkId)
                            && !valid_id($this->request->Admin_player->KingdomId)
                            && !valid_id($this->request->Admin_player->EventId)) {
                            $this->reject_award_grant('Where was this award given? Choose a location from the list. Award not saved!');
                            break;
                        }
                        $reconcile_params = array(
                                'Token' => $this->session->token,
                                'AwardsId' => $roastbeef,
                                'KingdomAwardId' => $this->request->Admin_player->KingdomAwardId,
                                'Rank' => $this->request->Admin_player->Rank,
                                'ZodiacMonth' => (int) ($this->request->Admin_player->ZodiacMonth ?? 0),
                                'Date' => $this->request->Admin_player->Date,
                                'GivenById' => $this->request->Admin_player->GivenById,
                                'Note' => $this->request->Admin_player->Note,
                                'ParkId' => valid_id($this->request->Admin_player->ParkId) ? $this->request->Admin_player->ParkId : 0,
                                'KingdomId' => valid_id($this->request->Admin_player->KingdomId) ? $this->request->Admin_player->KingdomId : 0,
                                'EventId' => valid_id($this->request->Admin_player->EventId) ? $this->request->Admin_player->EventId : 0
                        );
                        $r = $this->Player->reconcile_player_award($reconcile_params);
                        break;
                    case 'quitunit':
                        $r = $this->Unit->retire_unit_member(array('UnitId' => $id, 'UnitMundaneId' => $roastbeef, 'Token' => $this->session->token));
                        break;
                    case 'deletenote':
                        $r = $this->Player->remove_note(array('NotesId' => $roastbeef, 'MundaneId' => $id, 'Token' => $this->session->token ));
                        break;
                    case 'adddues':
                        if (!valid_id($id)) {
                            $this->data['Error'] = 'Invalid player selection, please try again.';
                            break;
                        }
                        if (!valid_id($this->request->Admin_player->KingdomId)) {
                            $this->data['Error'] = 'Invalid Kingdom, please try again.';
                            break;
                        }
                        $r = $this->Player->add_dues(array(
                                'Token' => $this->session->token,
                                'MundaneId' => $id,
                                'ParkId' => valid_id($this->request->Admin_player->ParkId) ? $this->request->Admin_player->ParkId : 0,
                                'KingdomId' => valid_id($this->request->Admin_player->KingdomId) ? $this->request->Admin_player->KingdomId : 0,
                                'DuesFrom' => $this->request->Admin_player->DuesFrom,
                                'Terms' => $this->request->Admin_player->Terms,
                                'Months' => $this->request->Admin_player->Months,
                                'DuesPeriodType' => $this->request->Admin_player->DuesPeriodType,
                                'DuesForLife' => $this->request->Admin_player->DuesForLife
                            ));
                        break;
                    case 'revokedues':
                        $r = $this->Player->revoke_dues(array(
                            'Token' => $this->session->token,
                            'DuesId' => $roastbeef,
                        ));
                        break;
                }
                if (strlen($this->data['Error']) == 0) {
                    if ($r['Status'] == 0) {
                        $this->data['Message'] .= 'Player has been updated:<blockquote>' . $r['Detail'] . '</blockquote>';
                        $this->request->clear('Admin_player');
                    } elseif ($r['Status'] == 5) {
                        $this->no_authorization("Admin/player/$id");
                    } else {
                        $this->data['Error'] = trim($r['Detail']) === '' ? $r['Error'] : ($r['Error'].':<p>'.$r['Detail']);
                    }
                }

                // AJAX callers get the verdict, not a 200-with-an-HTML-page.
                //
                // Everything above reports failure by setting $this->data['Error']
                // and falling through to render the full admin page -- with HTTP
                // 200. no_authorization() does the same for a logged-in caller
                // without rights. Four fetch()es in revised.js (the Kingdom, Player
                // and Park Add Award modals and the Player edit-award modal) used to
                // branch on resp.ok alone, so an unauthorised officer, a Rule-1
                // ladder rejection and an invalid-month rejection all rendered
                // "Award added!" with nothing written to the database.
                //
                // DETECTION IS DELIBERATELY NARROW. This method also serves real page
                // loads and half a dozen plain <form method=post> submits from
                // Admin_player.tpl, and a controller that stops rendering its page is
                // far worse than a modal that over-reports success. So the branch
                // requires an explicit Ajax=1 field in $_POST, which only those four
                // fetch bodies send. A browser navigation (GET, no body) can never
                // satisfy it, nor can any existing form or link on the page. It is
                // NOT keyed on X-Requested-With: jQuery sets that header on every
                // $.ajax call, which would flip other callers to JSON without their
                // knowing.
                //
                // Shape matches the *Ajax controllers ({status, error}, status 0 =
                // success, 5 = no authorization) so the two conventions in this
                // codebase converge instead of diverging further.
                if ($this->is_ajax_player_action()) {
                    header('Content-Type: application/json');
                    // data['Error'] is the single source of truth for "did this fail",
                    // because the validation arms above set it and break without ever
                    // touching $r.
                    if (trim((string) ($this->data['Error'] ?? '')) !== '') {
                        $ajax_status = (int) ($r['Status'] ?? 1);
                        $ajax_detail = trim((string) ($r['Detail'] ?? ''));
                        // Prefer Detail: that is the specific sentence a domain
                        // rejection wrote ("... is a ranked award — choose a rank").
                        // data['Error'] glues the generic Error onto it with ':<p>'
                        // for the page render, which flattens into a run-on line in a
                        // modal. Only trust Detail when $r actually reported a
                        // failure -- a validation arm leaves $r at Status 0 and any
                        // Detail there belongs to an unrelated earlier call.
                        $ajax_error = ($ajax_status !== 0 && $ajax_detail !== '')
                            ? $ajax_detail
                            : trim(strip_tags((string) $this->data['Error']));
                        // Never report an error under a success status.
                        echo json_encode([
                            'status' => $ajax_status === 0 ? 1 : $ajax_status,
                            'error' => $ajax_error,
                        ]);
                    } else {
                        echo json_encode([
                            'status' => 0,
                            'message' => trim(strip_tags((string) ($this->data['Message'] ?? ''))),
                        ]);
                    }
                    exit;
                }
            }
        } else {
            $this->request->clear('Admin_player');
        }

        if ($this->request->exists('Admin_player')) {
            $this->data['Admin_player'] = $this->request->Admin_player->Request;
        }
        $this->data['KingdomId'] = $this->session->kingdom_id;
        $this->data['KingdomConfig'] = Common::get_configs($this->session->kingdom_id);
        $this->data['AwardOptions'] = $this->Award->fetch_award_option_list($this->session->kingdom_id, 'Awards');
        $this->data['OfficerOptions'] = $this->Award->fetch_award_option_list($this->session->kingdom_id, 'Officers');
        $this->data['Player'] = $this->Player->fetch_player($id);

        // Preload Kingdom and Park Monarch/Regent for GivenBy autocomplete
        $this->load_model('Kingdom');
        $this->load_model('Park');
        $preloadOfficers = array();
        $kingdomOfficers = $this->Kingdom->get_officers($this->session->kingdom_id, $this->session->token);
        if (is_array($kingdomOfficers)) {
            foreach ($kingdomOfficers as $officer) {
                if (in_array($officer['OfficerRoleKey'] ?? '', array('monarch', 'regent'), true) && $officer['MundaneId'] > 0) {
                    $preloadOfficers[] = array('MundaneId' => $officer['MundaneId'], 'Persona' => $officer['Persona'], 'Role' => 'Kingdom ' . $officer['OfficerRole']);
                }
            }
        }
        $parkId = $this->data['Player']['ParkId'];
        if (valid_id($parkId)) {
            $parkOfficers = $this->Park->get_officers($parkId, $this->session->token);
            if (is_array($parkOfficers)) {
                foreach ($parkOfficers as $officer) {
                    if (in_array($officer['OfficerRoleKey'] ?? '', array('monarch', 'regent'), true) && $officer['MundaneId'] > 0) {
                        $preloadOfficers[] = array('MundaneId' => $officer['MundaneId'], 'Persona' => $officer['Persona'], 'Role' => 'Park ' . $officer['OfficerRole']);
                    }
                }
            }
        }
        $this->data['PreloadOfficers'] = $preloadOfficers;
        $this->data['PronounOptions'] = $this->Pronoun->fetch_pronoun_option_list($this->data['Player']['PronounId']);
        $this->data['PronounList'] = $this->Pronoun->fetch_pronoun_list();
        $this->data['Details'] = $this->Player->fetch_player_details($id);
        $this->data['Notes'] = $this->Player->get_notes($id);
        $this->data['Dues'] = $this->Player->get_dues($id);
        $this->data['Units'] = $this->Unit->get_unit_list(array( 'MundaneId' => $id, 'IncludeCompanies' => 1, 'IncludeHouseHolds' => 1, 'IncludeEvents' => 1, 'ActiveOnly' => 1, 'Lightweight' => 1 ));
        if ($this->data['LoggedIn']) {
            $this->data['menu']['admin'] = array( 'url' => UIR."Admin/player/$id", 'display' => 'Admin Panel <i class="fas fa-cog"></i>', 'no-crumb' => 'no-crumb' );
        }
        $this->data['menu']['player'] = array( 'url' => UIR."Player/profile/$id", 'display' => $this->data['Player']['Persona'] );
        $this->data[ 'page_title' ] = "Admin: " . $this->data['Player']['Persona'];
        $_uid = isset($this->session->user_id) ? (int)$this->session->user_id : 0;
        $_parkId = (int)($this->data['Player']['ParkId'] ?? 0);
        $this->data['CanEditPlayerMedia'] = $_uid > 0 && (
            $_uid === (int)$id
            || $this->Authorization->has_permission_or_authority($_uid, 'player.heraldry.manage', 'park', $_parkId, AUTH_EDIT)
        );
    }

    public function player_bak($mundane_id)
    {
        $this->load_model('Player');
        $this->data['Player'] = $this->Player->fetch_player($mundane_id);
        $this->data['MundaneId'] = $mundane_id;
        if ($this->data['LoggedIn']) {
            $this->data['menu']['admin'] = array( 'url' => UIR."Admin/player/$mundane_id", 'display' => 'Admin Panel <i class="fas fa-cog"></i>', 'no-crumb' => 'no-crumb' );
        }
        $this->data['menu']['player'] = array( 'url' => UIR."Player/profile/$mundane_id", 'display' => $this->data['Player']['Persona'] );
    }

    public function mergeplayer($params = null)
    {
        $params = explode('/', $params);
        if ('submit' == $params[0]) {
            $post = 'submit';
        } elseif ('park' == $params[0]) {
            $park_id = $params[1];
            $this->data['ParkId'] = $park_id;
            $this->data['KingdomId'] = $this->session->kingdom_id;
        } elseif ('kingdom' == $params[0]) {
            $kingdom_id = $params[1];
            $this->data['KingdomId'] = $kingdom_id;
        }
        $this->load_model('Player');
        if (strlen($post) > 0) {
            $this->request->save('Admin_mergeplayer', true);
            if (!isset($this->session->user_id)) {
                header('Location: '.UIR.'Login/login/Admin/mergeplayer');
                exit;
            } else {
                $r = $this->Player->merge_player(array(
                        'Token' => $this->session->token,
                        'FromMundaneId' => $this->request->Admin_mergeplayer->FromMundaneId,
                        'ToMundaneId' => $this->request->Admin_mergeplayer->ToMundaneId
                    ));
                if ($r['Status'] == 0) {
                    $this->data['Message'] = "Player created. <a href='".UIR."Player/profile/{$this->request->Admin_mergeplayer->ToMundaneId}'>View your abomination here.</a>";
                    $this->request->clear('Admin_mergeplayer');
                } elseif ($r['Status'] == 5) {
                    header('Location: '.UIR.'Login');
                    exit;
                } else {
                    $this->data['Error'] = trim($r['Detail']) === '' ? $r['Error'] : ($r['Error'].':<p>'.$r['Detail']);
                }
            }
        }
        if ($this->request->exists('Admin_mergeplayer')) {
            $this->data['Admin_mergeplayer'] = $this->request->Admin_mergeplayer->Request;
        }
    }

    public function claimplayer($params = null)
    {
        $params = explode('/', $params);
        if ('submit' == $params[0]) {
            $post = 'submit';
        } elseif ('park' == $params[0]) {
            $park_id = $params[1];
            $this->data['ParkId'] = $park_id;
            $this->data['KingdomId'] = $this->session->kingdom_id;
        } elseif ('kingdom' == $params[0]) {
            $kingdom_id = $params[1];
            $this->data['KingdomId'] = $kingdom_id;
        }
        $this->load_model('Player');
        if (strlen($post) > 0) {
            $this->request->save('Admin_claimplayer', true);
            if (!isset($this->session->user_id)) {
                header('Location: '.UIR.'Login/login/Admin/moveplayer');
                exit;
            } else {
                $r = $this->Player->move_player(array(
                        'Token' => $this->session->token,
                        'MundaneId' => $this->request->Admin_claimplayer->MundaneId,
                        'ParkId' => $this->request->Admin_claimplayer->ParkId
                    ));
                if ($r['Status'] == 0) {
                    $this->data['Message'] = "Player has been moved to <a href='".UIR."Park/profile/{$this->request->Admin_claimplayer->ParkId}'>their new home.</a>";
                    $this->request->clear('Admin_claimplayer');
                } elseif ($r['Status'] == 5) {
                    header('Location: '.UIR.'Login');
                    exit;
                } else {
                    $this->data['Error'] = trim($r['Detail']) === '' ? $r['Error'] : ($r['Error'].':<p>'.$r['Detail']);
                }
            }
        }
        if ($this->request->exists('Admin_claimplayer')) {
            $this->data['Admin_claimplayer'] = $this->request->Admin_claimplayer->Request;
        }
        $this->template = 'Admin_moveplayer.tpl';
    }

    public function suspendplayer($post = null)
    {
        $this->load_model('Player');
        if (strlen($post) > 0) {
            $this->request->save('Admin_suspendplayer', true);
            if (!isset($this->session->user_id)) {
                header('Location: '.UIR.'Login/login/Admin/suspendplayer');
                exit;
            } elseif (isset($this->request->Admin_suspendplayer->MundaneId)) {
                $suspended = isset($this->request->Admin_suspendplayer->Suspended) ? false : true;
                $r = $this->Player->suspend_player(array(
                        'Token' => $this->session->token,
                        'MundaneId' => $this->request->Admin_suspendplayer->MundaneId,
                        'Suspended' => $suspended,
                        'SuspendedById' => $this->request->Admin_suspendplayer->SuspendatorId,
                        'SuspendedAt' => $this->request->Admin_suspendplayer->SuspendedAt,
                        'SuspendedUntil' => $this->request->Admin_suspendplayer->SuspendedUntil,
                        'Suspension' => $this->request->Admin_suspendplayer->Suspension,
                    'SuspensionPropagates' => $this->request->Admin_suspendplayer->SuspensionPropagates,
                    ));
                if ($r['Status'] == 0) {
                    $this->data['Message'] = "Player has been <b><a href='" . UIR . "Reports/suspended/Kingdom&id=" . $this->session->kingdom_id . "'>" .
                        ($suspended ?
                         "suspended" :
                         "UNsuspended") . "</a></b>";
                    $this->request->clear('Admin_suspendplayer');
                } elseif ($r['Status'] == 5) {
                    header('Location: '.UIR.'Login');
                    exit;
                } else {
                    $this->data['Error'] = trim($r['Detail']) === '' ? $r['Error'] : ($r['Error'].':<p>'.$r['Detail']);
                }
            } else {
                $this->request->clear('Admin_suspendplayer');
            }
        }
        if ($this->request->exists('Admin_suspendplayer')) {
            $this->data['Admin_suspendplayer'] = $this->request->Admin_suspendplayer->Request;
        }
    }

    public function moveplayer($post = null)
    {
        $this->load_model('Player');
        // Only an ORK admin may move a Legend, so only their Move Player search asks for Legends.
        $_uid = (int)($this->session->user_id ?? 0);
        $this->data['IsOrkAdmin'] = $_uid > 0 && $this->Authorization->has_authority($_uid, AUTH_ADMIN, 0, AUTH_ADMIN);
        if (strlen($post) > 0) {
            $this->request->save('Admin_moveplayer', true);
            if (!isset($this->session->user_id)) {
                header('Location: '.UIR.'Login/login/Admin/moveplayer');
                exit;
            } else {
                $r = $this->Player->move_player(array(
                        'Token' => $this->session->token,
                        'MundaneId' => $this->request->Admin_moveplayer->MundaneId,
                        'ParkId' => $this->request->Admin_moveplayer->ParkId
                    ));
                if ($r['Status'] == 0) {
                    $this->data['Message'] = "Player has been moved to <a href='".UIR."Park/profile/{$this->request->Admin_moveplayer->ParkId}'>their new home.</a>";
                    $this->request->clear('Admin_moveplayer');
                } elseif ($r['Status'] == 5) {
                    header('Location: '.UIR.'Login');
                    exit;
                } else {
                    $this->data['Error'] = trim($r['Detail']) === '' ? $r['Error'] : ($r['Error'].':<p>'.$r['Detail']);
                }
            }
        }
        if ($this->request->exists('Admin_moveplayer')) {
            $this->data['Admin_moveplayer'] = $this->request->Admin_moveplayer->Request;
        }
    }

    public function createplayer($params = null)
    {
        $params = explode('/', $params);
        if ('submit' == $params[0]) {
            $post = 'submit';
        } elseif ('park' == $params[0]) {
            $park_id = $params[1];
            $this->data['ParkId'] = $park_id;
            $this->data['KingdomId'] = $this->session->kingdom_id;
        } elseif ('kingdom' == $params[0]) {
            $kingdom_id = $params[1];
            $this->data['KingdomId'] = $kingdom_id;
        }
        $this->load_model('Player');
        if (strlen($post) > 0) {
            $this->request->save('Admin_createplayer', true);
            if (!isset($this->session->user_id)) {
                header('Location: '.UIR.'Login/login/Admin/createplayer');
                exit;
            } elseif ($_FILES["Heraldry"]["size"] > 0 && $_FILES["Heraldry"]["error"] > 0) {
                $this->data['Error'] = $_FILES["Heraldry"]["error"];
            } elseif ($_FILES["Waiver"]["size"] > 0 && $_FILES["Waiver"]["error"] > 0) {
                $this->data['Error'] = $_FILES["Waiver"]["error"];
            } else {
                if ($_FILES["Heraldry"]["size"] > 0) {
                    move_uploaded_file($_FILES['Heraldry']['tmp_name'], DIR_ASSETS.'tmp/'.basename($_FILES['Heraldry']['tmp_name']));
                    $heraldry = $this->encode_image_file(DIR_ASSETS.'tmp/'.basename($_FILES['Heraldry']['tmp_name']));
                    unlink(DIR_ASSETS.'tmp/'.basename($_FILES['Heraldry']['tmp_name']));
                }
                if ($_FILES["Waiver"]["size"] > 0) {
                    move_uploaded_file($_FILES['Waiver']['tmp_name'], DIR_ASSETS.'tmp/'.basename($_FILES['Waiver']['tmp_name']));
                    $waiver = $this->encode_image_file(DIR_ASSETS.'tmp/'.basename($_FILES['Waiver']['tmp_name']));
                    unlink(DIR_ASSETS.'tmp/'.basename($_FILES['Waiver']['tmp_name']));
                }
                if ($_FILES["PlayerImage"]["size"] > 0) {
                    move_uploaded_file($_FILES['PlayerImage']['tmp_name'], DIR_ASSETS.'tmp/'.basename($_FILES['PlayerImage']['tmp_name']));
                    $playerimage = $this->encode_image_file(DIR_ASSETS.'tmp/'.basename($_FILES['PlayerImage']['tmp_name']));
                    unlink(DIR_ASSETS.'tmp/'.basename($_FILES['PlayerImage']['tmp_name']));
                }
                $r = $this->Player->CreatePlayer(array(
                        'Token' => $this->session->token,
                        'ParkId' => $this->request->Admin_createplayer->ParkId,
                        'GivenName' => $this->request->Admin_createplayer->GivenName,
                        'Surname' => $this->request->Admin_createplayer->Surname,
                        'OtherName' => '',
                        'UserName' => $this->request->Admin_createplayer->UserName,
                        'Persona' => $this->request->Admin_createplayer->Persona,
                        'Heraldry' => $heraldry,
                        'Email' => $this->request->Admin_createplayer->Email,
                        'Password' => $this->request->Admin_createplayer->Password,
                        'Restricted' => $this->request->Admin_createplayer->Restricted,
                        'Waivered' => $this->request->Admin_createplayer->Waivered,
                        'Waiver' => $waiver,
                        'HasImage' => strlen($playerimage),
                        'Image' => strlen($playerimage) > 0 ? $playerimage : null,
                        'ImageMimeType' => strlen($playerimage) > 0 ? $_FILES['PlayerImage']['type'] : '',
                        'IsActive' => 1,
                    ));
                if ($r['Status'] == 0) {
                    $this->data['Message'] = "Player created. <a href='".UIR."Player/profile/$r[Detail]'>View your spawn here.</a>";
                    $this->request->clear('Admin_createplayer');
                } elseif ($r['Status'] == 5) {
                    header('Location: '.UIR.'Login');
                    exit;
                } else {
                    $this->data['Error'] = trim($r['Detail']) === '' ? $r['Error'] : ($r['Error'].':<p>'.$r['Detail']);
                }
            }
        }
        if ($this->request->exists('Admin_createplayer')) {
            $this->data['Admin_createplayer'] = $this->request->Admin_createplayer->Request;
        }
    }

    public function banplayer($post = null)
    {
        $this->load_model('Player');
        $this->load_model('Reports');
        if (strlen($post) > 0) {
            $this->request->save('Admin_banplayer', true);
            if (!isset($this->session->user_id)) {
                header('Location: '.UIR.'Login/login/Admin/banplayer');
                exit;
            } else {
                $r = $this->Player->set_ban(array(
                        'Token' => $this->session->token,
                        'MundaneId' => $this->request->Admin_banplayer->MundaneId,
                        'Banned' => $this->request->Admin_banplayer->Ban
                    ));
                if ($r['Status'] == 0) {
                    $this->data['Message'] = "Player is ".($this->request->Admin_banplayer->Ban ? "banned." : "free.");
                    $this->request->clear('Admin_banplayer');
                } elseif ($r['Status'] == 5) {
                    header('Location: '.UIR.'Login');
                    exit;
                } else {
                    $this->data['Error'] = trim($r['Detail']) === '' ? $r['Error'] : ($r['Error'].':<p>'.$r['Detail']);
                }
            }
        }
        if ($this->request->exists('Admin_banplayer')) {
            $this->data['Admin_banplayer'] = $this->request->Admin_banplayer->Request;
        }
        $this->data['banned_players'] = $this->Reports->player_roster($type, $this->request->id, null, 0, 1);
    }

    public function createkingdom($post = null)
    {
        if (strlen($post) > 0) {
            $this->request->save('Admin_createkingdom', true);
            if (!isset($this->session->user_id)) {
                header('Location: '.UIR.'Login/login/Admin/createkingdom');
                exit;
            } else {
                if ($_FILES['Heraldry']['size'] > 0 && Common::supported_mime_types($_FILES['Heraldry']['type'])) {
                    if (move_uploaded_file($_FILES['Heraldry']['tmp_name'], DIR_TMP . sprintf("k_%04d", $id))) {
                        $k_im = file_get_contents(DIR_TMP . sprintf("k_%04d", $id));
                        $k_imdata = base64_encode($k_im);
                    }
                }
                $r = $this->Kingdom->create_kingdom(array(
                        'Token' => $this->session->token,
                        'Name' => $this->request->Admin_createkingdom->Name,
                        'ParentKingdomId' => $this->request->Admin_createkingdom->ParentKingdomId,
                        'Abbreviation' => $this->request->Admin_createkingdom->Abbreviation,
                        'Heraldry' => strlen($k_imdata) > 0 ? $k_imdata : null,
                        'HeraldryMimeType' => strlen($k_imdata) > 0 ? $_FILES['Heraldry']['type'] : '',
                        'AveragePeriod' => $this->request->Admin_createkingdom->AveragePeriod,
                        'AttendancePeriodType' => $this->request->Admin_createkingdom->AttendancePeriodType,
                        'AttendanceWeeklyMinimum' => $this->request->Admin_createkingdom->AttendanceWeeklyMinimum,
                        'AttendanceDailyMinimum' => $this->request->Admin_createkingdom->AttendanceDailyMinimum,
                        'AttendanceCreditMinimum' => $this->request->Admin_createkingdom->AttendanceCreditMinimum,
                        'DuesPeriodType' => $this->request->Admin_createkingdom->DuesPeriodType,
                        'DuesAmount' => $this->request->Admin_createkingdom->DuesAmount,
                        'KingdomDuesTake' => $this->request->Admin_createkingdom->KingdomDuesTake
                    ));
                if ($r['Status'] == 0) {
                    $this->request->clear('Admin_createkingdom');
                    header('Location: '.UIR.'Kingdom/profile/'.$r['Detail']);
                    exit;
                } elseif ($r['Status'] == 5) {
                    header('Location: '.UIR.'Login');
                    exit;
                } else {
                    $this->data['Error'] = trim($r['Detail']) === '' ? $r['Error'] : ($r['Error'].':<p>'.$r['Detail']);
                }
            }
        }
        $this->data['AttendancePeriodType_options'] = array('month' => 'Month','week' => 'Week');
        $this->data['DuesPeriodType_options'] = array('month' => 'Month','week' => 'Week');
        if ($this->request->exists('Admin_createkingdom')) {
            $this->data['Admin_createkingdom'] = $this->request->Admin_createkingdom->Request;
        }
    }

    public function editkingdom($id)
    {
        $this->kingdom_route($id);

        if (isset($this->request->Action)) {
            $this->request->save('Admin_editkingdom', true);
            if (!isset($this->session->user_id)) {
                header('Location: '.UIR.'Login/login/Admin/editkingdom/' . $id);
                exit;
            } else {
                switch ($this->request->Action) {
                    case 'details':
                        if ($_FILES['Heraldry']['size'] > 0 && Common::supported_mime_types($_FILES['Heraldry']['type'])) {
                            if (move_uploaded_file($_FILES['Heraldry']['tmp_name'], DIR_TMP . sprintf("k_%04d", $id))) {
                                $k_im = file_get_contents(DIR_TMP . sprintf("k_%04d", $id));
                                $k_imdata = base64_encode($k_im);
                            }
                        }
                        $r = $this->Kingdom->set_kingdom_details(array(
                                'Token' => $this->session->token,
                                'Name' => $this->request->Admin_editkingdom->Name,
                                'Abbreviation' => $this->request->Admin_editkingdom->Abbreviation,
                                'Heraldry' => strlen($k_imdata) > 0 ? $k_imdata : null,
                                'HeraldryMimeType' => strlen($k_imdata) > 0 ? $_FILES['Heraldry']['type'] : '',
                                'KingdomId' => $id
                            ));
                        break;
                    case 'config':
                        $config = array();
                        foreach ($this->request->Admin_editkingdom->Config as $config_id => $value) {
                            $config[] = array(
                                    'Action' => CFG_EDIT,
                                    'ConfigurationId' => $config_id,
                                    'Key' => null,
                                    'Value' => (is_string($value) && trim($value) === '') ? null : $value
                                );
                        }
                        $r = $this->Kingdom->set_kingdom_details(array(
                                'Token' => $this->session->token,
                                'KingdomConfiguration' => $config,
                                'KingdomId' => $id
                            ));
                        break;
                    case 'parktitles':
                        if (is_array($this->request->Admin_editkingdom->Title)) {
                            $title_edits = array();
                            foreach ($this->request->Admin_editkingdom->Title as $ParkTitleId => $title) {
                                $title_edits[] = array(
                                        'Action' => CFG_EDIT,
                                        'ParkTitleId' => $ParkTitleId,
                                        'Title' => $title,
                                        'Class' => $this->request->Admin_editkingdom->Class[$ParkTitleId],
                                        'MinimumAttendance' => $this->request->Admin_editkingdom->MinimumAttendance[$ParkTitleId],
                                        'MinimumCutoff' => $this->request->Admin_editkingdom->MinimumCutoff[$ParkTitleId],
                                        'Period' => $this->request->Admin_editkingdom->Period[$ParkTitleId],
                                        'PeriodLength' => $this->request->Admin_editkingdom->Length[$ParkTitleId],
                                    );
                            }
                        }
                        if (strlen($this->request->Admin_editkingdom->Title['New']) > 0) {
                            $title_edits[] = array(
                                    'Action' => CFG_ADD,
                                    'Title' => $this->request->Admin_editkingdom->Title['New'],
                                    'Class' => $this->request->Admin_editkingdom->Class['New'],
                                    'MinimumAttendance' => $this->request->Admin_editkingdom->MinimumAttendance['New'],
                                    'MinimumCutoff' => $this->request->Admin_editkingdom->MinimumCutoff['New'],
                                    'Period' => $this->request->Admin_editkingdom->Period['New'],
                                    'PeriodLength' => $this->request->Admin_editkingdom->Length['New'],
                                );
                        }
                        $r = $this->Kingdom->set_kingdom_parktitles(array(
                                'Token' => $this->session->token,
                                'ParkTitles' => $title_edits,
                                'KingdomId' => $id
                            ));
                        break;
                    case 'deletetitle':
                        $r = $this->Kingdom->set_kingdom_parktitles(array(
                                'Token' => $this->session->token,
                                'ParkTitles' => array( 0 => array(
                                        'Action' => CFG_REMOVE,
                                        'ParkTitleId' => $this->request->Admin_editkingdom->ParkTitleId,
                                    )),
                                'KingdomId' => $id
                            ));
                        break;
                    case 'awards':
                        $KAwards = $this->Kingdom->GetAwardList(array( 'KingdomId' => $id, 'IsLadder' => 'Either', 'IsTitle' => 'Either' ));
                        if (is_array($this->request->Admin_editkingdom->KingdomAwardName)) {
                            $award_edits = array();
                            foreach ($this->request->Admin_editkingdom->KingdomAwardName as $AwardId => $award) {
                                if (
                                    $AwardId > 0 && (
                                        $this->request->Admin_editkingdom->KingdomAwardName[$AwardId] != $KAwards['Awards'][$AwardId]['KingdomAwardName'] ||
                                    $this->request->Admin_editkingdom->ReignLimit[$AwardId] != $KAwards['Awards'][$AwardId]['ReignLimit'] ||
                                    $this->request->Admin_editkingdom->MonthLimit[$AwardId] != $KAwards['Awards'][$AwardId]['MonthLimit'] ||
                                    (isset($this->request->Admin_editkingdom->IsTitle[$AwardId]) && $this->request->Admin_editkingdom->IsTitle[$AwardId] != $KAwards['Awards'][$AwardId]['IsTitle']) ||
                                    (isset($this->request->Admin_editkingdom->TitleClass[$AwardId]) && $this->request->Admin_editkingdom->TitleClass[$AwardId] != $KAwards['Awards'][$AwardId]['TitleClass'])
                                    )
                                ) {
                                    // Keep the first failure so a rejected edit is
                                    // reported rather than silently swallowed.
                                    $_er = $this->Kingdom->EditAward(array(
                                        'Token' => $this->session->token,
                                        'KingdomId' => $id,
                                        'KingdomAwardId' => $AwardId,
                                        'Name' => $this->request->Admin_editkingdom->KingdomAwardName[$AwardId],
                                        'ReignLimit' => $this->request->Admin_editkingdom->ReignLimit[$AwardId],
                                        'MonthLimit' => $this->request->Admin_editkingdom->MonthLimit[$AwardId],
                                        'IsTitle' => $this->request->Admin_editkingdom->IsTitle[$AwardId],
                                        'TitleClass' => $this->request->Admin_editkingdom->TitleClass[$AwardId]
                                    ));
                                    if (!isset($r) && is_array($_er) && ($_er['Status'] ?? 0) != 0) {
                                        $r = $_er;
                                    }
                                }
                            }
                        }
                        if (strlen($this->request->Admin_editkingdom->KingdomAwardName['New']) > 0) {
                            $r = $this->Kingdom->CreateAward(array(
                                'Token' => $this->session->token,
                                'KingdomId' => $id,
                                'AwardId' => $this->request->Admin_editkingdom->AwardId,
                                'Name' => $this->request->Admin_editkingdom->KingdomAwardName[$AwardId],
                                'ReignLimit' => $this->request->Admin_editkingdom->ReignLimit[$AwardId],
                                'MonthLimit' => $this->request->Admin_editkingdom->MonthLimit[$AwardId],
                                'IsTitle' => $this->request->Admin_editkingdom->IsTitle[$AwardId],
                                'TitleClass' => $this->request->Admin_editkingdom->TitleClass[$AwardId]
                            ));
                        }
                        break;
                    case 'deleteaward': {
                        // Return value was discarded, so the shared status check
                        // below inspected whatever $r happened to hold and a
                        // denied delete reported success.
                        $r = $this->Kingdom->RemoveAward(array(
                            'Token' => $this->session->token,
                            'KingdomId' => $id,
                            'KingdomAwardId' => $this->request->Admin_editkingdom->KingdomAwardId,
                        ));
                        break;
                    }
                }
                // Not every branch above sets $r; without this the status check
                // dereferenced an undefined variable.
                if (!isset($r) || !is_array($r)) {
                    $r = Success();
                }
                if ($r['Status'] == 0) {
                    $this->request->clear('Admin_editkingdom');
                } elseif ($r['Status'] == 5) {
                    $this->no_authorization('Admin/editkingdom/' . $id);
                } else {
                    $this->data['Error'] = trim($r['Detail']) === '' ? $r['Error'] : ($r['Error'].':<p>'.$r['Detail']);
                }
            }
        }

        $this->data['AttendancePeriodType_options'] = array('month' => 'Month','week' => 'Week');
        $this->data['DuesPeriodType_options'] = array('month' => 'Month','week' => 'Week');
        $kingdom_info = $this->Kingdom->get_kingdom_details($id);
        $this->data['Kingdom_data'] = $kingdom_info['KingdomInfo'];
        $this->data['IsPrinz'] = $kingdom_info['KingdomInfo']['IsPrincipality'];
        $this->data['Kingdom_config'] = $kingdom_info['KingdomConfiguration'];
        $this->data['Kingdom_parktitles'] = $kingdom_info['ParkTitles'];
        $this->data['Kingdom_awards'] = $kingdom_info['Awards']['Awards'];
        $this->load_model('Award');
        $this->data['Canonical_awards'] = $this->Award->GetAwardList(array());
        $this->data['Kingdom_heraldryurl'] = $kingdom_info['Heraldry'];
    }

    public function createpark($params = null)
    {
        $params = explode('/', $params);
        if ('submit' == $params[0]) {
            $post = 'submit';
            $this->data['KingdomId'] = $this->session->kingdom_id;
        } elseif ('park' == $params[0]) {
            $park_id = $params[1];
            $this->data['ParkId'] = $park_id;
            $this->data['KingdomId'] = $this->session->kingdom_id;
        } elseif ('kingdom' == $params[0]) {
            $kingdom_id = $params[1];
            $this->data['KingdomId'] = $kingdom_id;
        }
        if (strlen($post) > 0) {
            $this->request->save('Admin_createpark', true);
            if (!isset($this->session->user_id)) {
                header('Location: '.UIR.'Login/login/Admin/createpark' . (($post != null) ? ('/'.$post) : ''));
                exit;
            } elseif (trimlen($this->request->Admin_createpark->Name) == 0) {
                $this->data['Error'] = "Park must have a name.";
            } elseif (trimlen($this->request->Admin_createpark->Abbreviation) == 0) {
                $this->data['Error'] = "Park must have an abbreviation.";
            } elseif (!valid_id($this->request->Admin_createpark->kingdom_id)) {
                $this->data['Error'] = "Somehow, a Kingdom was not selected.  Good luck with that.";
            } elseif (!valid_id($this->request->Admin_createpark->ParkTitleId)) {
                $this->data['Error'] = "Parks must have a title.";
            } else {
                $r = $this->Park->create_park(array(
                        'Token' => $this->session->token,
                        'Name' => $this->request->Admin_createpark->Name,
                        'Abbreviation' => $this->request->Admin_createpark->Abbreviation,
                        'KingdomId' => $this->session->kingdom_id,
                        'ParkTitleId' => $this->request->Admin_createpark->ParkTitleId
                    ));
                if ($r['Status'] == 0) {
                    $this->request->clear('Admin_createpark');
                    //header( 'Location: '.UIR.'Park/profile/'.$r['Detail'] );
                } elseif ($r['Status'] == 5) {
                    $this->no_authorization('Admin/createpark' . (($post != null) ? ('/'.$post) : ''));
                } else {
                    $this->data['Error'] = trim($r['Detail']) === '' ? $r['Error'] : ($r['Error'].':<p>'.$r['Detail']);
                }
            }
        }
        $this->data['ParkTitleId_options'] = array();
        $r = $this->Kingdom->get_kingdom_details($this->session->kingdom_id);
        foreach ($r['ParkTitles'] as $key => $detail) {
            $this->data['ParkTitleId_options'][$detail['ParkTitleId']] = $detail['Title'];
        }
        if ($this->request->exists('Admin_createpark')) {
            $this->data['Admin_createpark'] = $this->request->Admin_createpark->Request;
        }
    }

    public function roles($path = null)
    {
        if (empty($this->session->user_id)) {
            header('Location: ' . UIR . 'Login');
            exit;
        }
        $parts = explode('/', $path ?? '');
        $type  = ($parts[0] ?? '') === 'Kingdom' ? 'Kingdom' : null;
        $id    = (int)preg_replace('/[^0-9]/', '', $parts[1] ?? '');
        $uid   = (int)($this->session->user_id ?? 0);

        if (!$type || !valid_id($id)) {
            header('Location: ' . UIR . 'Admin');
            exit;
        }

        // Must have kingdom.auth.manage permission or legacy kingdom CREATE auth or be admin
        if (
            !$this->Authorization->has_permission_or_authority($uid, 'kingdom.auth.manage', 'kingdom', $id, AUTH_CREATE)
            && !$this->Authorization->has_authority($uid, AUTH_ADMIN, 0, AUTH_ADMIN)
        ) {
            header('Location: ' . UIR . 'Admin/kingdom/' . $id);
            exit;
        }

        $this->kingdom_route($id);
        $this->load_model('Kingdom');
        $this->load_model('RBACService');

        $kd = $this->Kingdom->get_kingdom_details($id);
        foreach ($kd as $key => $detail) {
            $this->data[$key] = $detail;
        }
        $this->data['page_title'] = "RBAC Roles: " . ($this->data['KingdomInfo']['KingdomName'] ?? '');
        $this->data['IsPrinz']    = $this->data['KingdomInfo']['IsPrincipality'] ?? false;
        $this->data['IsOrkAdmin'] = $uid > 0 && $this->Authorization->has_authority($uid, AUTH_ADMIN, 0, AUTH_ADMIN);

        // Available roles (system + custom for this kingdom)
        $this->data['AvailableRoles'] = $this->RBACService->GetAvailableRoles($id);

        // All role assignments scoped to this kingdom
        $this->data['RoleAssignments'] = $this->RBACService->GetKingdomRoleAssignments($id);

        // Parks for scope selector
        $r = $this->Kingdom->get_park_summary($id);
        $this->data['park_summary'] = $r;

        // All permissions from registry
        $this->data['AllPermissions'] = $this->RBACService->GetAllPermissions();

        // Effective permissions for current user (escalation prevention)
        $this->data['UserEffectivePermissions'] = $this->RBACService->GetEffectivePermissions($uid, 'kingdom', $id);

        // Custom roles with permission counts
        $this->data['CustomRoles'] = $this->RBACService->GetCustomRolesWithCounts($id);
        // The seeded starter roles (kingdom_id=0, is_system=1). CustomRoles filters
        // is_system=0 by definition, so without this the page never showed them.
        $this->data['SystemRoles'] = $this->RBACService->GetSystemRolesWithCounts($id);

        $this->template = '../revised-frontend/Admin_roles.tpl';
    }

    private function load_kingdom_admin_data($id = null)
    {
        if (empty($this->session->user_id)) {
            header('Location: ' . UIR . 'Login/login/Admin/kingdom/' . (int)$id);
            exit;
        }
        if (!valid_id($id)) {
            header('Location: ' . UIR);
            exit;
        }

        // Front-door gate, BEFORE any data loading: the individual cards are each
        // capability-gated, but the page itself (kingdom details, park summary, the
        // Reports link list) should not render for someone with no administrative
        // standing here. Placed above get_kingdom_details()/get_park_summary() -- the
        // latter is a 26-week attendance aggregate -- so a rejected request does not
        // pay for a page it will never see.
        if (!$this->admin_has_kingdom_standing((int)($this->session->user_id ?? 0), (int)$id)) {
            header('Location: ' . UIR);
            exit;
        }

        $this->kingdom_route($id);
        $kd = $this->Kingdom->get_kingdom_details($id);
        foreach ($kd as $key => $detail) {
            $this->data[$key] = $detail;
        }
        $this->data['page_title'] = "Admin: " . $this->data['KingdomInfo']['KingdomName'];
        $this->data['IsPrinz'] = $this->data['KingdomInfo']['IsPrincipality'];
        $r = $this->Kingdom->get_park_summary($id);
        $this->data['park_summary'] = $r;
        $_uid = isset($this->session->user_id) ? (int)$this->session->user_id : 0;
        $this->set_admin_kingdom_auth_flags($_uid, (int)$id);

        // Auth flags for revised admin template
        $uid = $_uid;
        $this->data['CanEditKingdom']   = $uid > 0 && $this->Authorization->has_permission_or_authority($uid, 'kingdom.details.edit', 'kingdom', (int)$id, AUTH_EDIT);
        $this->data['CanManageKingdom'] = $uid > 0 && $this->Authorization->has_permission_or_authority($uid, 'kingdom.officer.set', 'kingdom', (int)$id, AUTH_CREATE);
        // Park creation is global-admin only. Passing a kingdom id as the AUTH_ADMIN scope
        // is meaningless (HasAuthority() has no scoped-admin case and falls to `return
        // false`), so spell it the way the server gate in ParkAjax::park() does.
        $this->data['CanAddPark']       = $uid > 0 && $this->Authorization->has_authority($uid, AUTH_ADMIN, 0, AUTH_CREATE);
        // Claim Park is TransferPark, which is global-admin only for exactly the same
        // reason as CreatePark -- it moves a park (and every player and officer in it)
        // between kingdoms. The tile rendered unconditionally before, so a monarch could
        // open it, name a park, submit, and only then be refused. Same flag shape as
        // CanAddPark so the two stay in step if the policy ever changes.
        $this->data['CanClaimPark']     = $uid > 0 && $this->Authorization->has_authority($uid, AUTH_ADMIN, 0, AUTH_CREATE);
        $this->data['IsOrkAdmin']       = $uid > 0 && $this->Authorization->has_authority($uid, AUTH_ADMIN, 0, AUTH_ADMIN);
        $this->data['can_manage_officer_positions'] = $uid > 0 && $this->Authorization->has_permission_or_authority($uid, 'kingdom.officer.position.manage', 'kingdom', (int)$id, AUTH_EDIT);
        // Manage Officers' Correct the Rolls tab and its "Start date unknown" nudge:
        // the history-write gate itself (key, scope and legacy role), via the model,
        // so the console never offers an edit the ledger refuses.
        $this->load_model('OfficerPosition');
        $this->data['CanEditOfficerHistory'] = $this->OfficerPosition->can_edit_history_for($uid, (int)$id, 0);
        // Schedule an Event. The console's tile opens the shared create-event modal,
        // which posts EventAjax/create with ParkId 0 -- and Event::CreateEvent()
        // authorizes that kingdom-scoped branch on 'park.event.create' at KINGDOM scope
        // with AUTH_CREATE. Gate the tile on that exact check, the same discipline
        // Admin::park() applies to Reset Waivers: a tile promising an action its own
        // endpoint will refuse is worse than no tile. The nearest existing flag,
        // CanManageKingdom, is a different capability (kingdom.officer.set) that merely
        // happens to travel with this one on all three seeded kingdom roles.
        $this->data['CanCreateEvent']   = $uid > 0 && $this->Authorization->has_permission_or_authority($uid, 'park.event.create', 'kingdom', (int)$id, AUTH_CREATE);

        // Each remaining tile asks what its own save asks, so nobody is handed a form they
        // cannot submit, and the data block below fills every form that is offered.
        $daily = $this->daily_capabilities($uid, 'kingdom', (int)$id);
        $this->data['CanEnterAttendance']  = $daily['CanEnterAttendance'];
        $this->data['CanManageHeraldry']   = $daily['CanManageHeraldry'];
        $this->data['CanManageDues']       = $daily['CanManageDues'];
        $this->data['CanEditConfig']       = $uid > 0 && $this->Authorization->has_permission_or_authority($uid, 'kingdom.config.edit', 'kingdom', (int)$id, AUTH_EDIT);
        $this->data['CanManageParkTitles'] = $uid > 0 && $this->Authorization->has_permission_or_authority($uid, 'kingdom.parktitle.manage', 'kingdom', (int)$id, AUTH_EDIT);
        $this->data['CanManageAwards']     = $uid > 0 && $this->Authorization->has_permission_or_authority($uid, 'kingdom.award.edit', 'kingdom', (int)$id, AUTH_CREATE);

        // The front door now admits people whose only standing is the Court Planner or
        // Bonus Credits, so the tiles that used to ride on "you got in, so you are an
        // officer" need a flag of their own. This is the officer half of the front door,
        // unchanged; the tiles built on the kingdom-details modals keep it.
        $this->data['HasOfficerStanding'] = $this->admin_has_kingdom_officer_standing($uid, (int)$id);
        // The three Officers & Access links land on pages with gates of their own:
        // Admin::roles()/permissions() demand kingdom.auth.manage @AUTH_CREATE and
        // Admin::permissionsgrid() accepts @AUTH_EDIT or an ORK admin. Same checks here,
        // so a link is never a silent bounce home.
        $this->data['CanManageKingdomAuth'] = $uid > 0 && $this->Authorization->has_permission_or_authority($uid, 'kingdom.auth.manage', 'kingdom', (int)$id, AUTH_CREATE);
        $this->data['CanViewKingdomAuth']   = $uid > 0 && (
            $this->Authorization->has_permission_or_authority($uid, 'kingdom.auth.manage', 'kingdom', (int)$id, AUTH_EDIT)
            || $this->data['IsOrkAdmin']
        );

        // Bonus Credits, the same modal the kingdom profile hosts. BonusCreditAjax::options()
        // opens it at kingdom scope for a definer OR a granter, so the tile asks the same two
        // model questions -- never a re-derived permission check.
        $this->data['CanBonusCredits'] = $uid > 0 && $this->admin_can_kingdom_bonus_credits($uid, (int)$id);
        // Court Planner and the Recommendations Manager. Both destinations (the profile's
        // Admin Tasks tab and Recommendations::manage()) gate on Court::can_manage().
        $this->load_model('Court');
        $this->data['CanManageCourt'] = $uid > 0 && $this->Court->can_manage($uid, (int)$id, 0);
        $this->load_model('Survey');
        $this->data['CanViewSurveys'] = $uid > 0 && $this->Survey->can_view_results($uid, 'kingdom', (int)$id);
        // The officer wizard needs to know which holder is the viewer, so Vacate, Retire
        // and Transition can warn before someone ends their own office.
        $this->data['CurrentUserId'] = $uid;

        // Qualification tests (Walker) moved here from the Kingdom profile's Admin
        // Tasks tab. The four capabilities are separate on purpose: a subject-matter
        // expert on the test-manager list may write questions without being able to
        // change pass criteria or push a draft live.
        $this->load_model('QualTest');
        $qtCaps = $this->QualTest->capabilities($uid, (int)$id);
        $this->data['CanManageTests']       = $uid > 0 && in_array(true, $qtCaps, true);
        $this->data['CanConfigTests']       = $uid > 0 && $qtCaps['Config'];
        $this->data['CanEditTestQuestions'] = $uid > 0 && $qtCaps['Questions'];
        $this->data['CanPublishTests']      = $uid > 0 && $qtCaps['Publish'];
        $this->data['CanViewTestResults']   = $uid > 0 && $qtCaps['Results'];

        // One config read serves the qual-test toggles and AwardRecsPublic below.
        $knConfigs = Common::get_configs($id, CFG_KINGDOM);
        $this->data['QualTestReeveEnabled'] = isset($knConfigs['QualTestReeveEnabled'])
            ? (bool)(int)$knConfigs['QualTestReeveEnabled']['Value']
            : false;
        $this->data['QualTestCorporaEnabled'] = isset($knConfigs['QualTestCorporaEnabled'])
            ? (bool)(int)$knConfigs['QualTestCorporaEnabled']['Value']
            : false;
        $this->data['AwardRecsPublic'] = isset($knConfigs['AwardRecsPublic'])
            ? (bool)(int)$knConfigs['AwardRecsPublic']['Value'] : true;

        // Admin data for the revised template
        $this->data['AdminInfo']       = [];
        $this->data['AdminConfig']     = [];
        $this->data['AdminParkTitles'] = [];
        $this->data['AdminAwards']     = [];
        if ($this->data['CanEditKingdom'] || $this->data['IsOrkAdmin']) {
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
        }
        if ($this->data['CanEditConfig']) {
            // The Configuration modal used to receive ork_configuration rows straight from
            // the database, filtered only on the user_setting flag. That flag is data, not
            // contract: it renders whatever key any part of the app has ever written for
            // this kingdom -- stale keys no code reads any more, and, because
            // Treasury::create_accounts() stores the kingdom's ledger account ids the same
            // way, pointer-style rows one flipped flag away from being an editable text box.
            //
            // ConfigRegistry is the allow-list AND the presentation contract: a key it does
            // not know is not emitted at all, and every key it does know arrives with a
            // label, help text, a control type, the values that control may produce, and a
            // group. That is what lets the template render a typed control instead of
            // guessing from the value's PHP type, and it is why no label map belongs in the
            // template.
            //
            // Emitted as a list rather than a key => row map because the modal iterates it
            // with forEach(); FilterKnown() returns the keys in registry group order and
            // array_values() preserves that order.
            $this->load_model('ConfigRegistry');
            $this->data['AdminConfig']     = array_values(
                $this->ConfigRegistry->filter_known($kd['KingdomConfiguration'] ?? [])
            );
        }
        if ($this->data['CanManageParkTitles']) {
            $this->data['AdminParkTitles'] = array_values($kd['ParkTitles'] ?? []);
        }
        if ($this->data['CanManageAwards']) {
            // Retired awards included: the modal shows them struck through, with the button
            // that brings them back. GetKingdomDetails lists only the active ones.
            $allAwards   = $this->Kingdom->GetAwardList(['IsLadder' => 'Both', 'IsTitle' => 'Both', 'KingdomId' => (int)$id, 'IncludeDisabled' => true]);
            $rawAwards   = $allAwards['Awards'] ?? [];
            $adminAwards = [];
            foreach ($rawAwards as $kawId => $aw) {
                $adminAwards[] = [
                    'KingdomAwardId'   => (int)$kawId,
                    'KingdomAwardName' => $aw['KingdomAwardName']  ?? '',
                    'AwardId'          => (int)($aw['AwardId']     ?? 0),
                    'AwardName'        => $aw['AwardName']         ?? '',
                    'IsLadder'         => (int)($aw['IsLadder']    ?? 0),
                    // OfficialIsLadder is deliberately distinct from IsLadder above:
                    // IsLadder is the EFFECTIVE flag (1 for a kingdom's own
                    // ladder-ified awards too), while this is 1 only for the 16
                    // standard Amtgard orders. The Manage Awards modal locks the
                    // Ladder/Max Rank controls on this flag, never on IsLadder --
                    // locking a kingdom's own ladder would be wrong.
                    // Fails CLOSED (locked), not open: an absent key here (never
                    // observed against real GetAwardList output, which always
                    // supplies this key) must never be misread as "not official."
                    'OfficialIsLadder' => (int)($aw['OfficialIsLadder'] ?? 1),
                    'MaxLevel'         => (int)($aw['MaxLevel']    ?? 0),
                    'ReignLimit'       => (int)($aw['ReignLimit']  ?? 0),
                    'MonthLimit'       => (int)($aw['MonthLimit']  ?? 0),
                    'IsTitle'          => (int)($aw['IsTitle']     ?? 0),
                    'TitleClass'       => (int)($aw['TitleClass']  ?? 0),
                    // classifyAward() in _kingdom_admin_modals.tpl buckets every row by
                    // Peerage first. Omitting it here made that test read undefined on
                    // every award, so Knighthoods and Associate Titles fell through to
                    // "Offices & Other" and each Paragon was filed -- and labelled to a
                    // Monarch -- as a Masterhood. Kingdom::GetAwardList() has always
                    // returned it; it just was not being carried across.
                    'Peerage'          => (string)($aw['Peerage']  ?? ''),
                    // Soft delete: kingdomaward.disabled. A retired award still exists and
                    // still has grants hanging off it, so the modal has to be able to show
                    // it struck through rather than pretend it was never there.
                    'Disabled'         => (int)($aw['Disabled']    ?? 0),
                ];
            }
            $this->data['AdminAwards'] = $adminAwards;

            $this->load_model('Award');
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

        // The template reads these; before this they were never assigned on the
        // Admin route, so the hero art fell back to the placeholder, both hero
        // counters and all four trend cards rendered 0, and the Parks admin table
        // and every park-title select built from KaConfig came up empty.
        $this->data['kingdom_info'] = $this->Kingdom->get_kingdom_shortinfo($id);

        $dash = $this->Kingdom->get_admin_dashboard((int)$id);
        $this->data['AdminDashboard'] = $dash;
        $this->data['ActiveParkCount'] = $dash['Standing']['Parks'];
        $this->data['ActivePlayers']   = $dash['Standing']['ActivePlayers'];
        $this->data['TotalAttendance'] = $dash['Standing']['AttendanceYtd'];

        $this->data['ParkTitleId_options'] = [];
        foreach ($kd['ParkTitles'] ?? [] as $pt) {
            $this->data['ParkTitleId_options'][$pt['ParkTitleId']] = $pt['Title'];
        }

        $this->data['park_edit_lookup'] = [];
        $rawParks = $this->Kingdom->get_parks($id);
        foreach (($rawParks['Parks'] ?? []) as $p) {
            $this->data['park_edit_lookup'][(int)$p['ParkId']] = [
                'ParkId'       => (int)$p['ParkId'],
                'Name'         => $p['Name'],
                'Abbreviation' => $p['Abbreviation'] ?? '',
                'ParkTitleId'  => (int)($p['ParkTitleId'] ?? 0),
                'Active'       => $p['Active'],
            ];
        }
    }

    /**
     * Kingdom admin console.
     */
    public function kingdom($id = null)
    {
        $this->load_kingdom_admin_data($id);
        $this->template = '../revised-frontend/Admin_kingdom.tpl';
    }

    public function park($id = null)
    {
        if (empty($this->session->user_id)) {
            header('Location: ' . UIR . 'Login/login/Admin/park/' . (int)$id);
            exit;
        }
        if (!valid_id($id)) {
            header('Location: ' . UIR);
            exit;
        }
        $this->park_route($id);
        $r = $this->Park->get_park_info($id);
        foreach ($r as $key => $detail) {
            $this->data[$key] = $detail;
        }
        $this->data[ 'page_title' ] = "Admin: " . $this->data['ParkInfo']['ParkName'];
        $_uid = isset($this->session->user_id) ? (int)$this->session->user_id : 0;

        // Front door for Admin_park.tpl, the same one Admin::kingdom() and
        // Admin::resetwaivers() apply to the kingdom console: without it the whole park
        // admin page was served to ANY logged-in player for ANY park id. Park standing is
        // accepted alongside kingdom standing because this console is the park officers'
        // own page, not just the kingdom's view of it.
        //
        // Court Planner and Bonus Credits holders are admitted too: each has a tile here and
        // nowhere else to reach it from the console. Kingdom standing is the OFFICER half
        // (admin_has_kingdom_officer_standing) rather than the whole kingdom front door,
        // because the rest of that door -- qualification tests, kingdom court, kingdom bonus
        // credits -- has no tile on a park's console.
        $_standingKingdomId = (int)($this->data['ParkInfo']['KingdomId'] ?? 0);
        // has_park_admin_standing() (base Controller, shared with the nav) is
        // park.details.edit OR park court OR park bonus credits.
        if (!$this->can_open_park_console($_uid, (int)$id, $_standingKingdomId)) {
            header('Location: ' . UIR);
            exit;
        }
        $_officerStanding = $this->Authorization->has_permission_or_authority($_uid, 'park.details.edit', 'park', (int)$id, AUTH_EDIT)
            || $this->admin_has_kingdom_officer_standing($_uid, $_standingKingdomId);
        $this->load_model('Court');
        $this->load_model('BonusCredit');
        $_canCourt = $_uid > 0 && valid_id($_standingKingdomId) && $this->Court->can_manage($_uid, $_standingKingdomId, (int)$id);
        $_canBonus = $_uid > 0 && $this->BonusCredit->can_grant($_uid, (int)$id);
        $this->data['HasOfficerStanding'] = $_officerStanding;
        $this->data['CanManageCourt']     = $_canCourt;
        // Same model check the park profile's Bonus Credits button and
        // BonusCreditAjax::options() at park scope both use.
        $this->data['CanBonusCredits']    = $_canBonus;
        $this->load_model('Survey');
        $this->data['CanViewSurveys']     = $_uid > 0 && $this->Survey->can_view_results($_uid, 'park', (int)$id);
        // Manage Officers used to be implied by the front door. The wizard's first call
        // (OfficerAdminAjax 'list') is the 'set' family at park scope @AUTH_EDIT, so the
        // tile asks exactly that.
        $this->load_model('OfficerPosition');
        $this->data['CanManageParkOfficers'] = $_uid > 0 && $this->Authorization->has_permission_or_authority(
            $_uid,
            $this->OfficerPosition->permission_key_for('set', (int)$id),
            'park',
            (int)$id,
            AUTH_EDIT
        );
        // The history-write gate itself, for Manage Officers' Correct the Rolls tab
        // and its "Start date unknown" nudge (see load_kingdom_admin_data()).
        $this->data['CanEditOfficerHistory'] = $this->OfficerPosition->can_edit_history_for($_uid, $_standingKingdomId, (int)$id);
        // Admin::permissions() demands park.auth.manage @AUTH_CREATE; permissionsgrid()
        // accepts @AUTH_EDIT or an ORK admin.
        $this->data['CanManageParkAuth'] = $_uid > 0 && $this->Authorization->has_permission_or_authority($_uid, 'park.auth.manage', 'park', (int)$id, AUTH_CREATE);
        $this->data['CanViewParkAuth']   = $_uid > 0 && (
            $this->Authorization->has_permission_or_authority($_uid, 'park.auth.manage', 'park', (int)$id, AUTH_EDIT)
            || $this->Authorization->has_authority($_uid, AUTH_ADMIN, 0, AUTH_ADMIN)
        );
        $this->data['CurrentUserId'] = $_uid;
        foreach ($this->daily_capabilities($_uid, 'park', (int)$id) as $_flag => $_can) {
            $this->data[$_flag] = $_can;
        }

        // Park standing + work queue, the park mirror of the kingdom console's
        // AdminDashboard. Loaded AFTER the front door above on purpose: these are
        // membership and waiver counts for a specific park, so nothing should
        // compute them for a visitor who is about to be redirected home.
        $this->data['ParkAdminDashboard'] = $this->Park->get_admin_dashboard((int)$id);

        // What the console's Edit Park Details / Heraldry / Park Days modals render
        // from. get_park_info() above is GetParkShortInfo -- name, abbreviation,
        // kingdom and the heraldry FLAG, nothing else -- so without this the detail
        // fields would open blank, the heraldry preview would have no URL, and the
        // park-day panel would have nothing to list. Same call Park::profile() makes
        // for the same three field sets, so the console and the profile cannot drift.
        $_parkDetails = $this->Park->get_park_details((int)$id);
        $this->data['ParkDetails']  = $_parkDetails['ParkInfo'] ?? [];
        $this->data['ParkDays']     = $_parkDetails['ParkDays']['ParkDays'] ?? [];
        $this->data['ParkHeraldry'] = $_parkDetails['Heraldry'] ?? [];

        // Gate the tile on exactly what the tile's OWN endpoint checks, and nothing
        // more. The console's Reset Waivers modal posts to ParkAjax .../resetwaivers,
        // which calls Player::ResetWaivers -- and that accepts a park officer outright
        // (park.details.edit, or a legacy park EDIT row). admin_can_reset_waivers() asks
        // the domain that same question, so it is the correct and complete gate.
        //
        // This previously also required admin_has_kingdom_standing(). That was right
        // when the tile was a LINK to Admin::resetwaivers(), which really does demand
        // kingdom standing -- but the rebuild turned the tile into a modal posting to
        // ParkAjax, and the extra condition was left behind. The result was a silent
        // capability regression: 1,609 park-only officers in the production mirror
        // hold park authority with no kingdom row, could reset waivers from the park
        // profile's old admin pad before this branch, and saw no tile at all after it,
        // even though the endpoint would have said yes. Do not re-add the conjunction
        // without also changing where the modal posts.
        $this->data['CanResetWaivers'] = $this->admin_can_reset_waivers($_uid, 'park', (int)$id);
        $this->data['CanPrintScrolls'] = $this->admin_can_print_scrolls($_uid, AUTH_PARK, (int) $id);
        $this->template = '../revised-frontend/Admin_park.tpl';
    }

    public function new_player_attendance()
    {
        $this->template = 'Admin_newplayerattendance.tpl';
        $this->load_model('Admin');

        $start_date = isset($this->request->StartDate) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->request->StartDate)
            ? $this->request->StartDate
            : date('Y-m-d', strtotime('-3 months'));
        $end_date = isset($this->request->EndDate) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->request->EndDate)
            ? $this->request->EndDate
            : date('Y-m-d');

        // In-Person / Online / All; passed through unchanged, the domain normalizes it.
        $attendance_type = is_string($this->request->AttendanceType ?? null) ? $this->request->AttendanceType : 'all';
        $this->data['form'] = array('StartDate' => $start_date, 'EndDate' => $end_date, 'AttendanceType' => $attendance_type);
        $this->data['page_title'] = 'New Player Attendance';

        if (!isset($this->request->RunReport)) {
            return;
        }

        $result = $this->Admin->get_new_player_attendance_by_kingdom($start_date, $end_date, $attendance_type);
        if (is_array($result)) {
            $this->data['summary'] = $result['Summary'];
        }
    }

    public function inactivekingdoms()
    {
        $this->template = 'Admin_inactivekingdoms.tpl';
        $this->load_model('Admin');
        $_uid = isset($this->session->user_id) ? (int)$this->session->user_id : 0;
        // RBAC key first, legacy admin row as the fallback -- has_permission_or_authority()
        // at global scope resolves to exactly the old HasAuthority(uid, AUTH_ADMIN, 0,
        // AUTH_ADMIN) call when the key is absent, so no existing admin loses access.
        if (!$this->Authorization->has_permission_or_authority($_uid, 'global.kingdom.manage', 'global', 0, AUTH_ADMIN)) {
            header('Location: ' . UIR . 'Admin');
            exit;
        }
        $this->data['page_title'] = 'Inactive Kingdoms';
        unset($this->data['menu']['kingdom'], $this->data['menu']['park']);
        $result = $this->Admin->get_inactive_kingdoms();
        $this->data['Kingdoms'] = $result['Kingdoms'] ?? [];
    }

    public function inactiveparks()
    {
        $this->template = 'Admin_inactiveparks.tpl';
        $this->load_model('Admin');
        $_uid = isset($this->session->user_id) ? (int)$this->session->user_id : 0;
        if (!$this->Authorization->has_permission_or_authority($_uid, 'global.kingdom.manage', 'global', 0, AUTH_ADMIN)) {
            header('Location: ' . UIR . 'Admin');
            exit;
        }
        $this->data['page_title'] = 'Inactive Parks';
        unset($this->data['menu']['kingdom'], $this->data['menu']['park']);
        $kingdom_id = valid_id($this->request->KingdomId ?? 0) ? (int)$this->request->KingdomId : 0;
        $result = $this->Admin->get_inactive_parks($kingdom_id);
        $this->data['Parks']      = $result['Parks'] ?? [];
        $this->data['KingdomId']  = $kingdom_id;

        $this->load_model('AdminDashboard');
        $this->data['Kingdoms'] = $this->AdminDashboard->list_all_kingdom_names();
    }

    /**
     * Park Activity: last attendance and trailing sign-in totals for every park
     * in a kingdom. Global admins may pick any kingdom or all of them; kingdom
     * officers with edit rights see their own kingdom. Ported from the jsork
     * "Freehold Activity" page so it no longer runs one API call per park.
     */
    public function parkactivity()
    {
        $this->template = 'Admin_parkactivity.tpl';
        $this->load_model('Admin');
        $this->load_model('AdminDashboard');
        $_uid     = isset($this->session->user_id) ? (int)$this->session->user_id : 0;
        $is_admin = $_uid > 0 && $this->Authorization->has_authority($_uid, AUTH_ADMIN, 0, AUTH_ADMIN);

        $kingdom_id = valid_id($this->request->KingdomId ?? 0) ? (int)$this->request->KingdomId : 0;
        if (!$kingdom_id && !$is_admin && valid_id($this->session->kingdom_id ?? 0)) {
            $kingdom_id = (int)$this->session->kingdom_id;
        }
        if (!$is_admin && !($kingdom_id && $this->admin_can_edit_kingdom_reports($_uid, $kingdom_id))) {
            header('Location: ' . UIR . 'Admin');
            exit;
        }

        $months = (int)($this->request->Months ?? 24);
        if (!in_array($months, array(12, 24, 36, 60), true)) {
            $months = 24;
        }
        $include_retired = !empty($this->request->IncludeRetired);

        $this->data['page_title'] = 'Park Activity';
        if ($kingdom_id) {
            $this->kingdom_route($kingdom_id);
        } else {
            unset($this->data['menu']['kingdom'], $this->data['menu']['park']);
        }

        $result = $this->Admin->get_park_activity($kingdom_id, $months, $include_retired);
        $this->data['Parks']          = $result['Parks'] ?? [];
        $this->data['ReportDate']     = $result['ReportDate'] ?? date('Y-m-d');
        $this->data['WindowStart']    = $result['WindowStart'] ?? '';
        $this->data['Months']         = $months;
        $this->data['IncludeRetired'] = $include_retired;
        $this->data['KingdomId']      = $kingdom_id;
        $this->data['IsAdmin']        = $is_admin;
        $this->data['Kingdoms']       = $is_admin
            ? $this->AdminDashboard->list_all_kingdom_names()
            : array($kingdom_id => $this->Kingdom->get_kingdom_name($kingdom_id));
    }

    /**
     * Legacy menu target from Tournament worksheets. No admin tournament editor
     * exists here — send callers to the live Tournament UI instead of 500'ing.
     */
    public function tournament($id = null)
    {
        if (valid_id($id)) {
            header('Location: ' . UIR . 'Tournament/worksheet/' . (int)$id);
        } else {
            header('Location: ' . UIR . 'Tournament');
        }
        exit;
    }

    public function topparks($limit = null)
    {
        $this->load_model('Admin');
        $limit = intval($limit) > 0 ? intval($limit) : 25;
        $start_date = isset($this->request->StartDate) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->request->StartDate)
            ? $this->request->StartDate
            : date("Y-m-d", strtotime("-6 month"));
        $end_date = isset($this->request->EndDate) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->request->EndDate)
            ? $this->request->EndDate
            : date("Y-m-d");
        $week_count = max(1, ceil((strtotime($end_date) - strtotime($start_date)) / (7 * 86400)));
        $native_populace = !empty($this->request->NativePopulace);
        $waivered = !empty($this->request->Waivered);
        // In-Person / Online / All; passed through unchanged, the domain normalizes it.
        $attendance_type = is_string($this->request->AttendanceType ?? null) ? $this->request->AttendanceType : 'all';
        $result = $this->Admin->get_top_parks_by_attendance($limit, $start_date, $end_date, $native_populace, $waivered, $attendance_type);
        $this->data['TopParks'] = $result['TopParksSummary'];
        $this->data['StartDate'] = $start_date;
        $this->data['EndDate'] = $end_date;
        $this->data['WeekCount'] = $week_count;
        $this->data['Limit'] = $limit;
        $this->data['NativePopulace'] = $native_populace;
        $this->data['Waivered'] = $waivered;
        $this->data['AttendanceType'] = $attendance_type;
    }

    public function auditlog()
    {
        $_uid = isset($this->session->user_id) ? (int)$this->session->user_id : 0;
        if (!$this->Authorization->has_authority($_uid, AUTH_ADMIN, 0, AUTH_ADMIN)) {
            header('Location: ' . UIR . 'Admin');
            exit;
        }

        $page     = max(1, (int)($this->request->Page ?? 1));
        $per_page = 50;
        $offset   = ($page - 1) * $per_page;

        $start = isset($this->request->StartDate) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->request->StartDate)
            ? $this->request->StartDate : date('Y-m-d', strtotime('-7 days'));
        $end   = isset($this->request->EndDate) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->request->EndDate)
            ? $this->request->EndDate : date('Y-m-d');

        $method_filter = trim($this->request->MethodCall ?? '');
        $bywhom_filter = (int)($this->request->ByWhomId ?? 0);
        $entity_filter = (int)($this->request->EntityId ?? 0);
        $entity_type_filter = trim($this->request->EntityType ?? '');
        if (!in_array($entity_type_filter, ['Player', 'Park', 'Kingdom', 'Event', 'Unit'], true)) {
            $entity_type_filter = '';
        }

        $this->load_model('AdminDashboard');
        $audit = $this->AdminDashboard->audit_log([
            'Start' => $start,
            'End' => $end,
            'MethodCall' => $method_filter,
            'ByWhomId' => $bywhom_filter,
            'EntityId' => $entity_filter,
            'EntityType' => $entity_type_filter,
            'Page' => $page,
            'PerPage' => $per_page,
        ]);
        $total = $audit['total'];
        $rows = $audit['rows'];
        $methods = $this->AdminDashboard->audit_methods();

        $this->data['AuditRows']    = $rows;
        $this->data['AuditTotal']   = $total;
        $this->data['AuditPage']    = $page;
        $this->data['AuditPages']   = max(1, (int)ceil($total / $per_page));
        $this->data['AuditPerPage'] = $per_page;
        $this->data['AuditMethods'] = $methods;
        $this->data['StartDate']    = $start;
        $this->data['EndDate']      = $end;
        $this->data['MethodFilter'] = $method_filter;
        $this->data['ByWhomFilter'] = $bywhom_filter;
        $this->data['EntityFilter'] = $entity_filter;
        $this->data['EntityTypeFilter'] = $entity_type_filter;
        $maps = $this->AdminDashboard->audit_display_maps($rows, $bywhom_filter, $entity_filter, $entity_type_filter);
        $this->data['AuditParkMap'] = $maps['parkMap'];
        $this->data['AuditKingdomMap'] = $maps['kingdomMap'];
        $this->data['AuditMundaneMap'] = $maps['mundaneMap'];
        $this->data['AuditEventMap'] = $maps['eventMap'];
        $this->data['AuditKawardMap'] = $maps['kawardMap'];
        $this->data['AuditUnitMap'] = $maps['unitMap'];
        $this->data['AuditClassMap'] = $maps['classMap'];
        $this->data['AuditFilterPlayerNames'] = $maps['filterPlayerNames'];
        $this->data['AuditEntityFilterName'] = $maps['entityFilterName'];
        $this->data['page_title']   = 'Audit Log';
    }

    public function resetwaivers($params = null)
    {
        $this->load_model('Player');
        $params = explode('/', $params);
        $type = $params[0];
        $id = isset($params[1]) ? $params[1] : 0;

        if (!isset($this->session->user_id)) {
            header('Location: ' . UIR . "Login/login/Admin/resetwaivers/$type/$id");
            exit;
        }
        if (!in_array($type, array('kingdom', 'park')) || !valid_id($id)) {
            header('Location: ' . UIR);
            exit;
        }

        // This route renders Admin_kingdom.tpl / the park equivalent below, so it needs the
        // same front-door check Admin::kingdom() applies -- without it the whole admin page
        // (kingdom details, park summary, Reports list) was served to any logged-in player
        // at a second URL, even though reset_waivers itself correctly refused.
        $_uid = (int)($this->session->user_id ?? 0);
        if ($type === 'kingdom') {
            $_standingKingdomId = (int)$id;
        } else {
            $this->load_model('Park');
            $_pi = $this->Park->get_park_info($id);
            $_standingKingdomId = (int)($_pi['ParkInfo']['KingdomId'] ?? 0);
        }
        if (!$this->admin_has_kingdom_standing($_uid, $_standingKingdomId)) {
            header('Location: ' . UIR);
            exit;
        }

        $request = array('Token' => $this->session->token);
        if ($type == 'kingdom') {
            $request['KingdomId'] = $id;
        } elseif ($type == 'park') {
            $request['ParkId'] = $id;
        }

        $r = $this->Player->reset_waivers($request);

        if ($r['Status'] == 0) {
            $this->data['Message'] = $r['Detail'];
        } elseif ($r['Status'] == 5) {
            // Status 5 is NoAuthorization. The bare redirect sent a signed-in
            // officer to a login page, and `return` (not exit) handed index.php
            // back to $C->view(), so the 302 still carried a page body.
            // no_authorization() redirects only genuinely logged-out callers;
            // everyone else falls through and the kingdom/park page below
            // renders with the message.
            $this->no_authorization("Admin/resetwaivers/$type/$id");
        } else {
            $this->data['Error'] = $r['Error'] . ':<p>' . $r['Detail'];
        }

        // Re-render the console by DELEGATING to the method that owns it, rather than
        // re-assembling a subset of its data here.
        //
        // This arm used to hand-roll the render: kingdom_route + get_kingdom_details +
        // get_park_summary + set_admin_kingdom_auth_flags, then point $this->template at
        // the revised console. That was correct while the template was the small legacy
        // Admin_kingdom.tpl, which needed exactly those keys. Once the route was
        // re-pointed at ../revised-frontend/Admin_kingdom.tpl it stopped being correct
        // and became a half-built page: AdminDashboard, ActiveParkCount, ActivePlayers,
        // TotalAttendance, AdminInfo/AdminConfig/AdminParkTitles/AdminAwards,
        // CanManageKingdom, CanAddPark, IsOrkAdmin, the officer-position flag and every
        // qualification-test flag are set only by load_kingdom_admin_data(), which this
        // route never called. Every read is ??-guarded, so it rendered rather than
        // fataled -- a zeroed hero, four empty work-queue cards, placeholder heraldry,
        // missing tiles and five modals that open blank. The park arm had the identical
        // shape, missing ParkAdminDashboard / ParkDetails / ParkDays / ParkHeraldry.
        //
        // Delegating leaves exactly ONE place that assembles each console, so the next
        // key added to either one cannot be missed here. Both delegates re-run their own
        // front door, which is strictly narrower than or equal to the kingdom-standing
        // check above, and both are idempotent reads.
        //
        // Message/Error are captured and re-applied AFTER the delegate: the outcome of
        // the reset is the whole point of this route, and the delegates splat
        // get_kingdom_details()/get_park_info() straight into $this->data, so a future
        // key of either name in those payloads would silently eat the notice.
        $_notice      = $this->data['Message'] ?? null;
        $_noticeError = $this->data['Error']   ?? null;

        if ($type == 'kingdom') {
            $this->kingdom($id);
        } elseif ($type == 'park') {
            $this->park($id);
        }

        if ($_notice !== null) {
            $this->data['Message'] = $_notice;
        }
        if ($_noticeError !== null) {
            $this->data['Error'] = $_noticeError;
        }
    }

    public function serverhealth()
    {
        $this->template = 'Admin_serverhealth.tpl';
        $_uid = isset($this->session->user_id) ? (int)$this->session->user_id : 0;
        if (!$this->Authorization->has_permission_or_authority($_uid, 'global.health.view', 'global', 0, AUTH_ADMIN)) {
            header('Location: ' . UIR . 'Admin');
            exit;
        }
        $this->data['page_title'] = 'Server Health';
        unset($this->data['menu']['kingdom'], $this->data['menu']['park']);

        $this->data['ShowLoadTest'] = (getenv('ENVIRONMENT') === 'DEV');
        if ($this->data['ShowLoadTest']) {
            $this->load_model('AdminDashboard');
            $kingdoms = $this->AdminDashboard->load_test_kingdom_targets(10);
            $targets = [['label' => 'Home Page', 'url' => 'Home/index']];
            foreach ($kingdoms as $kr) {
                $targets[] = ['label' => 'Kingdom: ' . $kr['KingdomName'], 'url' => 'Kingdom/profile/' . $kr['KingdomId']];
            }
            $this->data['LoadTestTargets'] = $targets;
        }
    }

    /** Direct route for e2e (Route=Admin/serverhealth_weather_stats). */
    public function serverhealth_weather_stats()
    {
        $this->emit_serverhealth_weather_stats(getenv('ENVIRONMENT') === 'DEV');
    }

    private function emit_serverhealth_weather_stats(bool $loginOnly = false): void
    {
        header('Content-Type: application/json');
        if (!isset($this->session->user_id)) {
            echo json_encode(['status' => 5, 'error' => 'Not logged in']);
            exit;
        }
        if (!$loginOnly) {
            $uid = (int)($this->session->user_id ?? 0);
            if (!$this->Authorization->has_permission_or_authority($uid, 'global.health.view', 'global', 0, AUTH_ADMIN)) {
                echo json_encode(['status' => 5, 'error' => 'Unauthorized']);
                exit;
            }
        }
        $this->load_model('AdminDashboard');
        $stats = $this->AdminDashboard->api_stats(3);
        echo json_encode(['status' => 0, 'stats' => $stats, 'wx' => $stats]);
        exit;
    }

    public function ajax($action = null)
    {
        header('Content-Type: application/json');
        if (!isset($this->session->user_id)) {
            echo json_encode(['status' => 5, 'error' => 'Not logged in']);
            exit;
        }
        $uid = (int)($this->session->user_id ?? 0);
        // Per-arm RBAC key, legacy admin row as the fallback. One blanket AUTH_ADMIN gate
        // made every global.* key the domain already honours unreachable from the console;
        // keying the gate by action keeps the grants separate, so a holder of
        // global.health.view reaches the diagnostics arms without also reaching the player
        // and kingdom arms. An arm with no registry key of its own stays admin-only.
        $ajaxPermKeys = [
            'banplayer'                     => 'global.player.ban',
            'createkingdom'                 => 'global.kingdom.manage',
            // Create Kingdom's abbreviation pre-check: a read-only helper for createkingdom.
            'checkabbr'                     => 'global.kingdom.manage',
            'serverhealth_stats'            => 'global.health.view',
            'serverhealth_fs_check'         => 'global.health.view',
            'serverhealth_memcache_check'   => 'global.health.view',
            'serverhealth_opcache_check'    => 'global.health.view',
            'serverhealth_weather_refresh'  => 'global.health.view',
            'serverhealth_weather_stats'    => 'global.health.view',
        ];
        $ajaxPermKey = $ajaxPermKeys[(string)$action] ?? null;
        if (
            (!$ajaxPermKey || !$this->Authorization->has_permission_or_authority($uid, $ajaxPermKey, 'global', 0, AUTH_ADMIN))
            && !$this->Authorization->has_authority($uid, AUTH_ADMIN, 0, AUTH_ADMIN)
        ) {
            echo json_encode(['status' => 5, 'error' => 'Unauthorized']);
            exit;
        }

        if ($action === 'suspendplayer') {
            $this->load_model('Player');
            $mid        = (int)($_POST['MundaneId']  ?? 0);
            $suspended  = (int)($_POST['Suspended']  ?? 1);
            $byId       = (int)($_POST['SuspendedById'] ?? 0);
            $at         = trim($_POST['SuspendedAt']    ?? '');
            $until      = trim($_POST['SuspendedUntil'] ?? '');
            $reason     = trim($_POST['Suspension']    ?? '');
            $propagates = (int)($_POST['SuspensionPropagates'] ?? 0);
            if (!$mid) {
                echo json_encode(['status' => 1, 'error' => 'Select a player.']);
                exit;
            }
            if (!$byId) {
                $this->load_model('AdminDashboard');
                $byId = $this->AdminDashboard->infer_suspended_by_id($mid, 0, (int)$this->session->user_id);
            }
            $r = $this->Player->suspend_player([
                'Token'                => $this->session->token,
                'MundaneId'            => $mid,
                'Suspended'            => (bool)$suspended,
                'SuspendedById'        => $byId ?: null,
                'SuspendedAt'          => $at,
                'SuspendedUntil'       => $until,
                'Suspension'           => $reason,
                'SuspensionPropagates' => $propagates,
            ]);
            // SetPlayerSuspension returns null on success (no explicit return Success() in service layer)
            echo ($r === null || $r['Status'] == 0)
                ? json_encode(['status' => 0])
                : json_encode(['status' => $r['Status'] ?? 1, 'error' => rtrim(($r['Error'] ?? 'Error') . ': ' . ($r['Detail'] ?? ''), ': ')]);

        } elseif ($action === 'banplayer') {
            $this->load_model('Player');
            $mid    = (int)($_POST['MundaneId'] ?? 0);
            $banned = (int)($_POST['Banned']    ?? 0);
            if (!$mid) {
                echo json_encode(['status' => 1, 'error' => 'Select a player.']);
                exit;
            }
            $r = $this->Player->set_ban([
                'Token'     => $this->session->token,
                'MundaneId' => $mid,
                'Banned'    => $banned,
            ]);
            echo ($r['Status'] == 0)
                ? json_encode(['status' => 0])
                : json_encode(['status' => $r['Status'], 'error' => rtrim(($r['Error'] ?? 'Error') . ': ' . ($r['Detail'] ?? ''), ': ')]);

        } elseif ($action === 'mergepark') {
            $this->load_model('Park');
            $from = (int)($_POST['FromParkId'] ?? 0);
            $to   = (int)($_POST['ToParkId']   ?? 0);
            if (!$from || !$to) {
                echo json_encode(['status' => 1, 'error' => 'Both parks are required.']);
                exit;
            }
            if ($from === $to) {
                echo json_encode(['status' => 1, 'error' => 'Cannot merge a park into itself.']);
                exit;
            }
            $r = $this->Park->mergeparks([
                'Token'      => $this->session->token,
                'FromParkId' => $from,
                'ToParkId'   => $to,
            ]);
            echo ($r['Status'] == 0)
                ? json_encode(['status' => 0])
                : json_encode(['status' => $r['Status'], 'error' => rtrim(($r['Error'] ?? 'Error') . ': ' . ($r['Detail'] ?? ''), ': ')]);

        } elseif ($action === 'checkparkabbr') {
            $park_id    = (int)($_POST['ParkId']    ?? 0);
            $kingdom_id = (int)($_POST['KingdomId'] ?? 0);
            if (!$park_id || !$kingdom_id) {
                echo json_encode(['status' => 1, 'error' => 'Missing parameters.']);
                exit;
            }
            $this->load_model('AdminDashboard');
            $result = $this->AdminDashboard->park_abbr_check($park_id, $kingdom_id);
            echo json_encode($result);
            exit;

        } elseif ($action === 'transferpark') {
            $this->load_model('Park');
            $park_id    = (int)($_POST['ParkId']    ?? 0);
            $kingdom_id = (int)($_POST['KingdomId'] ?? 0);
            if (!$park_id || !$kingdom_id) {
                echo json_encode(['status' => 1, 'error' => 'Park and destination kingdom are required.']);
                exit;
            }
            $new_abbr   = preg_replace('/[^A-Za-z0-9]/', '', strtoupper(trim($_POST['Abbreviation'] ?? '')));
            $r = $this->Park->TransferPark([
                'Token'        => $this->session->token,
                'ParkId'       => $park_id,
                'KingdomId'    => $kingdom_id,
                'Abbreviation' => $new_abbr,
            ]);
            echo ($r['Status'] == 0)
                ? json_encode(['status' => 0])
                : json_encode(['status' => $r['Status'], 'error' => rtrim(($r['Error'] ?? 'Error') . ': ' . ($r['Detail'] ?? ''), ': ')]);

        } elseif ($action === 'mergeunit') {
            $this->load_model('Unit');
            $from = (int)($_POST['FromUnitId'] ?? 0);
            $to   = (int)($_POST['ToUnitId']   ?? 0);
            if (!$from || !$to) {
                echo json_encode(['status' => 1, 'error' => 'Both units are required.']);
                exit;
            }
            if ($from === $to) {
                echo json_encode(['status' => 1, 'error' => 'Cannot merge a unit into itself.']);
                exit;
            }
            $r = $this->Unit->merge([
                'Token'      => $this->session->token,
                'FromUnitId' => $from,
                'ToUnitId'   => $to,
            ]);
            echo ($r['Status'] == 0)
                ? json_encode(['status' => 0])
                : json_encode(['status' => $r['Status'], 'error' => rtrim(($r['Error'] ?? 'Error') . ': ' . ($r['Detail'] ?? ''), ': ')]);

        } elseif ($action === 'checkabbr') {
            $abbr      = preg_replace('/[^A-Za-z0-9]/', '', strtoupper(trim($_POST['Abbreviation'] ?? '')));
            $excludeId = (int)($_POST['ExcludeKingdomId'] ?? 0);
            if (!strlen($abbr)) {
                echo json_encode(['status' => 0, 'taken' => false]);
                exit;
            }
            $this->load_model('AdminDashboard');
            echo json_encode($this->AdminDashboard->kingdom_abbr_check($abbr, $excludeId));

        } elseif ($action === 'createkingdom') {
            $this->load_model('Kingdom');
            $name   = trim($_POST['Name'] ?? '');
            $abbr   = preg_replace('/[^A-Za-z0-9]/', '', strtoupper(trim($_POST['Abbreviation'] ?? '')));
            $parentId = (int)($_POST['ParentKingdomId'] ?? 0);
            if (!strlen($name)) {
                echo json_encode(['status' => 1, 'error' => 'Kingdom must have a name.']);
                exit;
            }
            if (!strlen($abbr)) {
                echo json_encode(['status' => 1, 'error' => 'Kingdom must have an abbreviation.']);
                exit;
            }
            $r = $this->Kingdom->create_kingdom([
                'Token'                   => $this->session->token,
                'Name'                    => $name,
                'Abbreviation'            => $abbr,
                'ParentKingdomId'         => $parentId,
                'AttendancePeriodType'    => in_array($_POST['AttendancePeriodType'] ?? '', ['week','month']) ? $_POST['AttendancePeriodType'] : 'week',
                'AttendancePeriod'        => max(1, (int)($_POST['AttendancePeriod']        ?? 26)),
                'AttendanceWeeklyMinimum' => strlen(trim($_POST['AttendanceWeeklyMinimum'] ?? '')) ? max(0, (int)$_POST['AttendanceWeeklyMinimum']) : null,
                'AttendanceDailyMinimum'  => strlen(trim($_POST['AttendanceDailyMinimum']  ?? '')) ? max(0, (int)$_POST['AttendanceDailyMinimum']) : null,
                'AttendanceCreditMinimum' => strlen(trim($_POST['AttendanceCreditMinimum'] ?? '')) ? max(0, (int)$_POST['AttendanceCreditMinimum']) : null,
                'MonthlyCreditMaximum'    => strlen(trim($_POST['MonthlyCreditMaximum']    ?? '')) ? max(0, (int)$_POST['MonthlyCreditMaximum']) : null,
                'DuesPeriodType'          => in_array($_POST['DuesPeriodType'] ?? '', ['week','month']) ? $_POST['DuesPeriodType'] : 'month',
                'DuesPeriod'              => max(1, (int)($_POST['DuesPeriod']   ?? 6)),
                'DuesAmount'              => max(0, (float)($_POST['DuesAmount'] ?? 6)),
                'KingdomDuesTake'         => max(0, (float)($_POST['KingdomDuesTake'] ?? 1)),
            ]);
            echo ($r['Status'] == 0)
                ? json_encode(['status' => 0, 'kingdomId' => (int)($r['Detail'] ?? 0)])
                : json_encode(['status' => $r['Status'], 'error' => rtrim(($r['Error'] ?? 'Error') . ': ' . ($r['Detail'] ?? ''), ': ')]);

        } elseif ($action === 'serverhealth_stats') {
            $fpm_data = null;
            $fpm_workers = [];
            $fpm_json = @file_get_contents('http://127.0.0.1/fpm-status?json&full');
            if ($fpm_json) {
                $fpm_data = json_decode($fpm_json, true);
                if (!empty($fpm_data['processes']) && is_array($fpm_data['processes'])) {
                    foreach ($fpm_data['processes'] as $proc) {
                        if (($proc['state'] ?? '') !== 'Running') {
                            continue;
                        }
                        $uri = $proc['request uri'] ?? '';
                        if (strpos($uri, '/fpm-status') === 0) {
                            continue;
                        }
                        if (strpos($uri, 'serverhealth_stats') !== false) {
                            continue;
                        }
                        $fpm_workers[] = [
                            'pid'      => (int)($proc['pid'] ?? 0),
                            'duration' => (int)($proc['request duration'] ?? 0),
                            'method'   => $proc['request method'] ?? '',
                            'uri'      => $uri,
                        ];
                    }
                    unset($fpm_data['processes']);
                }
            }

            $wanted = ['Slow_queries','Threads_connected','Threads_running','Questions','Uptime','Max_used_connections','Connections','Com_select','Com_insert','Com_update','Com_delete','Com_show_fields','Com_show_keys','Innodb_row_lock_current_waits','Innodb_row_lock_waits','Innodb_row_lock_time'];
            $this->load_model('AdminDashboard');
            $sessionToken = (string) ($this->session->token ?? '');
            $db_status = $this->AdminDashboard->server_health_db_status($wanted, $sessionToken);
            $processes = $this->AdminDashboard->server_health_processes(20, $sessionToken);

            $weather   = null;
            $wr = $this->AdminDashboard->server_health_weather_summary($sessionToken);
            $total     = (int)$wr['total_active'];
            $fresh     = (int)$wr['fresh'];
            $aging     = (int)$wr['aging'];
            $stale_row = (int)$wr['stale_row'];
            $weather = [
                'parks_active'        => $total,
                'parks_fresh'         => $fresh,
                'parks_aging'         => $aging,
                'parks_stale'         => $stale_row,
                'parks_no_data'       => max(0, $total - $fresh - $aging - $stale_row),
                'parks_oldest_min'    => $wr['oldest_min'],
                'events_upcoming'     => (int)$wr['events_upcoming'],
                'events_with_coords'  => (int)$wr['events_with_coords'],
            ];

            // Memcache health — cheap (single getStats roundtrip). Surfaced
            // on the live poll so a sudden curr_items drop or cmd_flush bump
            // is visible without clicking the on-demand panel.
            $memcache = null;
            if (class_exists('Memcached')) {
                $m = new Memcached();
                $m->addServer('localhost', 11211);
                $mstats = @$m->getStats();
                if (is_array($mstats) && !empty($mstats)) {
                    $first = reset($mstats);
                    $memcache = [
                        'uptime'            => (int)($first['uptime']            ?? 0),
                        'curr_items'        => (int)($first['curr_items']        ?? 0),
                        'evictions'         => (int)($first['evictions']         ?? 0),
                        'cmd_flush'         => (int)($first['cmd_flush']         ?? 0),
                        'curr_connections'  => (int)($first['curr_connections']  ?? 0),
                        'total_connections' => (int)($first['total_connections'] ?? 0),
                        'bytes'             => (int)($first['bytes']             ?? 0),
                        'limit_maxbytes'    => (int)($first['limit_maxbytes']    ?? 0),
                        'get_hits'          => (int)($first['get_hits']          ?? 0),
                        'get_misses'        => (int)($first['get_misses']        ?? 0),
                    ];
                }
            }

            echo json_encode(['status' => 0, 'fpm' => $fpm_data, 'workers' => $fpm_workers, 'db' => $db_status, 'processes' => $processes, 'memcache' => $memcache, 'weather' => $weather]);

        } elseif ($action === 'serverhealth_fs_check') {
            // On-demand filesystem check — not part of the 2s poll so the shell call
            // and OS reads are bounded by user clicks.
            $out = ['status' => 0];
            $total = @disk_total_space('/');
            $free  = @disk_free_space('/');
            if ($total && $free !== false) {
                $out['disk'] = [
                    'total'    => (int)$total,
                    'free'     => (int)$free,
                    'used_pct' => round(($total - $free) / $total * 100, 1),
                ];
            }
            $df = @shell_exec('df -i / 2>/dev/null | tail -n 1');
            if ($df) {
                $cols = preg_split('/\s+/', trim($df));
                // Expected: filesystem inodes_total inodes_used inodes_free use% mount
                if (count($cols) >= 5 && is_numeric($cols[1])) {
                    $out['inodes'] = [
                        'total'    => (int)$cols[1],
                        'used'     => (int)$cols[2],
                        'free'     => (int)$cols[3],
                        'used_pct' => (float)rtrim($cols[4], '%'),
                    ];
                }
            }
            echo json_encode($out);

        } elseif ($action === 'serverhealth_memcache_check') {
            $out = ['status' => 0];
            if (class_exists('Memcached')) {
                $m = new Memcached();
                $m->addServer('localhost', 11211);
                $stats = @$m->getStats();
                if (is_array($stats) && !empty($stats)) {
                    $first = reset($stats);
                    $out['memcache'] = [
                        'bytes'          => (int)($first['bytes']          ?? 0),
                        'limit_maxbytes' => (int)($first['limit_maxbytes'] ?? 0),
                        'curr_items'     => (int)($first['curr_items']     ?? 0),
                        'evictions'      => (int)($first['evictions']      ?? 0),
                        'get_hits'       => (int)($first['get_hits']       ?? 0),
                        'get_misses'     => (int)($first['get_misses']     ?? 0),
                    ];
                }
            }
            echo json_encode($out);

        } elseif ($action === 'serverhealth_opcache_check') {
            $out = ['status' => 0];
            if (function_exists('opcache_get_status')) {
                $st = @opcache_get_status(false);
                if (is_array($st)) {
                    $out['opcache'] = [
                        'memory_used'   => (int)($st['memory_usage']['used_memory']     ?? 0),
                        'memory_total'  => (int)(($st['memory_usage']['used_memory']    ?? 0) + ($st['memory_usage']['free_memory'] ?? 0) + ($st['memory_usage']['wasted_memory'] ?? 0)),
                        'memory_wasted' => (int)($st['memory_usage']['wasted_memory']   ?? 0),
                        'scripts'       => (int)($st['opcache_statistics']['num_cached_scripts'] ?? 0),
                        'hit_rate'      => (float)($st['opcache_statistics']['opcache_hit_rate'] ?? 0),
                    ];
                }
            }
            echo json_encode($out);

        } elseif ($action === 'serverhealth_weather_refresh') {
            $this->load_model('AdminDashboard');
            $refresh = $this->AdminDashboard->admin_refresh_with_prior();
            echo json_encode([
                'status'  => 0,
                'weather' => $refresh,
            ]);

        } elseif ($action === 'serverhealth_weather_stats') {
            $this->emit_serverhealth_weather_stats(false);

        } else {
            echo json_encode(['status' => 1, 'error' => 'Unknown action']);
        }
        exit;
    }

    private function kingdom_route($id)
    {
        $this->data['kingdom_id'] = $id;
        $this->session->kingdom_id = $id;

        if (isset($this->request->kingdom_name)) {
            $this->session->kingdom_name = $this->request->kingdom_name;
        } elseif (!isset($this->session->kingdom_name)) {
            // Direct link
            $this->session->kingdom_name = $this->Kingdom->get_kingdom_name($id);
        }
        $this->data['kingdom_name'] = $this->session->kingdom_name;

        unset($this->session->park_id);
        unset($this->session->park_name);
        if ($this->data['LoggedIn']) {
            $this->data['menu']['admin'] = array( 'url' => UIR.'Admin/kingdom/'.$this->session->kingdom_id, 'display' => 'Admin Panel <i class="fas fa-cog"></i>', 'no-crumb' => 'no-crumb' );
        }
        $this->data['menu']['kingdom'] = array( 'url' => UIR.'Kingdom/profile/'.$this->session->kingdom_id, 'display' => $this->session->kingdom_name );
    }

    private function park_route($id)
    {
        $this->session->park_id = $id;

        if (!isset($this->session->kingdom_id)) {
            // Direct link
            $park_info = $this->Park->get_park_info($id);
            $this->session->park_name = $park_info['ParkInfo']['ParkName'];
            $this->session->kingdom_id = $park_info['KingdomInfo']['KingdomId'];
            $this->session->kingdom_name = $park_info['KingdomInfo']['KingdomName'];
        }
        $this->data['kingdom_id'] = $this->session->kingdom_id;
        $this->data['park_id'] = $this->session->park_id;
        $this->data['kingdom_name'] = $this->session->kingdom_id;

        if (isset($this->request->park_name)) {
            $this->session->park_name = $this->request->park_name;
        }
        $this->data['park_name'] = $this->session->park_name;

        if ($this->data['LoggedIn']) {
            $this->data['menu']['admin'] = array( 'url' => UIR.'Admin/park/'.$this->session->park_id, 'display' => 'Admin Panel <i class="fas fa-cog"></i>', 'no-crumb' => 'no-crumb' );
        }
        $this->data['menu']['kingdom'] = array( 'url' => UIR.'Kingdom/profile/'.$this->session->kingdom_id, 'display' => $this->session->kingdom_name );
        $this->data['menu']['park'] = array( 'url' => UIR.'Park/profile/'.$this->session->park_id, 'display' => $this->session->park_name );
    }

    public function stateofamtgard($duh = null)
    {
        if (!isset($this->session->user_id)) {
            header('Location: ' . UIR . 'Home/index/login');
            exit;
        }
        $this->load_model('AdminDashboard');
        $bootstrap = $this->AdminDashboard->state_of_amtgard_bootstrap();
        $this->data['Kingdoms'] = $bootstrap['Kingdoms'];
        $this->data['MinDate'] = $bootstrap['MinDate'];
        $this->data['MaxDate'] = $bootstrap['MaxDate'];
        $this->data['RangeLimitMonths'] = $bootstrap['RangeLimitMonths'];
        $this->data['page_title'] = 'State of Amtgard Report';
        $this->template = '../revised-frontend/StateOfAmtgard_index.tpl';
    }

    /**
     * Player::ResetWaivers' own check, asked through the model so tile and endpoint agree.
     *
     * $scope must be the scope the reset will actually be submitted under: a park reset is
     * authorized against the park, never against its kingdom.
     */
    private function admin_can_reset_waivers(int $uid, string $scope, int $scopeId): bool
    {
        $this->load_model('Player');
        return $this->Player->may_reset_waivers($uid, $scope, $scopeId);
    }

    private function admin_can_edit_kingdom_reports(int $uid, int $kingdomId): bool
    {
        return $uid > 0 && $this->Authorization->has_permission_or_authority($uid, 'kingdom.details.edit', 'kingdom', $kingdomId, AUTH_EDIT);
    }

    private function set_admin_kingdom_auth_flags(int $uid, int $kingdomId): void
    {
        $this->data['CanResetWaivers'] = $this->admin_can_reset_waivers($uid, 'kingdom', $kingdomId);
        $this->data['CanEditKingdomReports'] = $this->admin_can_edit_kingdom_reports($uid, $kingdomId);
        $this->data['CanPrintScrolls'] = $this->admin_can_print_scrolls($uid, AUTH_KINGDOM, $kingdomId);
    }

    private function admin_can_print_scrolls(int $uid, string $authType, int $scopeId): bool
    {
        $this->load_model('Scrollery');
        return $this->Scrollery->may_issue_for($uid, $authType === AUTH_KINGDOM ? 'kingdom' : 'park', $scopeId);
    }

    /**
     * Refuse an award grant so BOTH clients of Admin/player/<id>/addaward can see it.
     *
     * The legacy page reads $this->data['Error']. The CRM's kingdom and park Enter
     * Awards modals (knDoSave / pkDoSave in revised.js) fetch this route and never
     * look at the body -- it is a whole rendered admin page -- so every rejection
     * here used to be reported to the officer as a successful grant. The header is a
     * machine-readable echo of the same message; it costs nothing on the page render
     * and is same-origin, so the modals can read it.
     */
    private function reject_award_grant(string $message): void
    {
        $this->data['Error'] = $message;
        if (!headers_sent()) {
            // Header values are a single line of ASCII; the messages here are literals,
            // but strip control characters rather than trusting that to stay true.
            header('X-Award-Error: ' . preg_replace('/[^\x20-\x7E]/', ' ', $message));
        }
    }

    /**
     * After a successful addaward: tell knDoSave / pkDoSave (which read headers, the
     * body being a rendered page) what they need for print-after-grant and for the
     * court lines the grant settled.
     *
     *  X-Ork-Awards-Id / X-Ork-Printable — the row just written, and whether THIS
     *    officer may print its scroll (Model_Scrollery::award_is_printable, the render
     *    route's own gate), so the modal never offers a dead link.
     *  X-Ork-Print-Chunk — Scroll::PRINT_CHUNK, the most scrolls one print tab takes;
     *    the modal's "Print these N scrolls" splits a long run into windows that size.
     *  X-Ork-Court-Lines — open court lines drawn from the source rec that were marked
     *    given (the same reconcile PlayerAjax::grantaward runs), so a later finalize
     *    cannot grant the award a second time.
     *
     * Everything here runs AFTER the permanent award row is committed, so nothing may
     * throw out of it: a 500 would read as "Save failed" and a retry would write a
     * second award (AddAward has no duplicate guard).
     */
    private function emit_award_grant_followups(array $r, int $recipientId, int $sourceRec): void
    {
        if (headers_sent()) {
            return;
        }
        $awardsId = (int)($r['AwardsId'] ?? 0);
        if ($awardsId > 0) {
            $printable = false;
            try {
                $this->load_model('Scrollery');
                $printable = $this->Scrollery->award_is_printable($awardsId, (int)$this->session->user_id);
            } catch (\Throwable $e) {
                error_log('Admin::addaward printable check failed (award ' . $awardsId . '): ' . $e->getMessage());
            }
            header('X-Ork-Awards-Id: ' . $awardsId);
            header('X-Ork-Printable: ' . ($printable ? '1' : '0'));
            if ($printable) {
                header('X-Ork-Print-Chunk: ' . (int)Scroll::PRINT_CHUNK);
            }
        }
        // Only once the rec is closed as granted: a rec left open (the award does not
        // back it) must keep its court line open too.
        if ($sourceRec > 0 && !empty($r['RecClosed'])) {
            $courtLines = 0;
            try {
                $this->load_model('Court');
                // The acting officer scopes the reconcile: only lines on courts they can
                // manage, never on a completed court (see Court::reconcileGrantForRecommendation).
                $courtLines = (int)$this->Court->reconcile_grant_for_recommendation(
                    $sourceRec,
                    $awardsId,
                    (int)$this->request->Admin_player->GivenById,
                    (int)$this->request->Admin_player->Rank,
                    $recipientId,
                    (int)$this->request->Admin_player->KingdomAwardId,
                    'leave',
                    (int)$this->session->user_id
                );
            } catch (\Throwable $e) {
                error_log('Admin::addaward court reconcile failed (award ' . $awardsId . ', rec ' . $sourceRec . '): ' . $e->getMessage());
            }
            header('X-Ork-Court-Lines: ' . $courtLines);
        }
    }

    /**
     * Does $uid have ANY administrative standing in this kingdom?
     *
     * The Admin_kingdom template exposes kingdom details, the park summary and the whole
     * Reports link list, so the page itself needs a front door even though each card is
     * separately capability-gated. Every route that renders that template must ask this --
     * Admin::kingdom() is not the only one (Admin::resetwaivers() renders it too, and was
     * serving the full page to any logged-in player).
     *
     * The qualification-test capabilities count: a non-officer test manager legitimately
     * reaches this page for the Qualification Tests section. So do the Court Planner
     * (Court::can_manage) and Bonus Credits (define or grant) capabilities: each has its
     * own tile, and an officer who holds one only through an RBAC role has no other way
     * into the console. Every check is the model method the tile's destination uses.
     */
    private function admin_has_kingdom_standing(int $uid, int $kingdomId): bool
    {
        // The definition lives on the base Controller so the nav's Admin Panel entry
        // and this front door cannot drift apart.
        return $this->has_kingdom_admin_standing($uid, $kingdomId);
    }

    private function admin_has_kingdom_officer_standing(int $uid, int $kingdomId): bool
    {
        return $this->has_kingdom_officer_standing($uid, $kingdomId);
    }

    private function admin_can_kingdom_bonus_credits(int $uid, int $kingdomId): bool
    {
        return $this->can_open_kingdom_bonus_credits($uid, $kingdomId);
    }

}

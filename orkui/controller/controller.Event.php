<?php

class Controller_Event extends Controller
{
    public function __construct($call = null, $id = null)
    {
        parent::__construct($call, $id);

        $this->load_model('Park');
        $this->load_model('Kingdom');

        $params = explode('/', $id);
        $event_id = (int) $params[0];

        $_uid = isset($this->session->user_id) ? (int)$this->session->user_id : 0;
        // A draft this viewer may not see: load none of it, so neither the page title
        // nor the menu can name it. The actions below show the "not visible" page.
        if (valid_id($event_id) && !$this->Event->can_view_event($_uid, $event_id)) {
            $this->data['page_title'] = 'Event';
            return;
        }

        $this->data['EventDetails'] = $this->Event->get_event_details($event_id);
        if ($this->data['EventDetails']['Status']['Status'] != 0) {
            $this->data['Error'] = $this->data['EventDetails']['Status']['Error'];
        }
        $this->data[ 'page_title' ] = $this->data['EventDetails']['Name'];

        // The trail so far is the last park and kingdom the viewer visited. An event's own
        // trail replaces all of it: a kingdom event has no park to replace that one with.
        if (valid_id($event_id)) {
            unset($this->data['menu']['kingdom'], $this->data['menu']['park']);
        }
        if (valid_id($this->data['EventDetails']['KingdomId'])) {
            $this->data['menu']['kingdom'] = array( 'url' => UIR.'Kingdom/profile/'.$this->data['EventDetails']['KingdomId'], 'display' => $this->data['EventDetails']['EventInfo'][0]['KingdomName'] );
        }
        if (valid_id($this->data['EventDetails']['ParkId'])) {
            $this->data['menu']['park'] = array( 'url' => UIR.'Park/profile/'.$this->data['EventDetails']['ParkId'], 'display' => $this->data['EventDetails']['EventInfo'][0]['ParkName'] );
        }
        $this->data['menu']['event'] = array( 'url' => UIR.'Event/index/'.$id, 'display' => $this->data['EventDetails']['Name'] );
        if ($_uid > 0 && valid_id($id) && $this->Authorization->has_authority($_uid, AUTH_EVENT, (int)$id, AUTH_EDIT)) {
            $this->data['menu']['admin'] = array( 'url' => UIR.'Admin/event/'.$id, 'display' => 'Admin Panel <i class="fas fa-cog"></i>', 'no-crumb' => 'no-crumb' );
            $this->data['menulist']['admin'] = array(
                array( 'url' => UIR.'Admin/event/'.$id, 'display' => 'Event' )
            );
        }
    }

    /** The "This event isn't visible" page, with nothing of the event on it. */
    private function show_hidden_event(int $event_id, int $detail_id = 0): void
    {
        $this->template = '../revised-frontend/Eventnew_index.tpl';
        unset(
            $this->data['menu']['kingdom'],
            $this->data['menu']['park'],
            $this->data['menu']['event'],
            $this->data['og'],
            $this->data['jsonld'],
            $this->data['EventDetails'],
            $this->data['EventInfo']
        );
        $this->data['page_title']   = 'Event';
        $this->data['event_id']     = $event_id;
        $this->data['detail_id']    = $detail_id;
        $this->data['DraftBlocked'] = true;
    }

    public function index($event_id = null)
    {
        $event_id = (int) $event_id;
        $uid = isset($this->session->user_id) ? (int)$this->session->user_id : 0;
        if (!$this->Event->can_view_event($uid, $event_id)) {
            // detail() tells a draft from an event that does not exist.
            header('Location: ' . UIR . 'Event/detail/' . $event_id);
            exit;
        }
        $this->data['EventDetails'] = $this->Event->get_event_details($event_id);
        if ($this->data['EventDetails']['Status']['Status'] != 0) {
            header('Location: ' . UIR . 'Event/list');
            exit;
        }
        if ($this->request->exists('Admin_event')) {
            $this->data['Admin_event'] = $this->request->Admin_event->Request;
        }

        if ($uid > 0 && isset($this->request->rsvp_detail_id)) {
            $detail_id = (int)$this->request->rsvp_detail_id;
            if ($this->Event->detail_belongs_to_event($event_id, $detail_id)) {
                $this->Event->toggle_rsvp($detail_id, $uid, (string)($this->session->token ?? ''));
            }
            header('Location: ' . UIR . 'Event/index/' . $event_id);
            exit;
        }

        $can_manage = $uid > 0 && valid_id($event_id)
            && $this->Authorization->has_authority($uid, AUTH_EVENT, $event_id, AUTH_CREATE);
        $this->data['CanManageEvent'] = $can_manage;

        $rsvp_data = [];
        $allDetails = $this->data['EventDetails']['CalendarEventDetails'] ?? [];
        if (!empty($allDetails)) {
            $detailIds = array_map(function ($d) {
                return (int)$d['EventCalendarDetailId'];
            }, $allDetails);
            $summary = $this->Event->get_rsvp_summary_batch($detailIds, $uid);
            foreach ($allDetails as $detail) {
                $did = (int)$detail['EventCalendarDetailId'];
                $counts = $summary[$did] ?? ['going' => 0, 'interested' => 0, 'total' => 0, 'status' => ''];
                $userStatus = $counts['status'] !== '' ? $counts['status'] : false;
                $rsvp_data[$did] = [
                    'Count'         => $counts['total'],
                    'UserAttending' => $userStatus,
                    'List'          => $can_manage ? $this->Event->get_rsvp_list($did) : [],
                ];
            }
        }
        $this->data['RsvpData'] = $rsvp_data;
    }

    public function template($event_id = null)
    {
        $this->template = '../revised-frontend/Eventtemplatenew_index.tpl';
        $event_id = (int)preg_replace('/[^0-9]/', '', $event_id);
        $uid      = isset($this->session->user_id) ? (int)$this->session->user_id : 0;
        if (!isset($this->data['EventDetails']) || !$this->Event->can_view_event($uid, $event_id)) {
            $this->show_hidden_event($event_id);
            return;
        }
        $details  = $this->data['EventDetails'];
        $info     = $details['EventInfo'][0] ?? [];

        if (!empty($info['KingdomId'])) {
            $this->data['menu']['kingdom'] = [
                'url'     => UIR . 'Kingdom/profile/' . $info['KingdomId'],
                'display' => $info['KingdomName'],
            ];
        }
        if (!empty($info['ParkId'])) {
            $this->data['menu']['park'] = [
                'url'     => UIR . 'Park/profile/' . $info['ParkId'],
                'display' => $info['ParkName'],
            ];
        }
        $this->data['menu']['event'] = [
            'url'     => '',
            'display' => $details['Name'],
        ];
        $uid = isset($this->session->user_id) ? (int)$this->session->user_id : 0;
        $can_manage = $uid > 0 && $this->Authorization->has_authority($uid, AUTH_EVENT, $event_id, AUTH_CREATE);
        if ($can_manage) {
            $this->data['menu']['admin'] = [
                'url'      => UIR . 'Admin/event/' . $event_id,
                'display'  => 'Admin Panel <i class="fas fa-cog"></i>',
                'no-crumb' => 'no-crumb',
            ];
            $this->data['menulist']['admin'] = [
                [ 'url' => UIR . 'Admin/event/' . $event_id, 'display' => 'Event' ],
            ];
        }

        $now      = time();
        $upcoming = [];
        $past     = [];

        foreach ($details['CalendarEventDetails'] ?? [] as $cd) {
            $cd['_LocationDisplay'] = '';
            $cd['_MapLink']         = '';
            if (!empty($cd['Location'])) {
                $loc = json_decode(stripslashes($cd['Location']));
                if ($loc) {
                    $pt = isset($loc->location) ? $loc->location : ($loc->bounds->northeast ?? null);
                    if ($pt) {
                        $cd['_MapLink'] = 'https://maps.google.com/maps?q=@' . $pt->lat . ',' . $pt->lng;
                    }
                }
            }
            $parts = array_filter([
                $cd['City']     ?? '',
                $cd['Province'] ?? '',
                $cd['Country']  ?? '',
            ]);
            $cd['_LocationDisplay'] = implode(', ', $parts);

            if (strtotime($cd['EventStart']) > $now) {
                $upcoming[] = $cd;
            } else {
                $past[] = $cd;
            }
        }

        usort($upcoming, fn ($a, $b) => strcmp($a['EventStart'], $b['EventStart']));
        usort($past, fn ($a, $b) => strcmp($b['EventStart'], $a['EventStart']));

        // Attach RSVP counts to all occurrences in a single batch query
        $allCds = array_merge($upcoming, $past);
        if (!empty($allCds)) {
            $detailIds = array_map(fn ($cd) => (int)$cd['EventCalendarDetailId'], $allCds);
            $rsvpCounts = $this->Event->get_rsvp_total_counts_batch($detailIds);
            foreach ($upcoming as &$cd) {
                $cd['_RsvpCount'] = $rsvpCounts[(int)$cd['EventCalendarDetailId']] ?? 0;
            }
            unset($cd);
            foreach ($past as &$cd) {
                $cd['_RsvpCount'] = $rsvpCounts[(int)$cd['EventCalendarDetailId']] ?? 0;
            }
            unset($cd);
        }

        $this->data['Upcoming']   = $upcoming;
        $this->data['Past']       = $past;
        $this->data['TotalDates'] = count($details['CalendarEventDetails'] ?? []);
        $this->data['NextDate']   = count($upcoming) > 0 ? $upcoming[0]['EventStart'] : null;
        $this->data['EventInfo']  = $info;

        $uid = isset($this->session->user_id) ? (int)$this->session->user_id : 0;
        $this->data['CanManageEvent'] = $uid > 0
            && $this->Authorization->has_authority($uid, AUTH_EVENT, $event_id, AUTH_CREATE);
    }

    public function detail($p = null)
    {
        $this->template = '../revised-frontend/Eventnew_index.tpl';
        $this->load_model('Attendance');
        $this->load_model('Reports');
        $this->load_model('EventPlanning');

        $params    = explode('/', $p ?? '');
        $event_id  = (int)preg_replace('/[^0-9]/', '', $params[0] ?? '');
        $detail_id = (int)preg_replace('/[^0-9]/', '', $params[1] ?? '');
        $action    = $params[2] ?? '';
        $del_id    = (int)preg_replace('/[^0-9]/', '', $params[3] ?? '');

        $eventInfo = $this->Attendance->get_event_info($event_id, true); // include drafts (consistent with Event/index)
        $info      = $eventInfo[0] ?? [];
        if (empty($info['EventId'])) {
            header('Location: ' . UIR . 'Event/list');
            exit;
        }

        // If the URL omits detail_id (e.g. someone shared /Event/detail/17955
        // without the occurrence id), pick the next upcoming detail and
        // redirect to the canonical URL. Without this fallback every
        // detail-scoped tab (schedule, feast, RSVPs, staff, attendance)
        // renders empty because their SQL is scoped to detail_id 0, and the
        // page banner reads "TBD / PAST" for the same reason.
        if ($detail_id <= 0) {
            $_pickedDetail = $this->Event->get_default_occurrence_id($event_id);
            if ($_pickedDetail > 0) {
                header('Location: ' . UIR . 'Event/detail/' . (int)$event_id . '/' . $_pickedDetail);
                exit;
            }
        }

        // A detail_id that no longer exists (deleted duplicate occurrence) or
        // belongs to a different event would render a self-canonical "TBD"
        // shell — which Google then indexes as real content. 301 to the
        // event's current occurrence instead; permanent, because a deleted
        // occurrence URL is never coming back.
        if ($detail_id > 0) {
            $_detailCheck = $this->Attendance->get_eventdetail_info($detail_id);
            if (!is_array($_detailCheck) || (int)($_detailCheck['EventId'] ?? 0) !== $event_id) {
                $_pickedDetail = $this->Event->get_default_occurrence_id($event_id);
                header('Location: ' . UIR . 'Event/detail/' . (int)$event_id . ($_pickedDetail > 0 ? '/' . $_pickedDetail : ''), true, 301);
                exit;
            }
        }

        // Before anything of the event is put on the page, and before any action runs.
        $uid = isset($this->session->user_id) ? (int)$this->session->user_id : 0;
        if (!$this->Event->can_view_event($uid, $event_id, $detail_id)) {
            $this->show_hidden_event($event_id, $detail_id);
            return;
        }

        $this->data['EventInfo']  = $info;
        $this->data['event_id']   = $event_id;
        $this->data['detail_id']  = $detail_id;
        $this->data['page_title'] = $info['Name'] ?? $this->data['page_title'];

        $occurrencePage = ($detail_id > 0)
            ? $this->Event->get_occurrence_page_data(
                $event_id,
                $detail_id,
                $uid,
                0,
                0,
                false,
                (string)($this->session->token ?? '')
            )
            : null;
        $occurrenceStatus = (string)($occurrencePage['OccurrenceStatus'] ?? 'scheduled');

        // Link-preview card: event links are what get pasted into Discord
        // most, so the embed should carry the event's own name, date and
        // location instead of the site-generic blurb. Text-only for now —
        // og:image policy (banners/heraldry) is a pending product decision.
        $ogParts = array();
        if ($occurrenceStatus !== 'scheduled') {
            $ogParts[] = strtoupper($occurrenceStatus);
        }
        if (!empty($info['NextDate']) && strtotime($info['NextDate']) !== false) {
            $ogParts[] = date('M j, Y', strtotime($info['NextDate']));
        }
        $ogWhere = trim(implode(', ', array_filter(array($info['ParkName'] ?? '', $info['KingdomName'] ?? ''))));
        if ($ogWhere !== '') {
            $ogParts[] = $ogWhere;
        }
        // Social proof sells events better than anything else on the card.
        $ogGoing = (int)($info['RsvpGoing'] ?? 0);
        if ($ogGoing > 0) {
            $ogParts[] = $ogGoing . ' going';
        }
        $ogDesc = implode(' · ', $ogParts);
        // Strip markdown heading/emphasis markers — descriptions are authored
        // in the event editor's markdown and render literally in an embed.
        $ogBlurb = trim(preg_replace('/[#*_>`]+/', ' ', strip_tags(html_entity_decode((string)($info['ShortDescription'] ?? '')))));
        // Some organizers put ONLY a link in the description (e.g. Pacwar).
        // A bare URL is useless as card/search-result prose — drop it and let
        // the date/place line carry the description instead.
        if (preg_match('#^https?://\S*$#', $ogBlurb)) {
            $ogBlurb = '';
        }
        if ($ogBlurb !== '') {
            if (function_exists('mb_substr')) {
                $ogBlurb = mb_substr($ogBlurb, 0, 180);
            } else {
                $ogBlurb = substr($ogBlurb, 0, 180);
            }
            $ogDesc .= ($ogDesc !== '' ? ' — ' : '') . $ogBlurb;
        }
        $og = array(
            'title'       => (string)($info['Name'] ?? 'Amtgard Event'),
            'url'         => UIR . 'Event/detail/' . (int)$event_id . ($detail_id > 0 ? '/' . (int)$detail_id : ''),
            'description' => $ogDesc !== '' ? $ogDesc : 'An Amtgard event on the ORK.',
        );
        // Event heraldry over the site logo when it exists (Ken's call).
        // Same resolve pattern as the event page header.
        if (!empty($info['HasHeraldry'])) {
            $ogHerFile = Common::resolve_image_ext(DIR_EVENT_HERALDRY, sprintf('%05d', $event_id));
            if ($ogHerFile !== '' && file_exists(DIR_EVENT_HERALDRY . $ogHerFile)) {
                $og['image'] = HTTP_EVENT_HERALDRY . $ogHerFile . '?v=' . filemtime(DIR_EVENT_HERALDRY . $ogHerFile);
                $og['image:width'] = '';
                $og['image:height'] = '';
            }
        }
        $this->data['og'] = $og;

        // schema.org Event structured data for Google rich results — built
        // from this occurrence's own dates and street address. Venue-local
        // naive datetimes on purpose; see ork_event_jsonld().
        if ($detail_id > 0) {
            $ogDetail = $this->Attendance->get_eventdetail_info($detail_id);
            if (is_array($ogDetail) && !empty($ogDetail['EventStart'])) {
                $this->data['jsonld'] = ork_event_jsonld(array(
                    'name'        => (string)($info['Name'] ?? ''),
                    'status'      => $occurrenceStatus,
                    'start'       => (string)$ogDetail['EventStart'],
                    'end'         => (string)($ogDetail['EventEnd'] ?? ''),
                    'description' => $ogBlurb,
                    'image'       => (string)($og['image'] ?? ''),
                    'venue'       => (string)($info['ParkName'] ?? ''),
                    'street'      => (string)($ogDetail['Address'] ?? ''),
                    'city'        => (string)($ogDetail['City'] ?? ''),
                    'province'    => (string)($ogDetail['Province'] ?? ''),
                    'postal'      => (string)($ogDetail['PostalCode'] ?? ''),
                    'country'     => (string)($ogDetail['Country'] ?? ''),
                    'organizer'   => (string)($info['KingdomName'] ?? ''),
                    'organizer_url' => !empty($info['KingdomId']) ? UIR . 'Kingdom/profile/' . (int)$info['KingdomId'] : '',
                    'url'         => $og['url'],
                ));
            }
        }

        unset($this->data['menu']['kingdom'], $this->data['menu']['park'], $this->data['menu']['event']);
        if (!empty($info['KingdomId'])) {
            $this->data['menu']['kingdom'] = [
                'url'     => UIR . 'Kingdom/profile/' . $info['KingdomId'],
                'display' => $info['KingdomName'],
            ];
        }
        if (!empty($info['ParkId'])) {
            $this->data['menu']['park'] = [
                'url'     => UIR . 'Park/profile/' . $info['ParkId'],
                'display' => $info['ParkName'],
            ];
        }
        $this->data['menu']['event'] = [
            'url'     => '',
            'display' => $info['Name'] ?? 'Event',
        ];
        if ($this->data['CanManageEvent']) {
            $this->data['menu']['admin'] = [
                'url'      => UIR . 'Admin/event/' . $event_id,
                'display'  => 'Admin Panel <i class="fas fa-cog"></i>',
                'no-crumb' => 'no-crumb',
            ];
            $this->data['menulist']['admin'] = [
                [ 'url' => UIR . 'Admin/event/' . $event_id, 'display' => 'Event' ],
            ];
        }

        $staffCaps = is_array($occurrencePage['StaffCaps'] ?? null) ? $occurrencePage['StaffCaps'] : [];
        $uid_staff_can_manage     = !empty($staffCaps['CanManage']);
        $uid_staff_can_attendance = !empty($staffCaps['CanAttendance']);
        $uid_staff_can_schedule   = !empty($staffCaps['CanSchedule']);
        $uid_staff_can_feast      = !empty($staffCaps['CanFeast']);

        $this->data['DefaultAttendanceCredits'] = 1;
        $this->data['DefaultParkName']    = $this->session->park_name    ?? '';
        $this->data['DefaultParkId']      = $this->session->park_id      ?? 0;
        $this->data['DefaultKingdomName'] = $this->session->kingdom_name ?? '';
        $this->data['DefaultKingdomId']   = $this->session->kingdom_id   ?? 0;

        if ($action === 'deletedetail' && $uid > 0) {
            if ($this->Authorization->has_authority($uid, AUTH_EVENT, $event_id, AUTH_CREATE)) {
                if (!$this->Event->detail_belongs_to_event($event_id, $detail_id)) {
                    header('Location: ' . UIR . 'Event/index/' . $event_id);
                    exit;
                }
                $depCounts = $this->Event->get_detail_dependency_counts($detail_id);
                if ($depCounts['attendance'] === 0 && $depCounts['rsvp'] === 0 && !$depCounts['payments']) {
                    $this->Event->delete_calendar_detail($this->session->token, $detail_id);
                }
            }
            $scope = $this->Event->get_event_redirect_scope($event_id);
            if ($scope['park_id'] > 0) {
                $redirect = UIR . 'Park/profile/' . $scope['park_id'] . '?tab=events';
            } elseif ($scope['kingdom_id'] > 0) {
                $redirect = UIR . 'Kingdom/profile/' . $scope['kingdom_id'] . '?tab=events';
            } else {
                $redirect = UIR;
            }
            header('Location: ' . $redirect);
            exit;
        }

        if ($action === 'rsvp' && $uid > 0) {
            if (!$this->Event->detail_belongs_to_event($event_id, $detail_id)) {
                header('Location: ' . UIR . 'Event/index/' . $event_id);
                exit;
            }
            $cdCheck = $this->Attendance->get_eventdetail_info($detail_id);
            $_refDate = $cdCheck['EventEnd'] ?: ($cdCheck['EventStart'] ?? '');
            if ($_refDate && strtotime(date('Y-m-d', strtotime($_refDate))) < strtotime(date('Y-m-d'))) {
                header('Location: ' . UIR . 'Event/detail/' . $event_id . '/' . $detail_id);
                exit;
            }
            $status = isset($_POST['status']) && $_POST['status'] === 'interested' ? 'interested' : 'going';
            $this->Event->set_rsvp($detail_id, $uid, $status, (string)($this->session->token ?? ''));
            header('Location: ' . UIR . 'Event/detail/' . $event_id . '/' . $detail_id);
            exit;
        }

        $cdInfo = $this->Attendance->get_eventdetail_info($detail_id);

        if (strlen($action) > 0 && $uid > 0) {

            if ($action === 'edit') {
                if ($this->Authorization->has_authority($uid, AUTH_EVENT, $event_id, AUTH_EDIT) || $uid_staff_can_manage) {
                    if (!$this->Event->detail_belongs_to_event($event_id, $detail_id)) {
                        header('Location: ' . UIR . 'Event/index/' . $event_id);
                        exit;
                    }
                    $this->request->save('Eventnew_edit', true);
                    // The occurrence first: when it is refused (an end before the start),
                    // the rest of the form is not saved either.
                    $r = $this->Event->update_event_detail([
                        'Token'                 => $this->session->token,
                        'EventCalendarDetailId' => $detail_id,
                        'EventId'               => $event_id,
                        'Current'               => $this->request->Eventnew_edit->Current ? 1 : 0,
                        'Price'                 => $this->request->Eventnew_edit->Price,
                        'EventStart'            => $this->request->Eventnew_edit->StartDate,
                        'EventEnd'              => $this->request->Eventnew_edit->EndDate,
                        'Description'           => $this->request->Eventnew_edit->Description,
                        'Url'                   => $this->request->Eventnew_edit->Url,
                        'UrlName'               => $this->request->Eventnew_edit->UrlName,
                        'Address'               => $this->request->Eventnew_edit->Address,
                        'Province'              => $this->request->Eventnew_edit->Province,
                        'PostalCode'            => $this->request->Eventnew_edit->PostalCode,
                        'City'                  => $this->request->Eventnew_edit->City,
                        'Country'               => $this->request->Eventnew_edit->Country,
                        'MapUrl'                => $this->request->Eventnew_edit->MapUrl,
                        'MapUrlName'            => $this->request->Eventnew_edit->MapUrlName,
                        'EventType'             => $this->request->Eventnew_edit->EventType,
                    ]);
                    if ($this->Event->event_api_ok($r)) {
                        $newName = trim($this->request->Eventnew_edit->EventName ?? '');
                        if ($newName) {
                            $this->Event->update_event($this->session->token, $event_id, null, null, null, null, $newName, '', '');
                        }
                        $_evType = trim($this->request->Eventnew_edit->EventType ?? '');
                        $this->Event->set_calendar_detail_event_type($event_id, $detail_id, $_evType, $this->session->token);
                        $this->request->clear('Eventnew_edit');
                        $_feesJson = trim($_POST['Fees'] ?? '');
                        $_feesIn = ($_feesJson !== '') ? json_decode($_feesJson, true) : [];
                        $_linksJson = trim($_POST['ExternalLinks'] ?? '');
                        $_linksIn = ($_linksJson !== '') ? json_decode($_linksJson, true) : [];
                        $sync = $this->Event->set_calendar_detail_fees_and_links(
                            $event_id,
                            $detail_id,
                            is_array($_feesIn) ? $_feesIn : [],
                            is_array($_linksIn) ? $_linksIn : [],
                            $this->session->token
                        );
                        $_feesOk = $sync['feesOk'];
                        $_linksOk = $sync['linksOk'];
                        if (!$_feesOk || !$_linksOk) {
                            $_failed = [];
                            if (!$_feesOk) {
                                $_failed[] = 'admission fees';
                            }
                            if (!$_linksOk) {
                                $_failed[] = 'external links';
                            }
                            $this->data['Error'] = 'Failed to save ' . implode(' and ', $_failed) . '. Other changes were saved. Please try again.';
                        } else {
                            header('Location: ' . UIR . 'Event/detail/' . $event_id . '/' . $detail_id);
                            exit;
                        }
                    } elseif ($this->Event->event_api_status($r) != 5) {
                        $this->data['Error'] = $r['Error'] . ':<p>' . $r['Detail'];
                    }
                }

            } elseif ($action === 'reconcile') {
                if ($this->Authorization->has_authority($uid, AUTH_EVENT, $event_id, AUTH_CREATE)) {
                    if (!$this->Event->detail_belongs_to_event($event_id, $detail_id)) {
                        header('Location: ' . UIR . 'Event/index/' . $event_id);
                        exit;
                    }
                    $new_detail_id = $this->Event->reconcile_past_attendance($this->session->token, $event_id, $detail_id);
                    if ($new_detail_id > 0) {
                        // UIR is "index.php?Route=", so a '?' here is swallowed
                        // into the Route value: the detail id parsed out of
                        // "9014?reconciled=1" became 90141 and the officer
                        // landed on an occurrence that does not exist,
                        // rendering TBD/0/0 with an Edit form pointed at the
                        // bogus id and no success message. Query parameters
                        // appended to a UIR link must use '&'.
                        header('Location: ' . UIR . 'Event/detail/' . $event_id . '/' . $detail_id . '&reconciled=1');
                        exit;
                    }
                    $attData = $this->data['AttendanceReport'] = $this->Attendance->get_attendance_for_event($event_id, $detail_id);
                    $today   = date('Y-m-d');
                    $pastAtt = array_filter(
                        $attData['Attendance'] ?? [],
                        fn ($a) => !empty($a['Date']) && strtotime($a['Date']) < strtotime($today)
                    );
                    $this->data['Error'] = empty($pastAtt)
                        ? 'No past-dated attendance found to reconcile.'
                        : 'Reconciliation failed: could not determine the new occurrence ID.';
                }

            } else {
                // Attendance actions
                $this->request->save('Attendance_event', true);
                $r = ['Status' => 0];
                switch ($action) {
                    case 'new':
                        $detail = $this->Attendance->get_eventdetail_info($detail_id);
                        $r = $this->Attendance->add_attendance(
                            $this->session->token,
                            $this->request->Attendance_event->AttendanceDate,
                            valid_id($detail['AtParkId']) ? $detail['AtParkId'] : null,
                            $detail_id,
                            $this->request->Attendance_event->MundaneId,
                            $this->request->Attendance_event->ClassId,
                            $this->request->Attendance_event->Credits
                        );
                        break;
                    case 'delete':
                        $r = $this->Attendance->delete_attendance($this->session->token, $del_id);
                        break;
                }
                if ($r['Status'] == 0) {
                    $this->data['DefaultParkName']          = $this->request->Attendance_event->ParkName    ?? $this->data['DefaultParkName'];
                    $this->data['DefaultParkId']            = $this->request->Attendance_event->ParkId      ?? $this->data['DefaultParkId'];
                    $this->data['DefaultKingdomName']       = $this->request->Attendance_event->KingdomName ?? $this->data['DefaultKingdomName'];
                    $this->data['DefaultKingdomId']         = $this->request->Attendance_event->KingdomId   ?? $this->data['DefaultKingdomId'];
                    $this->data['DefaultAttendanceCredits'] = $this->request->Attendance_event->Credits     ?? 1;
                    $this->request->clear('Attendance_event');
                } elseif ($r['Status'] != 5) {
                    $this->data['Error'] = $r['Error'] . ':<p>' . $r['Detail'];
                }
            }
        }

        $this->data['EventDetail'] = $cdInfo;

        $atParkId = (int)($this->data['EventDetail']['AtParkId'] ?? 0);
        if (!isset($this->data['AttendanceReport'])) {
            $this->data['AttendanceReport'] = $this->Attendance->get_attendance_for_event($event_id, $detail_id);
        }
        $classes                        = $this->Attendance->get_classes();
        $this->data['Classes']          = $classes['Classes'];
        // [TOURNAMENTS HIDDEN] $this->data['Tournaments'] = [];

        if ($this->request->exists('Attendance_event')) {
            $this->data['Attendance_event'] = $this->request->Attendance_event->Request;
        }

        $cd      = $this->data['EventDetail'];
        $mapLink = '';
        if (!empty($cd['Location'])) {
            $loc = json_decode(stripslashes($cd['Location']));
            if ($loc) {
                $pt = isset($loc->location) ? $loc->location : ($loc->bounds->northeast ?? null);
                if ($pt) {
                    $mapLink = 'https://maps.google.com/maps?q=@' . $pt->lat . ',' . $pt->lng;
                }
            }
        }
        $this->data['MapLink'] = $mapLink;

        $now = time();
        $this->data['IsUpcoming']      = strtotime($cd['EventStart'] ?? '') > $now;
        $this->data['IsOngoing']       = !$this->data['IsUpcoming'] && strtotime($cd['EventEnd'] ?? $cd['EventStart'] ?? '') > $now;
        $this->data['AttendanceCount'] = count($this->data['AttendanceReport']['Attendance'] ?? []);

        $this->data['CanManageEvent'] = $uid > 0
            && ($this->Authorization->has_authority($uid, AUTH_EVENT, $event_id, AUTH_EDIT) || $uid_staff_can_manage);
        $this->data['CanManageAttendance'] = $uid > 0
            && ($this->Authorization->has_authority($uid, AUTH_EVENT, $event_id, AUTH_CREATE) || $uid_staff_can_manage || $uid_staff_can_attendance);
        $this->data['CanManageSchedule'] = $uid > 0
            && ($this->Authorization->has_authority($uid, AUTH_EVENT, $event_id, AUTH_EDIT) || $uid_staff_can_manage || $uid_staff_can_schedule);
        $this->data['CanManageFeast'] = $uid > 0
            && ($this->Authorization->has_authority($uid, AUTH_EVENT, $event_id, AUTH_EDIT) || $uid_staff_can_manage || $uid_staff_can_feast);

        $occurrencePage = $this->Event->get_occurrence_page_data(
            $event_id,
            $detail_id,
            $uid,
            $atParkId,
            (int)($this->data['EventInfo']['ParkId'] ?? 0),
            $this->data['CanManageFeast'],
            (string)($this->session->token ?? '')
        );
        $atPark = is_array($occurrencePage['AtPark'] ?? null) ? $occurrencePage['AtPark'] : [];
        $this->data['AtParkName']       = $atPark['Name'] ?? '';
        $this->data['AtParkAddress']    = $atPark['Address'] ?? '';
        $this->data['AtParkCity']       = $atPark['City'] ?? '';
        $this->data['AtParkProvince']   = $atPark['Province'] ?? '';
        $this->data['AtParkPostalCode'] = $atPark['PostalCode'] ?? '';
        $this->data['AtParkLocation']   = $atPark['Location'] ?? '';

        $_evtStatus = (string)($occurrencePage['EventStatus'] ?? 'published');
        $_evtCreator = (int)($occurrencePage['CreatorId'] ?? 0);
        $this->data['EventStatus']        = $_evtStatus;
        // Cross-kingdom sharing control: kingdoms the viewer can share this event
        // INTO. A kingdom prerogative — determined by HasAuthority(), which covers
        // kingdom-level grants plus principality parent-chain traversal and global
        // admins. Excludes the owning kingdom; only offered for published events.
        $this->data['ShareableKingdoms'] = [];
        $_owningKingdom = (int)($info['KingdomId'] ?? 0);
        if ($uid > 0 && $_evtStatus === 'published') {
            $this->data['ShareableKingdoms'] = $this->Event->get_shareable_kingdoms_for_event(
                $uid,
                (int)$event_id,
                $_owningKingdom
            );
        }
        // Kingdoms this event is currently shared INTO, so the owning kingdom's
        // managers can see (and revoke) shares other kingdoms have created.
        // Seeing the list follows CanManageEvent, but REVOKING is gated per-row on
        // the same rule the unshare endpoint enforces — kingdom-edit over that
        // target kingdom OR over the owning kingdom. CanManageEvent is broader
        // (event creators, park officers and event staff all satisfy it), so
        // gating the button on it alone would render a control that silently
        // no-ops for those viewers.
        $this->data['SharedIntoKingdoms'] = [];
        if ($this->data['CanManageEvent']) {
            $_sharedInto = $this->Event->get_shared_kingdom_list_for_event((int)$event_id);
            $_ownerAuth  = $uid > 0 && valid_id($_owningKingdom)
                && $this->Authorization->has_authority($uid, AUTH_KINGDOM, $_owningKingdom, AUTH_EDIT);
            foreach ($_sharedInto as $_sik) {
                $_sik['CanRevoke'] = $_ownerAuth
                    || ($uid > 0 && $this->Authorization->has_authority(
                        $uid,
                        AUTH_KINGDOM,
                        (int)$_sik['KingdomId'],
                        AUTH_EDIT
                    ));
                $this->data['SharedIntoKingdoms'][] = $_sik;
            }
        }
        // The event as a whole (visibility, logo, banner), which running a past date does not give.
        $this->data['EventCanEditStatus'] = $this->EventPlanning->can_manage_event_detail($uid, $event_id, 0, 'manage');
        $this->data['OccurrenceStatus'] = (string)($occurrencePage['OccurrenceStatus'] ?? 'scheduled');
        $this->data['OccurrenceStatusNote'] = (string)($occurrencePage['StatusNote'] ?? '');
        if ($this->Event->is_draft_blocked_for_viewer(
            $_evtStatus,
            $_evtCreator,
            $uid,
            $this->data['CanManageEvent'],
            $staffCaps
        )) {
            $this->data['DraftBlocked'] = true;
        }

        $this->data['RsvpCount']     = $this->Event->get_rsvp_count($detail_id);
        $this->data['UserAttending'] = $uid > 0 ? $this->Event->get_rsvp($detail_id, $uid) : false;
        $this->data['RsvpList']      = $this->data['CanManageAttendance'] ? $this->Event->get_rsvp_list($detail_id) : [];

        // Tickets: this viewer's own, and for whoever may take attendance everyone's.
        $this->load_model('EventGate');
        $this->data['MyTicket'] = $uid > 0 && $detail_id > 0 ? ($this->EventGate->my_tickets($uid, $detail_id)[0] ?? null) : null;
        $this->data['GateTickets'] = $this->data['CanManageAttendance'] && $detail_id > 0
            ? $this->EventGate->tickets_by_player((string)($this->session->token ?? ''), $event_id, $detail_id) : [];

        $this->data['CalendarDetailCount'] = (int)($occurrencePage['CalendarDetailCount'] ?? 1);
        $this->data['StaffList'] = $occurrencePage['StaffList'] ?? [];
        $this->data['ScheduleList'] = $occurrencePage['ScheduleList'] ?? [];
        $this->data['ScheduleCategories'] = $this->Event->schedule_categories();
        $this->data['ScheduleBatchMax'] = $this->Event->schedule_batch_max();
        $this->data['EventFees'] = $occurrencePage['EventFees'] ?? [];
        $this->data['ExternalLinks'] = $occurrencePage['ExternalLinks'] ?? [];

        $this->data['MealList'] = array_values(array_filter(
            $this->data['ScheduleList'],
            fn ($s) => ($s['Category'] ?? '') === 'Feast and Food' || ($s['SecondaryCategory'] ?? '') === 'Feast and Food'
        ));

        $this->data['DietarySummary'] = null;
        if ($this->data['CanManageFeast'] && $detail_id > 0) {
            $this->data['DietarySummary'] = $occurrencePage['DietarySummary'] ?? [];
        }
    }

    // Gate Mode: the full-screen page for whoever is checking people in.
    public function gate($p = null)
    {
        $parts     = explode('/', $p ?? '');
        $event_id  = (int)($parts[0] ?? 0);
        $detail_id = (int)($parts[1] ?? 0);
        if (!isset($this->session->user_id)) {
            header('Location: ' . UIR . "Login/login/Event/gate/$event_id/$detail_id");
            exit;
        }
        $this->load_model('EventGate');
        $gate = $this->EventGate->gate((string)($this->session->token ?? ''), $event_id, $detail_id);
        if (isset($gate['error'])) {
            header('Location: ' . UIR . "Event/detail/$event_id/$detail_id");
            exit;
        }
        $this->load_model('Attendance');
        $this->data['Gate'] = $gate;
        $this->data['GateClasses'] = $this->Attendance->get_classes()['Classes'] ?? [];
        $this->data['page_title'] = 'Gate: ' . $gate['Event']['Name'];
        $this->template = '../revised-frontend/Event_gate.tpl';
    }

    // There is no events-listing page; Event/list is only used as a "not found"
    // fallback target by index()/detail(). Without this method the route 500s
    // (ReflectionException: Controller_Event::list() does not exist). Land on the
    // home page instead.
    public function list()
    {
        header('Location: ' . UIR);
        exit;
    }

    public function create($p = null)
    {
        $this->template = '../revised-frontend/Eventcreate_index.tpl';
        $this->load_model('Attendance');

        $parts      = explode('/', $p ?? '');
        $event_id   = (int)$parts[0];
        $at_park_id = isset($parts[1]) ? (int)$parts[1] : 0;
        $uid        = isset($this->session->user_id) ? (int)$this->session->user_id : 0;

        $eventInfo = $this->Attendance->get_event_info($event_id);
        $info      = $eventInfo[0] ?? [];

        $this->data['EventInfo']  = $info;
        $this->data['event_id']   = $event_id;
        $this->data['page_title'] = 'New Occurrence: ' . ($info['Name'] ?? 'Event');

        if (!empty($info['KingdomId'])) {
            $this->data['menu']['kingdom'] = [
                'url'     => UIR . 'Kingdom/profile/' . $info['KingdomId'],
                'display' => $info['KingdomName'],
            ];
        }
        if (!empty($info['ParkId'])) {
            $this->data['menu']['park'] = [
                'url'     => UIR . 'Park/profile/' . $info['ParkId'],
                'display' => $info['ParkName'],
            ];
        }
        $this->data['menu']['event'] = [
            'url'     => '',
            'display' => $info['Name'] ?? 'Event',
        ];
        $this->data['menu']['create'] = [
            'url'     => UIR . 'Event/create/' . $event_id,
            'display' => 'New Occurrence',
        ];

        // BR-054: a park-owned event defaults "Held At" to its own park (user can still change it).
        if ($at_park_id <= 0 && !empty($info['ParkId'])) {
            $at_park_id = (int)$info['ParkId'];
        }
        $this->data['AtParkId']   = $at_park_id;
        $this->data['AtParkName'] = '';
        $rawDate = trim($_GET['date'] ?? '');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawDate)) {
            $this->data['PresetDate']    = $rawDate . 'T12:00';
            $this->data['PresetEndDate'] = $rawDate . 'T18:00';
        } else {
            $this->data['PresetDate']    = '';
            $this->data['PresetEndDate'] = '';
        }
        if ($at_park_id > 0) {
            $this->data['AtParkName'] = $this->Event->get_park_name($at_park_id);
        }

        if (!$uid || !$this->Authorization->has_authority($uid, AUTH_EVENT, $event_id, AUTH_CREATE)) {
            header('Location: ' . UIR . 'Login');
            exit;
        }

        if (!empty($_POST)) {
            $this->request->save('Eventcreate', true);
            $r = $this->Event->add_event_detail([
                'Token'       => $this->session->token,
                'EventId'     => $event_id,
                'AtParkId'    => (int)($this->request->Eventcreate->AtParkId ?? 0) ?: null,
                'Current'     => 1,
                'Price'       => $this->request->Eventcreate->Price,
                'EventStart'  => $this->request->Eventcreate->StartDate,
                'EventEnd'    => $this->request->Eventcreate->EndDate,
                'Description' => $this->request->Eventcreate->Description,
                'Url'         => $this->request->Eventcreate->Url,
                'UrlName'     => $this->request->Eventcreate->UrlName,
                'Address'     => $this->request->Eventcreate->Address,
                'Province'    => $this->request->Eventcreate->Province,
                'PostalCode'  => $this->request->Eventcreate->PostalCode,
                'City'        => $this->request->Eventcreate->City,
                'Country'     => $this->request->Eventcreate->Country,
                'MapUrl'      => $this->request->Eventcreate->MapUrl,
                'MapUrlName'  => $this->request->Eventcreate->MapUrlName,
                'EventType'   => $this->request->Eventcreate->EventType,
            ]);
            if ($this->Event->event_api_ok($r)) {
                // Some SOAP implementations return new ID in Detail; fallback to newest detail
                $new_id = (int)($r['Detail'] ?? 0);
                if (!$new_id) {
                    $details = $this->Event->get_event_details($event_id);
                    $all     = $details['CalendarEventDetails'] ?? [];
                    if ($all) {
                        $new_id = max(array_map('intval', array_column($all, 'EventCalendarDetailId')));
                    }
                }
                $_feesJson = trim($_POST['Fees'] ?? '');
                $_feesIn = ($_feesJson !== '') ? json_decode($_feesJson, true) : [];
                $_linksJson2 = trim($_POST['ExternalLinks'] ?? '');
                $_linksIn2 = ($_linksJson2 !== '') ? json_decode($_linksJson2, true) : [];
                $_feesOk = true;
                $_linksOk = true;
                if ($new_id > 0 && ((is_array($_feesIn) && !empty($_feesIn)) || (is_array($_linksIn2) && !empty($_linksIn2)))) {
                    $sync = $this->Event->set_calendar_detail_fees_and_links(
                        $event_id,
                        $new_id,
                        is_array($_feesIn) ? $_feesIn : [],
                        is_array($_linksIn2) ? $_linksIn2 : [],
                        $this->session->token
                    );
                    $_feesOk = empty($_feesIn) || $sync['feesOk'];
                    $_linksOk = empty($_linksIn2) || $sync['linksOk'];
                }
                if (!$_feesOk || !$_linksOk) {
                    $_failed = [];
                    if (!$_feesOk) {
                        $_failed[] = 'admission fees';
                    }
                    if (!$_linksOk) {
                        $_failed[] = 'external links';
                    }
                    $this->data['Error'] = 'New occurrence created, but failed to save ' . implode(' and ', $_failed) . '. Please edit the occurrence to retry.';
                }
                header('Location: ' . UIR . "Event/detail/{$event_id}/{$new_id}");
                exit;
            } elseif ($this->Event->event_api_status($r) != 5) {
                $this->data['Error'] = $r['Error'] . ':<p>' . $r['Detail'];
            }
        }

        $this->data['EventDetails'] = $this->Event->get_event_details($event_id);
    }

}

<?php

class Controller_ArtsSciencesAjax extends Controller
{
    public function __construct($call = null, $id = null)
    {
        parent::__construct($call, $id);
        $this->load_model('ArtsSciences');
    }

    private function respond($payload)
    {
        header('Content-Type: application/json');
        echo json_encode($payload);
        exit;
    }

    private function bail_unauth($detail = 'Not logged in')
    {
        $this->respond(['status' => 5, 'error' => $detail]);
    }

    private function unwrap($r)
    {
        if (!isset($r['Status'])) {
            return ['status' => 1, 'error' => 'Bad response'];
        }
        if ($r['Status'] == 0) {
            return ['status' => 0, 'result' => $r['Detail'] ?? null];
        }
        $error  = $r['Error'] ?? 'Error';
        $detail = $r['Detail'] ?? null;
        if (is_string($detail) && $detail !== '') {
            // The detail is a whole sentence written for the person reading it; the status text
            // ("You have set a parameter incorrectly.") only stands in when there is none.
            $error = $detail;
        } elseif ($detail !== null) {
            // Anything else is internal: for the log, not for the person.
            error_log('AS_AUDIT.detail ' . json_encode(['error' => $r['Error'] ?? 'Error', 'detail' => $detail]));
        }
        return ['status' => (int)$r['Status'], 'error' => $error];
    }

    private function token()
    {
        return $this->session->token ?? '';
    }

    private function require_session()
    {
        if (!isset($this->session->user_id)) {
            $this->bail_unauth();
        }
    }

    // The posted fields among $keys. Those not sent stay out, so the library keeps or defaults them.
    private function posted(array $keys)
    {
        return array_intersect_key($_POST, array_flip($keys));
    }

    // Actions that only read. These may be fetched with GET; every other action changes something, so
    // it must be a POST that carries the CSRF token. New actions are protected unless listed here.
    private const READ_ACTIONS = [
        'get', 'taxonomy.list', 'criterion.list', 'division.list', 'participant.list', 'judge.list', 'entry.list',
        'score.list', 'award.list', 'award.preview', 'rec.context', 'results', 'preset.preview', 'mine.list',
    ];
    private const PRESET_READ_ACTIONS = ['list', 'get'];

    // Reads the token from the X-CSRF-Token header (preferred) or a csrf_token POST field and
    // compares with hash_equals.
    private function require_csrf($is_read = false)
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            if ($is_read) {
                return;
            }
            http_response_code(405);
            header('Allow: POST');
            $this->respond(['status' => 1, 'error' => 'This action must be sent as a POST request']);
        }
        $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? $_POST['csrf_token'] ?? '';
        if (!is_string($sent) || !hash_equals($this->_csrfToken(), $sent)) {
            $this->respond(['status' => 9, 'error' => 'This page has expired. Reload it and try again.']);
        }
    }

    // Who deleted or replaced what, in the PHP error log. logtrace() keeps nothing once TRACE is off.
    private function audit_destructive(array $fields)
    {
        $record = array_merge([
            'ts'         => date('c'),
            'ip'         => $_SERVER['REMOTE_ADDR'] ?? '',
            'user_id'    => (int)($this->session->user_id ?? 0),
        ], $fields);
        error_log('AS_AUDIT.destructive ' . json_encode($record));
    }

    // Route: ArtsSciencesAjax/create
    public function create()
    {
        $this->require_session();
        $this->require_csrf();
        $kingdom_id = (int)($_POST['KingdomId'] ?? 0);
        if (!valid_id($kingdom_id)) {
            $this->respond(['status' => 1, 'error' => 'KingdomId required']);
        }
        $req = [
            'Token'     => $this->token(),
            'KingdomId' => $kingdom_id,
            'Name'      => trim($_POST['Name'] ?? 'Untitled Competition'),
        ] + $this->posted([
            'EventId', 'Description', 'CompetitionDate', 'EntriesDueAt', 'JudgingStartsAt', 'JudgingEndsAt',
            'StartDateTime', 'EndDateTime', 'JudgingDeadline', 'ScoringMin', 'ScoringMax', 'ScoringDefault',
            'ScoringIncrement', 'AggregationMethod', 'MinJudges', 'AnonymousJudging', 'SelfEntry', 'RevealNames',
            'Status', 'ShareWithEntrants',
        ]);
        // The same competition sent twice within a few seconds is a double click: answer with the first.
        $sig = md5($kingdom_id . '|' . $req['Name'] . '|' . ($req['CompetitionDate'] ?? ''));
        $now = microtime(true);
        $last = $this->session->as_create_guard ?? null;
        if (is_array($last) && ($last['sig'] ?? '') === $sig
            && ($now - ($last['at'] ?? 0)) < 4 && !empty($last['result'])) {
            $this->respond($last['result']);
        }
        $result = $this->unwrap($this->ArtsSciences->create_competition($req));
        if ((int)($result['status'] ?? 1) === 0) {
            $this->session->as_create_guard = ['sig' => $sig, 'at' => $now, 'result' => $result];
        }
        $this->respond($result);
    }

    // Route: ArtsSciencesAjax/kingdom/{kingdom_id}
    public function kingdom($p = null)
    {
        $this->require_session();
        $kingdom_id = (int) preg_replace('/[^0-9]/', '', $p ?? '');
        if (!valid_id($kingdom_id)) {
            $this->respond(['status' => 1, 'error' => 'KingdomId required']);
        }
        $this->respond($this->unwrap($this->ArtsSciences->list_competitions([
            'Token'     => $this->token(),
            'KingdomId' => $kingdom_id,
        ])));
    }

    // Route: ArtsSciencesAjax/future_events/{kingdom_id}
    // Returns events for the kingdom with at least one calendar detail dated today or later.
    public function future_events($p = null)
    {
        $this->require_session();
        $kingdom_id = (int) preg_replace('/[^0-9]/', '', $p ?? '');
        if (!valid_id($kingdom_id)) {
            $this->respond(['status' => 1, 'error' => 'KingdomId required']);
        }
        $this->respond($this->unwrap($this->ArtsSciences->future_events([
            'Token'     => $this->token(),
            'KingdomId' => $kingdom_id,
        ])));
    }

    // Route: ArtsSciencesAjax/my_entries
    // The caller's own recent entries.
    public function my_entries($p = null)
    {
        $this->require_session();
        $this->respond($this->unwrap($this->ArtsSciences->get_my_entries($this->token())));
    }

    // Route: ArtsSciencesAjax/my_judging
    // Open competitions the caller is a seated judge for (link on their own profile).
    public function my_judging($p = null)
    {
        $this->require_session();
        $this->respond($this->unwrap($this->ArtsSciences->get_my_judging($this->token())));
    }

    // Route: ArtsSciencesAjax/my_entry_results/{entry_id}
    // Results of one of the caller's own entries, if the competition shares them.
    public function my_entry_results($p = null)
    {
        $this->require_session();
        $entry_id = (int) preg_replace('/[^0-9]/', '', $p ?? '');
        if (!valid_id($entry_id)) {
            $this->respond(['status' => 1, 'error' => 'Invalid entry id']);
        }
        $this->respond($this->unwrap($this->ArtsSciences->get_my_entry_results($this->token(), $entry_id)));
    }

    // Route: ArtsSciencesAjax/comp/{competition_id}/{action}
    public function comp($p = null)
    {
        $this->require_session();
        $parts = explode('/', $p ?? '');
        $competition_id = (int) preg_replace('/[^0-9]/', '', $parts[0] ?? '');
        $action = strtolower(trim($parts[1] ?? ''));
        $this->require_csrf(in_array($action, self::READ_ACTIONS, true));
        if (!valid_id($competition_id)) {
            $this->respond(['status' => 1, 'error' => 'Invalid competition id']);
        }

        $req = ['Token' => $this->token(), 'CompetitionId' => $competition_id];

        // Logged before they run, so a failure leaves a trace too.
        $destructive = [
            'delete', 'taxonomy.delete', 'criterion.delete', 'participant.delete',
            'judge.delete', 'entry.delete', 'award.delete', 'rec.delete',
            'preset.load_taxonomy', 'preset.load_award',
        ];
        if (in_array($action, $destructive, true)) {
            $targets = [];
            foreach (['TaxonomyId','CriterionId','ParticipantId','JudgeId','EntryId',
                      'AwardId','RecommendationsId','PresetId'] as $id) {
                if (isset($_POST[$id])) {
                    $targets[$id] = (int)$_POST[$id];
                }
            }
            $this->audit_destructive([
                'action'         => $action,
                'competition_id' => $competition_id,
                'targets'        => $targets,
            ]);
        }

        switch ($action) {
            case 'update':
                $req += $this->posted([
                    'Name', 'Description', 'StartDateTime', 'EndDateTime', 'JudgingDeadline',
                    'CompetitionDate', 'EntriesDueAt', 'JudgingStartsAt', 'JudgingEndsAt', 'ScoringMin',
                    'ScoringMax', 'ScoringDefault', 'ScoringIncrement', 'AggregationMethod', 'MinJudges',
                    'AnonymousJudging', 'Status', 'ShareWithEntrants', 'ParkId', 'EventId', 'SelfEntry',
                    'RevealNames',
                ]);
                $r = $this->ArtsSciences->update_competition($req);
                break;
            case 'delete':
                $r = $this->ArtsSciences->delete_competition($req);
                break;
            case 'get':
                $r = $this->ArtsSciences->get_competition($req);
                break;
            case 'taxonomy.list':
                $r = $this->ArtsSciences->get_taxonomy($req);
                break;
            case 'taxonomy.save':
                $req['TaxonomyId']  = $_POST['TaxonomyId']  ?? null;
                if (array_key_exists('ParentId', $_POST)) {
                    $req['ParentId'] = $_POST['ParentId'];
                }
                $req['Name']        = $_POST['Name']        ?? '';
                $req['Description'] = $_POST['Description'] ?? '';
                if (array_key_exists('Active', $_POST)) {
                    $req['Active'] = $_POST['Active'];
                }
                $r = $this->ArtsSciences->save_taxonomy($req);
                break;
            case 'taxonomy.delete':
                $req['TaxonomyId'] = $_POST['TaxonomyId'] ?? 0;
                $r = $this->ArtsSciences->delete_taxonomy($req);
                break;
            case 'taxonomy.reorder':
                $tree = json_decode($_POST['Tree'] ?? '[]', true);
                $req['Tree'] = is_array($tree) ? $tree : [];
                $r = $this->ArtsSciences->reorder_taxonomy($req);
                break;
            case 'criterion.list':
                $r = $this->ArtsSciences->get_criteria($req);
                break;
            case 'criterion.save':
                $req += $this->posted(['CriterionId', 'Name', 'Description', 'Weight', 'SortOrder']);
                $r = $this->ArtsSciences->save_criterion($req);
                break;
            case 'criterion.delete':
                $req['CriterionId'] = $_POST['CriterionId'] ?? 0;
                $r = $this->ArtsSciences->delete_criterion($req);
                break;
            case 'division.list':
                $r = $this->ArtsSciences->get_divisions($req);
                break;
            case 'division.save':
                $req += $this->posted(['DivisionId', 'Name', 'Description', 'Caps', 'AddAward']);
                $r = $this->ArtsSciences->save_division($req);
                break;
            case 'division.delete':
                $req['DivisionId'] = $_POST['DivisionId'] ?? 0;
                $r = $this->ArtsSciences->delete_division($req);
                break;
            case 'participant.list':
                $r = $this->ArtsSciences->get_participants($req);
                break;
            case 'participant.save':
                $req += $this->posted(['ParticipantId', 'MundaneId', 'Persona', 'ParkId', 'Notes']);
                $r = $this->ArtsSciences->save_participant($req);
                break;
            case 'participant.delete':
                $req['ParticipantId'] = $_POST['ParticipantId'] ?? 0;
                $r = $this->ArtsSciences->delete_participant($req);
                break;
            case 'judge.list':
                $r = $this->ArtsSciences->get_judges($req);
                break;
            case 'judge.save':
                $req += $this->posted(['JudgeId', 'MundaneId', 'Persona', 'FieldTaxonomyId', 'FieldTaxonomyIds']);
                $r = $this->ArtsSciences->save_judge($req);
                break;
            case 'judge.delete':
                $req['JudgeId'] = $_POST['JudgeId'] ?? 0;
                $r = $this->ArtsSciences->delete_judge($req);
                break;
            case 'entry.list':
                $req += $this->posted(['Offset', 'Limit']) + array_intersect_key($_GET, ['Offset' => 1, 'Limit' => 1]);
                $r = $this->ArtsSciences->get_entries($req);
                break;
            case 'entry.save':
                $req += $this->posted(['EntryId', 'ParticipantId', 'TaxonomyId', 'Title', 'Description', 'Documentation', 'EntryNumber', 'Status', 'Override', 'DivisionId']);
                $r = $this->ArtsSciences->save_entry($req);
                break;
            case 'entry.checkin':
                $req['EntryId'] = $_POST['EntryId'] ?? 0;
                $req['Undo']    = !empty($_POST['Undo']);
                $r = $this->ArtsSciences->check_in_entry($req);
                break;
            case 'entry.delete':
                $req['EntryId'] = $_POST['EntryId'] ?? 0;
                $r = $this->ArtsSciences->delete_entry($req);
                break;
            case 'mine.list':
                $r = $this->ArtsSciences->get_my_competition_entries($req);
                break;
            case 'mine.save':
                $req += $this->posted(['EntryId', 'TaxonomyId', 'Title', 'Description', 'Documentation', 'DivisionId']);
                $r = $this->ArtsSciences->save_my_entry($req);
                break;
            case 'mine.withdraw':
                $req['EntryId'] = $_POST['EntryId'] ?? 0;
                $req['Undo']    = !empty($_POST['Undo']);
                $r = $this->ArtsSciences->withdraw_my_entry($req);
                break;
            case 'score.list':
                $filters = ['EntryId', 'JudgeId', 'Offset', 'Limit'];
                $req += $this->posted($filters) + array_intersect_key($_GET, array_flip($filters));
                $r = $this->ArtsSciences->get_scores($req);
                break;
            case 'score.save':
                $req += $this->posted(['EntryId', 'JudgeId', 'CriterionId', 'Score', 'Feedback', 'Override']);
                $r = $this->ArtsSciences->save_score($req);
                break;
            case 'award.list':
                $r = $this->ArtsSciences->get_awards($req);
                break;
            case 'award.save':
                $req += $this->posted(['AwardId', 'Name', 'Description', 'AwardType', 'FieldTaxonomyId', 'TopN', 'MinDistinctFields', 'MinDistinctCategories', 'SortOrder', 'Rules']);
                $r = $this->ArtsSciences->save_award($req);
                break;
            case 'award.delete':
                $req['AwardId'] = $_POST['AwardId'] ?? 0;
                $r = $this->ArtsSciences->delete_award($req);
                break;
            case 'award.confirm':
                foreach (['AwardId','Winners','Note','Basis'] as $k) {
                    $req[$k] = $_POST[$k] ?? '';
                }
                $r = $this->ArtsSciences->confirm_award($req);
                break;
            case 'award.unconfirm':
                $req['AwardId'] = $_POST['AwardId'] ?? 0;
                $r = $this->ArtsSciences->unconfirm_award($req);
                break;
            case 'award.preview':
                $req['AwardId'] = $_POST['AwardId'] ?? 0;
                $req['Rules'] = $_POST['Rules'] ?? '[]';
                $r = $this->ArtsSciences->preview_award($req);
                break;
            case 'rec.context':
                $req['EntryId'] = $_POST['EntryId'] ?? $_GET['EntryId'] ?? 0;
                $r = $this->ArtsSciences->get_rec_context($req);
                break;
            case 'rec.save':
                $req += $this->posted(['EntryId', 'KingdomAwardId', 'Rank', 'Reason']);
                $r = $this->ArtsSciences->save_rec($req);
                break;
            case 'rec.delete':
                $req['RecommendationsId'] = $_POST['RecommendationsId'] ?? 0;
                $r = $this->ArtsSciences->delete_rec($req);
                break;
            case 'results':
                $r = $this->ArtsSciences->compute_results($req);
                break;
            case 'preset.save_taxonomy':
                $req['KingdomId']  = $_POST['KingdomId']  ?? 0;
                $req['PresetId']   = $_POST['PresetId']   ?? 0;
                $req['Name']       = $_POST['Name']       ?? '';
                $req['Description'] = $_POST['Description'] ?? '';
                $r = $this->ArtsSciences->save_taxonomy_preset($req);
                break;
            case 'preset.save_award':
                $req['KingdomId']  = $_POST['KingdomId']  ?? 0;
                $req['PresetId']   = $_POST['PresetId']   ?? 0;
                $req['Name']       = $_POST['Name']       ?? '';
                $req['Description'] = $_POST['Description'] ?? '';
                $r = $this->ArtsSciences->save_award_preset($req);
                break;
            case 'preset.preview':
                $req['PresetId'] = $_POST['PresetId'] ?? 0;
                $req['Type']     = $_POST['Type']     ?? 'taxonomy';
                $r = $this->ArtsSciences->preview_load_preset($req);
                break;
            case 'preset.load_taxonomy':
                $req['PresetId'] = $_POST['PresetId'] ?? 0;
                $r = $this->ArtsSciences->load_taxonomy_preset($req);
                break;
            case 'preset.load_award':
                $req['PresetId'] = $_POST['PresetId'] ?? 0;
                $r = $this->ArtsSciences->load_award_preset($req);
                break;
            default:
                $this->respond(['status' => 1, 'error' => 'Unknown action: ' . $action]);
        }
        $this->respond($this->unwrap($r));
    }

    // Player search with proximity ranking: rows that match the competition's park
    // surface first, then the kingdom, then everyone else. Always returns up to 15 results.
    // URL: index.php?Route=ArtsSciencesAjax/playersearch/{kingdom_id}&q=…&park_id=…
    public function playersearch($p = null)
    {
        $this->require_session();
        $parts = explode('/', $p ?? '');
        $kingdom_id = (int)preg_replace('/[^0-9]/', '', $parts[0] ?? '');
        $park_id    = (int)preg_replace('/[^0-9]/', '', $_GET['park_id'] ?? '');
        $q = trim($_GET['q'] ?? '');
        if (strlen($q) < 2) {
            $this->respond([]);
        }
        $r = $this->ArtsSciences->player_search([
            'Token'     => $this->token(),
            'KingdomId' => $kingdom_id,
            'ParkId'    => $park_id,
            'Query'     => $q,
        ]);
        // This endpoint returns a bare row array (not the {status,...} envelope) to match the
        // kn-ac autocomplete contract; unwrap the class result and emit just the rows.
        $u = $this->unwrap($r);
        $this->respond((int)($u['status'] ?? 1) === 0 && is_array($u['result'] ?? null) ? $u['result'] : []);
    }

    // Route: ArtsSciencesAjax/preset/{kingdom_id}/{action}
    //   action = list | get | delete
    //   POST: Type=taxonomy|award, PresetId (for get/delete)
    public function preset($p = null)
    {
        $this->require_session();
        $parts = explode('/', $p ?? '');
        $kingdom_id = (int) preg_replace('/[^0-9]/', '', $parts[0] ?? '');
        $action     = strtolower(trim($parts[1] ?? ''));
        $this->require_csrf(in_array($action, self::PRESET_READ_ACTIONS, true));
        if (!valid_id($kingdom_id)) {
            $this->respond(['status' => 1, 'error' => 'KingdomId required']);
        }
        $req = [
            'Token'     => $this->token(),
            'KingdomId' => $kingdom_id,
            'Type'      => $_POST['Type'] ?? $_GET['Type'] ?? 'taxonomy',
        ];
        if ($action === 'delete') {
            $this->audit_destructive([
                'action'    => 'preset.delete',
                'kingdom_id' => $kingdom_id,
                'preset_id' => (int)($_POST['PresetId'] ?? 0),
            ]);
        }
        switch ($action) {
            case 'list':
                $r = $this->ArtsSciences->list_presets($req);
                break;
            case 'get':
                $req['PresetId'] = (int)($_POST['PresetId'] ?? $_GET['PresetId'] ?? 0);
                $r = $this->ArtsSciences->get_preset($req);
                break;
            case 'delete':
                $req['PresetId'] = (int)($_POST['PresetId'] ?? 0);
                $r = $this->ArtsSciences->delete_preset($req);
                break;
            default:
                $this->respond(['status' => 1, 'error' => 'Unknown preset action: ' . $action]);
        }
        $this->respond($this->unwrap($r));
    }

}

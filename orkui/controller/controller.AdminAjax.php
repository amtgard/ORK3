<?php

class Controller_AdminAjax extends Controller
{
    /**
     * Global ORK-level AJAX handler.
     * Route: AdminAjax/global/{action}
     * Actions: playersearch, addauth, removeauth
     */
    public function global($p = null)
    {
        header('Content-Type: application/json');

        if (!isset($this->session->user_id)) {
            echo json_encode(['status' => 5, 'error' => 'Not logged in.']);
            exit;
        }

        $uid = (int)$this->session->user_id;
        // Deliberately true-admin only for every action, not global.admin.grant: that key
        // is view-only. addauth/removeauth mint and delete all-zero admin rows, which
        // AuthorizationGate refuses to anyone but a true admin, and playersearch exists
        // only to feed the Grant System Administrator card, which only they see.
        if (!$this->Authorization->has_authority($uid, AUTH_ADMIN, 0, AUTH_ADMIN)) {
            echo json_encode(['status' => 5, 'error' => 'Not authorized.']);
            exit;
        }

        $action = trim($p ?? '');

        if ($action === 'playersearch') {
            $q = trim($_GET['q'] ?? '');
            if (strlen($q) < 2) {
                echo json_encode([]);
                exit;
            }
            $this->load_model('Search');
            $results = $this->Search->scoped_player_search([
                'Query' => $q,
                'Scope' => 'global',
                // Already behind the global-admin gate above; Legends only on explicit opt-in.
                'IncludeLegend' => $_GET['include_legend'] ?? '',
                'CallerUserId'  => $uid,
                'Limit' => 20,
                'Format' => 'admin',
            ]);
            echo json_encode($results);

        } elseif ($action === 'addauth') {
            $mid = (int)($_POST['MundaneId'] ?? 0);
            if (!$mid) {
                echo json_encode(['status' => 1, 'error' => 'Invalid player.']);
                exit;
            }
            $this->load_model('Authorization');
            $r = $this->Authorization->add_auth([
                'Token'     => $this->session->token,
                'MundaneId' => $mid,
                'Type'      => AUTH_ADMIN,
                'Id'        => 0,
                'Role'      => AUTH_ADMIN,
            ]);
            if ($r['Status'] != 0) {
                echo json_encode(['status' => $r['Status'], 'error' => ($r['Error'] ?? 'Error') . (isset($r['Detail']) && $r['Detail'] !== '' ? ': ' . $r['Detail'] : '')]);
                exit;
            }
            $authId = (int)($r['Detail'] ?? 0);
            $this->load_model('Player');
            $persona = $this->Player->get_persona($mid);
            $this->Authorization->audit('Authorization::AddAuthorization', ['MundaneId' => $mid, 'Type' => AUTH_ADMIN, 'Id' => 0, 'Role' => AUTH_ADMIN], 'Player', $mid, null, [
                'authorization_id' => $authId,
                'mundane_id'       => $mid,
                'park_id'          => 0,
                'kingdom_id'       => 0,
                'event_id'         => 0,
                'unit_id'          => 0,
                'role'             => AUTH_ADMIN,
            ]);
            echo json_encode(['status' => 0, 'authId' => $authId, 'persona' => $persona, 'mundaneId' => $mid]);

        } elseif ($action === 'removeauth') {
            $this->load_model('Authorization');
            $r = $this->Authorization->del_auth([
                'Token'           => $this->session->token,
                'AuthorizationId' => (int)($_POST['AuthorizationId'] ?? 0),
            ]);
            echo ($r['Status'] == 0)
                ? json_encode(['status' => 0])
                : json_encode(['status' => $r['Status'], 'error' => rtrim(($r['Error'] ?? 'Error') . ': ' . ($r['Detail'] ?? ''), ': ')]);

        } else {
            echo json_encode(['status' => 1, 'error' => 'Unknown action']);
        }
        exit;
    }


    public function stateofamtgard($section = null)
    {
        header('Content-Type: application/json');
        if (!isset($this->session->user_id)) {
            echo json_encode(['error' => 'Not logged in.']);
            exit;
        }
        // stateofamtgard endpoints are open to all logged-in users

        $this->load_model('AdminDashboard');
        $validated = $this->AdminDashboard->state_of_amtgard_validate_date_range($_GET['start'] ?? null, $_GET['end'] ?? null);
        if (!$validated['ok']) {
            http_response_code($validated['httpCode'] ?? 400);
            echo json_encode(['error' => $validated['error'] ?? 'Invalid date range.']);
            exit;
        }
        $start = $validated['start'];
        $end = $validated['end'];

        $raw_kingdoms = isset($_GET['kingdoms']) && is_array($_GET['kingdoms']) ? $_GET['kingdoms'] : [];
        // Reject 0/negative and absurd IDs (real kingdom_ids fit well under 100000).
        $kingdom_ids = array_values(array_filter(
            array_map('intval', $raw_kingdoms),
            fn ($id) => $id > 0 && $id < 100000
        ));

        // In-Person / Online / All; anything else (or an array) is All.
        $attendance_type = is_string($_GET['AttendanceType'] ?? null) ? $_GET['AttendanceType'] : 'all';

        // Compare toggle: the cheap sections also return the same dates one year earlier.
        $compare = (($_GET['compare'] ?? '') === '1');

        $payload = $this->AdminDashboard->state_of_amtgard_chart_section(trim($section ?? ''), $start, $end, $kingdom_ids, $attendance_type, $compare);
        if ($payload === null) {
            echo json_encode(['error' => 'Unknown section.']);
        } else {
            echo json_encode($payload);
        }
        exit;
    }


}

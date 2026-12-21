<?php

/**
 * Officer endpoints for digital waivers (kingdom config panel, pending queue,
 * roster, approve/reject). Domain arrays pass through with their key names
 * unchanged; secrets never leave the server (the domain masks them).
 *
 *   WaiverAjax/kingdom/{kid}/config|pending|roster          GET
 *   WaiverAjax/kingdom/{kid}/saveconfig|test|rotatewebhook|preview   POST
 *   WaiverAjax/waiver/{waiverId}/approve|reject             POST
 */
class Controller_WaiverAjax extends Controller
{
    private function reply(array $r, array $ok = []): void
    {
        $st = (int) ($r['Status'] ?? 1);
        if ($st !== 0) {
            echo json_encode(['status' => $st, 'error' => (string) ($r['Error'] ?? 'Error')]);
        } else {
            echo json_encode(array_merge(['status' => 0], $ok));
        }
    }

    private function postOnly(): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            echo json_encode(['status' => 1, 'error' => 'POST required.']);
            exit;
        }
    }

    /** Input for config save/test: only the whitelisted fields, Settings as an array of scalars. */
    private function configInput(): array
    {
        $in = [];
        foreach (['Mode', 'ExpireDays', 'WarnDays', 'ParkMovePolicy', 'Instructions'] as $k) {
            if (isset($_POST[$k])) {
                $in[$k] = is_array($_POST[$k]) ? '' : (string) $_POST[$k];
            }
        }
        if (isset($_POST['Settings']) && is_array($_POST['Settings'])) {
            $in['Settings'] = [];
            foreach ($_POST['Settings'] as $k => $v) {
                if (is_string($k) && !is_array($v)) {
                    $in['Settings'][$k] = (string) $v;
                }
            }
        }
        return $in;
    }

    public function kingdom($p = null)
    {
        header('Content-Type: application/json');
        $parts      = explode('/', $p ?? '');
        $kingdom_id = (int) preg_replace('/[^0-9]/', '', $parts[0] ?? '');
        $action     = $parts[1] ?? '';

        if (!isset($this->session->user_id)) {
            echo json_encode(['status' => 5, 'error' => 'Not logged in']);
            exit;
        }
        if (!valid_id($kingdom_id)) {
            echo json_encode(['status' => 1, 'error' => 'Invalid kingdom ID']);
            exit;
        }
        $uid = (int) $this->session->user_id;
        $this->load_model('Waiver');

        if ($action === 'config') {
            if (!$this->Waiver->can_configure($uid, $kingdom_id)) {
                $this->reply(['Status' => 3, 'Error' => 'Not authorized.']);
                return;
            }
            $this->reply(['Status' => 0], [
                'config' => $this->Waiver->get_config($kingdom_id),
                'modes'  => $this->Waiver->modes_for_ui(),
                'counts' => $this->Waiver->counts($kingdom_id),
            ]);

        } elseif ($action === 'saveconfig') {
            $this->postOnly();
            $r = $this->Waiver->save_config($uid, $kingdom_id, $this->configInput());
            $this->reply($r, ['config' => $r['Config'] ?? null, 'legacyDated' => (int) ($r['LegacyDated'] ?? 0)]);

        } elseif ($action === 'test') {
            $this->postOnly();
            $r = $this->Waiver->test_connection($uid, $kingdom_id, $this->configInput());
            $this->reply($r, [
                'ok'        => (bool) ($r['Ok'] ?? false),
                'message'   => (string) ($r['Message'] ?? ''),
                'templates' => $r['Templates'] ?? [],
                'warnings'  => $r['Warnings'] ?? [],
            ]);

        } elseif ($action === 'rotatewebhook') {
            $this->postOnly();
            $r = $this->Waiver->rotate_webhook($uid, $kingdom_id);
            $this->reply($r, ['webhookUrl' => $r['WebhookUrl'] ?? null]);

        } elseif ($action === 'preview') {
            $this->postOnly();
            $r = $this->Waiver->preview_link_url($uid, $kingdom_id, (string) ($_POST['UrlTemplate'] ?? ''));
            $this->reply($r, ['url' => (string) ($r['Url'] ?? '')]);

        } elseif ($action === 'pending') {
            $r = $this->Waiver->pending_for_kingdom($uid, $kingdom_id);
            $this->reply($r, ['rows' => $r['Rows'] ?? []]);

        } elseif ($action === 'roster') {
            $filter = (string) ($_GET['filter'] ?? $_POST['filter'] ?? 'pending');
            $parkId = (int) ($_GET['park_id'] ?? $_POST['park_id'] ?? 0);
            $r = $this->Waiver->roster($uid, $kingdom_id, $filter, $parkId);
            $this->reply($r, ['rows' => $r['Rows'] ?? []]);

        } else {
            echo json_encode(['status' => 1, 'error' => 'Unknown action']);
        }
    }

    public function waiver($p = null)
    {
        header('Content-Type: application/json');
        $parts     = explode('/', $p ?? '');
        $waiver_id = (int) preg_replace('/[^0-9]/', '', $parts[0] ?? '');
        $action    = $parts[1] ?? '';

        if (!isset($this->session->user_id)) {
            echo json_encode(['status' => 5, 'error' => 'Not logged in']);
            exit;
        }
        if (!valid_id($waiver_id)) {
            echo json_encode(['status' => 1, 'error' => 'Invalid waiver ID']);
            exit;
        }
        $uid = (int) $this->session->user_id;
        $this->load_model('Waiver');

        if ($action === 'approve') {
            $this->postOnly();
            $this->reply($this->Waiver->approve($uid, $waiver_id));

        } elseif ($action === 'reject') {
            $this->postOnly();
            $this->reply($this->Waiver->reject($uid, $waiver_id, trim((string) ($_POST['Reason'] ?? ''))));

        } else {
            echo json_encode(['status' => 1, 'error' => 'Unknown action']);
        }
    }
}

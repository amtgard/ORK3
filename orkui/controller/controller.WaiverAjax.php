<?php

/**
 * Officer endpoints for digital waivers (kingdom config panel and roster). Domain arrays pass through with their key names
 * unchanged; secrets never leave the server (the domain masks them).
 *
 *   WaiverAjax/kingdom/{kid}/config|roster          GET
 *   WaiverAjax/kingdom/{kid}/saveconfig|test|rotatewebhook|preview|syncnow|installwebhook|removewebhook   POST
 *   WaiverAjax/player/{mid}/sync   POST (officer who can verify the player)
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
        foreach (['Mode', 'ExpireDays', 'ParkMovePolicy', 'Instructions'] as $k) {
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

        } elseif ($action === 'syncnow') {
            $this->postOnly();
            $r = $this->Waiver->sync_kingdom($uid, $kingdom_id);
            $this->reply($r, ['report' => $r['Report'] ?? null, 'config' => $this->Waiver->get_config($kingdom_id)]);

        } elseif ($action === 'installwebhook') {
            $this->postOnly();
            $r = $this->Waiver->install_webhook($uid, $kingdom_id);
            $this->reply($r, [
                'subscriptions' => $r['Subscriptions'] ?? [],
                'secretCaptured' => (bool) ($r['SecretCaptured'] ?? false),
                'warnings' => $r['Warnings'] ?? [],
                'config' => $this->Waiver->get_config($kingdom_id),
            ]);

        } elseif ($action === 'removewebhook') {
            $this->postOnly();
            $r = $this->Waiver->remove_webhook($uid, $kingdom_id);
            $this->reply($r, ['removed' => (int) ($r['Removed'] ?? 0), 'config' => $this->Waiver->get_config($kingdom_id)]);

        } elseif ($action === 'preview') {
            $this->postOnly();
            $r = $this->Waiver->preview_link_url($uid, $kingdom_id, (string) ($_POST['UrlTemplate'] ?? ''));
            $this->reply($r, ['url' => (string) ($r['Url'] ?? '')]);

        } elseif ($action === 'roster') {
            $filter = (string) ($_GET['filter'] ?? $_POST['filter'] ?? 'expiring');
            $parkId = (int) ($_GET['park_id'] ?? $_POST['park_id'] ?? 0);
            $r = $this->Waiver->roster($uid, $kingdom_id, $filter, $parkId);
            $this->reply($r, ['rows' => $r['Rows'] ?? []]);

        } else {
            echo json_encode(['status' => 1, 'error' => 'Unknown action']);
        }
    }

    /** WaiverAjax/player/{mid}/sync: officer re-checks one player's waiver with the provider. */
    public function player($p = null)
    {
        header('Content-Type: application/json');
        $parts  = explode('/', $p ?? '');
        $mid    = (int) preg_replace('/[^0-9]/', '', $parts[0] ?? '');
        $action = $parts[1] ?? '';

        if (!isset($this->session->user_id)) {
            echo json_encode(['status' => 5, 'error' => 'Not logged in']);
            exit;
        }
        if (!valid_id($mid)) {
            echo json_encode(['status' => 1, 'error' => 'Invalid player ID']);
            exit;
        }
        if ($action !== 'sync') {
            echo json_encode(['status' => 1, 'error' => 'Unknown action']);
            return;
        }
        $this->postOnly();
        $uid = (int) $this->session->user_id;
        $this->load_model('Waiver');
        $r = $this->Waiver->sync_player($uid, $mid);
        $officer = null;
        if ((int) ($r['Status'] ?? 1) === 0) {
            $officer = $this->Waiver->officer_view($uid, $mid);
        }
        $this->reply($r, [
            'state'     => $r['State'] ?? null,
            'expiresOn' => $r['ExpiresOn'] ?? null,
            'ingested'  => (int) ($r['Ingested'] ?? 0),
            'rechecked' => (int) ($r['Rechecked'] ?? 0),
            'changes'   => $r['Changes'] ?? [],
            'officer'   => $officer,
        ]);
    }
}

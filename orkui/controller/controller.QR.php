<?php

class Controller_QR extends Controller
{
    /**
     * Route: QR/link/{token}
     * Returns JSON { status: 0, data: "<base64 PNG>" }
     */
    public function link($token = null)
    {
        $token = preg_replace('/[^a-f0-9]/', '', (string)($token ?? ''));
        if (strlen($token) !== 48) {
            while (ob_get_level()) {
                ob_end_clean();
            }
            header('Content-Type: application/json');
            echo json_encode(['status' => 1, 'error' => 'Invalid token']);
            exit;
        }

        $this->load_model('Attendance');
        $info = $this->Attendance->get_attendance_link_info($token);
        if (($info['Status'] ?? 1) != 0) {
            while (ob_get_level()) {
                ob_end_clean();
            }
            header('Content-Type: application/json');
            echo json_encode(['status' => 1, 'error' => 'Link not found']);
            exit;
        }

        $url = HTTP_UI_REMOTE . 'index.php?Route=SignIn/index/' . $token;

        $png = $this->pngFor($url);

        // Discard any stray output (PHP notices, logtrace, etc.) before sending JSON
        while (ob_get_level()) {
            ob_end_clean();
        }
        header('Content-Type: application/json');

        if (!$png) {
            echo json_encode(['status' => 1, 'error' => 'QR generation failed']);
            exit;
        }

        echo json_encode(['status' => 0, 'data' => base64_encode($png)]);
        exit;
    }

    /** Render $url as a PNG QR code; null when generation fails. */
    private function pngFor(string $url): ?string
    {
        require_once(DIR_LIB . 'phpqrcode/phpqrcode.php');

        $tmpfile = tempnam(sys_get_temp_dir(), 'ork_qr_') . '.png';
        QRcode::png($url, $tmpfile, QR_ECLEVEL_M, 6, 2);
        $png = (file_exists($tmpfile) && filesize($tmpfile) > 0) ? file_get_contents($tmpfile) : false;
        @unlink($tmpfile);
        return $png === false ? null : $png;
    }

    private function jsonExit(array $payload): void
    {
        while (ob_get_level()) {
            ob_end_clean();
        }
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        echo json_encode($payload);
        exit;
    }

    /**
     * Route: QR/waiver/{player|park|kingdom}/{id}
     * Returns JSON { status:0, data:"<base64 PNG>", url, expires_at } or { status:1|3|5, error }.
     * expires_at is null for the static park and kingdom codes.
     */
    public function waiver($p = null)
    {
        if (!preg_match('#^(player|park|kingdom)/(\d+)$#', trim((string)($p ?? '')), $m)) {
            $this->jsonExit(['status' => 1, 'error' => 'Invalid request']);
        }
        $kind = $m[1];
        $id = (int)$m[2];
        $this->load_model('Waiver');
        $expiresAt = null;

        if ($kind === 'player') {
            $uid = (int)($this->session->user_id ?? 0);
            if ($uid <= 0) {
                $this->jsonExit(['status' => 5, 'error' => 'Not signed in']);
            }
            $r = $this->Waiver->issue_sign_token($uid, $id);
            if (($r['Status'] ?? 1) != 0) {
                $this->jsonExit(['status' => (int)$r['Status'] === 3 ? 3 : 1, 'error' => (string)($r['Error'] ?? 'Could not create a waiver code.')]);
            }
            $url = (string)$r['Url'];
            $expiresAt = $r['ExpiresAt'] ?? null;
        } else {
            $kid = 0;
            if ($kind === 'park') {
                $this->load_model('Park');
                $info = $this->Park->get_park_info($id);
                if (!is_array($info) || empty($info['ParkInfo']['ParkName'])) {
                    $this->jsonExit(['status' => 1, 'error' => 'Park not found']);
                }
                $kid = (int)($info['ParkInfo']['KingdomId'] ?? 0);
            } else {
                $this->load_model('Kingdom');
                $info = $this->Kingdom->get_kingdom_info($id);
                if (!is_array($info) || empty($info['KingdomInfo']['KingdomName'])) {
                    $this->jsonExit(['status' => 1, 'error' => 'Kingdom not found']);
                }
                $kid = $id;
            }
            if (!$this->Waiver->signing_available($kid)) {
                $this->jsonExit(['status' => 1, 'error' => 'Your kingdom has not set up digital waivers yet.']);
            }
            $url = $this->Waiver->ui_route('Waiver/start/' . $kind . '/' . $id);
        }

        $png = $this->pngFor($url);
        if (!$png) {
            $this->jsonExit(['status' => 1, 'error' => 'QR generation failed']);
        }
        $this->jsonExit(['status' => 0, 'data' => base64_encode($png), 'url' => $url, 'expires_at' => $expiresAt]);
    }
}

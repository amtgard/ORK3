<?php

/**
 * JSON endpoints for self-service beltline associations: the Add modal, the
 * confirm/decline/withdraw handshake, and Relinquish/Release.
 *
 * Envelope: {status: 0, ...} ok; {status: 1, error, code} bad request;
 * {status: 3, error, code} not allowed, or a write from another site;
 * {status: 5, error} not logged in.
 * Every rule is in the domain (class.Beltline.php); this layer only reads the
 * request and the session. The actor is always the session user.
 */
class Controller_BeltlineAjax extends Controller
{
    public function __construct($call = null, $id = null)
    {
        parent::__construct($call, $id);
        $this->load_model('Beltline');
    }

    /** Titles and eligibility for naming another player. GET. OtherIs and OtherId are query fields. */
    public function options($p = null)
    {
        $uid = $this->requireLogin();
        $r = $this->Beltline->options($uid, $this->field('OtherIs', $_GET), $this->idArg($_GET['OtherId'] ?? null));
        $this->envelope($r, [
            'other'     => $r['Other'] ?? [],
            'sponsor'   => $r['Sponsor'] ?? [],
            'associate' => $r['Associate'] ?? [],
            'titles'    => $r['Titles'] ?? [],
            'blocked'   => $r['Blocked'] ?? null,
            'customAlias' => $r['CustomAlias'] ?? ['available' => false, 'minLength' => Beltline::CUSTOM_NAME_MIN, 'maxLength' => Beltline::CUSTOM_NAME_MAX, 'ranks' => []],
        ]);
    }

    /** Ask another player to confirm an association. */
    public function request($p = null)
    {
        $uid = $this->requirePost();
        $r = $this->Beltline->request(
            $uid,
            $this->field('OtherIs'),
            $this->idArg($_POST['OtherId'] ?? null),
            $this->idArg($_POST['KingdomAwardId'] ?? null),
            $this->field('Date'),
            $this->field('Note'),
            $this->field('CustomName'),
            $this->field('AliasPeerage')
        );
        $this->envelope($r, ['request' => $r['Request'] ?? []]);
    }

    /** Confirm a request addressed to you ({requestId} in the route). */
    public function confirm($p = null)
    {
        $uid = $this->requirePost();
        $r = $this->Beltline->confirm($uid, $this->idArg($p));
        $this->envelope($r, ['requestId' => $r['RequestId'] ?? 0, 'otherIs' => $r['OtherIs'] ?? '', 'association' => $r['Association'] ?? null]);
    }

    /** Decline a request addressed to you. */
    public function decline($p = null)
    {
        $uid = $this->requirePost();
        $r = $this->Beltline->decline($uid, $this->idArg($p));
        $this->envelope($r, ['requestId' => $r['RequestId'] ?? 0]);
    }

    /** Withdraw a request you sent. */
    public function withdraw($p = null)
    {
        $uid = $this->requirePost();
        $r = $this->Beltline->withdraw($uid, $this->idArg($p));
        $this->envelope($r, ['requestId' => $r['RequestId'] ?? 0]);
    }

    /** Relinquish (associate) or Release (sponsor) an association ({awardsId} in the route). */
    public function end($p = null)
    {
        $uid = $this->requirePost();
        $r = $this->Beltline->end($uid, $this->idArg($p));
        $this->envelope($r, ['awardsId' => $r['AwardsId'] ?? 0, 'side' => $r['Side'] ?? '', 'reason' => $r['Reason'] ?? '']);
    }

    // -----------------------------------------------------------------------

    private function requireLogin(): int
    {
        if (!isset($this->session->user_id) || (int) $this->session->user_id <= 0) {
            $this->jsonOut(['status' => 5, 'error' => 'Not logged in']);
        }
        return (int) $this->session->user_id;
    }

    /** These write, so a link or an image tag must not be able to trigger them. */
    private function requirePost(): int
    {
        $uid = $this->requireLogin();
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            $this->jsonOut(['status' => 1, 'error' => 'This request must be a POST.']);
        }
        if (!$this->sameOrigin($_SERVER)) {
            $this->jsonOut(['status' => 3, 'error' => 'This request came from another site.']);
        }
        return $uid;
    }

    /**
     * Refuse only a value that names another site. A browser always sends Origin on
     * a cross-site POST but a referrer policy can drop Referer on a same-site one,
     * and a client that sends neither (curl) has no browser session to ride on.
     */
    private function sameOrigin(array $server): bool
    {
        foreach (array_filter([$server['HTTP_ORIGIN'] ?? '', $server['HTTP_REFERER'] ?? '']) as $url) {
            $u = parse_url($url) ?: [];
            if (strcasecmp(($u['host'] ?? '') . (isset($u['port']) ? ':' . $u['port'] : ''), $server['HTTP_HOST'] ?? '') !== 0) {
                return false;
            }
        }
        return true;
    }

    /** A route or form id; anything but digits reads as 0, which the domain refuses. */
    private function idArg($p): int
    {
        return ctype_digit((string) $p) ? (int) $p : 0;
    }

    /** A string form field ($_POST by default); an array (Field[]=x) reads as blank. */
    private function field(string $k, ?array $src = null): string
    {
        $src = $src ?? $_POST;
        $v = $src[$k] ?? '';
        return is_string($v) ? $v : '';
    }

    private function envelope(array $r, array $extra): void
    {
        if ((int) ($r['Status'] ?? 1) !== 0) {
            $out = [
                'status' => (int) ($r['Status'] ?? 1),
                'error'  => (string) ($r['Error'] ?? 'Request failed.'),
                'code'   => (string) ($r['Code'] ?? ''),
            ];
            if (!empty($r['RequestId'])) {
                $out['requestId'] = (int) $r['RequestId'];
            }
            $this->jsonOut($out);
        }
        $this->jsonOut(['status' => 0] + $extra);
    }

    private function jsonOut(array $payload): void
    {
        header('Content-Type: application/json');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }
}

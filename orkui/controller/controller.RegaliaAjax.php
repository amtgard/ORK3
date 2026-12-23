<?php

/**
 * JSON endpoints for Regalia Preferences writes: the player's profile and picked
 * makers, makers' jobs, and a kingdom's regalia coordinators. Every action
 * is a POST from this site by a logged-in user.
 *
 * Envelope: {status: 0, ...} ok; {status: 1, error, field?} bad request;
 * {status: 2, field, question, typed, suggest?} a value needs a second look;
 * {status: 3, error} not authorized, or a write from another site; {status: 5,
 * error} not logged in; {status: 9, error} changed by someone else.
 * Authority and every rule are in the domain (class.Regalia.php); this layer only
 * reads the request and the session. An id that is not all digits reads as 0.
 */
class Controller_RegaliaAjax extends Controller
{
    public function __construct($call = null, $id = null)
    {
        parent::__construct($call, $id);
        $this->load_model('Regalia');
    }

    /**
     * Save my profile ({playerId} must be me). Fields[key], Confirm[], Unit,
     * Silhouette and NoReminders are each optional. Status 2 asks for a second
     * look: field, question ('unit' or 'range'), typed and suggest.
     */
    public function save($p = null)
    {
        $uid = $this->requirePost();
        $input = array_intersect_key($_POST, ['Silhouette' => 0, 'Unit' => 0, 'Fields' => 0, 'Confirm' => 0, 'NoReminders' => 0]);
        $this->reply(
            fn (): array => $this->Regalia->save($uid, $this->id($p), $input),
            ['values' => 'Values', 'readiness' => 'Readiness', 'next' => 'Next', 'unlocked' => 'Unlocked', 'lost' => 'Lost']
        );
    }

    /** Every size of mine over a year old is still right. {playerId}, when sent, must be me. */
    public function recheck($p = null)
    {
        $uid = $this->requireOwner($p);
        $this->reply(fn (): array => $this->Regalia->recheck($uid), ['values' => 'Values']);
    }

    /** Delete every size, color and note of mine. {playerId}, when sent, must be me. */
    public function clearall($p = null)
    {
        $uid = $this->requireOwner($p);
        $this->reply(
            fn (): array => $this->Regalia->clear_all($uid),
            ['values' => 'Values', 'readiness' => 'Readiness', 'next' => 'Next']
        );
    }

    /** "Not now" on the starter card. */
    public function hidecard($p = null)
    {
        $uid = $this->requirePost();
        $this->reply(fn (): array => $this->Regalia->hide_card($uid));
    }

    /** Let MakerId read my whole profile. {playerId}, when sent, must be me. */
    public function addmaker($p = null)
    {
        $uid = $this->requireOwner($p);
        $this->reply(fn (): array => $this->Regalia->add_maker($uid, $this->id($_POST['MakerId'] ?? '')));
    }

    /** Take MakerId off my list. {playerId}, when sent, must be me. */
    public function removemaker($p = null)
    {
        $uid = $this->requireOwner($p);
        $this->reply(fn (): array => $this->Regalia->remove_maker($uid, $this->id($_POST['MakerId'] ?? '')));
    }

    /** Give MakerId a manual job: Piece for {playerId}, with an optional Label and Note. */
    public function assign($p = null)
    {
        $uid = $this->requirePost();
        $text = static fn (string $key): string => is_string($_POST[$key] ?? null) ? $_POST[$key] : '';
        $this->reply(
            fn (): array => $this->Regalia->assign($uid, $this->id($p), $this->id($_POST['MakerId'] ?? ''), $text('Piece'), $text('Label'), $text('Note')),
            ['assignmentId' => 'AssignmentId']
        );
    }

    /** Give {assignmentId} six more months. */
    public function renew($p = null)
    {
        $uid = $this->requirePost();
        $this->reply(fn (): array => $this->Regalia->renew($uid, $this->id($p)));
    }

    /** End {assignmentId} as an officer or coordinator. */
    public function remove($p = null)
    {
        $uid = $this->requirePost();
        $this->reply(fn (): array => $this->Regalia->remove($uid, $this->id($p)));
    }

    /** The assigned maker says {assignmentId} is finished. */
    public function done($p = null)
    {
        $uid = $this->requirePost();
        $this->reply(fn (): array => $this->Regalia->mark_done($uid, $this->id($p)));
    }

    /** The maker of {assignmentId} has started: its court piece becomes In Progress. */
    public function started($p = null)
    {
        $uid = $this->requirePost();
        $this->reply(fn (): array => $this->Regalia->started($uid, $this->id($p)));
    }

    /** The maker of {assignmentId} cannot make it and hands it back. */
    public function decline($p = null)
    {
        $uid = $this->requirePost();
        $this->reply(fn (): array => $this->Regalia->decline($uid, $this->id($p)));
    }

    /** The maker of {assignmentId} asks the officer who sent it for the missing sizes. */
    public function ask($p = null)
    {
        $uid = $this->requirePost();
        $this->reply(fn (): array => $this->Regalia->ask_officer($uid, $this->id($p)));
    }

    /**
     * Send court item {itemId} to its maker. MakerId and Piece are what the
     * officer was looking at; status 9 when either has changed since.
     */
    public function send($p = null)
    {
        $uid = $this->requirePost();
        $piece = is_string($_POST['Piece'] ?? null) ? $_POST['Piece'] : '';
        $this->reply(
            fn (): array => $this->Regalia->send($uid, $this->id($p), $this->id($_POST['MakerId'] ?? ''), $piece),
            ['message' => 'Message', 'Regalia' => 'Regalia']
        );
    }

    /** End every job on court item {itemId}. */
    public function stopsharing($p = null)
    {
        $uid = $this->requirePost();
        $this->reply(fn (): array => $this->Regalia->stop_sharing($uid, $this->id($p)), ['Regalia' => 'Regalia']);
    }

    /**
     * The group reminder of {kingdom or park}/{id}. Preview 1 counts and shows
     * it, sending nothing; Preview 0 sends it.
     */
    public function remind($p = null)
    {
        $uid = $this->requirePost();
        [$scope, $id] = array_pad(explode('/', (string) $p, 2), 2, '');
        // Anything but an explicit 0 previews.
        $send = ($_POST['Preview'] ?? '') === '0';
        $this->reply(
            fn (): array => $this->Regalia->reminder($uid, $scope, $this->id($id), $send),
            ['recipients' => 'Recipients', 'message' => 'Message']
        );
    }

    /**
     * Appoint MundaneId a regalia coordinator of {kingdomId}. The reply says
     * whether the row grants anything today (active, and inactive's reason), as
     * the panel shows it.
     */
    public function addcoordinator($p = null)
    {
        $uid = $this->requirePost();
        $kingdomId = $this->id($p);
        $mundaneId = $this->id($_POST['MundaneId'] ?? '');
        $this->reply(
            fn (): array => $this->Regalia->add_coordinator($uid, $kingdomId, $mundaneId),
            ['active' => 'Active', 'inactive' => 'Inactive']
        );
    }

    /** Remove MundaneId as a regalia coordinator of {kingdomId}. */
    public function removecoordinator($p = null)
    {
        $uid = $this->requirePost();
        $this->reply(fn (): array => $this->Regalia->remove_coordinator($uid, $this->id($p), $this->id($_POST['MundaneId'] ?? '')));
    }

    // -----------------------------------------------------------------------

    /**
     * Run a domain call and send its envelope. A failed read or write throws with
     * its SQL in the message, so the client is told only that it failed.
     *
     * @param callable(): array $call
     * @param array<string, string> $extra reply key => domain result key, sent on success
     */
    private function reply(callable $call, array $extra = []): void
    {
        try {
            $r = $call();
        } catch (Throwable $e) {
            error_log('RegaliaAjax: request failed (' . get_class($e) . ')');
            $r = ['Status' => 1, 'Error' => 'That did not work. Please try again.'];
        }
        $this->envelope($r, $extra);
    }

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
        if (!$this->isSameOrigin()) {
            $this->jsonOut(['status' => 3, 'error' => 'This request came from another site.']);
        }
        return $uid;
    }

    /**
     * These act on the caller alone, so the page names its player: a tab left
     * open while somebody else signed in must not touch their sizes or makers.
     */
    private function requireOwner(mixed $playerId): int
    {
        $uid = $this->requirePost();
        if ($playerId !== null && $this->id($playerId) !== $uid) {
            $this->jsonOut(['status' => 3, 'error' => 'Only the player can change their regalia profile.']);
        }
        return $uid;
    }

    /** A route or form id; anything but digits reads as 0, which the domain refuses. */
    private function id(mixed $value): int
    {
        return is_scalar($value) && ctype_digit((string) $value) ? (int) $value : 0;
    }

    /** @param array<string, string> $extra */
    private function envelope(array $r, array $extra): void
    {
        $status = (int) ($r['Status'] ?? 1);
        if ($status === 2) {
            $this->jsonOut(array_filter([
                'status' => 2,
                'field' => $r['Field'] ?? null,
                'question' => $r['Question'] ?? null,
                'typed' => $r['Typed'] ?? null,
                'suggest' => $r['Suggest'] ?? null,
            ], static fn ($v): bool => $v !== null));
            return;
        }
        if ($status !== 0) {
            $field = isset($r['Field']) ? ['field' => (string) $r['Field']] : [];
            $this->jsonOut(['status' => $status, 'error' => (string) ($r['Error'] ?? 'Request failed.')] + $field);
            return;
        }
        // values and readiness are maps: an empty one must not read as a list.
        $this->jsonOut(['status' => 0] + array_map(
            static fn (string $key) => ($r[$key] ?? null) === [] && in_array($key, ['Values', 'Readiness'], true) ? new stdClass() : ($r[$key] ?? null),
            $extra
        ));
    }

    /** Protected only so a test can catch the reply in place of the exit. */
    protected function jsonOut(array $payload): void
    {
        header('Content-Type: application/json');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }
}

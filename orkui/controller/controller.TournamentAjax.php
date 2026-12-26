<?php

class Controller_TournamentAjax extends Controller
{
    private const BRACKET_METHODS = ['single', 'double', 'swiss', 'round-robin', 'ironman', 'points'];

    /** Returns a compact JSON error string from a model response array. */
    private function modelError(array $r): string
    {
        $msg = $r['Error'] ?? 'Error';
        // Backend Detail can carry internal specifics; only expose it to authenticated
        // callers. Spectator (no-session) endpoints get a generic message. (#17)
        $det = (isset($this->session->user_id) && is_scalar($r['Detail'] ?? null)) ? trim((string)$r['Detail']) : '';
        if ($det !== '' && $msg === ServiceErrorMessages::InvalidParameter) {
            // The generic "You have set a parameter incorrectly." prefix adds nothing when
            // a specific Detail explains the problem; show the Detail alone.
            return json_encode(['status' => $r['Status'], 'error' => $det]);
        }
        return json_encode(['status' => $r['Status'], 'error' => $det !== '' ? "$msg: $det" : $msg]);
    }

    /**
     * Echoes the model result: `{status: 0, ...$ok()}` on success, else the model error.
     * $ok is only evaluated on success, so it may read success-only Detail shapes.
     */
    private function respond(array $r, callable $ok): void
    {
        echo ($r['Status'] == 0)
            ? json_encode(array_merge(['status' => 0], $ok()))
            : $this->modelError($r);
    }

    /**
     * A refusal the client must repaint on (the data it acted on changed under it):
     * `{status, error, stale: 1, ...$extra}`. Returns false when $r is not one.
     */
    private function respondStale(array $r, array $extra = []): bool
    {
        if ($r['Status'] == 0 || empty($r['Stale'])) {
            return false;
        }
        $det = is_scalar($r['Detail'] ?? null) ? trim((string)$r['Detail']) : '';
        echo json_encode(array_merge(['status' => $r['Status'], 'error' => $det !== '' ? $det : (string)($r['Error'] ?? 'This changed on another device.'), 'stale' => 1], $extra));
        return true;
    }

    /** Emits a JSON error and ends the request. */
    private function fail(string $error, int $status = 1): void
    {
        echo json_encode(['status' => $status, 'error' => $error]);
        exit;
    }

    /** Ends the request with status 5 unless a user is logged in. */
    private function requireLogin(): void
    {
        if (!isset($this->session->user_id)) {
            $this->fail('Not logged in', 5);
        }
    }

    /** Ends the request unless it is a POST: a change must not be made by opening a link. */
    private function requirePost(): void
    {
        if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            $this->fail('This action must be sent as a POST request.');
        }
    }

    /** Reads a positive integer from POST, or fails with $error. */
    private function requirePostId(string $field, string $error): int
    {
        $id = (int)($_POST[$field] ?? 0);
        if (!valid_id($id)) {
            $this->fail($error);
        }
        return $id;
    }

    /** Digits-only integer from a route segment. */
    private function routeId($segment): int
    {
        return (int)preg_replace('/[^0-9]/', '', $segment);
    }

    /** Model request carrying the session token and tournament id, then $fields. */
    private function tokenRequest(int $tournament_id, array $fields = []): array
    {
        return array_merge([
            'Token'        => $this->session->token,
            'TournamentId' => $tournament_id,
        ], $fields);
    }

    /**
     * Bracket settings shared by addbracket and updatebracket, after validating that
     * Style and Method are present and Method is a known bracket method.
     */
    private function postedBracketSettings(): array
    {
        $style  = trim($_POST['Style'] ?? '');
        $method = trim($_POST['Method'] ?? '');
        if (!strlen($style) || !strlen($method)) {
            $this->fail('Style and method are required.');
        }
        if (!in_array($method, self::BRACKET_METHODS, true)) {
            $this->fail('Invalid bracket method.');
        }
        return [
            'Style'           => $style,
            'StyleNote'       => trim($_POST['StyleNote'] ?? ''),
            'Method'          => $method,
            'Rings'           => max(1, min(20, (int)($_POST['Rings'] ?? 1))),
            'Participants'    => trim($_POST['Participants'] ?? 'individual'),
            'Seeding'         => trim($_POST['Seeding'] ?? 'random'),
            'DurationMinutes' => max(0, (int)($_POST['DurationMinutes'] ?? 0)),
            'BestOf'          => (int)($_POST['BestOf'] ?? 1),
            'PointRounds'     => (int)($_POST['PointRounds'] ?? 0),
            'PointMode'       => trim($_POST['PointMode'] ?? ''),
            'PointScale'      => trim($_POST['PointScale'] ?? ''),
        ];
    }

    /**
     * Team roster from a decoded Members payload: at most 64 entries (an abuse bound,
     * not a game rule), keeping only entries with a valid MundaneId.
     */
    private function cleanMembers(array $decoded): array
    {
        if (count($decoded) > 64) {
            $this->fail('Too many team members.');
        }
        $members = [];
        foreach ($decoded as $m) {
            if (is_array($m) && valid_id($m['MundaneId'] ?? 0)) {
                $members[] = ['MundaneId' => (int)$m['MundaneId']];
            }
        }
        return $members;
    }

    /**
     * Non-empty JSON list of positive integers from POST $field (at most 500 entries
     * before filtering), or fails with the matching error.
     */
    private function postedNumberList(string $field, string $missingError, string $tooManyError): array
    {
        $nums = json_decode(trim($_POST[$field] ?? ''), true);
        if (!is_array($nums) || count($nums) === 0) {
            $this->fail($missingError);
        }
        if (count($nums) > 500) {
            $this->fail($tooManyError);
        }
        return array_values(array_filter(array_map('intval', $nums), fn ($n) => $n > 0));
    }

    /**
     * CSRF guard for state-changing (POST) tournament AJAX. (#12)
     *
     * This branch has no per-session CSRF token infrastructure (no CmsAjax _begin()
     * to mirror, and the spectator/organizer JS does not send an X-CSRF-Token header),
     * so we enforce same-origin via the Origin / Referer headers — the standard
     * token-less CSRF defense (OWASP). A browser-driven cross-site POST always carries
     * an Origin header, so this blocks the CSRF attack vector without breaking the
     * existing client. Requests with no Origin/Referer at all (e.g. curl tooling) are
     * allowed through, as they cannot be forged by a third-party site. Read-only GET
     * endpoints are unaffected. When an app-wide session CSRF token + header lands,
     * upgrade this to validate it.
     *
     * Returns true when the request may proceed; on rejection it emits JSON and
     * returns false (caller must exit).
     */
    private function csrfOk(): bool
    {
        if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            return true;
        }
        // Compare host WITHOUT the port: HTTP_HOST carries the port (e.g. "localhost:19080")
        // but parse_url(origin, PHP_URL_HOST) never does, so a raw compare would reject
        // every same-origin POST on any non-default port.
        $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
        $host = preg_replace('/:\d+$/', '', $host);
        $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
        if ($origin === '' && isset($_SERVER['HTTP_REFERER'])) {
            $origin = (string)$_SERVER['HTTP_REFERER'];
        }
        // Cannot determine origin (non-browser tooling) — allow; a forging site
        // could not suppress the Origin header on a real cross-site POST.
        if ($origin === '' || $host === '') {
            return true;
        }
        // An origin with no host (notably "Origin: null" from sandboxed iframes and
        // some redirects) is not same-origin, so it is rejected too.
        $ohost = strtolower((string)parse_url($origin, PHP_URL_HOST));
        if ($ohost !== $host) {
            echo json_encode(['status' => 5, 'error' => 'Invalid request origin.']);
            return false;
        }
        return true;
    }

    /**
     * Ownership cross-check (#3): true when $bracket_id is one of the brackets owned
     * by $tournament_id. Prevents a caller authorized for one tournament from acting
     * on a bracket that actually belongs to another by supplying a mismatched id from
     * a different request location. The model methods re-verify ownership too — this
     * is dispatch-level defense in depth, resolved via the existing bracket list.
     */
    private function bracketBelongsTo(int $bracket_id, int $tournament_id): bool
    {
        if (!valid_id($bracket_id) || !valid_id($tournament_id)) {
            return false;
        }
        $r = $this->Tournament->get_brackets($tournament_id);
        if (($r['Status'] ?? 1) != 0) {
            return false;
        }
        foreach (($r['Detail'] ?? []) as $b) {
            if ((int)($b['BracketId'] ?? 0) === $bracket_id) {
                return true;
            }
        }
        return false;
    }

    /**
     * GET/POST to tournament-level actions.
     * Route: TournamentAjax/tournament/{tournament_id}/{action}
     *
     * GET  brackets   — list brackets for a tournament
     * POST addbracket — add a new bracket
     */
    public function tournament($p = null)
    {
        header('Content-Type: application/json');
        if (!$this->csrfOk()) {
            exit;
        }
        $parts         = explode('/', $p ?? '');
        $tournament_id = $this->routeId($parts[0] ?? '');
        $action        = $parts[1] ?? '';

        if (!valid_id($tournament_id)) {
            $this->fail('Invalid tournament ID');
        }

        $this->load_model('Tournament');

        // ── Public, read-only actions (spectator) — no session required ──
        // These expose read-only data only; no mutation is reachable here.
        if ($action === 'seq') {
            $known = $this->routeId($_GET['known'] ?? '0');
            $r = $this->Tournament->get_seq(['TournamentId' => $tournament_id, 'Known' => $known]);
            $this->respond($r, fn () => [
                'seq'    => (int)($r['Detail']['Seq'] ?? 0),
                'resync' => !empty($r['Detail']['Resync']),
            ]);
            exit;

        } elseif ($action === 'changes') {
            $since = $this->routeId($_GET['since'] ?? '0');
            $r = $this->Tournament->get_changes([
                'TournamentId' => $tournament_id,
                'Since'        => $since,
                'Token'        => $this->session->token ?? '',
            ]);
            if ($r['Status'] != 0) {
                echo $this->modelError($r);
                exit;
            }
            echo json_encode([
                'status' => 0,
                'resync' => !empty($r['Detail']['Resync']),
                'seq'    => (int)($r['Detail']['Seq'] ?? 0),
                'events' => $r['Detail']['Events'] ?? [],
            ]);
            exit;

        } elseif ($action === 'brackets') {
            $r = $this->Tournament->get_brackets($tournament_id);
            $this->respond($r, fn () => ['brackets' => $r['Detail'] ?? []]);
            exit;

        } elseif ($action === 'standings') {
            // Fresh standings, points config, bracket meta and leaderboard so the client
            // can rebuild the Standings tab without a reload.
            $r = $this->Tournament->get_tournament_standings(['TournamentId' => $tournament_id]);
            $this->respond($r, fn () => [
                'standings'   => (object)$r['Detail']['Standings'],
                'points'      => $r['Detail']['Points'],
                'brackets'    => $r['Detail']['Brackets'],
                'leaderboard' => $r['Detail']['Leaderboard'],
            ]);
            exit;
        }

        // ── All other tournament actions require a logged-in session ──
        $this->requireLogin();
        if (!in_array($action, ['reeves', 'registrants', 'registeredteams', 'details'], true)) {
            $this->requirePost();
        }

        // Ownership cross-check (#3): any BracketId supplied in a tournament-level POST
        // must belong to the tournament named in the route.
        $post_bid = (int)($_POST['BracketId'] ?? 0);
        if ($post_bid > 0 && !$this->bracketBelongsTo($post_bid, $tournament_id)) {
            $this->fail('Bracket does not belong to this tournament.');
        }

        if ($action === 'reeves') {
            $r = $this->Tournament->get_reeves($this->tokenRequest($tournament_id));
            $this->respond($r, fn () => ['reeves' => $r['Detail'] ?? []]);

        } elseif ($action === 'addreeve') {
            $mundaneId = $this->requirePostId('MundaneId', 'MundaneId required.');
            $role      = trim($_POST['Role'] ?? '');
            if (!in_array($role, ['organizer', 'bracket_runner'], true)) {
                $this->fail('Invalid role.');
            }
            $r = $this->Tournament->add_reeve($this->tokenRequest($tournament_id, [
                'MundaneId' => $mundaneId,
                'Role'      => $role,
            ]));
            $this->respond($r, fn () => ['mundaneId' => $mundaneId, 'role' => $role]);

        } elseif ($action === 'removereeve') {
            $mundaneId = $this->requirePostId('MundaneId', 'MundaneId required.');
            $r = $this->Tournament->remove_reeve($this->tokenRequest($tournament_id, [
                'MundaneId' => $mundaneId,
            ]));
            $this->respond($r, fn () => ['mundaneId' => $mundaneId]);

        } elseif ($action === 'presence') {
            // Ephemeral reeve presence heartbeat (#36): records that this reeve is
            // viewing $bid and returns the roster of currently-present reeves so the
            // client can render an "others here" badge. BracketId 0 = no bracket selected.
            $r = $this->Tournament->reeve_presence($this->tokenRequest($tournament_id, [
                'BracketId' => $post_bid,
            ]));
            $this->respond($r, fn () => ['presence' => $r['Detail']['presence'] ?? []]);

        } elseif ($action === 'addbracket') {
            $r = $this->Tournament->add_bracket(
                $this->tokenRequest($tournament_id, $this->postedBracketSettings())
            );
            $this->respond($r, fn () => ['bracketId' => (int)($r['Detail'] ?? 0)]);

        } elseif ($action === 'quickbracket') {
            $r = $this->Tournament->create_quick_bracket($this->tokenRequest($tournament_id, [
                'Method'   => trim($_POST['Method'] ?? ''),
                'DrawSize' => (int)($_POST['DrawSize'] ?? 0),
                'Style'    => trim($_POST['Style'] ?? ''),
            ]));
            $this->respond($r, fn () => ['bracketId' => (int)($r['Detail'] ?? 0)]);

        } elseif ($action === 'generate') {
            $bracket_id = $this->requirePostId('BracketId', 'BracketId required.');
            $r = $this->Tournament->generate_matches($this->tokenRequest($tournament_id, [
                'BracketId' => $bracket_id,
                'ActionId'  => trim($_POST['ActionId'] ?? ''),
            ]));
            $this->respond($r, fn () => ['bracketId' => (int)($r['Detail'] ?? 0)]);

        } elseif ($action === 'regenerate') {
            // Clear + Generate in one step: a refusal leaves the current draw and results.
            $bracket_id = $this->requirePostId('BracketId', 'BracketId required.');
            $r = $this->Tournament->regenerate_matches($this->tokenRequest($tournament_id, [
                'BracketId' => $bracket_id,
                'ActionId'  => trim($_POST['ActionId'] ?? ''),
            ]));
            $this->respond($r, fn () => ['bracketId' => (int)($r['Detail'] ?? 0)]);

        } elseif ($action === 'updatebracket') {
            // Manage-permission check first, so a non-manager gets NoAuthorization rather
            // than field-validation feedback. UpdateBracket re-checks it in the lib.
            $auth = $this->Tournament->auth_check($this->tokenRequest($tournament_id));
            if ($auth['Status'] != 0) {
                echo $this->modelError($auth);
                exit;
            }
            $bracket_id = $this->requirePostId('BracketId', 'BracketId required.');
            $fields = array_merge(
                ['BracketId' => $bracket_id],
                $this->postedBracketSettings(),
                ['ActionId' => trim($_POST['ActionId'] ?? '')]
            );
            // A running bracket's format fields are locked: the edit form leaves them out, and
            // a field not sent must not be replaced by a default that reads as a change.
            foreach (['Rings', 'Participants', 'Seeding'] as $_k) {
                if (!isset($_POST[$_k])) {
                    unset($fields[$_k]);
                }
            }
            // Only forward FirstRoundMode when the client actually sent it, so an edit
            // that didn't offer the control leaves the stored value untouched.
            if (isset($_POST['FirstRoundMode'])) {
                $fields['FirstRoundMode'] = trim($_POST['FirstRoundMode']);
            }
            $r = $this->Tournament->update_bracket($this->tokenRequest($tournament_id, $fields));
            $this->respond($r, fn () => ['bracketId' => (int)($r['Detail'] ?? 0)]);

        } elseif ($action === 'confirmationmatch') {
            $bracket_id = $this->requirePostId('BracketId', 'BracketId required.');
            $r = $this->Tournament->create_confirmation_match($this->tokenRequest($tournament_id, [
                'BracketId' => $bracket_id,
                'ActionId'  => trim($_POST['ActionId'] ?? ''),
            ]));
            $this->respond($r, fn () => ['matchId' => (int)($r['Detail'] ?? 0)]);

        } elseif ($action === 'tiebreakerfor3rd') {
            $bracket_id = $this->requirePostId('BracketId', 'BracketId required.');
            $r = $this->Tournament->create_tiebreaker_match($this->tokenRequest($tournament_id, [
                'BracketId' => $bracket_id,
                'ActionId'  => trim($_POST['ActionId'] ?? ''),
            ]));
            $this->respond($r, fn () => ['matchId' => (int)($r['Detail'] ?? 0)]);

        } elseif ($action === 'roundrobintiebreaker') {
            $bracket_id = $this->requirePostId('BracketId', 'BracketId required.');
            $fields = ['BracketId' => $bracket_id, 'ActionId' => trim($_POST['ActionId'] ?? '')];
            // ForRank (from Pools to Brackets): the tie at that place, at a cut line.
            if (isset($_POST['ForRank'])) {
                $fields['ForRank'] = max(1, (int)$_POST['ForRank']);
            }
            $r = $this->Tournament->create_round_robin_tiebreaker($this->tokenRequest($tournament_id, $fields));
            if (!$this->respondStale($r)) {
                // detail.Outright: the one active fighter in the tie wins it outright (the
                // others withdrew); detail.Note: what happened, for a toast.
                $this->respond($r, fn () => ['detail' => $r['Detail'], 'note' => (string)($r['Detail']['Note'] ?? '')]);
            }

        } elseif ($action === 'roundrobindecline') {
            $bracket_id = $this->requirePostId('BracketId', 'BracketId required.');
            $r = $this->Tournament->decline_round_robin_tiebreaker($this->tokenRequest($tournament_id, [
                'BracketId' => $bracket_id,
                'ActionId'  => trim($_POST['ActionId'] ?? ''),
            ]));
            if (!$this->respondStale($r)) {
                $this->respond($r, fn () => ['bracketId' => $bracket_id]);
            }

        } elseif ($action === 'completebracket') {
            $bracket_id = $this->requirePostId('BracketId', 'BracketId required.');
            $r = $this->Tournament->complete_bracket($this->tokenRequest($tournament_id, [
                'BracketId'  => $bracket_id,
                'WaiveReset' => (int)($_POST['WaiveReset'] ?? 0),
                'ActionId'   => trim($_POST['ActionId'] ?? ''),
            ]));
            // A round robin / Swiss tied for first stays complete (not finalized): `tied`
            // lists the names and `note` says to choose tiebreaker or joint winners.
            $this->respond($r, fn () => ['bracketId' => $bracket_id]
                + (is_array($r['Detail'] ?? null) && !empty($r['Detail']['Tied'])
                    ? ['tied' => $r['Detail']['Tied'], 'note' => (string)($r['Detail']['Note'] ?? ''), 'bracketStatus' => 'complete'] : []));

        } elseif ($action === 'reopenbracket') {
            $bracket_id = $this->requirePostId('BracketId', 'BracketId required.');
            $r = $this->Tournament->reopen_bracket($this->tokenRequest($tournament_id, [
                'BracketId' => $bracket_id,
                'ActionId'  => trim($_POST['ActionId'] ?? ''),
            ]));
            $this->respond($r, fn () => ['bracketId' => $bracket_id]);

        } elseif ($action === 'endswiss') {
            // A running Swiss stops after the round in play (later rounds are removed).
            $bracket_id = $this->requirePostId('BracketId', 'BracketId required.');
            $r = $this->Tournament->end_swiss_after_round($this->tokenRequest($tournament_id, [
                'BracketId' => $bracket_id,
                'ActionId'  => trim($_POST['ActionId'] ?? ''),
            ]));
            $this->respond($r, fn () => [
                'bracketId' => $bracket_id,
                'round'     => (int)($r['Detail']['Round'] ?? 0),
                'bracketStatus' => (string)($r['Detail']['Status'] ?? ''),
                'note'      => (string)($r['Detail']['Note'] ?? ''),
            ]);

        } elseif ($action === 'deletebracket') {
            $bracket_id = $this->requirePostId('BracketId', 'BracketId required.');
            $r = $this->Tournament->delete_bracket($this->tokenRequest($tournament_id, [
                'BracketId' => $bracket_id,
                'ActionId'  => trim($_POST['ActionId'] ?? ''),
            ]));
            $this->respond($r, fn () => ['bracketId' => $bracket_id]);

        } elseif ($action === 'savestandingspoints') {
            $points_raw = trim($_POST['Points'] ?? '');
            if ($points_raw === '') {
                $this->fail('Points data is required.');
            }
            $points_arr = json_decode($points_raw, true);
            if (!is_array($points_arr)) {
                $this->fail('Invalid points data.');
            }
            $r = $this->Tournament->save_standings_points($this->tokenRequest($tournament_id, [
                'Points' => $points_arr,
            ]));
            $this->respond($r, fn () => ['points' => $r['Detail'] ?? []]);

        } elseif ($action === 'savepointscore') {
            $bracket_id = $this->requirePostId('BracketId', 'BracketId required.');
            $fields = [
                'BracketId'     => $bracket_id,
                'ParticipantId' => (int)($_POST['ParticipantId'] ?? 0),
                'Round'         => (int)($_POST['Round'] ?? 0),
                'Points'        => (isset($_POST['Points']) && $_POST['Points'] !== '') ? trim($_POST['Points']) : null,
                'ActionId'      => trim($_POST['ActionId'] ?? ''),
            ];
            // The value this screen showed before the scorer typed ('' = empty cell): a
            // different stored value means another device changed it (conflict below).
            if (isset($_POST['Previous'])) {
                $fields['Previous'] = trim((string)$_POST['Previous']);
            }
            $r = $this->Tournament->save_point_score($this->tokenRequest($tournament_id, $fields));
            if ($r['Status'] != 0 && isset($r['Conflict'])) {
                echo json_encode([
                    'status'   => $r['Status'],
                    'error'    => (string)($r['Detail'] ?? 'Another scorer changed this score.'),
                    'conflict' => [
                        'current'  => $r['Conflict']['Current'],
                        'yours'    => $r['Conflict']['Yours'],
                        'scoredBy' => (string)$r['Conflict']['ScoredBy'],
                    ],
                ]);
                exit;
            }
            $this->respond($r, fn () => ['detail' => $r['Detail'], 'seq' => (int)($r['Detail']['Seq'] ?? 0)]);

        } elseif ($action === 'addpointsround') {
            $bracket_id = $this->requirePostId('BracketId', 'BracketId required.');
            $r = $this->Tournament->add_points_round($this->tokenRequest($tournament_id, [
                'BracketId' => $bracket_id,
                'ActionId'  => trim($_POST['ActionId'] ?? ''),
            ]));
            $this->respond($r, fn () => ['detail' => $r['Detail'], 'seq' => (int)($r['Detail']['Seq'] ?? 0)]);

        } elseif ($action === 'removepointsround') {
            // Take an empty last round off a Points bracket.
            $bracket_id = $this->requirePostId('BracketId', 'BracketId required.');
            $r = $this->Tournament->remove_points_round($this->tokenRequest($tournament_id, [
                'BracketId' => $bracket_id,
                'ActionId'  => trim($_POST['ActionId'] ?? ''),
            ]));
            $this->respond($r, fn () => ['detail' => $r['Detail'], 'seq' => (int)($r['Detail']['Seq'] ?? 0)]);

        } elseif ($action === 'details') {
            // The stored details, for an edit form opened on a page that may be out of date.
            $r = $this->Tournament->get_tournament_details($this->tokenRequest($tournament_id));
            $this->respond($r, fn () => ['details' => $r['Detail']]);

        } elseif ($action === 'updatetournament') {
            if (isset($_POST['Name']) && trim($_POST['Name']) === '') {
                $this->fail('Name is required.');
            }
            // A field not sent keeps its stored value.
            $fields = ['ActionId' => trim($_POST['ActionId'] ?? '')];
            foreach (['Name', 'Description', 'Url', 'When'] as $_k) {
                if (isset($_POST[$_k])) {
                    $fields[$_k] = trim($_POST[$_k]);
                }
            }
            foreach (['ParkId', 'KingdomId', 'EventCalendarDetailId'] as $_k) {
                if (isset($_POST[$_k])) {
                    $fields[$_k] = (int)$_POST[$_k];
                }
            }
            if (isset($_POST['Seen'])) {
                $fields['Seen'] = json_decode((string)$_POST['Seen'], true);
                if (!is_array($fields['Seen'])) {
                    $this->fail('Seen must be a JSON object.');
                }
            }
            $r = $this->Tournament->update_tournament($this->tokenRequest($tournament_id, $fields));
            if (!$this->respondStale($r)) {
                $this->respond($r, fn () => ['tournamentId' => $tournament_id]);
            }

        } elseif ($action === 'copybracket') {
            $source_bid = $this->requirePostId('BracketId', 'Source BracketId required.');
            $r = $this->Tournament->add_bracket($this->tokenRequest($tournament_id, [
                'CopyOfId' => $source_bid,
            ]));
            $this->respond($r, fn () => ['bracketId' => (int)($r['Detail'] ?? 0)]);

        } elseif ($action === 'registrants') {
            // Tournament-level roster: registered participants (bracket_id IS NULL),
            // each decorated with the brackets they are currently assigned to.
            $r = $this->Tournament->get_registrants($this->tokenRequest($tournament_id));
            $this->respond($r, fn () => ['registrants' => $r['Detail'] ?? []]);

        } elseif ($action === 'register') {
            // Register an individual at the tournament level (no bracket required).
            $alias     = trim($_POST['Alias'] ?? '');
            $mundaneId = (int)($_POST['MundaneId'] ?? 0);
            if (!strlen($alias) && !valid_id($mundaneId)) {
                $this->fail('An Alias or player is required.');
            }
            $r = $this->Tournament->register_participant($this->tokenRequest($tournament_id, [
                'Alias'     => $alias,
                'MundaneId' => $mundaneId,
                'UnitId'    => (int)($_POST['UnitId'] ?? 0),
                'ParkId'    => (int)($_POST['ParkId'] ?? 0),
                'KingdomId' => (int)($_POST['KingdomId'] ?? 0),
            ]));
            $this->respond($r, function () use ($r) {
                $detail = $r['Detail'];
                return [
                    'participantNumber' => is_array($detail) ? (int)($detail['ParticipantNumber'] ?? 0) : 0,
                    'registrationId'    => is_array($detail) ? (int)($detail['RegistrationId'] ?? 0) : (int)$detail,
                    'alreadyRegistered' => is_array($detail) && !empty($detail['AlreadyRegistered']),
                ];
            });

        } elseif ($action === 'registrationstatus') {
            $participant_number = $this->requirePostId('ParticipantNumber', 'ParticipantNumber required.');
            $status = trim($_POST['Status'] ?? '');
            $r = $this->Tournament->update_registration_status($this->tokenRequest($tournament_id, [
                'ParticipantNumber' => $participant_number,
                'Status'            => $status,
                'Mode'              => trim($_POST['Mode'] ?? ''),
                'ActionId'          => trim($_POST['ActionId'] ?? ''),
            ]));
            $this->respond($r, fn () => [
                'participantNumber' => $participant_number,
                'newStatus'         => $status,
                'brackets'          => $r['Detail']['Brackets'] ?? [],
                'seq'               => (int)($r['Detail']['Seq'] ?? 0),
            ]);

        } elseif ($action === 'removeregistrant') {
            $participant_number = $this->requirePostId('ParticipantNumber', 'ParticipantNumber required.');
            $r = $this->Tournament->remove_registrant($this->tokenRequest($tournament_id, [
                'ParticipantNumber' => $participant_number,
            ]));
            $this->respond($r, fn () => ['participantNumber' => $participant_number]);

        } elseif ($action === 'linkregistrant') {
            // Link a name-only entrant to their ORK player (every bracket row with that number).
            if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
                $this->fail('POST required.');
            }
            $participant_number = $this->requirePostId('ParticipantNumber', 'ParticipantNumber required.');
            $mundane_id         = $this->requirePostId('MundaneId', 'Pick a player from the list.');
            $r = $this->Tournament->link_registrant($this->tokenRequest($tournament_id, [
                'ParticipantNumber' => $participant_number,
                'MundaneId'         => $mundane_id,
            ]));
            $this->respond($r, fn () => [
                'participantNumber' => $participant_number,
                'mundaneId'         => $mundane_id,
                'persona'           => (string)($r['Detail']['Persona'] ?? ''),
            ]);

        } elseif ($action === 'deletetournament') {
            // Delete the whole tournament. POST only; DeleteTournament checks kingdom, park or
            // event edit rights (an organizer reeve is refused).
            if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
                $this->fail('POST required.');
            }
            if ((int)($_POST['Confirm'] ?? 0) !== $tournament_id) {
                $this->fail('Confirm the tournament to delete.');
            }
            $r = $this->Tournament->delete_tournament($this->tokenRequest($tournament_id));
            $this->respond($r, fn () => ['tournamentId' => $tournament_id]);

        } elseif ($action === 'registeredteams') {
            // Tournament-level team roster: registered teams (bracket_id IS NULL),
            // each with members and the brackets they are assigned to.
            $r = $this->Tournament->get_registered_teams($this->tokenRequest($tournament_id));
            $this->respond($r, fn () => ['teams' => $r['Detail'] ?? []]);

        } elseif ($action === 'createteam' || $action === 'updateteam') {
            $name = trim($_POST['Name'] ?? '');
            if (!strlen($name)) {
                $this->fail('Team name required.');
            }
            $members = [];
            $membersJson = $_POST['Members'] ?? '';
            if ($membersJson !== '') {
                $decoded = json_decode($membersJson, true);
                if (is_array($decoded)) {
                    $members = $this->cleanMembers($decoded);
                }
            }
            $params = $this->tokenRequest($tournament_id, [
                'Name'    => $name,
                'Members' => $members,
            ]);
            if ($action === 'updateteam') {
                $params['TeamNumber'] = $this->requirePostId('TeamNumber', 'TeamNumber required.');
                $r = $this->Tournament->update_team($params);
            } else {
                $r = $this->Tournament->register_team($params);
            }
            $this->respond($r, fn () => is_array($r['Detail']) ? $r['Detail'] : []);

        } elseif ($action === 'removeteam') {
            $tn = $this->requirePostId('TeamNumber', 'TeamNumber required.');
            $r = $this->Tournament->remove_registered_team($this->tokenRequest($tournament_id, [
                'TeamNumber' => $tn,
            ]));
            $this->respond($r, fn () => ['teamNumber' => $tn]);

        } else {
            $this->fail('Unknown action');
        }
        exit;
    }

    /**
     * GET/POST to bracket-level actions.
     * Route: TournamentAjax/bracket/{bracket_id}/{action}
     *
     * GET  participants    — list participants for a bracket
     * GET  matches         — list matches for a bracket
     * GET  drawplan        — what generating the bracket would draw now
     * POST addparticipant  — add a participant to a bracket
     */
    public function bracket($p = null)
    {
        header('Content-Type: application/json');
        if (!$this->csrfOk()) {
            exit;
        }
        $parts      = explode('/', $p ?? '');
        $bracket_id = $this->routeId($parts[0] ?? '');
        $action     = $parts[1] ?? '';

        if (!valid_id($bracket_id)) {
            $this->fail('Invalid bracket ID');
        }

        $this->load_model('Tournament');

        // ── Public, read-only actions (spectator) — no session required ──
        // These expose read-only data only; no mutation is reachable here.
        if ($action === 'participants') {
            $r = $this->Tournament->get_participants(['BracketId' => $bracket_id]);
            $this->respond($r, fn () => ['participants' => $r['Detail'] ?? []]);
            exit;

        } elseif ($action === 'matches') {
            $r = $this->Tournament->get_matches(['BracketId' => $bracket_id]);
            $this->respond($r, fn () => ['matches' => $r['Detail'] ?? []]);
            exit;

        } elseif ($action === 'drawplan') {
            $r = $this->Tournament->get_draw_plan(['BracketId' => $bracket_id]);
            $this->respond($r, fn () => ['plan' => $r['Detail'] ?? []]);
            exit;

        } elseif ($action === 'pointstandings') {
            // Points-bracket per-cell scores for collab sync (same data the profile page renders publicly).
            $r = $this->Tournament->get_point_standings(['BracketId' => $bracket_id]);
            $this->respond($r, fn () => ['standings' => $r['Detail'] ?? []]);
            exit;
        }

        // ── All other bracket actions require a logged-in session ──
        $this->requireLogin();
        $this->requirePost();

        // Ownership cross-check (#3): the route bracket must belong to the tournament
        // supplied in the POST body (a missing/invalid TournamentId is rejected per-action).
        $post_tid = (int)($_POST['TournamentId'] ?? 0);
        if (valid_id($post_tid) && !$this->bracketBelongsTo($bracket_id, $post_tid)) {
            $this->fail('Bracket does not belong to this tournament.');
        }

        if ($action === 'addparticipant') {
            $alias = trim($_POST['Alias'] ?? '');
            if (!strlen($alias)) {
                $this->fail('Alias is required.');
            }
            $tid = $this->requirePostId('TournamentId', 'Invalid tournament ID.');

            $params = $this->tokenRequest($tid, [
                'BracketId' => $bracket_id,
                'Alias'     => $alias,
                'MundaneId' => (int)($_POST['MundaneId'] ?? 0),
                'UnitId'    => (int)($_POST['UnitId'] ?? 0),
                'ParkId'    => (int)($_POST['ParkId'] ?? 0),
                'KingdomId' => (int)($_POST['KingdomId'] ?? 0),
            ]);

            // Team participant: pass Members array of {MundaneId} objects
            $membersJson = $_POST['Members'] ?? '';
            if ($membersJson !== '') {
                $decoded = json_decode($membersJson, true);
                if (is_array($decoded) && count($decoded) > 0) {
                    $members = $this->cleanMembers($decoded);
                    if (count($members) === 0) {
                        $this->fail('No valid team members.');
                    }
                    $params['Members'] = $members;
                }
            }

            $r = $this->Tournament->add_participant($params);
            $this->respond($r, function () use ($r) {
                $detail = $r['Detail'];
                return [
                    'participantId'     => is_array($detail) ? (int)($detail['ParticipantId'] ?? 0) : (int)$detail,
                    'participantNumber' => is_array($detail) ? (int)($detail['ParticipantNumber'] ?? 0) : 0,
                    // Late entry into a running bracket: where they join (Swiss) or that their cells are empty (Points).
                    'note'              => is_array($detail) ? (string)($detail['Note'] ?? '') : '',
                ];
            });

        } elseif ($action === 'quickplace') {
            $tid = $this->requirePostId('TournamentId', 'TournamentId required.');
            $r = $this->Tournament->quick_place($this->tokenRequest($tid, [
                'BracketId' => $bracket_id,
                'Seed'      => (int)($_POST['Seed'] ?? 0),
                'MundaneId' => (int)($_POST['MundaneId'] ?? 0),
                'Alias'     => trim($_POST['Alias'] ?? ''),
                'ActionId'  => trim($_POST['ActionId'] ?? ''),
            ]));
            $this->respond($r, function () use ($r) {
                $d = is_array($r['Detail'] ?? null) ? $r['Detail'] : [];
                return [
                    'participantId'     => (int)($d['ParticipantId'] ?? 0),
                    'participantNumber' => (int)($d['ParticipantNumber'] ?? 0),
                    'seq'               => (int)($d['Seq'] ?? 0),
                ];
            });

        } elseif ($action === 'quickstart') {
            $tid = $this->requirePostId('TournamentId', 'TournamentId required.');
            $r = $this->Tournament->start_quick_bracket($this->tokenRequest($tid, [
                'BracketId' => $bracket_id,
                'ActionId'  => trim($_POST['ActionId'] ?? ''),
            ]));
            $this->respond($r, fn () => ['bracketId' => $bracket_id]);

        } elseif ($action === 'removeparticipant') {
            $participant_id = $this->requirePostId('ParticipantId', 'ParticipantId required.');
            $tid = $this->requirePostId('TournamentId', 'TournamentId required.');
            $r = $this->Tournament->remove_participant($this->tokenRequest($tid, [
                'ParticipantId' => $participant_id,
                'ActionId'      => trim($_POST['ActionId'] ?? ''),
            ]));
            $this->respond($r, fn () => ['participantId' => $participant_id]);

        } elseif ($action === 'clearmatches') {
            $tid = $this->requirePostId('TournamentId', 'TournamentId required.');
            $r = $this->Tournament->clear_bracket_matches($this->tokenRequest($tid, [
                'BracketId' => $bracket_id,
                'ActionId'  => trim($_POST['ActionId'] ?? ''),
            ]));
            $this->respond($r, fn () => []);

        } elseif ($action === 'ironmanwin') {
            $winner_id = $this->requirePostId('WinnerId', 'WinnerId required.');
            $tid       = $this->requirePostId('TournamentId', 'TournamentId required.');
            $fields = [
                'BracketId'  => $bracket_id,
                'WinnerId'   => $winner_id,
                'RingNumber' => max(1, min(8, (int)($_POST['RingNumber'] ?? 1))),
                'ActionId'   => trim($_POST['ActionId'] ?? ''),
            ];
            // The ring's latest fight number as this screen showed it (0 = no fight yet).
            if (isset($_POST['LastFightNum']) && $_POST['LastFightNum'] !== '') {
                $fields['LastFightNum'] = max(0, (int)$_POST['LastFightNum']);
            }
            // ...and its match id (0 = none), which never repeats after an undo.
            if (isset($_POST['LastFightId']) && $_POST['LastFightId'] !== '') {
                $fields['LastFightId'] = max(0, (int)$_POST['LastFightId']);
            }
            $r = $this->Tournament->record_ironman_win($this->tokenRequest($tid, $fields));
            if ($this->respondStale($r, ['ringFightNum' => (int)($r['RingFightNum'] ?? 0), 'ringFightId' => (int)($r['RingFightId'] ?? 0), 'undone' => !empty($r['Undone']) ? 1 : 0])) {
                exit;
            }
            $detail = is_array($r['Detail'] ?? null) ? $r['Detail'] : ['FightNum' => (int)($r['Detail'] ?? 0)];
            $this->respond($r, fn () => array_merge($detail, ['seq' => (int)($detail['Seq'] ?? 0)]));

        } elseif ($action === 'ironmanundo') {
            // Take back the latest fight of one ring.
            $tid = $this->requirePostId('TournamentId', 'TournamentId required.');
            $fields = [
                'BracketId'  => $bracket_id,
                'RingNumber' => max(1, (int)($_POST['RingNumber'] ?? 1)),
                'ActionId'   => trim($_POST['ActionId'] ?? ''),
            ];
            if (isset($_POST['FightNum']) && $_POST['FightNum'] !== '') {
                $fields['FightNum'] = (int)$_POST['FightNum'];
            }
            $r = $this->Tournament->undo_ironman_fight($this->tokenRequest($tid, $fields));
            if ($r['Status'] != 0 && !empty($r['Stale'])) {
                echo json_encode(['status' => $r['Status'], 'error' => (string)($r['Detail'] ?? 'The fights changed.'), 'stale' => 1]);
                exit;
            }
            $this->respond($r, fn () => [
                'fightNum'   => (int)($r['Detail']['FightNum'] ?? 0),
                'ringNumber' => (int)($r['Detail']['RingNumber'] ?? 0),
                'winnerId'   => (int)($r['Detail']['WinnerId'] ?? 0),
                'kingId'     => (int)($r['Detail']['KingId'] ?? 0),
                'duplicate'  => (int)($r['Detail']['Duplicate'] ?? 0),
                'seq'        => (int)($r['Detail']['Seq'] ?? 0),
            ]);

        } elseif ($action === 'ironmancorrect') {
            // "Change winner" of a past fight, kept in its place in the log.
            if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
                $this->fail('Use POST to change a fight.');
            }
            $tid = $this->requirePostId('TournamentId', 'TournamentId required.');
            $fields = [
                'BracketId' => $bracket_id,
                'MatchId'   => $this->requirePostId('MatchId', 'MatchId required.'),
                'WinnerId'  => $this->requirePostId('WinnerId', 'Pick the fighter who won.'),
                'ActionId'  => trim($_POST['ActionId'] ?? ''),
            ];
            // The winner this screen showed: if another device changed the fight since, stale.
            if (isset($_POST['SeenWinnerId']) && $_POST['SeenWinnerId'] !== '') {
                $fields['SeenWinnerId'] = max(0, (int)$_POST['SeenWinnerId']);
            }
            $r = $this->Tournament->correct_ironman_fight($this->tokenRequest($tid, $fields));
            if ($r['Status'] != 0 && !empty($r['Stale'])) {
                echo json_encode(['status' => $r['Status'], 'error' => (string)($r['Detail'] ?? 'The fights changed.'), 'stale' => 1]);
                exit;
            }
            $this->respond($r, fn () => [
                'matchId'     => (int)($r['Detail']['MatchId'] ?? 0),
                'fightNum'    => (int)($r['Detail']['FightNum'] ?? 0),
                'ringNumber'  => (int)($r['Detail']['RingNumber'] ?? 0),
                'winnerId'    => (int)($r['Detail']['WinnerId'] ?? 0),
                'oldWinnerId' => (int)($r['Detail']['OldWinnerId'] ?? 0),
                'duplicate'   => (int)($r['Detail']['Duplicate'] ?? 0),
                'seq'         => (int)($r['Detail']['Seq'] ?? 0),
            ]);

        } elseif ($action === 'ironmantimer') {
            // The shared ironman clock: Op = start|pause|resume|expire|addtime|reset|end.
            $tid = $this->requirePostId('TournamentId', 'TournamentId required.');
            $r = $this->Tournament->ironman_timer($this->tokenRequest($tid, [
                'BracketId' => $bracket_id,
                'Op'        => trim($_POST['Op'] ?? ''),
                'Seconds'   => (int)($_POST['Seconds'] ?? 60),
                'ActionId'  => trim($_POST['ActionId'] ?? ''),
            ]));
            $this->respond($r, fn () => [
                'timer'     => $r['Detail']['Timer'] ?? null,
                'finalized' => !empty($r['Detail']['Finalized']),
                'seq'       => (int)($r['Detail']['Seq'] ?? 0),
            ]);

        } elseif ($action === 'poolstobrackets') {
            // Create a single/double-elim playoff from the top X of this Ironman's pool.
            $tid = $this->requirePostId('TournamentId', 'TournamentId required.');
            $r = $this->Tournament->pools_to_bracket($this->tokenRequest($tid, [
                'BracketId'  => $bracket_id,
                'Method'     => trim($_POST['Method'] ?? ''),
                'TopX'       => (int)($_POST['TopX'] ?? 0),
                'SeedMethod' => trim($_POST['SeedMethod'] ?? 'standing'),
            ]));
            if ($r['Status'] != 0 && !empty($r['CutTie']) && is_array($r['CutTie'])) {
                // A tie at the cut: the refusal carries who is tied, for the place, so the
                // modal can offer the tiebreaker (round robin / Swiss) or other Top X values.
                $ct = $r['CutTie'];
                echo json_encode(array_merge(json_decode($this->modelError($r), true), ['cutTie' => [
                    'rank'     => (int)($ct['Rank'] ?? 0),
                    'names'    => array_values(array_map('strval', (array)($ct['Names'] ?? []))),
                    'canBreak' => !empty($ct['CanBreak']),
                    'topX'     => array_values(array_map('intval', (array)($ct['TopX'] ?? []))),
                ]]));
            } else {
                $this->respond($r, fn () => ['bracketId' => (int)($r['Detail'] ?? 0), 'leftOut' => $r['LeftOut'] ?? []]);
            }

        } elseif ($action === 'reorder') {
            // Update seed order for participants (Phase 7 — drag-drop)
            $tid = $this->requirePostId('TournamentId', 'TournamentId required.');
            $order_arr = json_decode(trim($_POST['Order'] ?? ''), true);
            if (!is_array($order_arr)) {
                $this->fail('Invalid order data.');
            }
            $r = $this->Tournament->reorder_seeds($this->tokenRequest($tid, [
                'BracketId' => $bracket_id,
                'Order'     => $order_arr,
                'ActionId'  => trim($_POST['ActionId'] ?? ''),
            ]));
            $this->respond($r, fn () => []);

        } elseif ($action === 'updateparticipantstatus') {
            $tid            = $this->requirePostId('TournamentId', 'TournamentId required.');
            $participant_id = $this->requirePostId('ParticipantId', 'ParticipantId required.');
            $r = $this->Tournament->update_participant_status($this->tokenRequest($tid, [
                'BracketId'     => $bracket_id,
                'ParticipantId' => $participant_id,
                'Status'        => trim($_POST['Status'] ?? ''),
                'Mode'          => trim($_POST['Mode'] ?? ''),
                'ActionId'      => trim($_POST['ActionId'] ?? ''),
            ]));
            $this->respond($r, fn () => [
                'participantId' => (int)($r['Detail']['ParticipantId'] ?? $participant_id),
                'newStatus'     => $r['Detail']['Status'] ?? '',
                'seq'           => (int)($r['Detail']['Seq'] ?? 0),
                'unchanged'     => !empty($r['Detail']['Unchanged']),
                'note'          => (string)($r['Detail']['Note'] ?? ''),
            ]);

        } elseif ($action === 'updatealias') {
            $tid            = $this->requirePostId('TournamentId', 'TournamentId required.');
            $participant_id = $this->requirePostId('ParticipantId', 'ParticipantId required.');
            $r = $this->Tournament->update_alias($this->tokenRequest($tid, [
                'BracketId'     => $bracket_id,
                'ParticipantId' => $participant_id,
                'Alias'         => trim($_POST['Alias'] ?? ''),
                'ActionId'      => trim($_POST['ActionId'] ?? ''),
            ]));
            $this->respond($r, fn () => [
                'participantId' => (int)($r['Detail']['ParticipantId'] ?? $participant_id),
                'alias'         => $r['Detail']['Alias'] ?? '',
            ]);

        } elseif ($action === 'assign' || $action === 'unassign') {
            // Bulk-assign/remove tournament registrants to/from this bracket (setup brackets only).
            $tid  = $this->requirePostId('TournamentId', 'TournamentId required.');
            $nums = $this->postedNumberList('ParticipantNumbers', 'ParticipantNumbers required.', 'Too many participants.');
            $payload = $this->tokenRequest($tid, [
                'BracketId'          => $bracket_id,
                'ParticipantNumbers' => $nums,
            ]);
            if ($action === 'assign') {
                $r = $this->Tournament->assign_to_bracket($payload);
                $this->respond($r, fn () => ['assigned' => $r['Detail']['Assigned'] ?? []]);
            } else {
                $r = $this->Tournament->unassign_from_bracket($payload);
                $this->respond($r, fn () => []);
            }

        } elseif ($action === 'assignteams' || $action === 'unassignteams') {
            // Bulk-assign/remove registered teams to/from this team bracket (setup only).
            $tid  = $this->requirePostId('TournamentId', 'TournamentId required.');
            $nums = $this->postedNumberList('TeamNumbers', 'TeamNumbers required.', 'Too many teams.');
            $payload = $this->tokenRequest($tid, [
                'BracketId'   => $bracket_id,
                'TeamNumbers' => $nums,
            ]);
            if ($action === 'assignteams') {
                $r = $this->Tournament->assign_team_to_bracket($payload);
                $this->respond($r, fn () => ['assigned' => $r['Detail']['Assigned'] ?? []]);
            } else {
                $r = $this->Tournament->unassign_team_from_bracket($payload);
                $this->respond($r, fn () => []);
            }

        } else {
            $this->fail('Unknown action');
        }
        exit;
    }

    /**
     * POST match result.
     * Route: TournamentAjax/match/{match_id}/{tournament_id}
     *
     * POST result — record a match result and advance bracket
     */
    public function match($p = null)
    {
        header('Content-Type: application/json');
        if (!$this->csrfOk()) {
            exit;
        }
        $parts         = explode('/', $p ?? '');
        $match_id      = $this->routeId($parts[0] ?? '');
        $tournament_id = $this->routeId($parts[1] ?? '');
        $action        = $parts[2] ?? '';

        $this->requireLogin();
        $this->requirePost();

        if (!valid_id($match_id) || !valid_id($tournament_id)) {
            $this->fail('Invalid match or tournament ID');
        }

        $this->load_model('Tournament');

        if ($action === 'reset') {
            $r = $this->Tournament->reset_match($this->tokenRequest($tournament_id, [
                'MatchId'  => $match_id,
                'ActionId' => trim($_POST['ActionId'] ?? ''),
            ]));
            $this->respond($r, fn () => [
                'matchId'       => $match_id,
                'seq'           => (int)(is_array($r['Detail'] ?? null) ? ($r['Detail']['Seq'] ?? 0) : 0),
                'redrawnRounds' => is_array($r['Detail'] ?? null) ? ($r['Detail']['RedrawnRounds'] ?? []) : [],
            ]);
            exit;
        }

        $result = trim($_POST['Result'] ?? '');
        $allowed_results = ['1-wins', '2-wins', 'tie', 'forfeit', 'disqualified', '1-forfeits', '2-forfeits', '1-is-disqualified', '2-is-disqualified'];
        if (!in_array($result, $allowed_results, true)) {
            $this->fail('Invalid result value');
        }

        $fields = [
            'MatchId'  => $match_id,
            'Result'   => $result,
            'Score'    => trim($_POST['Score'] ?? ''),
            'Bouts'    => trim($_POST['Bouts'] ?? '[]'),
            'ActionId' => trim($_POST['ActionId'] ?? ''),
        ];
        // The two fighters the reeve was looking at: the result is refused (stale: 1) when
        // another device changed the match since.
        foreach (['Participant1Id', 'Participant2Id'] as $k) {
            if (isset($_POST[$k]) && $_POST[$k] !== '') {
                $fields[$k] = (int)$_POST[$k];
            }
        }
        $r = $this->Tournament->post_match_result($this->tokenRequest($tournament_id, $fields));
        if ($r['Status'] != 0 && !empty($r['Stale'])) {
            echo json_encode(['status' => $r['Status'], 'error' => (string)($r['Detail'] ?? 'This match changed.'), 'stale' => 1]);
            exit;
        }
        // settled: the match held a withdrawn / disqualified fighter and was settled
        // automatically instead of as entered (the text says how); repaint and show it.
        $this->respond($r, fn () => ['matchId' => $match_id, 'seq' => (int)($r['Detail']['Seq'] ?? 0), 'settled' => (string)($r['Detail']['Settled'] ?? '')]);
        exit;
    }

    /**
     * Park autocomplete search.
     * Route: TournamentAjax/parksearch?q={term}
     */
    public function parksearch($p = null)
    {
        header('Content-Type: application/json');
        $this->requireLogin();
        $q = trim($_GET['q'] ?? '');
        if (strlen($q) < 2) {
            echo json_encode([]);
            exit;
        }
        $this->load_model('Tournament');
        $r = $this->Tournament->search_parks($q);
        echo json_encode(($r['Status'] == 0) ? ($r['Detail'] ?? []) : []);
        exit;
    }

    /**
     * Event autocomplete search.
     * Route: TournamentAjax/eventsearch&q={term}&KingdomId={kid}&Recent=1
     * KingdomId (optional) scopes results to that kingdom's events.
     * Recent=1 (optional, for creating a tournament) lists events from the last 60
     * days onward, nearest first; without it every past event can be found.
     */
    public function eventsearch($p = null)
    {
        header('Content-Type: application/json');
        $this->requireLogin();
        $q = trim($_GET['q'] ?? '');
        if (strlen($q) < 2) {
            echo json_encode([]);
            exit;
        }
        $this->load_model('Tournament');
        $r = $this->Tournament->search_events($q, (int)($_GET['KingdomId'] ?? 0), !empty($_GET['Recent']) ? 60 : 0, $this->session->token ?? '');
        echo json_encode(($r['Status'] == 0) ? ($r['Detail'] ?? []) : []);
        exit;
    }

}

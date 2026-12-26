<?php

class Tournament extends Ork3
{
    public function __construct()
    {
        parent::__construct();
        $this->Bracket     = new yapo($this->db, DB_PREFIX . 'bracket');
        $this->Glicko2     = new yapo($this->db, DB_PREFIX . 'glicko2');
        $this->Match       = new yapo($this->db, DB_PREFIX . 'match');
        $this->Participant = new yapo($this->db, DB_PREFIX . 'participant');
        $this->Player      = new yapo($this->db, DB_PREFIX . 'participant_mundane');
        $this->Tournament  = new yapo($this->db, DB_PREFIX . 'tournament');
    }

    public function CreateTournament($request)
    {
        $mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token']);
        if (!valid_id($mundane_id)) {
            return NoAuthorization();
        }

        // Authorize AND save these exact int values: '7.5' is valid_id() yet casts to 7
        // here while MariaDB (non-strict) would round the raw string to 8 on save.
        $kingdom_id = (int)($request['KingdomId'] ?? 0);
        $park_id    = (int)($request['ParkId'] ?? 0);
        $ecd_id     = (int)($request['EventCalendarDetailId'] ?? 0);

        $event_id = 0;
        if (valid_id($ecd_id)) {
            $event_id = $this->eventIdForDetail($ecd_id);
            if ($event_id === 0) {
                return InvalidParameter('Event not found');
            }
        }

        $denied = $this->authorize_create($mundane_id, $kingdom_id, $park_id);
        if ($denied !== null) {
            return $denied;
        }
        if (valid_id($ecd_id) && !$this->can_link_event((int)$mundane_id, $ecd_id, $park_id)) {
            return NoAuthorization(self::EVENT_LINK_DENIED);
        }

        $name = trim(strip_tags((string)($request['Name'] ?? '')));
        if ($name === '') {
            return InvalidParameter('Tournament name is required.');
        }
        $url = trim((string)($request['Url'] ?? ''));
        if (!self::isWebUrl($url)) {
            return InvalidParameter(self::URL_INVALID);
        }

        // The same tournament sent twice (a retry after a lost reply, a double tap): refuse
        // the copy and point to the one that was saved.
        $dup = $this->q(
            "SELECT tournament_id FROM " . DB_PREFIX . "tournament
			 WHERE kingdom_id = $kingdom_id AND park_id = $park_id AND event_calendardetail_id = $ecd_id
			   AND name = :name AND DATE(date_time) = :day LIMIT 1",
            [
                ':name' => mb_substr($name, 0, self::NAME_LENGTH),
                ':day'  => date('Y-m-d', strtotime((string)($request['When'] ?? ''))),
            ]
        );
        if ($dup && $dup->next()) {
            return InvalidParameter('A tournament named "' . $name . '" already exists on that date. Open it instead of creating another.');
        }

        $out = $this->tnTransaction(0, function () use ($request, $kingdom_id, $park_id, $ecd_id, $event_id, $name, $url) {
            $this->Tournament->clear();
            $this->Tournament->kingdom_id             = $kingdom_id;
            $this->Tournament->park_id                = $park_id;
            $this->Tournament->event_calendardetail_id = $ecd_id;
            $this->Tournament->event_id = $event_id;
            $this->Tournament->name        = $name;
            $this->Tournament->description = strip_tags((string)($request['Description'] ?? ''), "<p><br><ul><li><b><i>");
            $this->Tournament->url         = $url;
            $this->Tournament->date_time   = $request['When'];
            $this->txSave($this->Tournament);
            return Success($this->Tournament->tournament_id);
        });
        if ((int)($out['Status'] ?? 1) === 0) {
            $this->bustTournamentReportCache();
        }
        return $out;
    }

    /** Length of ork_tournament.name (longer names are cut on save). */
    private const NAME_LENGTH = 50;

    private const URL_INVALID = 'The link must start with http:// or https://, or be left empty.';

    private const EVENT_LINK_DENIED = 'Linking a tournament to an event, or unlinking it, needs edit rights on that event.';

    /** True for an empty link or an http(s) address. */
    private static function isWebUrl(string $url): bool
    {
        return $url === '' || preg_match('~^https?://[^\s/?#]+~i', $url) === 1;
    }

    /** The event an event occurrence belongs to, or 0 when the occurrence does not exist. */
    private function eventIdForDetail(int $ecd_id): int
    {
        $r = $this->q("SELECT event_id FROM " . DB_PREFIX . "event_calendardetail WHERE event_calendardetail_id = $ecd_id LIMIT 1");
        return ($r && $r->next()) ? (int)$r->event_id : 0;
    }

    /**
     * Whether the player may link a tournament filed under $park_id to an event occurrence,
     * or unlink it: edit rights on the event, or on the park hosting that occurrence when the
     * tournament is that park's own (the event page offers Add Tournament to that park).
     */
    private function can_link_event(int $mundane_id, int $ecd_id, int $park_id): bool
    {
        $auth = Ork3::$Lib->authorization;
        $r = $this->q("SELECT event_id, at_park_id FROM " . DB_PREFIX . "event_calendardetail WHERE event_calendardetail_id = $ecd_id LIMIT 1");
        if (!$r || !$r->next()) {
            return false;
        }
        $event_id = (int)$r->event_id;
        $at_park  = (int)$r->at_park_id;
        return $auth->HasAuthority($mundane_id, AUTH_EVENT, $event_id, AUTH_EDIT)
            || ($at_park > 0 && $at_park === $park_id && $auth->HasAuthority($mundane_id, AUTH_PARK, $at_park, AUTH_EDIT));
    }

    /**
     * Whether the token holder may create a tournament under this kingdom/park, linked to
     * EventCalendarDetailId when one is given.
     * Success detail is a bool; the rule is the one CreateTournament enforces.
     */
    public function CanCreateTournament($request)
    {
        $mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? '');
        if (!valid_id($mundane_id)) {
            return Success(false);
        }
        $kingdom_id = (int)($request['KingdomId'] ?? 0);
        $park_id    = (int)($request['ParkId'] ?? 0);
        $ecd_id     = (int)($request['EventCalendarDetailId'] ?? 0);

        return Success($this->authorize_create($mundane_id, $kingdom_id, $park_id) === null
            && (!valid_id($ecd_id) || $this->can_link_event((int)$mundane_id, $ecd_id, $park_id)));
    }

    /**
     * Shared create gate. Derives $kingdom_id from the park (in place), then checks
     * authority. Returns null when allowed, else the error response.
     */
    private function authorize_create($mundane_id, int &$kingdom_id, int $park_id)
    {
        // A park attached alongside a kingdom must belong to that kingdom, so authority
        // over one scope can't be used to file the tournament under a foreign one.
        // Park-scoped tournaments always store the park's own kingdom (derived), so every
        // create path files the same park tournament in the same shape.
        if (valid_id($park_id)) {
            $park = new yapo($this->db, DB_PREFIX . 'park');
            $park->park_id = $park_id;
            if (!$park->find() || (valid_id($kingdom_id) && (int)$park->kingdom_id !== $kingdom_id)) {
                return InvalidParameter();
            }
            $kingdom_id = (int)$park->kingdom_id;
        }

        // Grant when the kingdom OR the park authorizes. Event authority is deliberately not
        // a create path: personal events need no authority to make, so it would let any
        // logged-in user create tournaments. (check_auth still honors it for management.)
        if (!$this->has_scope_edit($mundane_id, $kingdom_id, $park_id, 0)) {
            return NoAuthorization();
        }

        return null;
    }


    /**
     * Edits a tournament's details. A field left out of the request keeps its stored value.
     * Seen (optional): the values the editor loaded (Name, Description, Url, When, ParkId,
     * KingdomId, EventCalendarDetailId). If a stored one differs, nothing is saved and the
     * refusal is Stale, naming the fields another person changed.
     * Request: Token, TournamentId, [fields], [Seen], [ActionId].
     */
    public function UpdateTournament($request)
    {
        if (!$this->check_auth($request)) {
            return NoAuthorization();
        }
        $tournament_id = (int)$this->Tournament->tournament_id;
        $seq = 0;
        $out = $this->tnTransaction($tournament_id, function () use ($tournament_id, $request, &$seq) {
            return $this->updateTournamentLocked($tournament_id, $request, $seq);
        });
        if ((int)($out['Status'] ?? 1) === 0) {
            $this->bustTournamentReportCache();
            $this->tnPublishSeq($tournament_id, $seq);
        }
        return $out;
    }

    /** The details the edit form loads and sends back as Seen, in the formats it shows. */
    private function tournamentDetails(): array
    {
        $day = substr((string)$this->Tournament->date_time, 0, 10);
        return [
            'Name'                  => (string)$this->Tournament->name,
            'Description'           => trim((string)$this->Tournament->description),
            'Url'                   => trim((string)$this->Tournament->url),
            'When'                  => $day === '0000-00-00' ? '' : $day,
            'ParkId'                => (int)$this->Tournament->park_id,
            'KingdomId'             => (int)$this->Tournament->kingdom_id,
            'EventCalendarDetailId' => (int)$this->Tournament->event_calendardetail_id,
        ];
    }

    /**
     * The stored details for the edit form. Managers only.
     * Detail: Name, Description, Url, When (Y-m-d or ''), ParkId, ParkName, KingdomId,
     * EventCalendarDetailId, EventLabel.
     */
    public function GetTournamentDetails($request)
    {
        if (!$this->check_auth($request)) {
            return NoAuthorization();
        }
        $d    = $this->tournamentDetails();
        $park = $this->q("SELECT name FROM " . DB_PREFIX . "park WHERE park_id = " . $d['ParkId']);
        $d['ParkName']   = ($park && $park->next()) ? (string)$park->name : '';
        $d['EventLabel'] = (string)$this->GetTournamentEventLabel((int)$request['TournamentId'])['Detail'];
        return Success($d);
    }

    /** Names of the details that no longer match what the editor loaded (Seen). */
    private function detailsChangedSince(array $seen): array
    {
        $labels = ['Name' => 'name', 'Description' => 'description', 'Url' => 'link', 'When' => 'date',
                   'ParkId' => 'park', 'KingdomId' => 'kingdom', 'EventCalendarDetailId' => 'event'];
        $flat   = fn ($v) => trim(str_replace(["\r\n", "\r"], "\n", (string)$v));
        $out    = [];
        foreach ($this->tournamentDetails() as $field => $stored) {
            if (!isset($seen[$field]) || !is_scalar($seen[$field])) {
                continue;
            }
            $was  = $field === 'When' ? substr((string)$seen[$field], 0, 10) : $seen[$field];
            $same = is_int($stored) ? (int)$was === $stored : $flat($was) === $flat($stored);
            if (!$same) {
                $out[] = $labels[$field];
            }
        }
        return $out;
    }

    /** UpdateTournament's checks and save, inside its transaction. */
    private function updateTournamentLocked(int $tournament_id, array $request, int &$seq): array
    {
        // Read again under the tournament lock: another edit may have been saved meanwhile.
        $this->Tournament->clear();
        $this->Tournament->tournament_id = $tournament_id;
        if (!$this->Tournament->find()) {
            return InvalidParameter('Tournament not found');
        }
        $newer = $this->detailsChangedSince(is_array($request['Seen'] ?? null) ? $request['Seen'] : []);
        if ($newer) {
            $last = array_pop($newer);
            return $this->staleMatch('Someone else changed the ' . ($newer ? implode(', ', $newer) . ' and ' : '') . $last
                . ' while you were editing. Nothing was saved. Reload the current details, then make your change again.');
        }

        // check_auth only authorized the CURRENT scope. Capture the stored scope before overwriting so that any
        // change of park/kingdom/event requires authority over the DESTINATION too.
        $mundane_id  = Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? '');
        $cur_park    = (int)$this->Tournament->park_id;
        $cur_kingdom = (int)$this->Tournament->kingdom_id;
        $cur_ecd     = (int)$this->Tournament->event_calendardetail_id;

        // Capture pre-mutation scalar values so the audit event can summarize what changed.
        $old_name = (string)$this->Tournament->name;
        $old_desc = (string)$this->Tournament->description;
        $old_url  = (string)$this->Tournament->url;
        $old_when = (string)$this->Tournament->date_time;

        $new_park    = (int)($request['ParkId'] ?? $cur_park);
        $new_kingdom = (int)($request['KingdomId'] ?? $cur_kingdom);
        $new_ecd     = (int)($request['EventCalendarDetailId'] ?? $cur_ecd);

        // Park-scoped tournaments store the park's own kingdom (derived, as CreateTournament
        // does). Legacy rows may still hold kingdom_id=0 for a park tournament, so compare
        // against the stored park's kingdom when deciding whether the kingdom really moves.
        $eff_cur_kingdom = $cur_kingdom;
        if (valid_id($new_park)) {
            $park = new yapo($this->db, DB_PREFIX . 'park');
            $park->park_id = $new_park;
            if (!$park->find()) {
                return InvalidParameter('Park not found');
            }
            $new_kingdom = (int)$park->kingdom_id;
            if (!valid_id($cur_kingdom) && valid_id($cur_park)) {
                if ($cur_park === $new_park) {
                    $eff_cur_kingdom = $new_kingdom;
                } else {
                    $cpark = new yapo($this->db, DB_PREFIX . 'park');
                    $cpark->park_id = $cur_park;
                    if ($cpark->find()) {
                        $eff_cur_kingdom = (int)$cpark->kingdom_id;
                    }
                }
            }
        }

        // Changing or clearing a kingdom/park requires authority over BOTH the scope being
        // left (so a holder of another scope can't strip its owners out) and the destination.
        // A kingdom derived from the (new or unchanged) park that matches the effective
        // current kingdom is not a move: the park checks below govern that edit.
        if ($new_kingdom !== $eff_cur_kingdom) {
            foreach ([$eff_cur_kingdom, $new_kingdom] as $k) {
                if (valid_id($k) && !Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_KINGDOM, $k, AUTH_EDIT)) {
                    return NoAuthorization();
                }
            }
        } elseif (valid_id($cur_park) && !valid_id($new_park) && valid_id($new_kingdom)
            && !Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_KINGDOM, $new_kingdom, AUTH_EDIT)) {
            // Dropping the park re-files the tournament under its (derived) kingdom alone,
            // which still takes kingdom authority, as it did when park rows stored kingdom 0.
            return NoAuthorization();
        }
        if ($new_park !== $cur_park) {
            foreach ([$cur_park, $new_park] as $p) {
                if (valid_id($p) && !Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_PARK, $p, AUTH_EDIT)) {
                    return NoAuthorization();
                }
            }
        }

        $name = trim(strip_tags((string)($request['Name'] ?? $old_name)));
        if ($name === '') {
            return InvalidParameter('Tournament name is required.');
        }
        $url = trim((string)($request['Url'] ?? $old_url));
        if ($url !== trim($old_url) && !self::isWebUrl($url)) {
            return InvalidParameter(self::URL_INVALID);
        }
        // A bare Y-m-d (the edit modal's date-only picker) keeps the stored time of day
        // instead of silently resetting it to midnight.
        $when = (string)($request['When'] ?? $old_when);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $when)) {
            $when .= ' ' . (preg_match('/\d{2}:\d{2}:\d{2}$/', $old_when, $tm) ? $tm[0] : '00:00:00');
        }

        $this->Tournament->name        = $name;
        $this->Tournament->description = strip_tags((string)($request['Description'] ?? $old_desc), '<p><br><ul><li><b><i>');
        $this->Tournament->url         = $url;
        $this->Tournament->date_time   = $when;
        $this->Tournament->park_id     = $new_park;
        $this->Tournament->kingdom_id  = $new_kingdom;

        if ($new_ecd !== $cur_ecd) {
            // Moving to, from or between events takes rights over both events. An event that
            // no longer exists has nobody to ask, so it can always be left.
            $new_event = valid_id($new_ecd) ? $this->eventIdForDetail($new_ecd) : 0;
            if (valid_id($new_ecd) && $new_event === 0) {
                return InvalidParameter('Event not found');
            }
            $links = [[$new_ecd, $new_park]];
            if (valid_id($cur_ecd) && $this->eventIdForDetail($cur_ecd) > 0) {
                $links[] = [$cur_ecd, $cur_park];
            }
            foreach ($links as [$ecd, $park_id]) {
                if (valid_id($ecd) && !$this->can_link_event((int)$mundane_id, $ecd, $park_id)) {
                    return NoAuthorization(self::EVENT_LINK_DENIED);
                }
            }
            $this->Tournament->event_calendardetail_id = $new_ecd;
            $this->Tournament->event_id = $new_event;
        }

        // Summarize which fields actually changed for the change-log payload.
        $changed = [];
        if ($old_name !== (string)$this->Tournament->name) {
            $changed[] = 'name';
        }
        if ($old_desc !== (string)$this->Tournament->description) {
            $changed[] = 'description';
        }
        if ($old_url  !== (string)$this->Tournament->url) {
            $changed[] = 'url';
        }
        if ($old_when !== (string)$this->Tournament->date_time) {
            $changed[] = 'when';
        }
        if ($cur_park    !== $new_park) {
            $changed[] = 'park';
        }
        if ($cur_kingdom !== $new_kingdom) {
            $changed[] = 'kingdom';
        }
        if ($cur_ecd     !== $new_ecd) {
            $changed[] = 'event';
        }

        $this->txSave($this->Tournament);
        $seq = $this->tnEmitEvent($tournament_id, 0, 'tournament_updated', [
            'tournament_id' => $tournament_id,
            'changed'       => $changed,
        ], (int)$mundane_id, $this->requestActionId($request));
        return Success($tournament_id);
    }

    /**
     * Builds a WHERE clause fragment filtering by TournamentId and/or BracketId.
     * @param string $alias Table alias prefix (e.g. 'p' → p.tournament_id)
     */
    private function buildFilterWhere(array $request, string $alias): string
    {
        $w = '';
        if (valid_id($request['TournamentId'] ?? 0)) {
            $w .= " AND {$alias}.tournament_id = " . (int)$request['TournamentId'];
        }
        if (valid_id($request['BracketId']    ?? 0)) {
            $w .= " AND {$alias}.bracket_id = " . (int)$request['BracketId'];
        } elseif (valid_id($request['TournamentId'] ?? 0)) {
            // Exclude tournament-level registration rows (bracket_id IS NULL) from
            // participant/match queries. Use GetRegistrants() for the roster of
            // registered-but-unassigned participants.
            $w .= " AND {$alias}.bracket_id IS NOT NULL";
        }
        return $w;
    }

    /**
     * Returns [winner_id, loser_id] from a match result string.
     * For ties, both are 0.
     */
    private function resolveWinnerLoser(string $result, int $p1_id, int $p2_id): array
    {
        // Participant 1 wins.
        if ($result === '1-wins' || $result === '2-forfeits' || $result === '2-is-disqualified') {
            return [$p1_id, $p2_id];
        }
        // Participant 2 wins. Legacy 'forfeit'/'disqualified' (no side) mean participant 1
        // forfeited / was disqualified, so participant 2 takes the win.
        if ($result === '2-wins' || $result === 'forfeit' || $result === 'disqualified'
            || $result === '1-forfeits' || $result === '1-is-disqualified') {
            return [$p2_id, $p1_id];
        }
        return [0, 0]; // tie or unknown
    }

    public function CheckAuth($request)
    {
        return $this->check_auth($request) ? Success(null) : NoAuthorization();
    }

    /**
     * The caller's own (token-resolved) permissions on a tournament, from the same rules
     * the mutators enforce. No manage gate: an anonymous or unrelated viewer gets all false.
     * Detail: CanManage, Role ('organizer'|'bracket_runner'|null), CanRecordResult, CanRecommend.
     */
    public function GetViewerAccess($request)
    {
        $mundane_id    = Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? '');
        $tournament_id = (int)($request['TournamentId'] ?? 0);
        $canManage     = false;
        $canDelete     = false;
        $role          = null;
        if (valid_id($mundane_id) && valid_id($tournament_id)) {
            $canManage = $this->check_auth([
                'Token'        => $request['Token'],
                'TournamentId' => $tournament_id,
            ]);
            // Deleting needs the same authority DeleteTournament checks: kingdom, park or
            // event edit rights. An organizer reeve manages the tournament but cannot delete it.
            if ($canManage) {
                $this->db->Clear();
                $this->Tournament->clear();
                $this->Tournament->tournament_id = $tournament_id;
                $canDelete = $this->Tournament->find()
                    && $this->has_scope_edit($mundane_id, $this->Tournament->kingdom_id, $this->Tournament->park_id, $this->Tournament->event_id);
            }
            // The auth ORM shares the DB connection; clear it around the role lookup.
            $this->db->Clear();
            $role = $this->get_reeve_role($mundane_id, $tournament_id);
            $this->db->Clear();
        }
        // Mirrors can_run_brackets(): managers plus bracket runners.
        $canRunBrackets = $canManage || $role === 'bracket_runner';
        return Success([
            'CanManage'       => $canManage,
            'CanDelete'       => (bool)$canDelete,
            'Role'            => $role,
            'CanRecordResult' => $canRunBrackets,
            'CanRecommend'    => $canRunBrackets,
        ]);
    }

    private function check_auth(array $request)
    {
        $Token        = $request['Token'] ?? '';
        $TournamentId = $request['TournamentId'] ?? null;
        $mundane_id = Ork3::$Lib->authorization->IsAuthorized($Token);
        if (!valid_id($mundane_id)) {
            return false;
        }

        $this->Tournament->clear();
        $this->Tournament->tournament_id = $TournamentId;
        if (!$this->Tournament->find()) {
            return false;
        }

        if ($this->has_scope_edit($mundane_id, $this->Tournament->kingdom_id, $this->Tournament->park_id, $this->Tournament->event_id)) {
            return true;
        }

        // Organizer reeves get full manage rights, scoped to this tournament only.
        return $this->get_reeve_role($mundane_id, (int)$this->Tournament->tournament_id) === 'organizer';
    }

    /**
     * True when the mundane holds AUTH_EDIT over ANY of the given scopes
     * (kingdom OR park OR event). Invalid ids are skipped. Event authority (which
     * includes a personal event's owner) only counts when every kingdom/park the
     * tournament is filed under is the event's own, so attaching an event never
     * hands its holder a kingdom's or park's tournament.
     */
    private function has_scope_edit($mundane_id, $kingdom_id, $park_id, $event_id)
    {
        $auth       = Ork3::$Lib->authorization;
        $kingdom_id = (int)$kingdom_id;
        $park_id    = (int)$park_id;
        $event_id   = (int)$event_id;
        if (valid_id($kingdom_id) && $auth->HasAuthority($mundane_id, AUTH_KINGDOM, $kingdom_id, AUTH_EDIT)) {
            return true;
        }
        if (valid_id($park_id) && $auth->HasAuthority($mundane_id, AUTH_PARK, $park_id, AUTH_EDIT)) {
            return true;
        }
        if (!valid_id($event_id)) {
            return false;
        }
        if (valid_id($kingdom_id) || valid_id($park_id)) {
            $event = new yapo($this->db, DB_PREFIX . 'event');
            $event->event_id = $event_id;
            if (!$event->find()
                || (valid_id($kingdom_id) && (int)$event->kingdom_id !== $kingdom_id)
                || (valid_id($park_id) && (int)$event->park_id !== $park_id)) {
                return false;
            }
        }
        return $auth->HasAuthority($mundane_id, AUTH_EVENT, $event_id, AUTH_EDIT);
    }

    /**
     * Confirms a bracket belongs to the (already-authed) tournament. Guards bracket-id-only
     * mutators against cross-tournament IDOR, since check_auth only authorizes the request
     * TournamentId — not the tournament the bracket row actually belongs to.
     */
    private function bracketBelongsTo(int $bid, int $tid): bool
    {
        if ($bid <= 0 || $tid <= 0) {
            return false;
        }
        $r = $this->q("SELECT tournament_id FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bid LIMIT 1");
        return $r && $r->next() && (int)$r->tournament_id === $tid;
    }

    /**
     * Returns the reeve role ('organizer' | 'bracket_runner') the given mundane holds
     * for the given tournament, or null if they are not a reeve.
     */
    private function get_reeve_role($mundane_id, $tournament_id)
    {
        $mundane_id    = (int)$mundane_id;
        $tournament_id = (int)$tournament_id;
        if ($mundane_id <= 0 || $tournament_id <= 0) {
            return null;
        }

        $r = $this->q(
            "SELECT role FROM " . DB_PREFIX . "tournament_reeve WHERE tournament_id = :tid AND mundane_id = :mid LIMIT 1",
            [':tid' => $tournament_id, ':mid' => $mundane_id]
        );
        if ($r && $r->size() > 0 && $r->next()) {
            return $r->role;
        }
        return null;
    }

    /**
     * Result-entry auth gate. True when check_auth() passes (edit auth OR organizer
     * reeve) OR the resolved mundane is a 'bracket_runner' reeve for this tournament.
     * Used by PostMatchResult / ResetMatch / RecordIronmanWin / SavePointScore / AddPointsRound only —
     * bracket runners may record results (including appending an empty points round, which is
     * non-destructive live scoring) but cannot edit brackets, participants, or reeves.
     */
    private function can_run_brackets(array $request)
    {
        if ($this->check_auth($request)) {
            return true;
        }

        $mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? '');
        if (!valid_id($mundane_id)) {
            return false;
        }

        // Resolve the tournament id: prefer the request, else derive from the match.
        $tournament_id = (int)($request['TournamentId'] ?? 0);
        if (!valid_id($tournament_id) && valid_id($request['MatchId'] ?? 0)) {
            $mid = (int)$request['MatchId'];
            $mr  = $this->q("SELECT tournament_id FROM " . DB_PREFIX . "match WHERE match_id = $mid LIMIT 1");
            if ($mr && $mr->size() > 0 && $mr->next()) {
                $tournament_id = (int)$mr->tournament_id;
            }
        }
        if (!valid_id($tournament_id)) {
            return false;
        }

        return $this->get_reeve_role($mundane_id, $tournament_id) === 'bracket_runner';
    }


    private function bustTournamentReportCache()
    {
        // Report::TournamentReport folds this generation into every cache key, so rotating it
        // invalidates every request shape at once (legacy Tournament/create list, Event page,
        // Kingdom/Principality/Park profiles, single-tournament profile) regardless of which
        // kingdom/park/event the tournament belongs to — no key shapes to keep in sync.
        Ork3::$Lib->ghettocache->counterSet('tournaments.gen', uniqid(), 2592000);
    }

    public function AddBracket($request)
    {
        if (!$this->check_auth($request)) {
            return NoAuthorization();
        }

        if (valid_id($request['CopyOfId'])) {
            $copy_id       = (int)$request['CopyOfId'];
            $tournament_id = (int)($request['TournamentId'] ?? 0);
            if (!valid_id($tournament_id)) {
                return InvalidParameter('TournamentId required');
            }
            $src = $this->q("SELECT bracket_id FROM " . DB_PREFIX . "bracket WHERE bracket_id = $copy_id AND tournament_id = $tournament_id");
            if (!$src || !$src->next()) {
                return InvalidParameter('Source bracket not found in this tournament');
            }
            // The bracket, its entrants, their player links, team records (with their
            // tournament team numbers) and rosters are copied in one checked transaction:
            // a failure leaves no half-copied bracket behind.
            $bracket_id = 0;
            $out = $this->tnTransaction($tournament_id, function () use ($copy_id, $tournament_id, $request, &$bracket_id) {
                // Suffix the note with ', copy' (the UI already wraps notes in parens) so the copy is distinguishable from its source;
                // LEFT(…, 249) keeps the suffix inside style_note's varchar(255); an existing copy isn't re-suffixed.
                $sql = "INSERT INTO " . DB_PREFIX . "bracket (tournament_id, style, style_note, method, rings, participants, seeding, duration_minutes, best_of, first_round_mode, point_rounds, point_mode, point_scale)
							SELECT tournament_id, style, CASE WHEN TRIM(style_note) = '' THEN 'copy' WHEN TRIM(style_note) = 'copy' OR TRIM(style_note) LIKE '%, copy' THEN TRIM(style_note) ELSE CONCAT(LEFT(TRIM(style_note), 249), ', copy') END, method, rings, participants, seeding, duration_minutes, best_of, first_round_mode, point_rounds, point_mode, point_scale
							FROM " . DB_PREFIX . "bracket WHERE bracket_id = $copy_id AND tournament_id = $tournament_id";
                $this->q($sql);
                $bracket_id = (int)$this->db->GetLastInsertId();
                if (!valid_id($bracket_id)) {
                    return ProcessingError(null, self::TN_NOT_SAVED);
                }

                // Fetch old participant IDs in order (before copy)
                $old_pids = [];
                $opr = $this->q("SELECT participant_id FROM " . DB_PREFIX . "participant WHERE bracket_id = $copy_id ORDER BY participant_id ASC");
                if ($opr) {
                    while ($opr->next()) {
                        $old_pids[] = (int)$opr->participant_id;
                    }
                }

                // Legend status: the copy is new participation, so entrants carrying a Legend
                // stay behind (refusing would make such a bracket impossible to copy).
                $legends  = $this->participantsWithLegend($old_pids);
                $old_pids = array_values(array_filter($old_pids, fn ($p) => !isset($legends[$p])));

                if ($old_pids) {
                    $sql = "INSERT INTO " . DB_PREFIX . "participant (tournament_id, bracket_id, alias, unit_id, park_id, kingdom_id, participant_number, seed, warrior_level, griffon_level)
								SELECT tournament_id, $bracket_id, alias, unit_id, park_id, kingdom_id, participant_number, seed, warrior_level, griffon_level
								FROM " . DB_PREFIX . "participant WHERE participant_id IN (" . implode(',', $old_pids) . ") ORDER BY participant_id ASC";
                    $this->q($sql);
                    // Someone out of the whole tournament (their registration says so) is out of
                    // the copy too. Leaving one bracket is that bracket's own matter.
                    $this->q("UPDATE " . DB_PREFIX . "participant p
							JOIN " . DB_PREFIX . "participant reg ON reg.tournament_id = p.tournament_id
								AND reg.participant_number = p.participant_number AND reg.bracket_id IS NULL
							SET p.status = reg.status
							WHERE p.bracket_id = $bracket_id AND p.participant_number > 0 AND reg.status IN ('withdrawn', 'disqualified')");
                }

                // Fetch new participant IDs in order (same insertion order as old)
                $new_pids = [];
                $npr = $this->q("SELECT participant_id FROM " . DB_PREFIX . "participant WHERE bracket_id = $bracket_id ORDER BY participant_id ASC");
                if ($npr) {
                    while ($npr->next()) {
                        $new_pids[] = (int)$npr->participant_id;
                    }
                }
                if (count($new_pids) !== count($old_pids)) {
                    return ProcessingError(null, self::TN_NOT_SAVED);
                }

                // Build explicit old→new participant_id mapping (safe for duplicate aliases)
                $pid_map = [];
                for ($i = 0; $i < count($old_pids) && $i < count($new_pids); $i++) {
                    $pid_map[$old_pids[$i]] = $new_pids[$i];
                }

                // Copy participant_mundane links using explicit mapping
                foreach ($pid_map as $old_pid => $new_pid) {
                    $this->q("INSERT INTO " . DB_PREFIX . "participant_mundane (participant_id, mundane_id, tournament_id, bracket_id)
						SELECT $new_pid, mundane_id, tournament_id, $bracket_id
						FROM " . DB_PREFIX . "participant_mundane WHERE participant_id = $old_pid");
                }

                // Copy team records using explicit mapping. team_number is the team's
                // tournament-wide number and is unique per bracket: without it every copied
                // team collided on 0 and only the first kept its record and roster.
                foreach ($pid_map as $old_pid => $new_pid) {
                    $this->q("INSERT INTO " . DB_PREFIX . "participant_teams (tournament_id, bracket_id, participant_id, name, team_number)
						SELECT tournament_id, $bracket_id, $new_pid, name, team_number
						FROM " . DB_PREFIX . "participant_teams WHERE participant_id = $old_pid AND bracket_id = $copy_id");
                }

                // Copy team members: map old team_ids to new team_ids via participant_id
                // (positional zipping is fragile; join on the mapped participant_id instead).
                $old_teams = $this->q("SELECT team_id, participant_id FROM " . DB_PREFIX . "participant_teams WHERE bracket_id = $copy_id ORDER BY team_id");
                $oldTeamByPid = [];
                while ($old_teams && $old_teams->next()) {
                    $oldTeamByPid[(int)$old_teams->participant_id] = (int)$old_teams->team_id;
                }
                $new_teams = $this->q("SELECT team_id, participant_id FROM " . DB_PREFIX . "participant_teams WHERE bracket_id = $bracket_id ORDER BY team_id");
                $newTeamByPid = [];
                while ($new_teams && $new_teams->next()) {
                    $newTeamByPid[(int)$new_teams->participant_id] = (int)$new_teams->team_id;
                }
                $team_map = [];
                foreach ($oldTeamByPid as $old_participant_id => $old_team_id) {
                    $mapped_pid = $pid_map[$old_participant_id] ?? 0;
                    if (!$mapped_pid) {
                        continue; // a Legend's team stays behind
                    }
                    if (!isset($newTeamByPid[$mapped_pid])) {
                        return ProcessingError(null, self::TN_NOT_SAVED);
                    }
                    $team_map[$old_team_id] = $newTeamByPid[$mapped_pid];
                }
                foreach ($team_map as $old_tid => $new_tid) {
                    $this->q("INSERT INTO " . DB_PREFIX . "participant_team_members (team_id, mundane_id, tournament_id)
						SELECT $new_tid, mundane_id, tournament_id
						FROM " . DB_PREFIX . "participant_team_members WHERE team_id = $old_tid");
                }
                $this->tnSetupEvent($tournament_id, $bracket_id, 'bracket_added', ['bracket_id' => $bracket_id, 'copy_of' => $copy_id], $request);
                return Success($bracket_id);
            });
            if ((int)($out['Status'] ?? 1) !== 0) {
                return $out;
            }

            $this->bustTournamentReportCache();
            return Success($bracket_id);
        } else {
            $bad = self::invalid_bracket_enum($request, true);
            if ($bad !== null) {
                return InvalidParameter(null, "Invalid $bad.");
            }
            // Gate: Ironman brackets do not support team participants.
            if (($request['Method'] ?? '') === 'ironman' && ($request['Participants'] ?? '') === 'team') {
                return InvalidParameter(null, 'Team mode is not supported for Ironman brackets.');
            }
            if (($request['Method'] ?? '') === 'ironman' && (int)($request['Rings'] ?? 1) > self::IRONMAN_MAX_RINGS) {
                return InvalidParameter(null, 'An ironman can run at most ' . self::IRONMAN_MAX_RINGS . ' rings at once.');
            }
            if (($request['Method'] ?? '') === 'points') {
                $err = $this->validate_points_config($request, true);
                if ($err !== null) {
                    return InvalidParameter(null, $err);
                }
            }
            $new_bid = 0;
            $out = $this->tnTransaction((int)$request['TournamentId'], function () use ($request, &$new_bid) {
                $this->Bracket->clear();
                $this->Bracket->tournament_id = $request['TournamentId'];
                $this->Bracket->style         = $request['Style'];
                $this->Bracket->style_note    = $request['StyleNote'];
                $this->Bracket->method        = $request['Method'];
                $this->Bracket->rings         = (int)$request['Rings'];
                $this->Bracket->participants  = $request['Participants'];
                $this->Bracket->seeding          = $request['Seeding'];
                $this->Bracket->duration_minutes = max(0, (int)($request['DurationMinutes'] ?? 0));
                $this->Bracket->best_of          = self::normalize_best_of($request['BestOf'] ?? 1);
                if (($request['Method'] ?? '') === 'points') {
                    $this->Bracket->point_rounds = (int)$request['PointRounds'];
                    $this->Bracket->point_mode   = $request['PointMode'];
                    $this->Bracket->point_scale  = ($request['PointMode'] === 'fixed')
                        ? $this->normalize_point_scale($request['PointScale'] ?? '')
                        : null;
                }
                $this->txSave($this->Bracket);
                $new_bid = (int)$this->Bracket->bracket_id;
                $this->tnSetupEvent((int)$request['TournamentId'], $new_bid, 'bracket_added', ['bracket_id' => $new_bid], $request);
                return Success($new_bid);
            });
            if ((int)($out['Status'] ?? 1) === 0) {
                $this->bustTournamentReportCache();
            }
            return $out;
        }
    }

    /** Seconds after the clock runs out in which a fight that ended at the bell can still be entered. */
    private const IRONMAN_TIME_UP_GRACE = 10;

    /** Most rings an ironman runs at once (the Run view draws at most this many). */
    public const IRONMAN_MAX_RINGS = 8;

    /** Allowed values for the ork_bracket ENUM columns (non-strict sql_mode stores '' otherwise). */
    private const BRACKET_ENUMS = [
        'Style'        => ['Single Sword', 'Florentine', 'Sword and Shield', 'Great Weapon', 'Missile',
                           'Other', 'Jugging', 'Battlegame', 'Quest', 'Open Weapons'],
        'Method'       => ['single', 'double', 'swiss', 'round-robin', 'ironman', 'points'],
        'Participants' => ['individual', 'team'],
        'Seeding'      => ['manual', 'glicko2', 'random', 'glicko2-manual', 'random-manual', 'warrior'],
    ];

    /**
     * Returns the first ENUM field in $request whose value is not allowed, or null.
     * With $require, missing fields are invalid too; otherwise only present ones are checked.
     */
    private static function invalid_bracket_enum(array $request, bool $require)
    {
        foreach (self::BRACKET_ENUMS as $field => $allowed) {
            if (!$require && !isset($request[$field])) {
                continue;
            }
            if (!in_array($request[$field] ?? null, $allowed, true)) {
                return $field;
            }
        }
        return null;
    }

    /** Clamp best_of to a valid odd value in {1,3,5,7,9}. */
    private static function normalize_best_of($v)
    {
        $n = (int)$v;
        $allowed = [1, 3, 5, 7, 9];
        return in_array($n, $allowed, true) ? $n : 1;
    }

    /**
     * Validate Points-bracket config. Returns null on success, an error string on failure.
     * @param array $r Request payload (PointRounds, PointMode, PointScale).
     * @param bool $allowScaleAndMode If false, callers (mid-run edits with scoring already
     *                                started) skip mode/scale validation since those fields
     *                                are locked.
     */
    private function validate_points_config($r, $allowScaleAndMode = true)
    {
        $rounds = (int)($r['PointRounds'] ?? 0);
        if ($rounds < 1 || $rounds > 32) {
            return 'PointRounds must be 1-32.';
        }
        if ($allowScaleAndMode) {
            $mode = $r['PointMode'] ?? '';
            if ($mode !== 'fixed' && $mode !== 'open') {
                return 'PointMode must be fixed or open.';
            }
            if ($mode === 'fixed') {
                $raw = trim((string)($r['PointScale'] ?? ''));
                if ($raw === '') {
                    return 'PointScale CSV required for fixed mode.';
                }
                $parts = array_map('trim', explode(',', $raw));
                if (count($parts) < 1 || count($parts) > 16) {
                    return 'PointScale must have 1-16 values.';
                }
                $seen = [];
                foreach ($parts as $p) {
                    if (!preg_match('/^\\d+(\\.\\d{1,2})?$/', $p)) {
                        return "PointScale value \"$p\" invalid (non-neg decimal, <=2 dp).";
                    }
                    $f = (float)$p;
                    if ($f < 0 || $f > 999.99) {
                        return "PointScale value \"$p\" out of range (0-999.99).";
                    }
                    $key = number_format($f, 2, '.', '');
                    if (isset($seen[$key])) {
                        return "PointScale has duplicate value \"$p\".";
                    }
                    $seen[$key] = true;
                }
            }
        }
        return null;
    }

    /**
     * Normalize a PointScale CSV for storage: comma-joined, trimmed, no spaces.
     */
    private function normalize_point_scale($raw)
    {
        $parts = array_map('trim', explode(',', (string)$raw));
        return implode(',', $parts);
    }

    public function UpdateBracket($request)
    {
        if (!$this->check_auth($request)) {
            return NoAuthorization();
        }

        $bracket_id = (int)($request['BracketId'] ?? 0);
        if (!valid_id($bracket_id)) {
            return InvalidParameter('BracketId required');
        }
        if (!$this->bracketBelongsTo($bracket_id, (int)$this->Tournament->tournament_id)) {
            return InvalidParameter('Bracket does not belong to tournament');
        }
        $bad = self::invalid_bracket_enum($request, false);
        if ($bad !== null) {
            return InvalidParameter(null, "Invalid $bad.");
        }

        $tournament_id = (int)$this->Tournament->tournament_id;
        $seq = 0;
        $out = $this->tnTransaction($tournament_id, function () use ($tournament_id, $bracket_id, $request, &$seq) {
            return $this->updateBracketLocked($tournament_id, $bracket_id, $request, $seq);
        });
        if ((int)($out['Status'] ?? 1) === 0) {
            $this->bustTournamentReportCache();
            $this->tnPublishSeq($tournament_id, $seq);
        }
        return $out;
    }

    /**
     * UpdateBracket's checks and save, inside its transaction: the bracket is read under the
     * lock, so a draw, a score or a finalize that landed meanwhile is seen and never undone.
     */
    private function updateBracketLocked(int $tournament_id, int $bracket_id, array $request, int &$seq): array
    {
        $this->q("SELECT bracket_id FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id FOR UPDATE");
        $this->Bracket->clear();
        $this->Bracket->bracket_id = $bracket_id;
        if (!$this->Bracket->find()) {
            return InvalidParameter('Bracket not found');
        }

        // Snapshot pre-mutation values so the audit event can summarize what changed.
        // Int keys are compared as ints; everything else as strings.
        $old = [
            'style'            => (string)$this->Bracket->style,
            'style_note'       => (string)$this->Bracket->style_note,
            'duration_minutes' => (int)$this->Bracket->duration_minutes,
            'best_of'          => (string)$this->Bracket->best_of,
            'first_round_mode' => (string)$this->Bracket->first_round_mode,
            'method'           => (string)$this->Bracket->method,
            'rings'            => (int)$this->Bracket->rings,
            'participants'     => (string)$this->Bracket->participants,
            'seeding'          => (string)$this->Bracket->seeding,
            'point_rounds'     => (int)($this->Bracket->point_rounds ?? 0),
            'point_mode'       => (string)$this->Bracket->point_mode,
            'point_scale'      => (string)$this->Bracket->point_scale,
        ];

        $is_setup = ($this->Bracket->status === 'setup' || $this->Bracket->status === '');

        // Past setup the draw fixes the format, entrants, seeding and (Swiss) rounds: a change
        // to them is refused with the way forward instead of being ignored with "updated".
        // A running ironman can still open or close rings (below).
        if (!$is_setup) {
            $curMethod = (string)$this->Bracket->method;
            $locked = [];
            if (isset($request['Method']) && (string)$request['Method'] !== $curMethod) {
                $locked[] = 'format';
            }
            if (isset($request['Participants']) && (string)$request['Participants'] !== (string)$this->Bracket->participants) {
                $locked[] = 'fighters or teams choice';
            }
            if (isset($request['Seeding']) && (string)$request['Seeding'] !== (string)$this->Bracket->seeding) {
                $locked[] = 'seeding';
            }
            if (isset($request['Rings']) && $curMethod !== 'ironman' && max(1, (int)$request['Rings']) !== max(1, (int)$this->Bracket->rings)) {
                $locked[] = ($curMethod === 'swiss') ? 'number of rounds' : 'matches at once';
            }
            if ($locked) {
                $rounds = in_array('number of rounds', $locked, true);
                $many = count($locked) > 1;
                $last = array_pop($locked);
                $what = $locked ? implode(', ', $locked) . ' and ' . $last : $last;
                return InvalidParameter(null, 'The draw is made, so the ' . $what . ' ' . ($many ? 'are' : 'is') . ' locked. To use other settings, '
                    . 'copy the bracket (Copy bracket in its More menu, Duplicate bracket on a phone: a new bracket in setup with the same fighters, no results), change the copy, then delete this one.'
                    . ($rounds ? ' To stop a Swiss early, use End after this round in the bracket\'s More menu.' : ''));
            }
        }

        // Style/StyleNote/DurationMinutes/BestOf are cosmetic — always editable
        if (isset($request['Style'])) {
            $this->Bracket->style            = $request['Style'];
        }
        if (isset($request['StyleNote'])) {
            $this->Bracket->style_note       = $request['StyleNote'];
        }
        if (isset($request['DurationMinutes'])) {
            $this->Bracket->duration_minutes = max(0, (int)$request['DurationMinutes']);
        }
        if (isset($request['BestOf'])) {
            $this->Bracket->best_of          = self::normalize_best_of($request['BestOf']);
        }
        if (isset($request['FirstRoundMode'])) {
            $this->Bracket->first_round_mode = (in_array($request['FirstRoundMode'], ['byes','play-in'], true) ? $request['FirstRoundMode'] : 'byes');
        }

        // Structural fields — only editable while bracket is still in setup
        if ($is_setup) {
            if (isset($request['Method'])) {
                $this->Bracket->method       = $request['Method'];
            }
            if (isset($request['Rings'])) {
                $this->Bracket->rings        = (int)$request['Rings'];
            }
            if (isset($request['Participants'])) {
                $this->Bracket->participants = $request['Participants'];
            }
            if (isset($request['Seeding'])) {
                $this->Bracket->seeding      = $request['Seeding'];
            }
            // Gate: Ironman brackets do not support team participants. Checked on the
            // resulting pair, so sending only one of the two fields cannot slip past.
            if ($this->Bracket->method === 'ironman' && $this->Bracket->participants === 'team') {
                return InvalidParameter(null, 'Team mode is not supported for Ironman brackets.');
            }
            if ($this->Bracket->method === 'ironman' && (int)$this->Bracket->rings > self::IRONMAN_MAX_RINGS) {
                return InvalidParameter(null, 'An ironman can run at most ' . self::IRONMAN_MAX_RINGS . ' rings at once.');
            }
        } elseif ($this->Bracket->method === 'ironman' && isset($request['Rings']) && (int)$request['Rings'] !== (int)$this->Bracket->rings) {
            // A running ironman can open or close rings: fights record a ring number only.
            // A ring that already has fights stays (its holder would be stranded there).
            $newRings = (int)$request['Rings'];
            if (in_array((string)$this->Bracket->status, ['complete', 'finalized'], true)) {
                return InvalidParameter(null, 'This ironman is finished. Reopen it to change its rings.');
            }
            if ($newRings < 1 || $newRings > self::IRONMAN_MAX_RINGS) {
                return InvalidParameter(null, 'An ironman can run 1 to ' . self::IRONMAN_MAX_RINGS . ' rings at once.');
            }
            $hr = $this->q("SELECT MAX(ring_number) AS r FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND voided = 0");
            $highest = ($hr && $hr->next()) ? (int)$hr->r : 0;
            if ($newRings < $highest) {
                return InvalidParameter(null, 'Ring ' . $highest . ' already has fights, so it cannot be closed. Keep at least ' . $highest . ' rings.');
            }
            $this->Bracket->rings = $newRings;
        }

        // The bracket's resulting method, not the requested one: past setup a requested
        // Method is not saved, so it must not pull in points settings either.
        if ($this->Bracket->method === 'points') {
            // Determine if any cells are already scored — locks mode + scale.
            $hasScores = false;
            $r = $this->q("SELECT COUNT(*) AS n FROM " . DB_PREFIX . "point_score WHERE bracket_id = $bracket_id AND points IS NOT NULL");
            if ($r && $r->next()) {
                $hasScores = ((int)$r->n > 0);
            }

            // An edit that leaves Rounds out (e.g. a note change) keeps the current rounds.
            if (!isset($request['PointRounds']) || (int)$request['PointRounds'] <= 0) {
                $request['PointRounds'] = (int)($this->Bracket->point_rounds ?? 0);
            }
            if (trim((string)($request['PointMode'] ?? '')) === '' && (string)$this->Bracket->point_mode !== '') {
                $request['PointMode']  = (string)$this->Bracket->point_mode;
                $request['PointScale'] = (string)$this->Bracket->point_scale;
            }
            // Once scoring has started the mode and scale are locked: say so instead of
            // reporting success and ignoring the change.
            if ($hasScores) {
                $reqMode  = trim((string)($request['PointMode'] ?? ''));
                $reqScale = $this->normalize_point_scale($request['PointScale'] ?? '');
                $curMode  = (string)$this->Bracket->point_mode;
                if (($reqMode !== '' && $reqMode !== $curMode)
                    || ($reqMode === 'fixed' && $curMode === 'fixed' && trim((string)($request['PointScale'] ?? '')) !== '' && $reqScale !== (string)$this->Bracket->point_scale)) {
                    return InvalidParameter(null, 'Scoring has started, so the scoring mode and scale are locked. Clear every score to change them.');
                }
            }
            $err = $this->validate_points_config($request, !$hasScores);
            if ($err !== null) {
                return InvalidParameter(null, $err);
            }

            $newRounds = (int)$request['PointRounds'];
            $curRounds = (int)($this->Bracket->point_rounds ?? 0);
            if ($newRounds < $curRounds) {
                // Rounds can only go if nobody has a score in them.
                $sc = $this->q("SELECT MAX(round) AS r FROM " . DB_PREFIX . "point_score WHERE bracket_id = $bracket_id AND points IS NOT NULL AND round > $newRounds");
                $hi = ($sc && $sc->next()) ? (int)$sc->r : 0;
                if ($hi > 0) {
                    return InvalidParameter(null, 'Round ' . $hi . ' has scores, so it cannot be removed. Clear its scores first, or keep ' . $hi . ' rounds.');
                }
            }
            $this->Bracket->point_rounds = $newRounds;
            if (!$hasScores) {
                $this->Bracket->point_mode  = $request['PointMode'];
                $this->Bracket->point_scale = ($request['PointMode'] === 'fixed')
                    ? $this->normalize_point_scale($request['PointScale'] ?? '')
                    : '';
            }
        }

        // Summarize which fields actually changed for the change-log payload.
        $changed = [];
        foreach ($old as $k => $ov) {
            $nv = is_int($ov) ? (int)$this->Bracket->$k : (string)$this->Bracket->$k;
            if ($ov !== $nv) {
                $changed[] = $k;
            }
        }
        // A finished bracket's results are locked: scoring settings (rounds, mode, scale)
        // would rewrite its standings. The organizer reopens it first (ReopenBracket).
        if (in_array((string)$this->Bracket->status, ['complete', 'finalized'], true)
            && array_intersect($changed, ['point_rounds', 'point_mode', 'point_scale'])) {
            return InvalidParameter(null, 'This bracket is finalized, so its scoring is locked. Reopen the bracket to change rounds or scoring.');
        }

        $actor_id = (int)Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? '');
        if ($this->Bracket->method === 'points' && (int)$this->Bracket->point_rounds < $old['point_rounds']) {
            // The removed rounds hold no scores (checked above): drop their empty cells.
            $this->q("DELETE FROM " . DB_PREFIX . "point_score WHERE bracket_id = $bracket_id AND round > " . (int)$this->Bracket->point_rounds . " AND points IS NULL");
        }
        // A running ironman's clock follows an edited time limit (never an old run revived).
        if ($this->Bracket->method === 'ironman' && in_array('duration_minutes', $changed, true)
            && !in_array((string)$this->Bracket->status, ['complete', 'finalized'], true)) {
            $err = $this->ironmanClockForNewLimit($tournament_id, $bracket_id, $old['duration_minutes'], (int)$this->Bracket->duration_minutes, $actor_id);
            if ($err !== null) {
                return InvalidParameter(null, $err);
            }
        }
        $this->txSave($this->Bracket);
        $seq = $this->tnEmitEvent($tournament_id, $bracket_id, 'bracket_updated', [
            'bracket_id' => $bracket_id,
            'changed'    => $changed,
        ], $actor_id, $this->requestActionId($request));
        return Success($bracket_id);
    }

    public function GetBrackets($request)
    {
        if (!valid_id($request['TournamentId'])) {
            return InvalidParameter();
        }
        $tournament_id = (int)$request['TournamentId'];

        $sql = "SELECT * FROM " . DB_PREFIX . "bracket
				WHERE tournament_id = $tournament_id
				ORDER BY bracket_id";
        $r = $this->q($sql);
        $brackets = [];
        if ($r !== false && $r->size() > 0) {
            while ($r->next()) {
                $brackets[] = [
                    'BracketId'    => (int)$r->bracket_id,
                    'TournamentId' => (int)$r->tournament_id,
                    'Style'        => $r->style,
                    'StyleNote'    => $r->style_note,
                    'Method'       => $r->method,
                    'Rings'        => (int)$r->rings,
                    'Participants' => $r->participants,
                    'Seeding'      => $r->seeding,
                    'Status'          => $r->status,
                    'DurationMinutes' => (int)$r->duration_minutes,
                    'BestOf'          => (int)$r->best_of,
                    'TiebreakerDeclined' => (int)$r->tiebreaker_declined,
                    'FirstRoundMode' => $r->first_round_mode,
                    'PointRounds'    => (int)$r->point_rounds,
                    'PointMode'      => (string)$r->point_mode,
                    'PointScale'     => (string)$r->point_scale,
                    'DrawSize'       => ($r->draw_size === null || $r->draw_size === '') ? null : (int)$r->draw_size,
                    'Timer'          => null,
                ];
            }
        }
        // Ironman: status changes placed in the fight log (the client replays fights with them).
        foreach ($brackets as $i => $b) {
            if ($b['Method'] === 'ironman') {
                $brackets[$i]['IronmanStatusLog'] = $this->ironmanStatusLogList((int)$b['BracketId']);
            }
        }
        // Timed ironman: the shared clock every device renders (see IronmanTimer).
        $timed = [];
        foreach ($brackets as $i => $b) {
            if ($b['Method'] === 'ironman' && $b['DurationMinutes'] > 0) {
                $timed[$b['BracketId']] = $i;
            }
        }
        if ($timed) {
            $states = $this->ironmanTimerStates($tournament_id, array_keys($timed));
            foreach ($timed as $bid => $i) {
                $brackets[$i]['Timer'] = $this->ironmanTimerView($states[$bid] ?? null, $brackets[$i]['DurationMinutes']);
            }
        }
        return Success($brackets);
    }

    /**
     * Fill a missing (0) park/kingdom from the player's home park when a valid MundaneId
     * is known, so participant rows for real players don't store park_id/kingdom_id = 0.
     * The kingdom is taken from the effective park. Returns [park_id, kingdom_id].
     */
    private function resolveHomeScope(int $mundane_id, int $park_id, int $kingdom_id): array
    {
        if (!valid_id($mundane_id) || (valid_id($park_id) && valid_id($kingdom_id))) {
            return [$park_id, $kingdom_id];
        }
        if (!valid_id($park_id)) {
            // Only adopt the home park when it is consistent with a caller-supplied kingdom.
            $m = $this->q(
                "SELECT m.park_id, p.kingdom_id FROM " . DB_PREFIX . "mundane m
				 LEFT JOIN " . DB_PREFIX . "park p ON p.park_id = m.park_id
				 WHERE m.mundane_id = :mid LIMIT 1",
                [':mid' => $mundane_id]
            );
            if ($m && $m->next() && (!valid_id($kingdom_id) || (int)$m->kingdom_id === $kingdom_id)) {
                $park_id = (int)$m->park_id;
            }
        }
        if (!valid_id($kingdom_id) && valid_id($park_id)) {
            $k = $this->q(
                "SELECT kingdom_id FROM " . DB_PREFIX . "park WHERE park_id = :pid LIMIT 1",
                [':pid' => $park_id]
            );
            if ($k && $k->next()) {
                $kingdom_id = (int)$k->kingdom_id;
            }
        }
        return [$park_id, $kingdom_id];
    }

    /**
     * Shared core of a per-bracket add — the long-way AddParticipant and QuickPlace both run it,
     * so a quick-placed fighter can't drift from a long-way one: auto-register at the tournament
     * level (ensureRegistrant), insert the bracket entrant sharing that participant_number, and for
     * a player link them and snapshot warrior/griffon levels. $person: ['MundaneId'=>int,
     * 'Alias'=>string, 'UnitId'=>int, 'ParkId'=>int, 'KingdomId'=>int] with ParkId/KingdomId already
     * resolved via resolveHomeScope. Caller owns the transaction.
     * Returns ['ParticipantId'=>int, 'ParticipantNumber'=>int]; ParticipantId 0 = save failed.
     */
    private function insertBracketEntrant(int $tournament_id, int $bracket_id, array $person): array
    {
        $mid  = (int)($person['MundaneId'] ?? 0);
        // A team is not a person: it gets no individual registration row and no
        // player number (same as AssignTeamToBracket, which copies the identity's 0).
        if (!empty($person['IsTeam'])) {
            $pnum = 0;
        } else {
            $reg  = $this->ensureRegistrant($tournament_id, $person);
            $pnum = (int)$reg['ParticipantNumber'];
            // The same person twice in one bracket would only hit the unique key: report it.
            if ($bracket_id > 0 && $pnum > 0) {
                $in = $this->q("SELECT participant_id FROM " . DB_PREFIX . "participant
					WHERE tournament_id = $tournament_id AND bracket_id = $bracket_id AND participant_number = $pnum LIMIT 1");
                if ($in && $in->next()) {
                    return ['ParticipantId' => 0, 'ParticipantNumber' => $pnum, 'Duplicate' => true];
                }
            }
        }

        $this->Participant->clear();
        $this->Participant->tournament_id      = $tournament_id;
        $this->Participant->bracket_id         = $bracket_id;
        $this->Participant->alias              = $person['Alias'] ?? '';
        $this->Participant->unit_id            = (int)($person['UnitId'] ?? 0);
        $this->Participant->park_id            = (int)($person['ParkId'] ?? 0);
        $this->Participant->kingdom_id         = (int)($person['KingdomId'] ?? 0);
        $this->Participant->participant_number = $pnum;
        $this->txSave($this->Participant);
        $pid = (int)$this->Participant->participant_id;
        if (!valid_id($pid)) {
            return ['ParticipantId' => 0, 'ParticipantNumber' => $pnum];
        }

        if (valid_id($mid)) {
            $this->Player->clear();
            $this->Player->participant_id = $pid;
            $this->Player->mundane_id     = $mid;
            $this->Player->tournament_id  = $tournament_id;
            $this->Player->bracket_id     = $bracket_id;
            $this->txSave($this->Player);
            // Snapshot Order-of-the-Warrior level (0-12) at time of competition.
            $this->snapshotParticipantLevels($pid, [$mid], $this->fetchAwardsForMundanes([$mid]));
        }
        return ['ParticipantId' => $pid, 'ParticipantNumber' => $pnum];
    }

    /**
     * Find-or-create the tournament-level registration row (bracket_id IS NULL)
     * for a person, keyed by the tournament-stable participant_number. Shared by
     * AddParticipant (per-bracket auto-register) and RegisterParticipant.
     * $person: ['MundaneId'=>int, 'Alias'=>string, 'UnitId'=>int, 'ParkId'=>int, 'KingdomId'=>int]
     * Returns ['ParticipantNumber'=>int, 'RegistrationId'=>int, 'AlreadyRegistered'=>bool].
     * Caller wraps in a transaction.
     */
    private function ensureRegistrant(int $tournament_id, array $person, ?array $awardsMap = null): array
    {
        $mid = (int)($person['MundaneId'] ?? 0);
        $pnum = 0;
        if (valid_id($mid)) {
            $ex = $this->q(
                "SELECT p.participant_number FROM " . DB_PREFIX . "participant p
				 JOIN " . DB_PREFIX . "participant_mundane pm ON pm.participant_id = p.participant_id
				 WHERE p.tournament_id = $tournament_id AND pm.mundane_id = $mid AND p.participant_number > 0 LIMIT 1"
            );
            if ($ex && $ex->next()) {
                $pnum = (int)$ex->participant_number;
            }
        } else {
            $alias = trim($person['Alias'] ?? '');
            if ($alias !== '') {
                $exa = $this->q(
                    "SELECT p.participant_number FROM " . DB_PREFIX . "participant p
					 LEFT JOIN " . DB_PREFIX . "participant_mundane pm ON pm.participant_id = p.participant_id
					 WHERE p.tournament_id = $tournament_id AND pm.mundane_id IS NULL AND p.participant_number > 0 AND p.alias = :a LIMIT 1",
                    [':a' => $alias]
                );
                if ($exa && $exa->next()) {
                    $pnum = (int)$exa->participant_number;
                }
            }
        }
        if (!$pnum) {
            // Locking read: serialize concurrent registrations so two callers can't both
            // grab the same MAX+1. Callers wrap this in a transaction, so FOR UPDATE holds
            // the lock until commit; UNIQUE(tournament_id, participant_number) is the backstop.
            $max = $this->q("SELECT MAX(participant_number) AS m FROM " . DB_PREFIX . "participant WHERE tournament_id = $tournament_id FOR UPDATE");
            $pnum = ($max && $max->next() && $max->m > 0) ? (int)$max->m + 1 : 1;
        }

        // Already have a registration row (bracket_id IS NULL) for this number?
        $reg = $this->q(
            "SELECT participant_id FROM " . DB_PREFIX . "participant
			 WHERE tournament_id = $tournament_id AND participant_number = $pnum AND bracket_id IS NULL LIMIT 1"
        );
        if ($reg && $reg->next() && valid_id($reg->participant_id)) {
            return ['ParticipantNumber' => $pnum, 'RegistrationId' => (int)$reg->participant_id, 'AlreadyRegistered' => true];
        }

        // Create the registration row (bracket_id NULL).
        [$person['ParkId'], $person['KingdomId']] = $this->resolveHomeScope(
            $mid,
            (int)($person['ParkId'] ?? 0),
            (int)($person['KingdomId'] ?? 0)
        );
        $this->Participant->clear();
        $this->Participant->tournament_id      = $tournament_id;
        $this->Participant->alias              = $person['Alias'] ?? '';
        $this->Participant->unit_id            = (int)($person['UnitId'] ?? 0);
        $this->Participant->park_id            = (int)($person['ParkId'] ?? 0);
        $this->Participant->kingdom_id         = (int)($person['KingdomId'] ?? 0);
        $this->Participant->participant_number = $pnum;
        $this->txSave($this->Participant);
        $reg_id = (int)$this->Participant->participant_id;
        // GetLastInsertId (which yapo's save() trusts for participant_id) is unreliable after a
        // dup-key no-op INSERT — it returns the stale prior id. Read the row back by its unique
        // (tournament_id, participant_number, bracket_id IS NULL) identity instead. Under PDO
        // WARNING mode a dup INSERT doesn't throw, so the read-back is the reliable signal.
        $rb = $this->q(
            "SELECT participant_id FROM " . DB_PREFIX . "participant
			 WHERE tournament_id = $tournament_id AND participant_number = $pnum AND bracket_id IS NULL
			 ORDER BY participant_id ASC LIMIT 1"
        );
        if ($rb && $rb->next() && valid_id($rb->participant_id)) {
            $reg_id = (int)$rb->participant_id;
        }
        if (!valid_id($reg_id)) {
            throw new \RuntimeException('Registration row save failed — check sql_mode/constraints');
        }
        // yapo drops null fields; force bracket_id NULL explicitly.
        $this->q("UPDATE " . DB_PREFIX . "participant SET bracket_id = NULL WHERE participant_id = $reg_id");
        if (valid_id($mid)) {
            $this->Player->clear();
            $this->Player->participant_id = $reg_id;
            $this->Player->mundane_id     = $mid;
            $this->Player->tournament_id  = $tournament_id;
            $this->txSave($this->Player);
            $this->q("UPDATE " . DB_PREFIX . "participant_mundane SET bracket_id = NULL WHERE participant_id = $reg_id");
            // Reuse a caller-supplied awards map (e.g. ensureTeam prefetches once for the
            // whole roster) to avoid one single-mundane award query per member.
            $awards_map = ($awardsMap !== null) ? $awardsMap : $this->fetchAwardsForMundanes([$mid]);
            $this->snapshotParticipantLevels($reg_id, [$mid], $awards_map);
        }
        return ['ParticipantNumber' => $pnum, 'RegistrationId' => $reg_id, 'AlreadyRegistered' => false];
    }

    /**
     * Find-or-create the tournament-level registration rows for a team:
     *  - a registration ork_participant row (the team identity, bracket_id IS NULL, alias=name,
     *    participant_number 0 so it is NOT counted as an individual registrant)
     *  - an ork_participant_teams row (bracket_id IS NULL, participant_id -> that row, team_number)
     *  - ork_participant_team_members rows for each member (and ensureRegistrant per member).
     * Keyed by the tournament-stable team_number. Reuses an existing registration team when
     * $team['TeamNumber'] is supplied (edit) or a registration row already exists.
     * $team: ['Name'=>string, 'Members'=>[['MundaneId'=>int],...], 'TeamNumber'=>int(optional)].
     * Returns ['TeamNumber'=>int, 'TeamId'=>int, 'ParticipantId'=>int]. Caller wraps in a transaction.
     */
    private function ensureTeam(int $tournament_id, array $team): array
    {
        $name    = trim($team['Name'] ?? '');
        $members = is_array($team['Members'] ?? null) ? $team['Members'] : [];
        $tnum    = (int)($team['TeamNumber'] ?? 0);

        // Resolve team_number: explicit (edit), else MAX+1.
        if ($tnum <= 0) {
            // Locking read: serialize concurrent team registrations (see ensureRegistrant).
            // UNIQUE(tournament_id, team_number) is the backstop for the race.
            $max = $this->q("SELECT MAX(team_number) AS m FROM " . DB_PREFIX . "participant_teams WHERE tournament_id = $tournament_id FOR UPDATE");
            $tnum = ($max && $max->next() && $max->m > 0) ? (int)$max->m + 1 : 1;
        }

        // Existing registration team (bracket_id IS NULL) for this number?
        $reg = $this->q(
            "SELECT team_id, participant_id FROM " . DB_PREFIX . "participant_teams
			 WHERE tournament_id = $tournament_id AND team_number = $tnum AND bracket_id IS NULL LIMIT 1"
        );
        if ($reg && $reg->next() && valid_id($reg->team_id)) {
            $team_id = (int)$reg->team_id;
            $pid     = (int)$reg->participant_id;
            $this->q("UPDATE " . DB_PREFIX . "participant SET alias = :a WHERE participant_id = :p", [':a' => $name, ':p' => $pid]);
            $this->q("UPDATE " . DB_PREFIX . "participant_teams SET name = :a WHERE team_id = :t", [':a' => $name, ':t' => $team_id]);
        } else {
            // Create the registration participant identity row (bracket_id NULL, participant_number 0).
            $this->Participant->clear();
            $this->Participant->tournament_id      = $tournament_id;
            $this->Participant->alias              = $name;
            $this->Participant->participant_number = 0;
            $this->txSave($this->Participant);
            $pid = (int)$this->Participant->participant_id;
            if (!valid_id($pid)) {
                throw new \RuntimeException('Team identity row save failed');
            }
            $this->q("UPDATE " . DB_PREFIX . "participant SET bracket_id = NULL WHERE participant_id = $pid");
            // Create the registration team row (bracket_id NULL).
            $this->q(
                "INSERT INTO " . DB_PREFIX . "participant_teams (tournament_id, bracket_id, participant_id, name, team_number)
				 VALUES (:tid, NULL, :pid, :name, :tnum)",
                [':tid' => $tournament_id, ':pid' => $pid, ':name' => $name, ':tnum' => $tnum]
            );
            // GetLastInsertId is unreliable after a dup-key no-op INSERT (returns the stale prior
            // id), so read the team back by its unique (tournament_id, team_number, bracket_id IS
            // NULL) identity before writing dependent rows against it.
            $team_id = (int)$this->db->GetLastInsertId();
            $trb = $this->q(
                "SELECT team_id FROM " . DB_PREFIX . "participant_teams
				 WHERE tournament_id = $tournament_id AND team_number = $tnum AND bracket_id IS NULL
				 ORDER BY team_id ASC LIMIT 1"
            );
            if ($trb && $trb->next() && valid_id($trb->team_id)) {
                $team_id = (int)$trb->team_id;
            }
            if (!valid_id($team_id)) {
                throw new \RuntimeException('Team registration row save failed');
            }
        }

        // One player, one team: a mundane may not sit on two different registration
        // teams in the same tournament. Scope strictly to registration teams
        // (pt.bracket_id IS NULL) — bracket-assigned rows legitimately clone the same
        // mundane across a team's multiple bracket assignments and must NOT count.
        // Exclude this team's own number so re-saving an existing roster is allowed.
        foreach ($members as $m) {
            $mid = (int)($m['MundaneId'] ?? 0);
            if (!valid_id($mid)) {
                continue;
            }
            $dupe = $this->q(
                "SELECT mn.persona FROM " . DB_PREFIX . "participant_team_members ptm
				 JOIN " . DB_PREFIX . "participant_teams pt ON pt.team_id = ptm.team_id
				 LEFT JOIN " . DB_PREFIX . "mundane mn ON mn.mundane_id = ptm.mundane_id
				 WHERE pt.tournament_id = $tournament_id AND pt.bracket_id IS NULL
				   AND ptm.mundane_id = $mid AND pt.team_number <> $tnum
				 LIMIT 1"
            );
            if ($dupe && $dupe->next()) {
                $who = trim((string)$dupe->persona);
                // Abort the whole ensureTeam: the error, returned from the callers'
                // tnTransaction, rolls the open transaction back (RegisterTeam, UpdateTeam, AddParticipant).
                return InvalidParameter(($who !== '' ? $who : 'A player') . ' is already on another team');
            }
        }

        // Replace the member roster for this registration team.
        $this->q("DELETE FROM " . DB_PREFIX . "participant_team_members WHERE team_id = $team_id");
        // Pre-fetch awards once for the whole roster so ensureRegistrant (per member) and
        // the team-level snapshot below both reuse it instead of one query per member.
        $memberMids = [];
        foreach ($members as $m) {
            $mid = (int)($m['MundaneId'] ?? 0);
            if (valid_id($mid)) {
                $memberMids[] = $mid;
            }
        }
        $awards = !empty($memberMids) ? $this->fetchAwardsForMundanes($memberMids) : [];
        foreach ($members as $m) {
            $mid = (int)($m['MundaneId'] ?? 0);
            if (!valid_id($mid)) {
                continue;
            }
            $this->q(
                "INSERT IGNORE INTO " . DB_PREFIX . "participant_team_members (team_id, mundane_id, tournament_id) VALUES (:t, :m, :tid)",
                [':t' => $team_id, ':m' => $mid, ':tid' => $tournament_id]
            );
            // Ensure each member is a registered individual too (reuse prefetched awards).
            $this->ensureRegistrant($tournament_id, ['MundaneId' => $mid, 'Alias' => ''], $awards);
        }

        // Snapshot summed warrior/griffon level on the team identity row.
        $this->snapshotParticipantLevels($pid, $memberMids, $awards);

        return ['TeamNumber' => $tnum, 'TeamId' => $team_id, 'ParticipantId' => $pid];
    }

    /**
     * Legend status: the NoAuthorization response when the request's MundaneId or any
     * Members[].MundaneId is a Legend (no new participation), else null.
     */
    private function refuseLegendEntrants($request): ?array
    {
        $entrants = [(int)($request['MundaneId'] ?? 0)];
        foreach ((array)($request['Members'] ?? []) as $member) {
            $entrants[] = (int)($member['MundaneId'] ?? 0);
        }
        foreach ($entrants as $entrant) {
            if (Legend::isLegend($entrant)) {
                return NoAuthorization(Legend::REFUSED);
            }
        }
        return null;
    }

    /**
     * Which of these participant rows carry a Legend, as a linked player or on the team
     * roster. Returns [participant_id => true].
     */
    private function participantsWithLegend(array $participant_ids): array
    {
        $ids = implode(',', array_filter(array_map('intval', $participant_ids)));
        if ($ids === '') {
            return [];
        }
        $r = $this->q(
            "SELECT pm.participant_id FROM " . DB_PREFIX . "participant_mundane pm
			 JOIN " . DB_PREFIX . "mundane m ON m.mundane_id = pm.mundane_id
			 WHERE m.is_legend = 1 AND pm.participant_id IN ($ids)
			 UNION
			 SELECT pt.participant_id FROM " . DB_PREFIX . "participant_teams pt
			 JOIN " . DB_PREFIX . "participant_team_members tm ON tm.team_id = pt.team_id
			 JOIN " . DB_PREFIX . "mundane m ON m.mundane_id = tm.mundane_id
			 WHERE m.is_legend = 1 AND pt.participant_id IN ($ids)"
        );
        $found = [];
        if ($r) {
            while ($r->next()) {
                $found[(int)$r->participant_id] = true;
            }
        }
        return $found;
    }

    /** Legend status: refusal when any participant_id selected by $sql carries a Legend. */
    private function refuseLegendRows(string $sql): ?array
    {
        $r = $this->q($sql);
        $ids = [];
        if ($r) {
            while ($r->next()) {
                $ids[] = (int)$r->participant_id;
            }
        }
        return $this->participantsWithLegend($ids) ? NoAuthorization(Legend::REFUSED) : null;
    }

    /** Why a bracket in $status takes no new entrant (Points and Swiss take late entrants while running). */
    private static function addRefusal(string $status, string $method): string
    {
        if (in_array($status, ['complete', 'finalized'], true)) {
            if ($method === 'points') {
                return 'This bracket is finished. Reopen it (More menu) to add a late entrant; every score is kept.';
            }
            if ($method === 'swiss') {
                return 'This Swiss is finished: every round has been fought, so a new fighter would have no matches.';
            }
        }
        return 'Participants can only be added while the bracket is in setup.';
    }

    /** Formats that take a new entrant while running: Points (empty score cells) and Swiss. */
    private static function takesLateEntrants(string $method): bool
    {
        return in_array($method, ['points', 'swiss'], true);
    }

    /**
     * Why this entrant cannot join bracket $bid because they are already in it, or ''.
     * Individuals: the same linked player, or the same typed (unlinked) name. Teams: a
     * member already on a team in this bracket (that team, or another one).
     */
    private function bracketEntrantClash(int $tid, int $bid, int $mid, string $alias, array $members): string
    {
        if ($members) {
            $mids = implode(',', array_filter(array_map(fn ($m) => (int)($m['MundaneId'] ?? 0), $members)));
            if ($mids === '') {
                return '';
            }
            $r = $this->q(
                "SELECT pt.name, mn.persona FROM " . DB_PREFIX . "participant_team_members tm
				 JOIN " . DB_PREFIX . "participant_teams pt ON pt.team_id = tm.team_id
				 LEFT JOIN " . DB_PREFIX . "mundane mn ON mn.mundane_id = tm.mundane_id
				 WHERE pt.tournament_id = $tid AND pt.bracket_id = $bid AND tm.mundane_id IN ($mids) LIMIT 1"
            );
            if (!$r || !$r->next()) {
                return '';
            }
            $team = trim((string)$r->name);
            if ($team !== '' && mb_strtolower($team) === mb_strtolower($alias)) {
                return $team . ' is already in this bracket.';
            }
            $who = trim((string)$r->persona);
            return ($who !== '' ? $who : 'A player') . ' is already on ' . ($team !== '' ? $team : 'a team') . ' in this bracket.';
        }
        if (valid_id($mid)) {
            $r = $this->q(
                "SELECT p.alias FROM " . DB_PREFIX . "participant_mundane pm
				 JOIN " . DB_PREFIX . "participant p ON p.participant_id = pm.participant_id
				 WHERE p.tournament_id = $tid AND p.bracket_id = $bid AND pm.mundane_id = $mid LIMIT 1"
            );
            if ($r && $r->next()) {
                $nm = trim((string)$r->alias);
                return ($nm !== '' ? $nm : ($alias !== '' ? $alias : 'This player')) . ' is already in this bracket.';
            }
            return '';
        }
        if ($alias === '') {
            return '';
        }
        $r = $this->q(
            "SELECT p.participant_id FROM " . DB_PREFIX . "participant p
			 LEFT JOIN " . DB_PREFIX . "participant_mundane pm ON pm.participant_id = p.participant_id
			 WHERE p.tournament_id = $tid AND p.bracket_id = $bid AND pm.mundane_id IS NULL AND p.alias = :a LIMIT 1",
            [':a' => $alias]
        );
        return ($r && $r->next()) ? $alias . ' is already in this bracket.' : '';
    }

    /**
     * A new entrant just added to a running Points or Swiss bracket, inside the add's
     * transaction. They are seeded last. Points: nothing else (their score cells are empty).
     * Swiss: they are paired from the next round nobody has fought in —
     *  - round 1 with a bye: they take the bye seat (a real match for the bye holder);
     *  - a round paired but not fought yet (every earlier round finished): that round is
     *    paired again with them in;
     *  - otherwise from the round after the one under way, once it is finished.
     * Rounds they missed count as a bye already had, so the next bye goes to someone who
     * was there (see populate_swiss_round). Refused when the last round is under way.
     * Returns Success(note) or a refusal (which rolls the add back).
     */
    private function lateEntrantJoin(int $bid, int $tid, int $pid, string $method): array
    {
        $mx = $this->q("SELECT MAX(seed) AS s FROM " . DB_PREFIX . "participant WHERE bracket_id = $bid AND participant_id <> $pid");
        $seed = (($mx && $mx->next()) ? (int)$mx->s : 0) + 1;
        $this->q("UPDATE " . DB_PREFIX . "participant SET seed = $seed WHERE participant_id = $pid");
        $nm = $this->participantName($pid);
        if ($method === 'points') {
            return Success("$nm joins with empty score cells.");
        }

        $r = $this->q("SELECT
				MAX(round + 0) AS last_round,
				MAX(CASE WHEN voided = 0 AND (participant_1_id > 0 OR participant_2_id > 0) THEN round + 0 END) AS cur
			FROM " . DB_PREFIX . "match WHERE bracket_id = $bid AND bracket_side = 'winners'");
        $last = 0;
        $cur  = 0;
        if ($r && $r->next()) {
            $last = (int)$r->last_round;
            $cur  = (int)$r->cur;
        }
        if ($cur < 1) {
            return InvalidParameter('This Swiss has no draw yet.');
        }
        $s = $this->q("SELECT
				SUM(CASE WHEN round + 0 = $cur AND result IS NOT NULL AND result != '' AND auto_resolved = 0
				          AND participant_1_id > 0 AND participant_2_id > 0 THEN 1 ELSE 0 END) AS fought,
				SUM(CASE WHEN round + 0 < $cur AND (result IS NULL OR result = '') AND participant_1_id > 0 AND participant_2_id > 0 THEN 1 ELSE 0 END) AS earlier
			FROM " . DB_PREFIX . "match WHERE bracket_id = $bid AND bracket_side = 'winners' AND voided = 0");
        $fought  = 0;
        $earlier = 0;
        if ($s && $s->next()) {
            $fought  = (int)$s->fought;
            $earlier = (int)$s->earlier;
        }

        if ($cur === 1) {
            // Round 1 is the draw: they take the bye seat if there is one.
            $bye = $this->q("SELECT match_id, participant_1_id AS a, participant_2_id AS b FROM " . DB_PREFIX . "match
				WHERE bracket_id = $bid AND bracket_side = 'winners' AND round + 0 = 1 AND voided = 0
				  AND ((participant_1_id > 0 AND participant_2_id = 0) OR (participant_1_id = 0 AND participant_2_id > 0))
				ORDER BY match_id LIMIT 1");
            if ($bye && $bye->next()) {
                $holder = (int)$bye->a > 0 ? (int)$bye->a : (int)$bye->b;
                $this->q("UPDATE " . DB_PREFIX . "match SET participant_1_id = $holder, participant_2_id = $pid, result = NULL, score = NULL,
						bouts = '', auto_resolved = 0 WHERE match_id = " . (int)$bye->match_id);
                $hs = $this->q("SELECT status FROM " . DB_PREFIX . "participant WHERE participant_id = $holder");
                $hst = ($hs && $hs->next()) ? (string)$hs->status : '';
                if (!in_array($hst, ['active', ''], true)) {
                    // The bye holder has left: the late entrant wins the walkover now, as any
                    // match against a withdrawn or disqualified fighter does.
                    $wErr = $this->resolveEliminationWalkovers($bid, $tid);
                    if ($wErr !== null) {
                        return InvalidParameter($wErr);
                    }
                    return Success("$nm takes the bye seat in round 1. " . $this->participantName($holder) . ' ' . ($hst === 'withdrawn' ? 'has withdrawn' : 'is disqualified') . ", so $nm wins that match by walkover.");
                }
                return Success("$nm takes the bye seat in round 1 and meets " . $this->participantName($holder) . '.');
            }
        } elseif ($fought === 0 && $earlier === 0) {
            // Round $cur is paired but nobody has fought in it: pair it again with them in.
            $cl = $this->swissClearLaterRounds($bid, $cur - 1);
            if (!is_string($cl)) {
                $this->swissAdvance($bid, $tid, $cur - 1);
                $w = $this->q("SELECT participant_1_id AS a, participant_2_id AS b FROM " . DB_PREFIX . "match WHERE bracket_id = $bid
						AND bracket_side = 'winners' AND round + 0 = $cur AND voided = 0 AND (participant_1_id = $pid OR participant_2_id = $pid) LIMIT 1");
                if ($w && $w->next()) {
                    $opp = (int)$w->a === $pid ? (int)$w->b : (int)$w->a;
                    return Success("Nobody had fought in round $cur yet, so it was paired again with $nm in: "
                        . ($opp > 0 ? "$nm meets " . $this->participantName($opp) . '.' : "$nm has the bye."));
                }
            }
        }
        if ($cur >= $last) {
            return InvalidParameter("The last round of this Swiss is already under way, so $nm would have no matches. Nobody was added.");
        }
        return Success("$nm joins from round " . ($cur + 1) . ", paired once round $cur is finished.");
    }

    public function AddParticipant($request)
    {
        // Legend status: refuse new participation by a Legend (upstream 2eaa0a702).
        $legendRefusal = $this->refuseLegendEntrants($request);
        if ($legendRefusal !== null) {
            return $legendRefusal;
        }

        if (!$this->check_auth($request)) {
            return NoAuthorization();
        }

        // IDOR guard: the target bracket must belong to the claimed tournament.
        $_bidChk = (int)($request['BracketId'] ?? 0);
        $_tidChk = (int)($request['TournamentId'] ?? 0);
        if (valid_id($_bidChk)) {
            $_bchk = $this->q(
                "SELECT tournament_id, status, method FROM " . DB_PREFIX . "bracket WHERE bracket_id = :bid LIMIT 1",
                [':bid' => $_bidChk]
            );
            if (!$_bchk || !$_bchk->next() || (int)$_bchk->tournament_id !== $_tidChk) {
                return InvalidParameter(null, 'Bracket does not belong to this tournament.');
            }
            // Same rule as RemoveParticipant/AssignToBracket: entrants may only
            // join a bracket still in setup, so a complete/finalized result can't be altered.
            // A running Points or Swiss bracket also takes a new entrant (late entry).
            $_lateOk = $_bchk->status === 'active' && self::takesLateEntrants((string)$_bchk->method);
            if ($_bchk->status !== 'setup' && $_bchk->status !== '' && !$_lateOk) {
                return InvalidParameter(self::addRefusal((string)$_bchk->status, (string)$_bchk->method));
            }
        }

        $hasAlias   = strlen(trim($request['Alias']   ?? '')) > 0;
        $hasMundane = valid_id($request['MundaneId']  ?? 0);
        $hasMembers = !empty($request['Members']);
        if (!$hasAlias && !$hasMundane && !$hasMembers) {
            return InvalidParameter('Participant requires an Alias, MundaneId, or Members');
        }
        // Compute participant_number BEFORE the insert and serialize the
        // SELECT MAX + INSERT inside a transaction so two concurrent registrations
        // can't both grab the same MAX+1 and a crash between save() and the number
        // assignment can't leave a row stuck at 0.
        $_tid  = (int)$request['TournamentId'];
        $_mid  = (int)($request['MundaneId'] ?? 0);
        [$_park, $_kingdom] = $this->resolveHomeScope(
            $_mid,
            (int)($request['ParkId'] ?? 0),
            (int)($request['KingdomId'] ?? 0)
        );
        // One checked transaction (tnTransaction): a statement that fails or a deadlock
        // rolls everything back and retries, so a rolled-back add is never reported as
        // saved and leaves no team or roster rows behind.
        $out = $this->tnTransaction($_tid, function () use ($request, $_tid, $_mid, $_park, $_kingdom) {
            $_bidNow = (int)$request['BracketId'];
            $_isTeam = !valid_id($_mid) && !empty($request['Members']);
            $_late   = '';
            if (valid_id($_bidNow)) {
                $_bnow = $this->q("SELECT status, method FROM " . DB_PREFIX . "bracket WHERE bracket_id = $_bidNow");
                $_st   = ($_bnow && $_bnow->next()) ? (string)$_bnow->status : '';
                $_meth = (string)($_bnow->method ?? '');
                if ($_st === 'active' && self::takesLateEntrants($_meth)) {
                    $_late = $_meth;
                } elseif (!in_array($_st, ['setup', ''], true)) {
                    return InvalidParameter(self::addRefusal($_st, $_meth));
                }
                // Same rule as registration: a typed name may not sit beside a linked player
                // of the same name (two linked players may share one).
                if (!$_isTeam) {
                    $_aliasT = trim((string)($request['Alias'] ?? ''));
                    $_taken = $this->registrantNameClash($_tid, $_mid, $_aliasT);
                    if ($_taken > 0) {
                        return InvalidParameter($_aliasT . ' is already registered as #' . $_taken
                            . '. If this is a different fighter, give them a different alias.');
                    }
                }
                // Already in this bracket: say so (the insert would only hit the unique key).
                $_dup = $this->bracketEntrantClash($_tid, $_bidNow, $_mid, trim((string)($request['Alias'] ?? '')), $_isTeam ? $request['Members'] : []);
                if ($_dup !== '') {
                    return InvalidParameter($_dup);
                }
            }
            $ent = $this->insertBracketEntrant($_tid, $_bidNow, [
                'MundaneId' => $_mid,
                'Alias'     => $request['Alias'] ?? '',
                'UnitId'    => (int)($request['UnitId'] ?? 0),
                'ParkId'    => $_park,
                'KingdomId' => $_kingdom,
                'IsTeam'    => $_isTeam,
            ]);
            $_pnum = $ent['ParticipantNumber'];
            if (!empty($ent['Duplicate'])) {
                $_who = trim((string)($request['Alias'] ?? ''));
                return InvalidParameter(($_who !== '' ? $_who : 'This fighter') . ' is already in this bracket.');
            }
            if (!valid_id($ent['ParticipantId'])) {
                return ProcessingError(null, self::TN_NOT_SAVED);
            }
            $_pid = $ent['ParticipantId'];

            if ($_isTeam) {
                // Team participant — create durable team record then link members
                $_tid2  = (int)$this->Participant->tournament_id;
                $_bid2  = (int)$this->Participant->bracket_id;
                $_pid2  = (int)$this->Participant->participant_id;
                // Read before ensureTeam: it reuses $this->Participant for the team's
                // registration row, after which ->alias no longer holds this entrant's name.
                $_tname = (string)$this->Participant->alias;
                // Auto-register the team at the tournament level (find-or-create the
                // registration team) and reuse its tournament-stable team_number so the
                // per-bracket "Add Team" flow coexists with tournament-level team management.
                $_treg = $this->ensureTeam($_tid2, ['Name' => $_tname, 'Members' => $request['Members']]);
                // ensureTeam returns an error response on a one-player-one-team violation
                // (a present non-zero Status): returned, it rolls the whole add back.
                if (isset($_treg['Status']) && (int)$_treg['Status'] !== 0) {
                    return $_treg;
                }
                $_tnum2 = (int)$_treg['TeamNumber'];
                $this->q(
                    "INSERT INTO " . DB_PREFIX . "participant_teams (tournament_id, bracket_id, participant_id, name, team_number)"
                    . " VALUES (:tid2, :bid2, :pid2, :tname, :tnum2)",
                    [':tid2' => $_tid2, ':bid2' => $_bid2, ':pid2' => $_pid2, ':tname' => $_tname, ':tnum2' => $_tnum2]
                );
                $_team_id = (int)$this->db->GetLastInsertId();
                if (!valid_id($_team_id)) {
                    return InvalidParameter(null, 'Team record could not be created.');
                }
                foreach ($request['Members'] as $member) {
                    $_mid2 = (int)$member['MundaneId'];
                    if (!valid_id($_mid2)) {
                        continue;
                    }
                    // Roster row in new team tables
                    $this->q(
                        "INSERT IGNORE INTO " . DB_PREFIX . "participant_team_members (team_id, mundane_id, tournament_id)"
                        . " VALUES (:team_id, :mid2, :tid2)",
                        [":team_id" => $_team_id, ":mid2" => $_mid2, ":tid2" => $_tid2]
                    );
                    // Also keep ork_participant_mundane populated for backwards-compat queries
                    $this->Player->clear();
                    $this->Player->participant_id = $_pid2;
                    $this->Player->mundane_id     = $_mid2;
                    $this->Player->tournament_id  = $_tid2;
                    $this->Player->bracket_id     = $_bid2;
                    $this->txSave($this->Player);
                }
                // Snapshot team warrior_level / griffon_level as the sum of member
                // levels at time of registration.
                $memberMids = array_map(fn ($m) => (int)$m['MundaneId'], $request['Members']);
                $this->snapshotParticipantLevels($_pid2, $memberMids, $this->fetchAwardsForMundanes($memberMids));
            }
            // Late entry into a running Points or Swiss bracket: seeded last; Swiss pairs
            // them from the next round nobody has fought in. A refusal rolls the add back.
            $_note = '';
            if ($_late !== '') {
                $_join = $this->lateEntrantJoin($_bidNow, $_tid, (int)$_pid, $_late);
                if ((int)($_join['Status'] ?? 1) !== 0) {
                    return $_join;
                }
                $_note = (string)($_join['Detail'] ?? '');
            }
            $this->tnSetupEvent($_tid, $_bidNow, 'roster_changed', [
                'bracket_id'     => $_bidNow,
                'participant_id' => (int)$_pid,
                'late'           => $_late !== '',
            ], $request);
            return Success(['ParticipantId' => (int)$_pid, 'ParticipantNumber' => (int)$_pnum, 'Note' => $_note]);
        });
        if ((int)($out['Status'] ?? 1) !== 0) {
            return $out;
        }
        $this->bustTournamentReportCache();
        return $out;
    }

    /**
     * Quick Bracket final seed order. Seeded entrants keep their seat (a duplicate seed goes to
     * the lower participant id); seed-0 entrants — added the long way — fill the lowest empty
     * seats by participant id; then gaps close. $rows: list of ['ParticipantId'=>int,'Seed'=>int].
     * Returns participant ids, top seed first. Pure (no DB, no token), hence the underscore
     * name: the JSON service refuses '_' methods.
     */
    public static function quick_seed_order(array $rows): array
    {
        return array_values(self::quick_seat_map($rows));
    }

    /**
     * Quick Bracket draft seat map (seat => participant id, ascending) before gaps close;
     * same rows and seat rules as quick_seed_order. GetParticipants serves it as DraftSeat.
     */
    private static function quick_seat_map(array $rows): array
    {
        usort($rows, fn ($a, $b) => (int)$a['ParticipantId'] <=> (int)$b['ParticipantId']);
        $seats    = [];
        $unseeded = [];
        foreach ($rows as $row) {
            $s = (int)$row['Seed'];
            if ($s > 0 && !isset($seats[$s])) {
                $seats[$s] = (int)$row['ParticipantId'];
            } else {
                $unseeded[] = (int)$row['ParticipantId'];
            }
        }
        $s = 1;
        foreach ($unseeded as $pid) {
            while (isset($seats[$s])) {
                $s++;
            }
            $seats[$s] = $pid;
        }
        ksort($seats);
        return $seats;
    }

    /** Quick Bracket starting sizes (spec 2026-10-02). */
    private const QUICK_DRAW_SIZES = [4, 8, 12, 16, 24, 32];

    /**
     * Quick Bracket: an individual, manually seeded single/double-elim bracket with the defaults
     * below plus draw_size, which makes the UI render it as an empty seeded draft draw.
     * Request: Token, TournamentId, Method (single|double), DrawSize (4|8|12|16|24|32),
     * Style (optional weapon style; defaults to Open Weapons, validated by AddBracket).
     */
    public function CreateQuickBracket($request)
    {
        $style     = trim((string)($request['Style'] ?? ''));
        $method    = (string)($request['Method'] ?? '');
        $draw_size = (int)($request['DrawSize'] ?? 0);
        if (!in_array($method, ['single', 'double'], true)) {
            return InvalidParameter(null, 'Quick brackets are single or double elimination.');
        }
        if (!in_array($draw_size, self::QUICK_DRAW_SIZES, true)) {
            return InvalidParameter(null, 'Invalid starting size.');
        }
        $r = $this->AddBracket([
            'Token'           => $request['Token'] ?? '',
            'TournamentId'    => (int)($request['TournamentId'] ?? 0),
            'Style'           => $style !== '' ? $style : 'Open Weapons',
            'StyleNote'       => '',
            'Method'          => $method,
            'Rings'           => 1,
            'Participants'    => 'individual',
            'Seeding'         => 'manual',
            'DurationMinutes' => 0,
            'BestOf'          => 3,
        ]);
        if ($r['Status'] != 0) {
            return $r;
        }
        $bracket_id = (int)$r['Detail'];
        // db->query never returns false: read the SQLSTATE. A missing draw_size column (migration
        // not run) leaves a plain setup bracket behind; nothing is deleted.
        $u = @$this->q(
            "UPDATE " . DB_PREFIX . "bracket SET draw_size = :ds WHERE bracket_id = :bid",
            [':ds' => $draw_size, ':bid' => $bracket_id]
        );
        if ((string)($u->__ERROR[0][1] ?? '') !== '00000') {
            return InvalidParameter(null, "Quick Bracket isn't available yet — run the draw_size migration.");
        }
        return Success($bracket_id);
    }

    /**
     * Quick Bracket: place one fighter into one seat of a draft draw. Runs the same entrant core
     * as the long-way AddParticipant (registration + entrant + player link + level snapshots),
     * then sets the seed. Request: Token, TournamentId, BracketId, Seed, MundaneId and/or Alias,
     * ActionId. A player with no Alias gets their persona.
     */
    public function QuickPlace($request)
    {
        // Legend status: refuse new participation by a Legend.
        $legendRefusal = $this->refuseLegendEntrants($request);
        if ($legendRefusal !== null) {
            return $legendRefusal;
        }
        if (!$this->check_auth($request)) {
            return NoAuthorization();
        }
        $tid   = (int)($request['TournamentId'] ?? 0);
        $bid   = (int)($request['BracketId'] ?? 0);
        $seed  = (int)($request['Seed'] ?? 0);
        $mid   = (int)($request['MundaneId'] ?? 0);
        $alias = trim((string)($request['Alias'] ?? ''));
        if (!$this->bracketBelongsTo($bid, $tid)) {
            return InvalidParameter(null, 'Bracket does not belong to this tournament.');
        }
        if (!valid_id($mid) && $alias === '') {
            return InvalidParameter(null, 'Pick a player or type a name.');
        }
        if (valid_id($mid) && $alias === '') {
            // Persona only — never the player's legal name.
            $pr = $this->q(
                "SELECT persona FROM " . DB_PREFIX . "mundane WHERE mundane_id = :m LIMIT 1",
                [':m' => $mid]
            );
            $alias = ($pr && $pr->next()) ? trim((string)$pr->persona) : '';
            if ($alias === '') {
                return InvalidParameter(null, 'Player has no persona — type a name instead.');
            }
        }
        $alias = mb_substr($alias, 0, 100);
        [$park, $kingdom] = $this->resolveHomeScope($mid, 0, 0);

        $seq = 0;
        $ent = [];
        $txOut = $this->tnTransaction($tid, function () use ($request, $tid, $bid, $seed, $mid, $alias, $park, $kingdom, &$seq, &$ent) {
            // Lock the bracket row: serializes concurrent placements into the same draft.
            $b = $this->q(
                "SELECT status, draw_size, participants FROM " . DB_PREFIX . "bracket WHERE bracket_id = :bid FOR UPDATE",
                [':bid' => $bid]
            );
            if (!$b || !$b->next()) {
                return InvalidParameter(null, 'Bracket not found.');
            }
            if (!in_array((string)$b->status, ['setup', ''], true)) {
                return InvalidParameter(null, 'This bracket has already started.');
            }
            $draw_size = (int)$b->draw_size;
            if ($draw_size <= 0) {
                return InvalidParameter(null, 'Not a quick bracket.');
            }
            if ((string)$b->participants !== 'individual') {
                return InvalidParameter(null, 'Quick placement is for individual brackets.');
            }
            $cnt = $this->q("SELECT COUNT(*) AS n FROM " . DB_PREFIX . "participant WHERE bracket_id = :bid", [':bid' => $bid]);
            $entrants = ($cnt && $cnt->next()) ? (int)$cnt->n : 0;
            // A full draw takes one more fighter in the next seat (the draw grows on Start).
            if ($seed < 1 || $seed > max($draw_size, $entrants + 1)) {
                return InvalidParameter(null, 'Invalid seed.');
            }
            $taken = $this->q(
                "SELECT participant_id FROM " . DB_PREFIX . "participant WHERE bracket_id = :bid AND seed = :s LIMIT 1",
                [':bid' => $bid, ':s' => $seed]
            );
            if ($taken && $taken->next()) {
                return InvalidParameter(null, 'Seed ' . $seed . ' was just filled.');
            }
            if (valid_id($mid)) {
                $dup = $this->q(
                    "SELECT participant_id FROM " . DB_PREFIX . "participant_mundane WHERE bracket_id = :bid AND mundane_id = :m LIMIT 1",
                    [':bid' => $bid, ':m' => $mid]
                );
            } else {
                $dup = $this->q(
                    "SELECT p.participant_id FROM " . DB_PREFIX . "participant p
					 LEFT JOIN " . DB_PREFIX . "participant_mundane pm ON pm.participant_id = p.participant_id
					 WHERE p.bracket_id = :bid AND pm.mundane_id IS NULL AND p.alias = :a LIMIT 1",
                    [':bid' => $bid, ':a' => $alias]
                );
            }
            if ($dup && $dup->next()) {
                return InvalidParameter(null, $alias . ' is already in this bracket.');
            }

            $ent = $this->insertBracketEntrant($tid, $bid, [
                'MundaneId' => $mid,
                'Alias'     => $alias,
                'UnitId'    => 0,
                'ParkId'    => $park,
                'KingdomId' => $kingdom,
            ]);
            if (!empty($ent['Duplicate'])) {
                return InvalidParameter(null, $alias . ' is already in this bracket.');
            }
            if (!valid_id($ent['ParticipantId'])) {
                return ProcessingError(null, self::TN_NOT_SAVED);
            }
            $this->q(
                "UPDATE " . DB_PREFIX . "participant SET seed = :s WHERE participant_id = :pid",
                [':s' => $seed, ':pid' => $ent['ParticipantId']]
            );

            $actor_id  = (int)Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? '');
            $action_id = $this->requestActionId($request);
            $seq = $this->tnEmitEvent($tid, $bid, 'participant_placed', [
                'bracket_id' => $bid,
                'seed'       => $seed,
            ], $actor_id, $action_id);
            return Success(true);
        });
        if ((int)($txOut['Status'] ?? 1) !== 0) {
            return $txOut;
        }
        $this->bustTournamentReportCache();
        $this->tnPublishSeq($tid, $seq);
        return Success(['ParticipantId' => $ent['ParticipantId'], 'ParticipantNumber' => $ent['ParticipantNumber'], 'Seq' => $seq]);
    }

    /**
     * Quick Bracket Start: normalize seeds with quick_seed_order (seed-0 long-way adds take the
     * lowest empty seats, gaps close) and run the normal generator, which sizes the draw to the
     * fighters placed and gives byes to the top seeds. Request: Token, TournamentId, BracketId, ActionId.
     */
    public function StartQuickBracket($request)
    {
        if (!$this->check_auth($request)) {
            return NoAuthorization();
        }
        $tid = (int)($request['TournamentId'] ?? 0);
        $bid = (int)($request['BracketId'] ?? 0);
        if (!$this->bracketBelongsTo($bid, $tid)) {
            return InvalidParameter(null, 'Bracket does not belong to this tournament.');
        }
        $rows = [];
        $r = $this->q(
            "SELECT participant_id, seed FROM " . DB_PREFIX . "participant WHERE bracket_id = :bid",
            [':bid' => $bid]
        );
        if ($r) {
            while ($r->next()) {
                $rows[] = ['ParticipantId' => (int)$r->participant_id, 'Seed' => (int)$r->seed];
            }
        }
        // Pre-validate what GenerateMatches would reject, so a refused Start never renumbers seats.
        $br = $this->q(
            "SELECT status, method FROM " . DB_PREFIX . "bracket WHERE bracket_id = :bid LIMIT 1",
            [':bid' => $bid]
        );
        if (!$br || !$br->next()) {
            return InvalidParameter('Bracket not found');
        }
        if (!in_array((string)$br->status, ['setup', ''], true)) {
            return InvalidParameter(null, 'This bracket has already started.');
        }
        if (count($rows) < 2) {
            return InvalidParameter('Need at least 2 participant(s)');
        }
        if ((string)$br->method === 'double' && count($rows) < 3) {
            return InvalidParameter('Double elimination requires at least 3 participants');
        }
        $order = self::quick_seed_order($rows);
        if (count($order) > 0) {
            $ro = $this->ReorderSeeds([
                'Token'        => $request['Token'] ?? '',
                'TournamentId' => $tid,
                'BracketId'    => $bid,
                'Order'        => $order,
            ]);
            if ($ro['Status'] != 0) {
                return $ro;
            }
        }
        return $this->GenerateMatches([
            'Token'        => $request['Token'] ?? '',
            'TournamentId' => $tid,
            'BracketId'    => $bid,
            'ActionId'     => $request['ActionId'] ?? '',
        ]);
    }

    public function GetParticipants($request)
    {
        if (!valid_id($request['BracketId'] ?? 0) && !valid_id($request['TournamentId'] ?? 0)) {
            return InvalidParameter('BracketId or TournamentId required');
        }
        $where = $this->buildFilterWhere($request, 'p');

        // Determine bracket type (team vs individual) so we can collapse rows correctly.
        // Callers that already know the type can pass BracketType to skip this lookup.
        $bracketParticipants = 'individual';
        $bracket_id = (int)($request['BracketId'] ?? 0);
        if (!empty($request['BracketType'])) {
            $bracketParticipants = $request['BracketType'];
        } elseif (valid_id($bracket_id)) {
            $br = $this->q(
                "SELECT participants FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id LIMIT 1"
            );
            if ($br && $br->size() > 0 && $br->next()) {
                $bracketParticipants = $br->participants;
            }
        }

        // Main row query — no correlated award subqueries; awards batched below.
        // p.* includes warrior_level (used for seeding on team brackets too).
        $sql = "SELECT p.*, m.persona, pm.mundane_id, k.name AS kingdom_name,
					COALESCE(park.name, mpark.name) AS park_name,
					u.name AS unit_name
				FROM " . DB_PREFIX . "participant p
					LEFT JOIN " . DB_PREFIX . "participant_mundane pm ON pm.participant_id = p.participant_id
						LEFT JOIN " . DB_PREFIX . "mundane m ON pm.mundane_id = m.mundane_id
							LEFT JOIN " . DB_PREFIX . "park mpark ON mpark.park_id = m.park_id
					LEFT JOIN " . DB_PREFIX . "unit u ON p.unit_id = u.unit_id
					LEFT JOIN " . DB_PREFIX . "park park ON p.park_id = park.park_id
					LEFT JOIN " . DB_PREFIX . "kingdom k ON k.kingdom_id = p.kingdom_id
				WHERE 1 $where
				ORDER BY (COALESCE(p.seed, 0) <= 0), p.seed, p.participant_id";
        $r = $this->q($sql);
        $participants = [];
        $mids = [];
        if ($r !== false && $r->size() > 0) {
            while ($r->next()) {
                $mid = (int)$r->mundane_id;
                if ($mid > 0) {
                    $mids[$mid] = true;
                }
                $participants[] = [
                    'ParticipantId' => (int)$r->participant_id,
                    'TournamentId'  => (int)$r->tournament_id,
                    'BracketId'     => (int)$r->bracket_id,
                    'Alias'         => $r->alias,
                    'UnitId'        => (int)$r->unit_id,
                    'ParkId'        => (int)$r->park_id,
                    'KingdomId'     => (int)$r->kingdom_id,
                    'Persona'       => $r->persona,
                    'MundaneId'     => $mid,
                    'KingdomName'   => $r->kingdom_name,
                    'ParkName'      => $r->park_name,
                    'UnitName'      => $r->unit_name,
                    'WarriorCount'  => 0,
                    'WarriorRank'   => 0,
                    'IsWarlord'     => false,
                    'IsKnightSword' => false,
                    'Seed'          => (int)$r->seed,
                    'ParticipantNumber' => (int)$r->participant_number,
                    'Eliminated'    => (int)$r->eliminated,
                    'BracketSide'   => $r->bracket_side,
                    'WarriorLevel'  => (int)$r->warrior_level,
                    'GriffonLevel'  => (int)$r->griffon_level,
                    'Status'        => $r->status,
                ];
            }
        }

        // Batched award lookup: one query for all mundane_ids on the page,
        // joined back into the participant rows in PHP.
        // Skipped for team brackets: those rows are collapsed below and use the
        // team's warrior_level snapshot / per-member teamRoster levels, never these
        // individual award fields (all tnParticipantPills() reads are guarded by !IsTeam).
        if ($bracketParticipants !== 'team' && !empty($mids)) {
            $awards_map = $this->fetchAwardsForMundanes(array_keys($mids));
            foreach ($participants as &$participant) {
                $mid = (int)$participant['MundaneId'];
                if ($mid > 0 && isset($awards_map[$mid])) {
                    $participant['WarriorCount']  = $awards_map[$mid]['warrior_count'];
                    $participant['WarriorRank']   = $awards_map[$mid]['warrior_rank'];
                    $participant['IsWarlord']     = $awards_map[$mid]['is_warlord'];
                    $participant['IsKnightSword'] = $awards_map[$mid]['is_knight_sword'];
                }
            }
            unset($participant);
        }

        // Team brackets: collapse N duplicate rows (one per member from the LEFT JOIN
        // on ork_participant_mundane) into one row per participant, then attach a
        // Members[] roster via the shared teamRoster() helper.
        if ($bracketParticipants === 'team') {
            $byPid = [];
            foreach ($participants as $row) {
                $pid = (int)$row['ParticipantId'];
                if (!isset($byPid[$pid])) {
                    $row['IsTeam']    = true;
                    $row['MundaneId'] = 0;
                    $row['Members']   = [];
                    $byPid[$pid] = $row;
                }
            }
            // Populate Members[] from the shared teamRoster() helper.
            $roster = $this->teamRoster($bracket_id);
            foreach ($byPid as $pid => &$teamRow) {
                $teamRow['Members'] = $roster[$pid] ?? [];
            }
            unset($teamRow);
            $participants = array_values($byPid);
        }

        // DraftSeat: where each entrant sits in their bracket's Quick Bracket draft.
        $rowsByBracket = [];
        foreach ($participants as $p) {
            $rowsByBracket[(int)$p['BracketId']][] = $p;
        }
        $draftSeats = [];
        foreach ($rowsByBracket as $rows) {
            $draftSeats += array_flip(self::quick_seat_map($rows));
        }
        foreach ($participants as $i => $p) {
            $participants[$i]['DraftSeat'] = $draftSeats[(int)$p['ParticipantId']] ?? 0;
        }
        return Success($participants);
    }

    /**
     * Seed order for every draw size (slots => 1-indexed seeds, consumed two at a time as
     * round-1 pairings), for clients that draw an empty or draft bracket.
     */
    public function GetSeedOrders($request = [])
    {
        $orders = [];
        for ($slots = 2; $slots <= 1024; $slots *= 2) {
            $orders[$slots] = $this->bracket_seed_order($slots);
        }
        return Success($orders);
    }

    /**
     * What generating a bracket would draw right now. Read-only.
     * Request: BracketId. Detail: Fighters (entrants drawn), LeftOut [{Name, Status}], Byes
     * (first round, elimination), Rounds (winners rounds for double), LosersRounds (double),
     * Rematches (more Swiss rounds than opponents), Refusal (why Generate would refuse, ''
     * when it would draw).
     */
    public function GetDrawPlan($request)
    {
        $bracket_id = (int)($request['BracketId'] ?? 0);
        if (!valid_id($bracket_id)) {
            return InvalidParameter('BracketId required');
        }
        $br = $this->q(
            "SELECT tournament_id, method, rings, participants FROM " . DB_PREFIX . "bracket WHERE bracket_id = :bid LIMIT 1",
            [':bid' => $bracket_id]
        );
        if (!$br || !$br->next()) {
            return InvalidParameter('Bracket not found');
        }
        $method        = (string)$br->method;
        $rings         = max(1, (int)$br->rings);
        $tournament_id = (int)$br->tournament_id;
        $teams         = ((string)$br->participants === 'team');
        $pr = $this->GetParticipants(['BracketId' => $bracket_id, 'TournamentId' => $tournament_id]);
        if ($pr['Status'] != 0) {
            return $pr;
        }
        [$drawn, $out] = self::split_draw_field($method, $pr['Detail']);
        $n      = count($drawn);
        $byes   = 0;
        $rounds = 0;
        $losers = 0;
        if ($method === 'single' || $method === 'double') {
            $slots  = $this->next_power_of_two($n);
            $byes   = $slots - $n;
            $rounds = (int)round(log($slots, 2));
            $losers = $method === 'double' ? max(0, ($rounds - 1) * 2) : 0;
        } elseif ($method === 'swiss') {
            $rounds = self::swiss_round_count($rings, $n);
        } elseif ($method === 'round-robin') {
            $rounds = max(0, $n % 2 === 0 ? $n - 1 : $n);
        }
        return Success([
            'Fighters'     => $n,
            'LeftOut'      => array_map(fn ($p) => [
                'Name'   => (string)(($p['Alias'] ?? '') ?: (($p['Persona'] ?? '') ?: 'Fighter')),
                'Status' => strtolower((string)$p['Status']),
            ], $out),
            'Byes'         => $byes,
            'Rounds'       => $rounds,
            'LosersRounds' => $losers,
            'Rematches'    => $method === 'swiss' && $n >= 2 && $rounds >= $n,
            'Refusal'      => self::drawRefusal($method, $teams, $drawn, $out),
        ]);
    }

    /**
     * [drawn, leftOut]: a fighter withdrawn or disqualified before the draw (a no-show) is left
     * out of a drawn format; every other format takes the whole field.
     */
    private static function split_draw_field(string $method, array $participants): array
    {
        if (!in_array($method, ['single', 'double', 'swiss', 'round-robin'], true)) {
            return [$participants, []];
        }
        $isDrawn = fn ($p) => in_array((string)($p['Status'] ?? ''), ['active', ''], true);
        return [
            array_values(array_filter($participants, $isDrawn)),
            array_values(array_filter($participants, fn ($p) => !$isDrawn($p))),
        ];
    }

    /** Swiss rounds: the configured rings, or ceil(log2(fighters)) when rings = 1. */
    private static function swiss_round_count(int $rings, int $fighters): int
    {
        if ($rings > 1) {
            return $rings;
        }
        return $fighters > 1 ? (int)ceil(log($fighters, 2)) : 0;
    }

    /**
     * GetRegistrants($request)
     * Returns the tournament roster of individuals: one row per registration
     * (ork_participant rows with bracket_id IS NULL, participant_number > 0). Team
     * identity rows carry number 0; a registration row that shares its number with a
     * team's bracket entrant (left by the per-bracket Add Team flow before it stopped
     * registering the team name as a person) is a team too, so it is skipped. Decorated with award/warrior pills and a
     * Brackets[] list of which brackets each registrant is assigned to (matched
     * by the tournament-stable participant_number).
     */
    public function GetRegistrants($request)
    {
        $tid = (int)($request['TournamentId'] ?? 0);
        if (!valid_id($tid)) {
            return InvalidParameter('TournamentId required');
        }

        $sql = "SELECT p.*, m.persona, pm.mundane_id, k.name AS kingdom_name,
					COALESCE(park.name, mpark.name) AS park_name, u.name AS unit_name
				FROM " . DB_PREFIX . "participant p
					LEFT JOIN " . DB_PREFIX . "participant_mundane pm ON pm.participant_id = p.participant_id
					LEFT JOIN " . DB_PREFIX . "mundane m ON pm.mundane_id = m.mundane_id
					LEFT JOIN " . DB_PREFIX . "park mpark ON mpark.park_id = m.park_id
					LEFT JOIN " . DB_PREFIX . "unit u ON p.unit_id = u.unit_id
					LEFT JOIN " . DB_PREFIX . "park park ON p.park_id = park.park_id
					LEFT JOIN " . DB_PREFIX . "kingdom k ON k.kingdom_id = p.kingdom_id
				WHERE p.tournament_id = $tid AND p.bracket_id IS NULL AND p.participant_number > 0
					AND NOT EXISTS (SELECT 1 FROM " . DB_PREFIX . "participant_teams pt
						JOIN " . DB_PREFIX . "participant tp ON tp.participant_id = pt.participant_id
						WHERE pt.tournament_id = p.tournament_id AND pt.bracket_id IS NOT NULL
						  AND tp.participant_number = p.participant_number)
				ORDER BY p.participant_number";
        $r = $this->q($sql);
        $regs = [];
        $byNum = [];
        $mids = [];
        if ($r !== false && $r->size() > 0) {
            while ($r->next()) {
                $mid = (int)$r->mundane_id;
                if ($mid > 0) {
                    $mids[$mid] = true;
                }
                $row = [
                    'ParticipantId'     => (int)$r->participant_id,
                    'TournamentId'      => (int)$r->tournament_id,
                    'ParticipantNumber' => (int)$r->participant_number,
                    'Alias'             => $r->alias,
                    'UnitId'            => (int)$r->unit_id,
                    'ParkId'            => (int)$r->park_id,
                    'KingdomId'         => (int)$r->kingdom_id,
                    'Persona'           => $r->persona,
                    'MundaneId'         => $mid,
                    'KingdomName'       => $r->kingdom_name,
                    'ParkName'          => $r->park_name,
                    'UnitName'          => $r->unit_name,
                    'WarriorLevel'      => (int)$r->warrior_level,
                    'GriffonLevel'      => (int)$r->griffon_level,
                    'WarriorCount'      => 0, 'WarriorRank' => 0,
                    'IsWarlord'         => false, 'IsKnightSword' => false,
                    'Status'            => $r->status,
                    'Brackets'          => [],
                ];
                $regs[] = $row;
                $byNum[(int)$r->participant_number] = count($regs) - 1;
            }
        }
        if (!empty($mids)) {
            $awards_map = $this->fetchAwardsForMundanes(array_keys($mids));
            foreach ($regs as &$rg) {
                $mid = (int)$rg['MundaneId'];
                if ($mid > 0 && isset($awards_map[$mid])) {
                    $rg['WarriorCount']  = $awards_map[$mid]['warrior_count'];
                    $rg['WarriorRank']   = $awards_map[$mid]['warrior_rank'];
                    $rg['IsWarlord']     = $awards_map[$mid]['is_warlord'];
                    $rg['IsKnightSword'] = $awards_map[$mid]['is_knight_sword'];
                }
            }
            unset($rg);
        }
        if (!empty($byNum)) {
            $br = $this->q(
                "SELECT p.participant_number AS num, b.bracket_id AS bid, b.style AS style
				 FROM " . DB_PREFIX . "participant p
				 JOIN " . DB_PREFIX . "bracket b ON b.bracket_id = p.bracket_id
				 WHERE p.tournament_id = $tid AND p.bracket_id IS NOT NULL"
            );
            if ($br && $br->size() > 0) {
                while ($br->next()) {
                    $num = (int)$br->num;
                    if (isset($byNum[$num])) {
                        $regs[$byNum[$num]]['Brackets'][] = ['BracketId' => (int)$br->bid, 'BracketStyle' => $br->style];
                    }
                }
            }
        }
        return Success($regs);
    }

    /**
     * teamRoster($bracketId)
     * Returns a map of participant_id => Members[] for all teams in a bracket.
     * Members[] contains MundaneId, Persona, ParkName, WarriorLevel.
     * Shared by GetParticipants and GetStandings to avoid duplicating the join.
     */
    private function teamRoster(int $bracketId): array
    {
        $r = $this->q(
            "SELECT pt.participant_id AS participant_id, ptm.mundane_id AS mundane_id,
			        mn.persona AS persona, mpark.name AS park_name
			 FROM " . DB_PREFIX . "participant_teams pt
			 JOIN " . DB_PREFIX . "participant_team_members ptm ON ptm.team_id = pt.team_id
			 LEFT JOIN " . DB_PREFIX . "mundane mn ON mn.mundane_id = ptm.mundane_id
			 LEFT JOIN " . DB_PREFIX . "park mpark ON mpark.park_id = mn.park_id
			 WHERE pt.bracket_id = :bid",
            [':bid' => $bracketId]
        );
        $byPid = [];
        if ($r && $r->size() > 0) {
            while ($r->next()) {
                $pid = (int)$r->participant_id;
                $byPid[$pid][] = [
                    'MundaneId'    => (int)$r->mundane_id,
                    'Persona'      => $r->persona ?? '',
                    'ParkName'     => $r->park_name ?? '',
                    'WarriorLevel' => 0, // placeholder; filled below
                ];
            }
        }
        // Decorate each member with their individual WarriorLevel.
        $allMids = [];
        foreach ($byPid as $members) {
            foreach ($members as $m) {
                $allMids[] = $m['MundaneId'];
            }
        }
        $allMids = array_values(array_unique($allMids));
        $rosterAwards = !empty($allMids) ? $this->fetchAwardsForMundanes($allMids) : [];
        foreach ($byPid as $pid => &$members) {
            foreach ($members as &$m) {
                $rmid = $m['MundaneId'];
                $m['WarriorLevel'] = isset($rosterAwards[$rmid])
                    ? $this->warriorLevelFromAwards($rosterAwards[$rmid]) : 0;
            }
            unset($m);
        }
        unset($members);
        return $byPid;
    }

    /**
     * Maps a single award-row (from fetchAwardsForMundanes) to the 0–12
     * warrior level used for seeding. Extracted to avoid repeating the
     * mapping in AddParticipant (individual), AddParticipant (team), and
     * teamRoster().
     */
    private function warriorLevelFromAwards(array $a): int
    {
        if (!empty($a['is_knight_sword'])) {
            return 12;
        }
        if (!empty($a['is_warlord'])) {
            return 11;
        }
        return min(10, (int)($a['warrior_rank'] ?? 0));
    }

    /**
     * Maps a single award-row (from fetchAwardsForMundanes) to the 0–11
     * griffon level. Mirrors warriorLevelFromAwards but the Griffin ladder
     * has no Knight-of-the-Sword equivalent, so it tops out at Master Griffin (11).
     */
    private function griffonLevelFromAwards(array $a): int
    {
        if (!empty($a['is_master_griffin'])) {
            return 11;
        }
        return min(10, (int)($a['griffon_rank'] ?? 0));
    }

    /**
     * Snapshot warrior_level / griffon_level onto a participant row as the sum of the given
     * mundanes' levels (one id for an individual, the roster for a team), read from an awards
     * map prefetched by fetchAwardsForMundanes. Mundanes absent from the map count as 0.
     */
    private function snapshotParticipantLevels(int $participant_id, array $mundane_ids, array $awards): void
    {
        $warrior = 0;
        $griffon = 0;
        foreach ($mundane_ids as $mid) {
            if (isset($awards[$mid])) {
                $warrior += $this->warriorLevelFromAwards($awards[$mid]);
                $griffon += $this->griffonLevelFromAwards($awards[$mid]);
            }
        }
        $this->q(
            "UPDATE " . DB_PREFIX . "participant SET warrior_level = :lvl, griffon_level = :glvl WHERE participant_id = :pid",
            [':lvl' => $warrior, ':glvl' => $griffon, ':pid' => $participant_id]
        );
    }

    /**
     * Batched award decoration: returns a map keyed by mundane_id with
     * warrior_count, warrior_rank, is_warlord, is_knight_sword. Replaces
     * the per-row correlated subqueries that GetParticipants/GetStandings
     * used to fire (4 subqueries × N rows).
     */
    private function fetchAwardsForMundanes(array $mundane_ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $mundane_ids)));
        $ids = array_filter($ids, fn ($x) => $x > 0);
        $out = [];
        if (empty($ids)) {
            return $out;
        }
        $id_list = implode(',', $ids);
        // Warrior ladder: 27 = Order of the Warrior (rank/count), 12 = Warlord, 20 = Sword Knight.
        // Griffin ladder: 33 = Order of the Griffin (rank/count), 11 = Master Griffin.
        $r = $this->q(
            "SELECT mundane_id, award_id, IFNULL(MAX(`rank`), 0) AS rnk, COUNT(*) AS cnt
			 FROM " . DB_PREFIX . "awards
			 WHERE mundane_id IN ($id_list)
			   AND award_id IN (11, 12, 20, 27, 33)
			   AND revoked = 0
			 GROUP BY mundane_id, award_id"
        );
        if ($r && $r->size() > 0) {
            while ($r->next()) {
                $mid = (int)$r->mundane_id;
                if (!isset($out[$mid])) {
                    $out[$mid] = [
                        'warrior_count' => 0, 'warrior_rank' => 0, 'is_warlord' => false, 'is_knight_sword' => false,
                        'griffon_count' => 0, 'griffon_rank' => 0, 'is_master_griffin' => false,
                    ];
                }
                $aid = (int)$r->award_id;
                $cnt = (int)$r->cnt;
                $rnk = (int)$r->rnk;
                if ($aid === 27) {
                    $out[$mid]['warrior_count'] = $cnt;
                    $out[$mid]['warrior_rank']  = $rnk;
                } elseif ($aid === 12) {
                    $out[$mid]['is_warlord'] = $cnt > 0;
                } elseif ($aid === 20) {
                    $out[$mid]['is_knight_sword'] = $cnt > 0;
                } elseif ($aid === 33) {
                    $out[$mid]['griffon_count'] = $cnt;
                    $out[$mid]['griffon_rank']  = $rnk;
                } elseif ($aid === 11) {
                    $out[$mid]['is_master_griffin'] = $cnt > 0;
                }
            }
        }
        return $out;
    }

    /**
     * deleteTeamRows($whereColumn, $id)
     * Removes participant_team_members (via join) and participant_teams rows for a
     * given owning column. $whereColumn is a fixed internal literal; $id is an int.
     */
    private function deleteTeamRows(string $whereColumn, int $id): void
    {
        $this->q('DELETE ptm FROM ' . DB_PREFIX . 'participant_team_members ptm'
            . ' INNER JOIN ' . DB_PREFIX . 'participant_teams pt ON ptm.team_id = pt.team_id'
            . ' WHERE pt.' . $whereColumn . ' = ' . $id);
        $this->q('DELETE FROM ' . DB_PREFIX . 'participant_teams WHERE ' . $whereColumn . ' = ' . $id);
    }

    public function RemoveParticipant($request)
    {
        if (!$this->check_auth($request)) {
            return NoAuthorization();
        }

        $participant_id = (int)($request['ParticipantId'] ?? 0);
        $tournament_id  = (int)($request['TournamentId']  ?? 0);
        if (!valid_id($participant_id)) {
            return InvalidParameter('ParticipantId required');
        }
        if (!valid_id($tournament_id)) {
            return InvalidParameter('TournamentId required');
        }

        // Verify participant belongs to the authorized tournament before deleting
        $check = $this->q('SELECT participant_id, bracket_id, participant_number FROM ' . DB_PREFIX . 'participant WHERE participant_id = ' . $participant_id . ' AND tournament_id = ' . $tournament_id);
        if (!$check || !$check->next()) {
            return InvalidParameter('Participant not found in this tournament');
        }

        // A registration row is the person's (or team's) place in the whole tournament: remove
        // it with their bracket entries, under the rules that go with that.
        if ($check->bracket_id === null) {
            $out  = null;
            $pnum = (int)$check->participant_number;
            $team = $this->q("SELECT team_number FROM " . DB_PREFIX . "participant_teams WHERE participant_id = $participant_id AND bracket_id IS NULL");
            if ($pnum > 0) {
                $out = $this->RemoveRegistrant(['ParticipantNumber' => $pnum] + $request);
            } elseif ($team && $team->next()) {
                $out = $this->RemoveRegisteredTeam(['TeamNumber' => (int)$team->team_number] + $request);
            }
            if ($out !== null) {
                return (int)($out['Status'] ?? 1) === 0 ? Success($participant_id) : $out;
            }
        }

        // If this participant is assigned to a bracket, that bracket must still be in setup —
        // same guard UnassignFromBracket enforces. Deleting an entrant from a bracket that has
        // begun play would orphan match references.
        $p_bid = ($check->bracket_id !== null) ? (int)$check->bracket_id : 0;
        if ($p_bid > 0) {
            $pb = $this->q("SELECT status FROM " . DB_PREFIX . "bracket WHERE bracket_id = $p_bid LIMIT 1");
            if ($pb && $pb->next() && $pb->status !== 'setup' && $pb->status !== '') {
                return InvalidParameter('Participants can only be removed while the bracket is in setup.');
            }
        }

        $txOut = $this->tnTransaction($tournament_id, function () use ($participant_id, $tournament_id, $p_bid, $request, &$seq) {
            if ($p_bid > 0 && !in_array($this->bracketStatusNow($p_bid), ['setup', ''], true)) {
                return InvalidParameter('Participants can only be removed while the bracket is in setup.');
            }
            $this->deleteTeamRows('participant_id', $participant_id);
            $this->q("DELETE FROM " . DB_PREFIX . "participant_mundane WHERE participant_id = $participant_id");
            $this->q("DELETE FROM " . DB_PREFIX . "participant WHERE participant_id = $participant_id AND tournament_id = $tournament_id");
            $seq = 0;
            if ($p_bid > 0) {
                $actor_id  = (int)Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? '');
                $action_id = $this->requestActionId($request);
                $seq = $this->tnEmitEvent($tournament_id, $p_bid, 'participant_removed', [
                    'bracket_id'     => $p_bid,
                    'participant_id' => $participant_id,
                ], $actor_id, $action_id);
            }
            return Success(true);
        });
        if ((int)($txOut['Status'] ?? 1) !== 0) {
            return $txOut;
        }

        $this->bustTournamentReportCache();
        if ($seq > 0) {
            $this->tnPublishSeq($tournament_id, $seq);
        }
        return Success($participant_id);
    }

    /**
     * Bulk-assign tournament registrants to a bracket. Each registrant is identified
     * by its tournament-stable participant_number; for each one not already in the
     * bracket, clone the registration row into a per-bracket entrant row (carrying the
     * warrior_level snapshot) and copy its individual player link. Allowed only while
     * the bracket is in 'setup'. Teams are not handled here (team brackets use their
     * own per-bracket roster flow).
     */
    public function AssignToBracket($request)
    {
        if (!$this->check_auth($request)) {
            return NoAuthorization();
        }
        $tid  = (int)($request['TournamentId'] ?? 0);
        $bid  = (int)($request['BracketId'] ?? 0);
        $nums = $request['ParticipantNumbers'] ?? [];
        if (!valid_id($tid) || !valid_id($bid)) {
            return InvalidParameter('TournamentId and BracketId required');
        }
        if (!is_array($nums) || empty($nums)) {
            return InvalidParameter('ParticipantNumbers required');
        }

        $b = $this->q("SELECT tournament_id, status, participants FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bid LIMIT 1");
        if (!$b || !$b->next() || (int)$b->tournament_id !== $tid) {
            return InvalidParameter('Bracket does not belong to this tournament.');
        }
        if ($b->participants !== 'individual') {
            return InvalidParameter('This bracket is not an individual bracket.');
        }
        if ($b->status !== 'setup') {
            return InvalidParameter('Participants can only be assigned while the bracket is in setup.');
        }
        // Legend status: a registrant who is now a Legend may not enter another bracket.
        $numList = implode(',', array_map('intval', $nums));
        $legendRefusal = $this->refuseLegendRows(
            "SELECT participant_id FROM " . DB_PREFIX . "participant
			 WHERE tournament_id = $tid AND bracket_id IS NULL AND participant_number IN ($numList)"
        );
        if ($legendRefusal !== null) {
            return $legendRefusal;
        }

        // Normalize the request to unique positive numbers, preserving first-seen order
        // (dedup is equivalent to the old per-row flow: a repeated number assigns once,
        // then hits the already-in-bracket skip).
        $order = [];
        $seen  = [];
        foreach ($nums as $num) {
            $num = (int)$num;
            if ($num <= 0 || isset($seen[$num])) {
                continue;
            }
            $seen[$num] = true;
            $order[] = $num;
        }

        $assigned = [];
        $txOut = $this->tnTransaction($tid, function () use ($order, $tid, $bid, $request, &$assigned) {
            // Per attempt: a retried transaction must not report the rolled-back attempt's rows.
            $assigned = [];
            // Re-checked under the tournament lock: the bracket may have started meanwhile.
            if (!in_array($this->bracketStatusNow($bid), ['setup', ''], true)) {
                return InvalidParameter('Participants can only be assigned while the bracket is in setup.');
            }
            if (!empty($order)) {
                $inList = implode(',', $order);
                // Numbers already in this bracket are skipped (set-based existence check).
                $existing = [];
                $ex = $this->q("SELECT participant_number FROM " . DB_PREFIX . "participant WHERE tournament_id = $tid AND bracket_id = $bid AND participant_number IN ($inList)");
                if ($ex) {
                    while ($ex->next()) {
                        $existing[(int)$ex->participant_number] = true;
                    }
                }
                $todo = array_values(array_filter($order, fn ($n) => !isset($existing[$n])));

                if (!empty($todo)) {
                    $todoList = implode(',', $todo);
                    // Clone the registration rows (bracket_id IS NULL) into this bracket in one
                    // INSERT...SELECT, carrying the warrior_level + griffon_level snapshots.
                    // INSERT IGNORE + UNIQUE(tournament_id, bracket_id, participant_number) makes
                    // this atomic vs. a concurrent request: a collision inserts 0 rows (benign skip).
                    $this->q(
                        "INSERT IGNORE INTO " . DB_PREFIX . "participant (tournament_id, bracket_id, alias, unit_id, park_id, kingdom_id, participant_number, warrior_level, griffon_level)
						 SELECT tournament_id, $bid, alias, unit_id, park_id, kingdom_id, participant_number, warrior_level, griffon_level
						 FROM " . DB_PREFIX . "participant
						 WHERE tournament_id = $tid AND bracket_id IS NULL AND participant_number IN ($todoList)"
                    );
                    // Copy the individual player links (mundane) for the just-cloned rows. The new
                    // entrant id is mapped from its source by the shared participant_number: the
                    // source is the unique registration row (bracket_id IS NULL) and the clone is
                    // unique per (tournament_id, bracket_id, participant_number).
                    $this->q(
                        "INSERT INTO " . DB_PREFIX . "participant_mundane (participant_id, mundane_id, tournament_id, bracket_id)
						 SELECT newp.participant_id, pm.mundane_id, $tid, $bid
						 FROM " . DB_PREFIX . "participant newp
						 JOIN " . DB_PREFIX . "participant srcp
						   ON srcp.tournament_id = $tid AND srcp.bracket_id IS NULL AND srcp.participant_number = newp.participant_number
						 JOIN " . DB_PREFIX . "participant_mundane pm ON pm.participant_id = srcp.participant_id
						 WHERE newp.tournament_id = $tid AND newp.bracket_id = $bid AND newp.participant_number IN ($todoList)"
                    );
                    // Read back the assigned ids for the response, reported in request order.
                    $map = [];
                    $rr = $this->q("SELECT participant_id, participant_number FROM " . DB_PREFIX . "participant WHERE tournament_id = $tid AND bracket_id = $bid AND participant_number IN ($todoList)");
                    if ($rr) {
                        while ($rr->next()) {
                            $map[(int)$rr->participant_number] = (int)$rr->participant_id;
                        }
                    }
                    foreach ($order as $n) {
                        if (!isset($existing[$n]) && isset($map[$n])) {
                            $assigned[] = ['ParticipantNumber' => $n, 'ParticipantId' => $map[$n]];
                        }
                    }
                }
            }
            if ($assigned) {
                $this->tnSetupEvent($tid, $bid, 'roster_changed', ['bracket_id' => $bid, 'assigned' => count($assigned)], $request);
            }
            return Success(true);
        });
        if ((int)($txOut['Status'] ?? 1) !== 0) {
            return $txOut;
        }
        $this->bustTournamentReportCache();
        return Success(['Assigned' => $assigned]);
    }

    /**
     * Bulk-remove registrants from a bracket by participant_number. Deletes the
     * per-bracket entrant rows (and their player links / team rows) but leaves the
     * tournament-level registration row intact. Allowed only while the bracket is
     * in 'setup'.
     */
    public function UnassignFromBracket($request)
    {
        if (!$this->check_auth($request)) {
            return NoAuthorization();
        }
        $tid  = (int)($request['TournamentId'] ?? 0);
        $bid  = (int)($request['BracketId'] ?? 0);
        $nums = $request['ParticipantNumbers'] ?? [];
        if (!valid_id($tid) || !valid_id($bid)) {
            return InvalidParameter('TournamentId and BracketId required');
        }
        if (!is_array($nums) || empty($nums)) {
            return InvalidParameter('ParticipantNumbers required');
        }

        $b = $this->q("SELECT tournament_id, status FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bid LIMIT 1");
        if (!$b || !$b->next() || (int)$b->tournament_id !== $tid) {
            return InvalidParameter('Bracket does not belong to this tournament.');
        }
        if ($b->status !== 'setup') {
            return InvalidParameter('Participants can only be removed while the bracket is in setup.');
        }

        $txOut = $this->tnTransaction($tid, function () use ($nums, $tid, $bid, $request) {
            // Re-checked under the tournament lock: the bracket may have started meanwhile.
            if (!in_array($this->bracketStatusNow($bid), ['setup', ''], true)) {
                return InvalidParameter('Participants can only be removed while the bracket is in setup.');
            }
            $this->tnSetupEvent($tid, $bid, 'roster_changed', ['bracket_id' => $bid, 'unassigned' => count($nums)], $request);
            foreach ($nums as $num) {
                $num = (int)$num;
                if ($num <= 0) {
                    continue;
                }
                $pids = [];
                $rows = $this->q("SELECT participant_id FROM " . DB_PREFIX . "participant WHERE tournament_id = $tid AND bracket_id = $bid AND participant_number = $num");
                if ($rows && $rows->size() > 0) {
                    while ($rows->next()) {
                        $pids[] = (int)$rows->participant_id;
                    }
                }
                foreach ($pids as $pid) {
                    if (!valid_id($pid)) {
                        continue;
                    }
                    $this->deleteTeamRows('participant_id', $pid);
                    $this->q("DELETE FROM " . DB_PREFIX . "participant_mundane WHERE participant_id = $pid");
                    $this->q("DELETE FROM " . DB_PREFIX . "participant WHERE participant_id = $pid AND tournament_id = $tid");
                }
            }
            return Success(true);
        });
        if ((int)($txOut['Status'] ?? 1) !== 0) {
            return $txOut;
        }
        $this->bustTournamentReportCache();
        return Success(true);
    }

    public function RegisterTeam($request)
    {
        // Legend status: refuse new participation by a Legend (upstream 2eaa0a702).
        $legendRefusal = $this->refuseLegendEntrants($request);
        if ($legendRefusal !== null) {
            return $legendRefusal;
        }

        if (!$this->check_auth($request)) {
            return NoAuthorization();
        }
        $tid  = (int)($request['TournamentId'] ?? 0);
        $name = trim($request['Name'] ?? '');
        $members = is_array($request['Members'] ?? null) ? $request['Members'] : [];
        if (!valid_id($tid)) {
            return InvalidParameter('TournamentId required');
        }
        if ($name === '') {
            return InvalidParameter('Team name required');
        }
        $hasMember = false;
        foreach ($members as $m) {
            if (valid_id($m['MundaneId'] ?? 0)) {
                $hasMember = true;
                break;
            }
        }
        if (!$hasMember) {
            return InvalidParameter('A team needs at least one member');
        }
        // One checked transaction: a failed statement or deadlock rolls the whole team back
        // (and retries), so a team is never reported registered without its rows.
        $out = $this->tnTransaction($tid, function () use ($tid, $name, $members, $request) {
            $res = $this->ensureTeam($tid, ['Name' => $name, 'Members' => $members]);
            // ensureTeam returns an error response on a one-player-one-team violation —
            // surface it unchanged (returned, it rolls the transaction back). Success returns a
            // bare ['TeamNumber'=>..] array with no Status key; the error path is
            // InvalidParameter() (Status=4), so a present, non-zero Status is the discriminator.
            if (isset($res['Status']) && (int)$res['Status'] !== 0) {
                return $res;
            }
            $this->tnSetupEvent($tid, 0, 'roster_changed', ['team_number' => (int)$res['TeamNumber']], $request);
            return Success($res);
        });
        if ((int)($out['Status'] ?? 1) !== 0) {
            return $out;
        }
        $this->bustTournamentReportCache();
        return $out;
    }

    public function GetRegisteredTeams($request)
    {
        $tid = (int)($request['TournamentId'] ?? 0);
        if (!valid_id($tid)) {
            return InvalidParameter('TournamentId required');
        }

        // Registration teams (bracket_id IS NULL), with their identity participant row.
        // INNER JOIN through the live identity row (same tournament) so orphaned team rows
        // whose participant no longer exists never surface as phantom teams.
        $r = $this->q(
            "SELECT pt.team_id, pt.team_number, pt.participant_id, pt.name,
			        p.warrior_level, p.griffon_level
			 FROM " . DB_PREFIX . "participant_teams pt
			 JOIN " . DB_PREFIX . "participant p ON p.participant_id = pt.participant_id AND p.tournament_id = pt.tournament_id
			 WHERE pt.tournament_id = $tid AND pt.bracket_id IS NULL
			 ORDER BY pt.team_number"
        );
        $teams = [];
        $byNum = [];
        $teamIdToIdx = [];
        if ($r !== false && $r->size() > 0) {
            while ($r->next()) {
                $row = [
                    'TeamId'        => (int)$r->team_id,
                    'TeamNumber'    => (int)$r->team_number,
                    'ParticipantId' => (int)$r->participant_id,
                    'Name'          => $r->name,
                    'WarriorLevel'  => (int)$r->warrior_level,
                    'GriffonLevel'  => (int)$r->griffon_level,
                    'Members'       => [],
                    'Brackets'      => [],
                ];
                $teams[] = $row;
                $byNum[(int)$r->team_number] = count($teams) - 1;
                $teamIdToIdx[(int)$r->team_id] = count($teams) - 1;
            }
        }
        if (empty($teams)) {
            return Success([]);
        }

        // Members per registration team.
        $teamIds = array_map(fn ($t) => $t['TeamId'], $teams);
        $inIds   = implode(',', array_map('intval', $teamIds));
        $mids = [];
        $rosterByTeam = [];
        $mr = $this->q(
            "SELECT ptm.team_id, ptm.mundane_id, mn.persona, mpark.name AS park_name
			 FROM " . DB_PREFIX . "participant_team_members ptm
			 LEFT JOIN " . DB_PREFIX . "mundane mn ON mn.mundane_id = ptm.mundane_id
			 LEFT JOIN " . DB_PREFIX . "park mpark ON mpark.park_id = mn.park_id
			 WHERE ptm.team_id IN ($inIds)"
        );
        if ($mr && $mr->size() > 0) {
            while ($mr->next()) {
                $mid = (int)$mr->mundane_id;
                if ($mid > 0) {
                    $mids[$mid] = true;
                }
                $rosterByTeam[(int)$mr->team_id][] = [
                    'MundaneId' => $mid, 'Persona' => $mr->persona ?? '',
                    'ParkName' => $mr->park_name ?? '', 'WarriorLevel' => 0,
                ];
            }
        }
        $awards = !empty($mids) ? $this->fetchAwardsForMundanes(array_keys($mids)) : [];
        foreach ($rosterByTeam as $teamId => $mList) {
            foreach ($mList as $idx => $m) {
                $mid = $m['MundaneId'];
                $mList[$idx]['WarriorLevel'] = isset($awards[$mid]) ? $this->warriorLevelFromAwards($awards[$mid]) : 0;
            }
            if (isset($teamIdToIdx[$teamId])) {
                $teams[$teamIdToIdx[$teamId]]['Members'] = $mList;
            }
        }

        // Bracket assignments per team_number (non-null bracket team rows joined to bracket).
        $br = $this->q(
            "SELECT pt.team_number AS num, b.bracket_id AS bid, b.style AS style
			 FROM " . DB_PREFIX . "participant_teams pt
			 JOIN " . DB_PREFIX . "participant p ON p.participant_id = pt.participant_id AND p.tournament_id = pt.tournament_id
			 JOIN " . DB_PREFIX . "bracket b ON b.bracket_id = pt.bracket_id AND b.tournament_id = pt.tournament_id
			 WHERE pt.tournament_id = $tid AND pt.bracket_id IS NOT NULL"
        );
        if ($br && $br->size() > 0) {
            while ($br->next()) {
                $num = (int)$br->num;
                if (isset($byNum[$num])) {
                    $teams[$byNum[$num]]['Brackets'][] = ['BracketId' => (int)$br->bid, 'BracketStyle' => $br->style];
                }
            }
        }
        return Success($teams);
    }

    public function AssignTeamToBracket($request)
    {
        if (!$this->check_auth($request)) {
            return NoAuthorization();
        }
        $tid  = (int)($request['TournamentId'] ?? 0);
        $bid  = (int)($request['BracketId'] ?? 0);
        $nums = $request['TeamNumbers'] ?? [];
        if (!valid_id($tid) || !valid_id($bid)) {
            return InvalidParameter('TournamentId and BracketId required');
        }
        if (!is_array($nums) || empty($nums)) {
            return InvalidParameter('TeamNumbers required');
        }

        $b = $this->q("SELECT tournament_id, status, participants FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bid LIMIT 1");
        if (!$b || !$b->next() || (int)$b->tournament_id !== $tid) {
            return InvalidParameter('Bracket does not belong to this tournament.');
        }
        if ($b->participants !== 'team') {
            return InvalidParameter('This bracket is not a team bracket.');
        }
        if ($b->status !== 'setup') {
            return InvalidParameter('Teams can only be assigned while the bracket is in setup.');
        }
        // Legend status: a team with a Legend on its roster may not enter another bracket.
        $numList = implode(',', array_map('intval', $nums));
        $legendRefusal = $this->refuseLegendRows(
            "SELECT participant_id FROM " . DB_PREFIX . "participant_teams
			 WHERE tournament_id = $tid AND bracket_id IS NULL AND team_number IN ($numList)"
        );
        if ($legendRefusal !== null) {
            return $legendRefusal;
        }

        $assigned = [];
        $txOut = $this->tnTransaction($tid, function () use ($nums, $tid, $bid, $request, &$assigned) {
            // Per attempt: a retried transaction must not report the rolled-back attempt's rows.
            $assigned = [];
            // Re-checked under the tournament lock: the bracket may have started meanwhile.
            if (!in_array($this->bracketStatusNow($bid), ['setup', ''], true)) {
                return InvalidParameter('Teams can only be assigned while the bracket is in setup.');
            }
            $this->tnSetupEvent($tid, $bid, 'roster_changed', ['bracket_id' => $bid, 'teams' => count($nums)], $request);
            foreach ($nums as $num) {
                $num = (int)$num;
                if ($num <= 0) {
                    continue;
                }
                $ex = $this->q("SELECT team_id FROM " . DB_PREFIX . "participant_teams WHERE tournament_id=$tid AND bracket_id=$bid AND team_number=$num LIMIT 1");
                if ($ex && $ex->next() && valid_id($ex->team_id)) {
                    continue;
                }
                $src = $this->q("SELECT team_id, participant_id, name FROM " . DB_PREFIX . "participant_teams WHERE tournament_id=$tid AND team_number=$num AND bracket_id IS NULL LIMIT 1");
                if (!$src || !$src->next() || !valid_id($src->team_id)) {
                    continue;
                }
                $srcTeamId = (int)$src->team_id;
                $srcPid    = (int)$src->participant_id;
                $teamName  = $src->name;
                $this->q(
                    "INSERT INTO " . DB_PREFIX . "participant (tournament_id, bracket_id, alias, unit_id, park_id, kingdom_id, participant_number, warrior_level, griffon_level)
					 SELECT tournament_id, $bid, alias, unit_id, park_id, kingdom_id, participant_number, warrior_level, griffon_level
					 FROM " . DB_PREFIX . "participant WHERE participant_id = $srcPid"
                );
                $newPid = (int)$this->db->GetLastInsertId();
                if (!valid_id($newPid)) {
                    return InvalidParameter('Team assignment failed.');
                }
                // INSERT IGNORE + UNIQUE(tournament_id, bracket_id, team_number) makes the
                // check-then-insert atomic: if a concurrent request already assigned this
                // team, the collision inserts 0 rows — drop the orphan participant clone
                // created just above and skip cleanly.
                $tins = $this->q(
                    "INSERT IGNORE INTO " . DB_PREFIX . "participant_teams (tournament_id, bracket_id, participant_id, name, team_number)
					 VALUES (:tid, :bid, :pid, :name, :num)",
                    [':tid' => $tid, ':bid' => $bid, ':pid' => $newPid, ':name' => $teamName, ':num' => $num]
                );
                if (!$tins || (int)$tins->Size() < 1) {
                    $this->q("DELETE FROM " . DB_PREFIX . "participant WHERE participant_id = $newPid");
                    continue;
                }
                $newTeamId = (int)$this->db->GetLastInsertId();
                if (!valid_id($newTeamId)) {
                    return InvalidParameter('Team assignment failed.');
                }
                $rows = $this->q("SELECT mundane_id FROM " . DB_PREFIX . "participant_team_members WHERE team_id = $srcTeamId");
                if ($rows && $rows->size() > 0) {
                    $mids = [];
                    while ($rows->next()) {
                        $mids[] = (int)$rows->mundane_id;
                    }
                    foreach ($mids as $mid) {
                        if (!valid_id($mid)) {
                            continue;
                        }
                        $this->q(
                            "INSERT IGNORE INTO " . DB_PREFIX . "participant_team_members (team_id, mundane_id, tournament_id) VALUES (:t, :m, :tid)",
                            [':t' => $newTeamId, ':m' => $mid, ':tid' => $tid]
                        );
                        $this->Player->clear();
                        $this->Player->participant_id = $newPid;
                        $this->Player->mundane_id     = $mid;
                        $this->Player->tournament_id  = $tid;
                        $this->Player->bracket_id     = $bid;
                        $this->txSave($this->Player);
                    }
                }
                $assigned[] = ['TeamNumber' => $num, 'TeamId' => $newTeamId, 'ParticipantId' => $newPid];
            }
            return Success(true);
        });
        if ((int)($txOut['Status'] ?? 1) !== 0) {
            return $txOut;
        }
        $this->bustTournamentReportCache();
        return Success(['Assigned' => $assigned]);
    }

    public function UnassignTeamFromBracket($request)
    {
        if (!$this->check_auth($request)) {
            return NoAuthorization();
        }
        $tid  = (int)($request['TournamentId'] ?? 0);
        $bid  = (int)($request['BracketId'] ?? 0);
        $nums = $request['TeamNumbers'] ?? [];
        if (!valid_id($tid) || !valid_id($bid)) {
            return InvalidParameter('TournamentId and BracketId required');
        }
        if (!is_array($nums) || empty($nums)) {
            return InvalidParameter('TeamNumbers required');
        }
        $b = $this->q("SELECT tournament_id, status FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bid LIMIT 1");
        if (!$b || !$b->next() || (int)$b->tournament_id !== $tid) {
            return InvalidParameter('Bracket does not belong to this tournament.');
        }
        if ($b->status !== 'setup') {
            return InvalidParameter('Teams can only be removed while the bracket is in setup.');
        }
        $txOut = $this->tnTransaction($tid, function () use ($nums, $tid, $bid, $request) {
            // Re-checked under the tournament lock: the bracket may have started meanwhile.
            if (!in_array($this->bracketStatusNow($bid), ['setup', ''], true)) {
                return InvalidParameter('Teams can only be removed while the bracket is in setup.');
            }
            $this->tnSetupEvent($tid, $bid, 'roster_changed', ['bracket_id' => $bid, 'teams' => count($nums)], $request);
            foreach ($nums as $num) {
                $num = (int)$num;
                if ($num <= 0) {
                    continue;
                }
                $rows = $this->q("SELECT team_id, participant_id FROM " . DB_PREFIX . "participant_teams WHERE tournament_id=$tid AND bracket_id=$bid AND team_number=$num");
                if ($rows && $rows->size() > 0) {
                    $pairs = [];
                    while ($rows->next()) {
                        $pairs[] = [(int)$rows->team_id, (int)$rows->participant_id];
                    }
                    foreach ($pairs as $pr) {
                        list($teamId, $pid) = $pr;
                        $this->q("DELETE FROM " . DB_PREFIX . "participant_team_members WHERE team_id = $teamId");
                        $this->q("DELETE FROM " . DB_PREFIX . "participant_teams WHERE team_id = $teamId");
                        if (valid_id($pid)) {
                            $this->q("DELETE FROM " . DB_PREFIX . "participant_mundane WHERE participant_id = $pid");
                            $this->q("DELETE FROM " . DB_PREFIX . "participant WHERE participant_id = $pid AND tournament_id = $tid");
                        }
                    }
                }
            }
            return Success(true);
        });
        if ((int)($txOut['Status'] ?? 1) !== 0) {
            return $txOut;
        }
        $this->bustTournamentReportCache();
        return Success(true);
    }

    public function UpdateTeam($request)
    {
        if (!$this->check_auth($request)) {
            return NoAuthorization();
        }
        $tid  = (int)($request['TournamentId'] ?? 0);
        $num  = (int)($request['TeamNumber'] ?? 0);
        $name = trim($request['Name'] ?? '');
        $members = is_array($request['Members'] ?? null) ? $request['Members'] : [];
        if (!valid_id($tid) || $num <= 0) {
            return InvalidParameter('TournamentId and TeamNumber required');
        }
        if ($name === '') {
            return InvalidParameter('Team name required');
        }
        // Roster edits blocked when the team is in a non-setup bracket; rename always allowed.
        $lock = $this->q(
            "SELECT COUNT(*) AS c FROM " . DB_PREFIX . "participant_teams pt
			 JOIN " . DB_PREFIX . "bracket b ON b.bracket_id = pt.bracket_id
			 WHERE pt.tournament_id = $tid AND pt.team_number = $num AND b.status <> 'setup'"
        );
        $locked = ($lock && $lock->next() && (int)$lock->c > 0);
        // Legend status: refuse adding a Legend to the roster. One already on it stays, so
        // the rest of the team can still be edited. A locked roster ignores Members.
        if (!$locked) {
            $current = [];
            $cr = $this->q(
                "SELECT tm.mundane_id FROM " . DB_PREFIX . "participant_teams pt
				 JOIN " . DB_PREFIX . "participant_team_members tm ON tm.team_id = pt.team_id
				 WHERE pt.tournament_id = $tid AND pt.team_number = $num AND pt.bracket_id IS NULL"
            );
            if ($cr) {
                while ($cr->next()) {
                    $current[(int)$cr->mundane_id] = true;
                }
            }
            $added = array_filter($members, fn ($m) => !isset($current[(int)($m['MundaneId'] ?? 0)]));
            $legendRefusal = $this->refuseLegendEntrants(['Members' => $added]);
            if ($legendRefusal !== null) {
                return $legendRefusal;
            }
        }
        $out = $this->tnTransaction($tid, function () use ($tid, $num, $name, $members, $locked, $request) {
            // Every bracket holding this team refreshes on other screens (name and roster).
            $tb = $this->q("SELECT DISTINCT bracket_id FROM " . DB_PREFIX . "participant_teams WHERE tournament_id = $tid AND team_number = $num AND bracket_id IS NOT NULL");
            $teamBids = [];
            while ($tb && $tb->next()) {
                $teamBids[] = (int)$tb->bracket_id;
            }
            $this->tnSetupEvent($tid, 0, 'roster_changed', ['team_number' => $num], $request);
            foreach ($teamBids as $tbid) {
                $this->tnSetupEvent($tid, $tbid, 'roster_changed', ['bracket_id' => $tbid, 'team_number' => $num], $request);
            }
            if ($locked) {
                $this->q("UPDATE " . DB_PREFIX . "participant_teams SET name = :n WHERE tournament_id = :t AND team_number = :num", [':n' => $name, ':t' => $tid, ':num' => $num]);
                $this->q(
                    "UPDATE " . DB_PREFIX . "participant p
					 JOIN " . DB_PREFIX . "participant_teams pt ON pt.participant_id = p.participant_id
					 SET p.alias = :n WHERE pt.tournament_id = :t AND pt.team_number = :num",
                    [':n' => $name, ':t' => $tid, ':num' => $num]
                );
                return Success(['TeamNumber' => $num, 'RosterLocked' => true]);
            }
            // Not locked: re-run ensureTeam (updates name + replaces registration roster).
            $res = $this->ensureTeam($tid, ['Name' => $name, 'Members' => $members, 'TeamNumber' => $num]);
            // One-player-one-team violation: surface unchanged (returned, it rolls back).
            // (Success is a bare array with no Status key; the error path is InvalidParameter()
            // with Status=4, so a present, non-zero Status is the reliable error discriminator.)
            if (isset($res['Status']) && (int)$res['Status'] !== 0) {
                return $res;
            }
            // Propagate name + roster to setup-bracket entrant team rows for this number.
            $setupRows = $this->q(
                "SELECT pt.team_id, pt.participant_id, pt.bracket_id FROM " . DB_PREFIX . "participant_teams pt
				 JOIN " . DB_PREFIX . "bracket b ON b.bracket_id = pt.bracket_id
				 WHERE pt.tournament_id = $tid AND pt.team_number = $num AND b.status = 'setup'"
            );
            $targets = [];
            if ($setupRows && $setupRows->size() > 0) {
                while ($setupRows->next()) {
                    $targets[] = [(int)$setupRows->team_id, (int)$setupRows->participant_id, (int)$setupRows->bracket_id];
                }
            }
            $srcMids = [];
            foreach ($members as $m) {
                $mid = (int)($m['MundaneId'] ?? 0);
                if (valid_id($mid)) {
                    $srcMids[] = $mid;
                }
            }
            foreach ($targets as $tg) {
                list($teamId, $pid, $bid) = $tg;
                $this->q("UPDATE " . DB_PREFIX . "participant SET alias = :n WHERE participant_id = :p", [':n' => $name, ':p' => $pid]);
                $this->q("UPDATE " . DB_PREFIX . "participant_teams SET name = :n WHERE team_id = :t", [':n' => $name, ':t' => $teamId]);
                $this->q("DELETE FROM " . DB_PREFIX . "participant_team_members WHERE team_id = $teamId");
                $this->q("DELETE FROM " . DB_PREFIX . "participant_mundane WHERE participant_id = $pid");
                foreach ($srcMids as $mid) {
                    $this->q("INSERT IGNORE INTO " . DB_PREFIX . "participant_team_members (team_id, mundane_id, tournament_id) VALUES (:t,:m,:tid)", [':t' => $teamId, ':m' => $mid, ':tid' => $tid]);
                    $this->Player->clear();
                    $this->Player->participant_id = $pid;
                    $this->Player->mundane_id = $mid;
                    $this->Player->tournament_id = $tid;
                    $this->Player->bracket_id = $bid;
                    $this->txSave($this->Player);
                }
            }
            return Success(['TeamNumber' => $num, 'RosterLocked' => false]);
        });
        if ((int)($out['Status'] ?? 1) === 0) {
            $this->bustTournamentReportCache();
        }
        return $out;
    }

    public function RemoveRegisteredTeam($request)
    {
        if (!$this->check_auth($request)) {
            return NoAuthorization();
        }
        $tid = (int)($request['TournamentId'] ?? 0);
        $num = (int)($request['TeamNumber'] ?? 0);
        if (!valid_id($tid) || $num <= 0) {
            return InvalidParameter('TournamentId and TeamNumber required');
        }
        $txOut = $this->tnTransaction($tid, function () use ($tid, $num, $request) {
            // Checked under the tournament lock: a bracket may have started meanwhile.
            $lock = $this->q(
                "SELECT COUNT(*) AS c FROM " . DB_PREFIX . "participant_teams pt
			 JOIN " . DB_PREFIX . "bracket b ON b.bracket_id = pt.bracket_id
			 WHERE pt.tournament_id = $tid AND pt.team_number = $num AND b.status NOT IN ('setup', '')"
            );
            if ($lock && $lock->next() && (int)$lock->c > 0) {
                return InvalidParameter('This team is in a bracket that has started. Remove it from that bracket first.');
            }
            $rows = $this->q("SELECT team_id, participant_id, bracket_id FROM " . DB_PREFIX . "participant_teams WHERE tournament_id=$tid AND team_number=$num");
            $pairs = [];
            $bids = [];
            if ($rows && $rows->size() > 0) {
                while ($rows->next()) {
                    $pairs[] = [(int)$rows->team_id, (int)$rows->participant_id];
                    if ((int)$rows->bracket_id > 0) {
                        $bids[(int)$rows->bracket_id] = true;
                    }
                }
            }
            $this->tnSetupEvent($tid, 0, 'roster_changed', ['team_number' => $num, 'removed' => true], $request);
            foreach (array_keys($bids) as $rbid) {
                $this->tnSetupEvent($tid, $rbid, 'roster_changed', ['bracket_id' => $rbid, 'team_number' => $num, 'removed' => true], $request);
            }
            foreach ($pairs as $pr) {
                list($teamId, $pid) = $pr;
                $this->q("DELETE FROM " . DB_PREFIX . "participant_team_members WHERE team_id = $teamId");
                $this->q("DELETE FROM " . DB_PREFIX . "participant_teams WHERE team_id = $teamId");
                if (valid_id($pid)) {
                    $this->q("DELETE FROM " . DB_PREFIX . "participant_mundane WHERE participant_id = $pid");
                    $this->q("DELETE FROM " . DB_PREFIX . "participant WHERE participant_id = $pid AND tournament_id = $tid");
                }
            }
            return Success(true);
        });
        if ((int)($txOut['Status'] ?? 1) !== 0) {
            return $txOut;
        }
        $this->bustTournamentReportCache();
        return Success(true);
    }

    /**
     * Tournament-level registration (individual). Creates the registration row
     * (bracket_id IS NULL) via ensureRegistrant; re-registering the same person
     * reuses the existing registration rather than creating a duplicate, and a name
     * already on the roster is refused when either entry has no linked player.
     * Saves run in tnTransaction, so two simultaneous posts cannot both insert.
     */
    public function RegisterParticipant($request)
    {
        // Legend status: refuse new participation by a Legend (upstream 2eaa0a702).
        $legendRefusal = $this->refuseLegendEntrants($request);
        if ($legendRefusal !== null) {
            return $legendRefusal;
        }

        if (!$this->check_auth($request)) {
            return NoAuthorization();
        }
        $tid = (int)($request['TournamentId'] ?? 0);
        if (!valid_id($tid)) {
            return InvalidParameter('TournamentId required');
        }
        $hasAlias   = strlen(trim($request['Alias'] ?? '')) > 0;
        $hasMundane = valid_id($request['MundaneId'] ?? 0);
        if (!$hasAlias && !$hasMundane) {
            return InvalidParameter('Registration requires an Alias or MundaneId');
        }
        $mid   = (int)($request['MundaneId'] ?? 0);
        $alias = trim($request['Alias'] ?? '');
        $out = $this->tnTransaction($tid, function () use ($tid, $mid, $alias, $request) {
            $taken = $this->registrantNameClash($tid, $mid, $alias);
            if ($taken > 0) {
                return InvalidParameter($alias . ' is already registered as #' . $taken
                    . '. If this is a different fighter, give them a different alias.');
            }
            $reg = $this->ensureRegistrant($tid, [
                'MundaneId' => $mid,
                'Alias'     => $alias,
                'UnitId'    => (int)($request['UnitId'] ?? 0),
                'ParkId'    => (int)($request['ParkId'] ?? 0),
                'KingdomId' => (int)($request['KingdomId'] ?? 0),
            ]);
            if (empty($reg['AlreadyRegistered'])) {
                $this->tnSetupEvent($tid, 0, 'roster_changed', ['participant_number' => (int)$reg['ParticipantNumber']], $request);
            }
            return Success($reg);
        });
        if ((int)($out['Status'] ?? 1) === 0) {
            $this->bustTournamentReportCache();
        }
        return $out;
    }

    /**
     * The roster number already using $alias when the new entry and the existing one
     * cannot be told apart (either has no linked player). 0 when there is no clash:
     * two different linked players may share a name, and a person already on the
     * roster is left to ensureRegistrant, which reuses their registration.
     */
    private function registrantNameClash(int $tournament_id, int $mundane_id, string $alias): int
    {
        if ($alias === '') {
            return 0;
        }
        if ($mundane_id > 0) {
            $own = $this->q(
                "SELECT participant_id FROM " . DB_PREFIX . "participant_mundane
				 WHERE tournament_id = $tournament_id AND mundane_id = $mundane_id LIMIT 1"
            );
            if ($own && $own->next()) {
                return 0;
            }
        }
        // An unlinked entry only clashes with a linked one here: unlinked + unlinked is the
        // same registration, which ensureRegistrant returns as AlreadyRegistered.
        $other = $mundane_id > 0 ? 'pm.mundane_id IS NULL' : 'pm.mundane_id IS NOT NULL';
        $r = $this->q(
            "SELECT p.participant_number FROM " . DB_PREFIX . "participant p
			 LEFT JOIN " . DB_PREFIX . "participant_mundane pm ON pm.participant_id = p.participant_id
			 WHERE p.tournament_id = $tournament_id AND p.bracket_id IS NULL AND p.participant_number > 0
			   AND p.alias = :a AND $other
			 ORDER BY p.participant_number LIMIT 1",
            [':a' => $alias]
        );
        return ($r && $r->next()) ? (int)$r->participant_number : 0;
    }

    /**
     * UpdateRegistrationStatus($request)
     * The roster's Withdraw / Reactivate. Sets the registration row, then applies the same
     * bracket logic as the bracket status menu (applyParticipantStatus) to every bracket the
     * person is in, in one transaction:
     *  - setup brackets: status only (Generate leaves them out);
     *  - running brackets: walkovers / forfeit (round-robin uses Mode, default 'forfeit');
     *  - complete/finalized brackets are left unchanged (their places stand);
     *  - Reactivate never lifts a bracket disqualification.
     * Request: Token, TournamentId, ParticipantNumber, Status (active|withdrawn), [Mode], [ActionId]
     * Returns Success(['ParticipantNumber','Status','Seq','Brackets' => [{BracketId, Outcome:
     *   'changed'|'unchanged'|'finished'|'disqualified'}]]).
     */
    public function UpdateRegistrationStatus($request)
    {
        if (!$this->check_auth($request)) {
            return NoAuthorization();
        }
        $tid    = (int)($request['TournamentId'] ?? 0);
        $num    = (int)($request['ParticipantNumber'] ?? 0);
        $status = $request['Status'] ?? '';
        if (!valid_id($tid) || $num <= 0) {
            return InvalidParameter('TournamentId and ParticipantNumber required');
        }
        if (!in_array($status, ['active', 'withdrawn'], true)) {
            return InvalidParameter('Invalid status');
        }
        // Legend status: withdrawing is always allowed; reactivating is new participation.
        if ($status === 'active') {
            $legendRefusal = $this->refuseLegendRows(
                "SELECT participant_id FROM " . DB_PREFIX . "participant WHERE tournament_id = $tid AND participant_number = $num"
            );
            if ($legendRefusal !== null) {
                return $legendRefusal;
            }
        }
        $mode = trim($request['Mode'] ?? '');
        if (!in_array($mode, ['forfeit', 'annul'], true)) {
            $mode = 'forfeit';
        }
        $actor_id  = (int)Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? '');
        $action_id = $this->requestActionId($request);

        $seq = 0;
        $out = $this->tnTransaction($tid, function () use ($tid, $num, $status, $mode, $request, $actor_id, $action_id, &$seq) {
            $this->q(
                "UPDATE " . DB_PREFIX . "participant SET status = :s WHERE tournament_id = :t AND participant_number = :n AND bracket_id IS NULL",
                [':s' => $status, ':t' => $tid, ':n' => $num]
            );
            $rows = $this->q("SELECT p.participant_id, p.bracket_id, p.status, b.status AS bstatus
				FROM " . DB_PREFIX . "participant p JOIN " . DB_PREFIX . "bracket b ON b.bracket_id = p.bracket_id
				WHERE p.tournament_id = $tid AND p.participant_number = $num
				ORDER BY p.bracket_id");
            $entries = [];
            while ($rows && $rows->next()) {
                $entries[] = [(int)$rows->participant_id, (int)$rows->bracket_id, (string)$rows->status, (string)$rows->bstatus];
            }
            $brackets = [];
            $n = 0;
            foreach ($entries as [$pid, $bid, $pstatus, $bstatus]) {
                if (in_array($bstatus, ['complete', 'finalized'], true)) {
                    $brackets[] = ['BracketId' => $bid, 'Outcome' => 'finished'];
                    continue;
                }
                // A bracket disqualification is the bracket's own ruling: a roster Withdraw
                // must not turn it into a withdrawal (which keeps a place), and Reactivate
                // must not lift it. Both leave it alone.
                if ($pstatus === 'disqualified') {
                    $brackets[] = ['BracketId' => $bid, 'Outcome' => 'disqualified'];
                    continue;
                }
                // Each bracket event gets its own derived ActionId (the unique key is per tournament).
                $aid = $action_id !== null ? substr($action_id, 0, 30) . ':' . (++$n) : null;
                $r = $this->applyParticipantStatus($bid, $tid, $pid, $status, $mode, $request, $actor_id, $aid);
                if ((int)($r['Status'] ?? 1) !== 0) {
                    return $r;
                }
                $entry = ['BracketId' => $bid, 'Outcome' => !empty($r['Detail']['Unchanged']) ? 'unchanged' : 'changed'];
                if ((string)($r['Detail']['Note'] ?? '') !== '') {
                    $entry['Note'] = (string)$r['Detail']['Note'];
                }
                $brackets[] = $entry;
            }
            $seq = $this->tnEmitEvent($tid, 0, 'registration_status', [
                'participant_number' => $num,
                'status'             => $status,
                'brackets'           => $brackets,
            ], $actor_id, $action_id);
            return Success(['ParticipantNumber' => $num, 'Status' => $status, 'Seq' => $seq, 'Brackets' => $brackets]);
        });

        if ((int)($out['Status'] ?? 1) === 0) {
            $this->bustTournamentReportCache();
            $this->tnPublishSeq($tid, $seq);
        }
        return $out;
    }

    /**
     * Remove a registrant entirely (registration row plus any bracket rows
     * sharing the participant_number). Blocked if the person is in any bracket
     * that has left 'setup' (active/complete/finalized) -- they must be removed
     * from that bracket first. Mirrors RemoveParticipant's multi-table cleanup
     * (deleteTeamRows + participant_mundane + participant) for each row.
     */
    public function RemoveRegistrant($request)
    {
        if (!$this->check_auth($request)) {
            return NoAuthorization();
        }
        $tid = (int)($request['TournamentId'] ?? 0);
        $num = (int)($request['ParticipantNumber'] ?? 0);
        if (!valid_id($tid) || $num <= 0) {
            return InvalidParameter('TournamentId and ParticipantNumber required');
        }

        $txOut = $this->tnTransaction($tid, function () use ($tid, $num, $request) {
            // Checked under the tournament lock: a bracket may have started meanwhile.
            $lock = $this->q(
                "SELECT COUNT(*) AS c FROM " . DB_PREFIX . "participant p
			 JOIN " . DB_PREFIX . "bracket b ON b.bracket_id = p.bracket_id
			 WHERE p.tournament_id = $tid AND p.participant_number = $num AND b.status NOT IN ('setup', '')"
            );
            if ($lock && $lock->next() && (int)$lock->c > 0) {
                return InvalidParameter('This participant is in a bracket that has started. Remove them from that bracket first.');
            }
            $pids = [];
            $bids = [];
            $rows = $this->q("SELECT participant_id, bracket_id FROM " . DB_PREFIX . "participant WHERE tournament_id = $tid AND participant_number = $num");
            if ($rows && $rows->size() > 0) {
                while ($rows->next()) {
                    $pids[] = (int)$rows->participant_id;
                    if ((int)$rows->bracket_id > 0) {
                        $bids[(int)$rows->bracket_id] = true;
                    }
                }
            }
            $this->tnSetupEvent($tid, 0, 'roster_changed', ['participant_number' => $num, 'removed' => true], $request);
            foreach (array_keys($bids) as $rbid) {
                $this->tnSetupEvent($tid, $rbid, 'roster_changed', ['bracket_id' => $rbid, 'participant_number' => $num, 'removed' => true], $request);
            }
            foreach ($pids as $pid) {
                if (!valid_id($pid)) {
                    continue;
                }
                // Mirror RemoveParticipant cleanup for each row sharing this number.
                $this->deleteTeamRows('participant_id', $pid);
                $this->q("DELETE FROM " . DB_PREFIX . "participant_mundane WHERE participant_id = $pid");
                $this->q("DELETE FROM " . DB_PREFIX . "participant WHERE participant_id = $pid AND tournament_id = $tid");
            }
            return Success(true);
        });
        if ((int)($txOut['Status'] ?? 1) !== 0) {
            return $txOut;
        }
        $this->bustTournamentReportCache();
        return Success(true);
    }


    /**
     * LinkRegistrant($request)
     * Links an entrant registered by name only (no ORK player) to their ORK player: the
     * registration row and every bracket row with the same number get the player link, so
     * results reach the player's profile. The entrant keeps their name. Refused when the
     * entrant is already linked, the player is already on this roster, or is a Legend.
     * Request: Token, TournamentId, ParticipantNumber, MundaneId.
     * Returns Success(['ParticipantNumber', 'MundaneId', 'Persona']).
     */
    public function LinkRegistrant($request)
    {
        if (!$this->check_auth($request)) {
            return NoAuthorization();
        }
        $tid = (int)($request['TournamentId'] ?? 0);
        $num = (int)($request['ParticipantNumber'] ?? 0);
        $mid = (int)($request['MundaneId'] ?? 0);
        if (!valid_id($tid) || $num <= 0 || !valid_id($mid)) {
            return InvalidParameter('TournamentId, ParticipantNumber and MundaneId required');
        }
        $legendRefusal = $this->refuseLegendEntrants(['MundaneId' => $mid]);
        if ($legendRefusal !== null) {
            return $legendRefusal;
        }
        $pr = $this->q("SELECT persona FROM " . DB_PREFIX . "mundane WHERE mundane_id = $mid LIMIT 1");
        if (!$pr || !$pr->next()) {
            return InvalidParameter('Player not found.');
        }
        $persona = trim((string)$pr->persona);
        [$park, $kingdom] = $this->resolveHomeScope($mid, 0, 0);
        $awards = $this->fetchAwardsForMundanes([$mid]);

        $out = $this->tnTransaction($tid, function () use ($tid, $num, $mid, $persona, $park, $kingdom, $awards, $request) {
            $rows = [];
            $r = $this->q("SELECT p.participant_id, p.bracket_id, b.status AS bstatus FROM " . DB_PREFIX . "participant p
				LEFT JOIN " . DB_PREFIX . "bracket b ON b.bracket_id = p.bracket_id
				WHERE p.tournament_id = $tid AND p.participant_number = $num");
            while ($r && $r->next()) {
                $rows[] = [(int)$r->participant_id, $r->bracket_id !== null ? (int)$r->bracket_id : 0, (string)$r->bstatus];
            }
            if (!$rows) {
                return InvalidParameter('Participant not found in this tournament.');
            }
            $ids = implode(',', array_map(fn ($x) => $x[0], $rows));
            $linked = $this->q("SELECT participant_id FROM " . DB_PREFIX . "participant_mundane WHERE participant_id IN ($ids) LIMIT 1");
            if ($linked && $linked->next()) {
                return InvalidParameter('#' . $num . ' is already linked to an ORK player.');
            }
            $dup = $this->q("SELECT p.participant_number FROM " . DB_PREFIX . "participant p
				JOIN " . DB_PREFIX . "participant_mundane pm ON pm.participant_id = p.participant_id
				WHERE p.tournament_id = $tid AND pm.mundane_id = $mid AND p.participant_number > 0 LIMIT 1");
            if ($dup && $dup->next()) {
                return InvalidParameter(($persona !== '' ? $persona : 'This player') . ' is already registered as #' . (int)$dup->participant_number . '.');
            }
            foreach ($rows as [$pid, $bid, $bstatus]) {
                $this->q("INSERT INTO " . DB_PREFIX . "participant_mundane (participant_id, mundane_id, tournament_id, bracket_id)
					VALUES ($pid, $mid, $tid, " . ($bid > 0 ? $bid : 'NULL') . ")");
                // The level snapshot drives seeding, so only rows not yet drawn take the player's.
                if ($bid === 0 || in_array($bstatus, ['setup', ''], true)) {
                    $this->snapshotParticipantLevels($pid, [$mid], $awards);
                }
            }
            // Home park and kingdom, where the name-only entry had none.
            $this->q("UPDATE " . DB_PREFIX . "participant SET park_id = :pk, kingdom_id = :k
				WHERE tournament_id = :t AND participant_number = :n AND park_id = 0", [':pk' => $park, ':k' => $kingdom, ':t' => $tid, ':n' => $num]);
            $this->tnSetupEvent($tid, 0, 'roster_changed', ['participant_number' => $num, 'linked' => $mid], $request);
            foreach ($rows as [$pid, $bid]) {
                if ($bid > 0) {
                    $this->tnSetupEvent($tid, $bid, 'roster_changed', ['bracket_id' => $bid, 'participant_id' => $pid, 'linked' => $mid], $request);
                }
            }
            return Success(['ParticipantNumber' => $num, 'MundaneId' => $mid, 'Persona' => $persona]);
        });
        if ((int)($out['Status'] ?? 1) === 0) {
            $this->bustTournamentReportCache();
        }
        return $out;
    }

    public function DeleteTournament($request)
    {
        $mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token']);
        if (!valid_id($mundane_id)) {
            return NoAuthorization();
        }

        $tournament_id = (int)$request['TournamentId'];
        $this->Tournament->clear();
        $this->Tournament->tournament_id = $tournament_id;
        if (!$this->Tournament->find()) {
            return InvalidParameter('Tournament not found.');
        }

        if (!$this->has_scope_edit($mundane_id, $this->Tournament->kingdom_id, $this->Tournament->park_id, $this->Tournament->event_id)) {
            return NoAuthorization();
        }

        // Cascade-delete child rows before removing the tournament itself
        $tid = (int)$tournament_id;
        $txOut = $this->tnTransaction($tid, function () use ($tid) {
            $this->deleteTeamRows('tournament_id', $tid);
            // Bracket-scoped child rows (keyed by bracket_id, no tournament_id column) must
            // be removed while the parent bracket rows still exist to resolve the subquery.
            $bracketSub = '(SELECT bracket_id FROM ' . DB_PREFIX . 'bracket WHERE tournament_id = ' . $tid . ')';
            $this->q('DELETE FROM ' . DB_PREFIX . 'point_score        WHERE bracket_id IN ' . $bracketSub);
            $this->q('DELETE FROM ' . DB_PREFIX . 'seed               WHERE bracket_id IN ' . $bracketSub);
            $this->q('DELETE FROM ' . DB_PREFIX . 'bracket_officiant  WHERE bracket_id IN ' . $bracketSub);
            $this->q('DELETE FROM ' . DB_PREFIX . 'match               WHERE tournament_id = ' . $tid);
            $this->q('DELETE FROM ' . DB_PREFIX . 'participant_mundane WHERE tournament_id = ' . $tid);
            $this->q('DELETE FROM ' . DB_PREFIX . 'participant         WHERE tournament_id = ' . $tid);
            $this->q('DELETE FROM ' . DB_PREFIX . 'bracket             WHERE tournament_id = ' . $tid);
            // Tournament-scoped live-collab + roster rows.
            $this->q('DELETE FROM ' . DB_PREFIX . 'tournament_reeve    WHERE tournament_id = ' . $tid);
            $this->q('DELETE FROM ' . DB_PREFIX . 'tournament_event    WHERE tournament_id = ' . $tid);
            $this->q('DELETE FROM ' . DB_PREFIX . 'tournament_seq      WHERE tournament_id = ' . $tid);
            $this->Tournament->delete();
            return Success(true);
        });
        if ((int)($txOut['Status'] ?? 1) !== 0) {
            return $txOut;
        }

        $this->bustTournamentReportCache();

        return Success($tournament_id);
    }

    public function GetMatches($request)
    {
        if (!valid_id($request['BracketId'] ?? 0) && !valid_id($request['TournamentId'] ?? 0)) {
            return InvalidParameter('BracketId or TournamentId required');
        }
        $where = $this->buildFilterWhere($request, 'm');

        // Participants linked to a player (a mundane) carry an empty participant.alias —
        // their real name lives in mundane.persona. COALESCE alias with the linked persona
        // so match tables never show blanks. The persona is looked up per side, not joined:
        // a team links several players to one participant and a join repeats the match.
        $persona = fn (string $column) => "(SELECT mnd.persona
						FROM " . DB_PREFIX . "participant_mundane pm
							JOIN " . DB_PREFIX . "mundane mnd ON mnd.mundane_id = pm.mundane_id
						WHERE pm.participant_id = m.$column
						ORDER BY pm.mundane_id LIMIT 1)";
        $sql = "SELECT m.*,
					COALESCE(NULLIF(p1.alias,''), " . $persona('participant_1_id') . ") AS participant1_alias,
					COALESCE(NULLIF(p2.alias,''), " . $persona('participant_2_id') . ") AS participant2_alias
				FROM " . DB_PREFIX . "match m
					LEFT JOIN " . DB_PREFIX . "participant p1 ON p1.participant_id = m.participant_1_id
					LEFT JOIN " . DB_PREFIX . "participant p2 ON p2.participant_id = m.participant_2_id
				WHERE 1 $where
				ORDER BY m.round + 0, m.`order`";
        $r = $this->q($sql);
        $matches = [];
        if ($r !== false && $r->size() > 0) {
            while ($r->next()) {
                $matches[] = [
                    'MatchId'           => (int)$r->match_id,
                    'TournamentId'      => (int)$r->tournament_id,
                    'BracketId'         => (int)$r->bracket_id,
                    'Round'             => $r->round,
                    'Match'             => $r->match,
                    'Order'             => (int)$r->order,
                    'Participant1Id'    => (int)$r->participant_1_id,
                    'Participant2Id'    => (int)$r->participant_2_id,
                    'Participant1Alias' => $r->participant1_alias,
                    'Participant2Alias' => $r->participant2_alias,
                    'Result'            => $r->result,
                    'Score'             => $r->score,
                    'Bouts'             => $r->bouts,
                    'BracketSide'       => $r->bracket_side,
                    'RingNumber'        => (int)$r->ring_number,
                    'Voided'            => (int)$r->voided,
                    'AutoResolved'      => (int)$r->auto_resolved,
                ];
            }
        }
        $this->decorateElimSlotStates($matches);
        $this->decorateMatchMeta($matches);
        return Success($matches);
    }

    /**
     * Adds to every row of $matches (needs whole brackets, as GetMatches by BracketId or
     * TournamentId returns them):
     *  - Counts (0|1): the row is a real match for "N matches" / "M of N played" counts. Byes,
     *    void rows, round-robin bye rows and the bye seat of an unpaired Swiss round are not;
     *    elimination matches still waiting for a fighter are; every ironman fight is.
     *  - ResetBlock (string): why Reset is refused for this result ('' = allowed). The same
     *    rules ResetMatch enforces (it checks this first), so the UI never re-derives them.
     *  - ResetAlso (string): what else a reset changes ("also removes the 3rd place match",
     *    "also redraws the round 3 pairings", ...), '' when nothing.
     */
    private function decorateMatchMeta(array &$matches): void
    {
        $byBracket = [];
        foreach ($matches as $i => $m) {
            $byBracket[$m['BracketId']][] = $i;
        }
        if (!$byBracket) {
            return;
        }
        $ids = implode(',', array_map('intval', array_keys($byBracket)));
        $meta = [];
        $br = $this->q("SELECT bracket_id, method, status FROM " . DB_PREFIX . "bracket WHERE bracket_id IN ($ids)");
        while ($br && $br->next()) {
            $meta[(int)$br->bracket_id] = ['method' => (string)$br->method, 'status' => (string)$br->status];
        }
        $pstat = [];
        $active = [];
        $pr = $this->q("SELECT participant_id, bracket_id, status FROM " . DB_PREFIX . "participant WHERE bracket_id IN ($ids)");
        while ($pr && $pr->next()) {
            $s = ((string)$pr->status === '') ? 'active' : (string)$pr->status;
            $pstat[(int)$pr->participant_id] = $s;
            if ($s === 'active') {
                $active[(int)$pr->bracket_id] = ($active[(int)$pr->bracket_id] ?? 0) + 1;
            }
        }
        foreach ($byBracket as $bid => $idx) {
            $method  = $meta[$bid]['method'] ?? '';
            $bstatus = $meta[$bid]['status'] ?? '';
            $rows = [];
            foreach ($idx as $i) {
                $rows[$matches[$i]['MatchId']] = $matches[$i];
            }
            $counts = $this->matchCountFlags($rows, $method, (int)($active[$bid] ?? 0));
            $reset  = $this->resetInfoForBracket((int)$bid, $method, $bstatus, $rows, $pstat);
            foreach ($idx as $i) {
                $id = $matches[$i]['MatchId'];
                $matches[$i]['Counts']     = $counts[$id] ?? 0;
                $matches[$i]['ResetBlock'] = $reset[$id]['block'] ?? '';
                $matches[$i]['ResetAlso']  = $reset[$id]['also'] ?? '';
            }
        }
    }

    /** Counts flag per match id of one bracket (see decorateMatchMeta). */
    private function matchCountFlags(array $rows, string $method, int $activeCount): array
    {
        $out = [];
        $swissEmptyRound = [];
        if ($method === 'swiss') {
            foreach ($rows as $m) {
                if ($m['BracketSide'] !== 'winners') {
                    continue;
                }
                $r = (int)$m['Round'];
                $swissEmptyRound[$r] = ($swissEmptyRound[$r] ?? true) && $m['Participant1Id'] <= 0 && $m['Participant2Id'] <= 0;
            }
        }
        $taken = [];
        foreach ($rows as $id => $m) {
            $both = $m['Participant1Id'] > 0 && $m['Participant2Id'] > 0;
            $res  = (string)$m['Result'];
            $c = 0;
            if ($m['Voided'] === 1) {
                $c = 0;
            } elseif ($method === 'ironman') {
                $c = $res !== '' ? 1 : 0;
            } elseif ($method === 'single' || $method === 'double') {
                $c = (($m['Slot1State'] ?? '') === 'bye' || ($m['Slot2State'] ?? '') === 'bye' || substr($res, -7) === '-is-bye'
                    || ($res !== '' && !$both)) ? 0 : 1;
            } elseif ($method === 'swiss' && $m['BracketSide'] === 'winners' && !empty($swissEmptyRound[(int)$m['Round']])) {
                // A round still to be paired: its pairs, not the seat that will be the bye.
                $r = (int)$m['Round'];
                $taken[$r] = ($taken[$r] ?? 0) + 1;
                $c = $taken[$r] <= intdiv($activeCount, 2) ? 1 : 0;
            } else {
                $c = $both ? 1 : 0;
            }
            $out[$id] = $c;
        }
        return $out;
    }

    /**
     * Reset eligibility of every decided match of one bracket: [match_id => ['block' => reason
     * or '', 'also' => what else changes or '']]. $rows: GetMatches rows keyed by match id
     * (with Slot states); $pstat: participant id => status. Mirrors ResetMatch /
     * resetMatchInternal / undoAutoDependents / swissClearLaterRounds.
     */
    private function resetInfoForBracket(int $bracket_id, string $method, string $bstatus, array $rows, array $pstat): array
    {
        $finished = in_array($bstatus, ['complete', 'finalized'], true);
        $name = function (array $m, int $pid): string {
            if ($pid === (int)$m['Participant1Id']) {
                return trim((string)$m['Participant1Alias']) !== '' ? (string)$m['Participant1Alias'] : 'that fighter';
            }
            return trim((string)$m['Participant2Alias']) !== '' ? (string)$m['Participant2Alias'] : 'that fighter';
        };
        $out = [];
        $isElim = ($method === 'single' || $method === 'double');
        $L = null;
        $byKey = [];
        $maxWR = 0;
        if ($isElim) {
            $wr1 = 0;
            foreach ($rows as $id => $m) {
                $byKey[$m['BracketSide'] . '|' . (int)$m['Round'] . '|' . (int)$m['Match']] = $id;
                if ($m['BracketSide'] === 'winners') {
                    $maxWR = max($maxWR, (int)$m['Round']);
                    if ((int)$m['Round'] === 1) {
                        $wr1++;
                    }
                }
            }
            $wr1 = max(1, $wr1);
            $wrRounds = max(1, (int)round(log($wr1 * 2, 2)));
            $L = [
                'method' => $method, 'wr1' => $wr1, 'wr_rounds' => $wrRounds,
                'lb_total' => ($method === 'double') ? ($wrRounds - 1) * 2 : 0,
                'drop' => ($method === 'double') ? $this->bracketDropMap($bracket_id) : 1,
            ];
        }
        $deps = function (int $id) use (&$rows, $L, $byKey): array {
            $m = $rows[$id];
            $side = (string)$m['BracketSide'];
            if (!in_array($side, ['winners', 'losers'], true)) {
                return [];
            }
            $dests = [$this->elimWinnerDest($L, $side, (int)$m['Round'], (int)$m['Match'])];
            if ($side === 'winners') {
                $dests[] = $this->elimLoserDest($L, (int)$m['Round'], (int)$m['Match']);
            }
            $o = [];
            foreach ($dests as $d) {
                if ($d !== null && isset($byKey[$d[0] . '|' . $d[1] . '|' . $d[2]])) {
                    $o[] = $byKey[$d[0] . '|' . $d[1] . '|' . $d[2]];
                }
            }
            return $o;
        };
        $involves = fn (array $m, array $ids) => (in_array((int)$m['Participant1Id'], $ids, true) && (int)$m['Participant1Id'] > 0)
            || (in_array((int)$m['Participant2Id'], $ids, true) && (int)$m['Participant2Id'] > 0);
        $decided = fn (array $m) => (string)$m['Result'] !== '' && $m['Voided'] !== 1;
        $pairLabel = fn (array $m) => trim((string)$m['Participant1Alias']) . ' v ' . trim((string)$m['Participant2Alias']);

        // Elimination guards of one match, recursing through the automatic results downstream
        // that a reset undoes first. Returns [block, also-parts].
        $elimCheck = function (int $id, int $depth) use (&$elimCheck, &$rows, $deps, $method, $maxWR, $involves, $decided, $pairLabel): array {
            $m = $rows[$id];
            $side = (string)$m['BracketSide'];
            $r = (int)$m['Round'];
            $ids = array_values(array_filter([(int)$m['Participant1Id'], (int)$m['Participant2Id']]));
            $also = [];
            if ($depth > 64) {
                return ['Cannot reset: the bracket is too deeply linked.', []];
            }
            if ($method === 'single' && $side === 'winners' && $maxWR >= 2 && $r === $maxWR - 1) {
                foreach ($rows as $t) {
                    if ($t['BracketSide'] === 'tiebreaker-3rd') {
                        // An automatic result there (a semifinal loser withdrew) was never fought:
                        // it goes with the reset like an unplayed 3rd place match.
                        if ((string)$t['Result'] !== '' && (int)$t['AutoResolved'] !== 1) {
                            return ['Reset the 3rd place match first: it was fought between the semifinal losers.', []];
                        }
                        $also['3rd'] = 'removes the 3rd place match';
                    }
                }
            }
            if ($method === 'double' && $side !== 'grand-final') {
                foreach ($rows as $g) {
                    // An automatic Grand Final (a finalist withdrew) was never fought: it is undone
                    // with this reset, like any automatic result further on.
                    if ($g['BracketSide'] === 'grand-final' && (string)$g['Result'] !== '' && (int)$g['AutoResolved'] !== 1 && $involves($g, $ids)) {
                        $gfName = (int)$g['Round'] > 1 ? 'Grand Final rematch' : 'Grand Final';
                        return ["The $gfName (" . $pairLabel($g) . ") with this fighter has a result. Reset the $gfName first.", []];
                    }
                }
            }
            if ($method === 'double' && $side === 'grand-final' && $r === 1) {
                foreach ($rows as $g) {
                    if ($g['BracketSide'] === 'grand-final' && (int)$g['Round'] > 1) {
                        if ((string)$g['Result'] !== '' && (int)$g['AutoResolved'] !== 1) {
                            return ['Reset the Grand Final rematch (' . $pairLabel($g) . ') first.', []];
                        }
                        $also['gf2'] = 'removes the Grand Final rematch';
                    }
                }
            }
            foreach ($deps($id) as $d) {
                $dm = $rows[$d];
                if ($dm['Voided'] === 1) {
                    // A void match passes nobody on: only automatic results past it are undone
                    // (and can block through their own guards); fought ones stay as they are.
                    foreach ($deps($d) as $dd) {
                        if ((string)$rows[$dd]['Result'] !== '' && (int)$rows[$dd]['AutoResolved'] === 1) {
                            [$blk, $a] = $elimCheck($dd, $depth + 1);
                            if ($blk !== '') {
                                return [$blk, []];
                            }
                        }
                    }
                    continue;
                }
                if ((string)$dm['Result'] === '') {
                    continue;
                }
                if ((int)$dm['AutoResolved'] === 1 || $dm['Participant1Id'] <= 0 || $dm['Participant2Id'] <= 0) {
                    [$blk, $a] = $elimCheck($d, $depth + 1);
                    if ($blk !== '') {
                        return [$blk, []];
                    }
                    $also = $also + $a;
                    $also['auto'] = 'undoes the automatic result after it';
                    continue;
                }
                $dWhere = $dm['BracketSide'] === 'losers' ? 'losers round ' . (int)$dm['Round']
                    : ($dm['BracketSide'] === 'grand-final' ? ((int)$dm['Round'] > 1 ? 'Grand Final rematch' : 'Grand Final') : 'round ' . (int)$dm['Round']);
                return ['A later match (' . $pairLabel($dm) . ', ' . $dWhere . ') already has a result. Reset that match first (latest first).', []];
            }
            return ['', $also];
        };

        foreach ($rows as $id => $m) {
            if ((string)$m['Result'] === '') {
                continue;
            }
            $p1 = (int)$m['Participant1Id'];
            $p2 = (int)$m['Participant2Id'];
            $side = (string)$m['BracketSide'];
            $r = (int)$m['Round'];
            $block = '';
            $also = [];
            if ($method === 'ironman') {
                $block = 'An ironman fight is taken back with Undo last fight on its ring.';
            } elseif ($m['Voided'] === 1) {
                $block = 'This match does not count (it was voided), so there is nothing to reset.';
            } elseif ($p1 <= 0 || $p2 <= 0) {
                $block = 'A bye has nothing to reset.';
            } else {
                $out1 = ($pstat[$p1] ?? 'active') !== 'active';
                $out2 = ($pstat[$p2] ?? 'active') !== 'active';
                $reopen = $finished ? 'reopen the bracket (Reopen bracket in its menu), then ' : '';
                if ((int)$m['AutoResolved'] === 1) {
                    [, $loser] = $this->resolveWinnerLoser((string)$m['Result'], $p1, $p2);
                    $who = $loser > 0 && ($pstat[$loser] ?? 'active') !== 'active' ? $loser : ($out1 ? $p1 : ($out2 ? $p2 : 0));
                    if ($who > 0) {
                        $nm = $name($m, $who);
                        $how = ($pstat[$who] ?? '') === 'disqualified' ? 'was disqualified' : 'withdrew';
                        $block = "This result was automatic: $nm $how. To undo it, {$reopen}set $nm back to Active in this bracket's status menu.";
                    } else {
                        $block = "This result was automatic (a fighter withdrew or was disqualified). To undo it, {$reopen}set that fighter back to Active in this bracket's status menu.";
                    }
                } elseif ($out1 || $out2) {
                    $who = $out1 ? $p1 : $p2;
                    $nm  = $name($m, $who);
                    $st  = ($pstat[$who] ?? '') === 'disqualified' ? 'disqualified' : 'withdrawn';
                    $block = "$nm is $st, so this match cannot be fought again. To correct it, {$reopen}set $nm back to Active, reset and record this match, then set them " . ucfirst($st) . ' again.';
                } elseif ($isElim) {
                    [$block, $also] = $elimCheck($id, 0);
                } elseif ($method === 'round-robin' || $method === 'swiss') {
                    if ($side === 'tiebreaker') {
                        // Mirrors laterFoughtTiebreaker: any fought later tiebreaker round blocks;
                        // an unfought one is removed with this reset.
                        $laterPending = false;
                        foreach ($rows as $t) {
                            if ($t['BracketSide'] !== 'tiebreaker' || (int)$t['Round'] <= $r) {
                                continue;
                            }
                            if ($decided($t) && (int)$t['AutoResolved'] !== 1) {
                                $block = self::TN_LATER_TIEBREAKER;
                            } else {
                                $laterPending = true;
                            }
                        }
                        if ($block === '' && $laterPending) {
                            $also['tb'] = 'removes the unplayed later tiebreaker round';
                        }
                    } else {
                        $tbPlayed = false;
                        $tbPending = false;
                        foreach ($rows as $t) {
                            if ($t['BracketSide'] === 'tiebreaker' && $t['Voided'] !== 1) {
                                // An automatic tiebreaker result (a withdrawn fighter's forfeit) is
                                // not "played": the reset removes it with the rest of the tiebreaker.
                                if ((string)$t['Result'] !== '' && (int)$t['AutoResolved'] !== 1) {
                                    $tbPlayed = true;
                                } else {
                                    $tbPending = true;
                                }
                            }
                        }
                        if ($tbPlayed) {
                            $block = 'A tiebreaker match has been played. Reset the tiebreaker first.';
                        }
                        if ($block === '' && $method === 'swiss') {
                            $fought = 0;
                            $later = [];
                            foreach ($rows as $t) {
                                $tr = (int)$t['Round'];
                                if ($t['BracketSide'] !== 'winners' || $tr <= $r) {
                                    continue;
                                }
                                if ($decided($t) && (int)$t['AutoResolved'] !== 1 && $t['Participant1Id'] > 0 && $t['Participant2Id'] > 0) {
                                    $fought = max($fought, $tr);
                                }
                                if ($t['Participant1Id'] > 0 || $t['Participant2Id'] > 0) {
                                    $later[$tr] = $tr;
                                }
                            }
                            if ($fought > 0) {
                                $block = "Round $fought already has results. Reset the later rounds first (latest round first), then this match.";
                            } elseif ($later) {
                                ksort($later);
                                $lr = array_values($later);
                                $last = array_pop($lr);
                                $also['redraw'] = 'redraws the round ' . ($lr ? implode(', ', $lr) . ' and ' : '') . $last . ' pairings';
                            }
                        }
                        if ($block === '' && $tbPending) {
                            $also['tb'] = 'removes the pending tiebreaker';
                        }
                    }
                }
            }
            $out[$id] = [
                'block' => $block,
                'also'  => ($block === '' && $also) ? 'also ' . implode(' and ', array_values($also)) : '',
            ];
        }
        return $out;
    }

    /**
     * Adds Slot1State / Slot2State to every match of a single/double bracket in $matches:
     * 'filled', 'awaiting' (the feeding match is still open) or 'bye' (nobody will ever
     * arrive). Other formats get 'filled' / 'awaiting' from the slot alone. The server's
     * own feeder map, so the UI never re-derives the drop mapping. Needs every match of a
     * bracket in the list (GetMatches by BracketId or TournamentId).
     */
    private function decorateElimSlotStates(array &$matches): void
    {
        $byBracket = [];
        foreach ($matches as $i => $m) {
            $byBracket[$m['BracketId']][] = $i;
        }
        if (!$byBracket) {
            return;
        }
        $methods = [];
        $mr = $this->q("SELECT bracket_id, method FROM " . DB_PREFIX . "bracket WHERE bracket_id IN (" . implode(',', array_map('intval', array_keys($byBracket))) . ")");
        while ($mr && $mr->next()) {
            $methods[(int)$mr->bracket_id] = (string)$mr->method;
        }
        foreach ($byBracket as $bid => $idx) {
            $method = $methods[$bid] ?? '';
            $states = [];
            if ($method === 'single' || $method === 'double') {
                $rows = [];
                foreach ($idx as $i) {
                    $m = $matches[$i];
                    $rows[$m['MatchId']] = [
                        'id' => $m['MatchId'], 'side' => (string)$m['BracketSide'], 'round' => (int)$m['Round'],
                        'match' => (int)$m['Match'], 'p1' => $m['Participant1Id'], 'p2' => $m['Participant2Id'],
                        'result' => (string)$m['Result'], 'voided' => $m['Voided'] === 1,
                    ];
                }
                $states = $this->elimSlotStates($rows, $this->elimLayout((int)$bid, $method));
            }
            foreach ($idx as $i) {
                $id = $matches[$i]['MatchId'];
                $matches[$i]['Slot1State'] = $states[$id][1] ?? ($matches[$i]['Participant1Id'] > 0 ? 'filled' : 'awaiting');
                $matches[$i]['Slot2State'] = $states[$id][2] ?? ($matches[$i]['Participant2Id'] > 0 ? 'filled' : 'awaiting');
                $matches[$i]['Rematch'] = 0;
            }
            // Swiss: flag a pairing of two fighters who already met in an earlier round (only
            // when no other pairing was possible), so the organiser can be told.
            if ($method === 'swiss') {
                $ord = $idx;
                usort($ord, fn ($x, $y) => [(int)$matches[$x]['Round'], $matches[$x]['Order']] <=> [(int)$matches[$y]['Round'], $matches[$y]['Order']]);
                $seen = [];
                foreach ($ord as $i) {
                    $m = $matches[$i];
                    $a = min($m['Participant1Id'], $m['Participant2Id']);
                    $b = max($m['Participant1Id'], $m['Participant2Id']);
                    if ($a <= 0 || $m['Voided'] === 1 || $m['BracketSide'] !== 'winners') {
                        continue;
                    }
                    $k = $a . '-' . $b;
                    if (isset($seen[$k]) && $seen[$k] < (int)$m['Round']) {
                        $matches[$i]['Rematch'] = 1;
                    }
                    $seen[$k] = min($seen[$k] ?? PHP_INT_MAX, (int)$m['Round']);
                }
            }
        }
    }

    // =========================================================================
    // Phase 3 — Bracket Generation & Match Result
    // =========================================================================

    /**
     * GenerateMatches($request)
     * Draws a bracket in setup and marks it active (drawBracket, in one transaction).
     *
     * Request: Token, TournamentId, BracketId, [ActionId]
     */
    public function GenerateMatches($request)
    {
        if (!$this->check_auth($request)) {
            return NoAuthorization();
        }

        $bracket_id    = (int)$request['BracketId'];
        $tournament_id = (int)$request['TournamentId'];
        if (!$this->bracketBelongsTo($bracket_id, $tournament_id)) {
            return InvalidParameter('Bracket does not belong to this tournament.');
        }

        return $this->drawInTransaction($tournament_id, $bracket_id, $request, false);
    }

    /**
     * RegenerateMatches($request)
     * Clears a bracket and draws it again in one transaction: when the new draw is refused
     * (too few active fighters, an empty team, ...) the matches and results there stay as
     * they were. A retry with the same ActionId returns the draw already made.
     *
     * Request: Token, TournamentId, BracketId, [ActionId]
     */
    public function RegenerateMatches($request)
    {
        if (!$this->check_auth($request)) {
            return NoAuthorization();
        }

        $bracket_id    = (int)($request['BracketId'] ?? 0);
        $tournament_id = (int)($request['TournamentId'] ?? 0);
        if (!$this->bracketBelongsTo($bracket_id, $tournament_id)) {
            return InvalidParameter('Bracket does not belong to this tournament.');
        }
        return $this->drawInTransaction($tournament_id, $bracket_id, $request, true);
    }

    /** Draws a bracket (after clearing it, with $clearFirst) in one transaction, then publishes it. */
    private function drawInTransaction(int $tournament_id, int $bracket_id, array $request, bool $clearFirst): array
    {
        $seq = 0;
        $out = $this->tnTransaction($tournament_id, function () use ($tournament_id, $bracket_id, $request, $clearFirst, &$seq) {
            if ($clearFirst) {
                $action_id = $this->requestActionId($request);
                if ($action_id !== null) {
                    $done = $this->q("SELECT event_id FROM " . DB_PREFIX . "tournament_event
						WHERE tournament_id = $tournament_id AND bracket_id = $bracket_id AND type = 'matches_generated' AND action_id = :aid", [':aid' => $action_id]);
                    if ($done && $done->next()) {
                        return Success($bracket_id);
                    }
                }
                // One event covers both steps: peers reload the bracket on matches_generated.
                $err = $this->clearBracketLocked($tournament_id, $bracket_id, (int)Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? ''), $action_id);
                if ($err !== null) {
                    return $err;
                }
            }
            return $this->drawBracket($tournament_id, $bracket_id, $request, $seq);
        });
        if ((int)($out['Status'] ?? 1) === 0) {
            $this->bustTournamentReportCache();
            $this->tnPublishSeq($tournament_id, $seq);
        }
        return $out;
    }

    /**
     * Why a bracket cannot be drawn ('' when it can). $drawn and $leftOut: split_draw_field
     * of its GetParticipants rows. GetDrawPlan reports the same text before anyone asks.
     */
    private static function drawRefusal(string $method, bool $teams, array $drawn, array $leftOut): string
    {
        $n       = count($leftOut);
        $outNote = $n > 0 ? ' (' . $n . ' withdrawn or disqualified ' . ($n === 1 ? 'fighter is' : 'fighters are') . ' left out of the draw)' : '';
        $min     = ($method === 'points') ? 1 : 2;
        if (count($drawn) < $min) {
            return 'Need at least ' . $min . ' active participant(s)' . $outNote;
        }
        if ($method === 'double' && count($drawn) < 3) {
            return 'Double elimination requires at least 3 active participants' . $outNote;
        }
        if ($teams) {
            foreach ($drawn as $team) {
                if (empty($team['Members'])) {
                    return 'Every team must have at least one member before generating.';
                }
            }
        }
        return '';
    }

    /**
     * The draw itself, inside the caller's transaction. The bracket, its status and its roster
     * are all read here, under the lock, so a fighter added or withdrawn meanwhile, or a
     * second Generate, is seen.
     */
    private function drawBracket(int $tournament_id, int $bracket_id, array $request, int &$seq): array
    {
        $this->q("SELECT bracket_id FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id FOR UPDATE");
        $this->Bracket->clear();
        $this->Bracket->bracket_id = $bracket_id;
        if (!$this->Bracket->find()) {
            return InvalidParameter('Bracket not found');
        }
        if (!in_array($this->Bracket->status, ['setup', '', null])) {
            return InvalidParameter('Cannot regenerate matches for an active bracket');
        }
        $genMethod = (string)$this->Bracket->method;
        $genRings  = max(1, (int)$this->Bracket->rings);
        $genTeam   = ($this->Bracket->participants === 'team');

        $pr = $this->GetParticipants(['BracketId' => $bracket_id, 'TournamentId' => $tournament_id]);
        if ($pr['Status'] != 0) {
            return $pr;
        }
        // A fighter withdrawn or disqualified before the draw (a no-show) is left out of a
        // drawn format, so nobody is paired against an empty seat that can never be recorded.
        // They stay on the roster: set them Active and Clear + Generate to draw them in.
        [$participants, $notDrawn] = self::split_draw_field($genMethod, $pr['Detail']);
        $leftOut = count($notDrawn);
        $refusal = self::drawRefusal($genMethod, $genTeam, $participants, $notDrawn);
        if ($refusal !== '') {
            return InvalidParameter($refusal);
        }

        // Seeding
        $seeding = $this->Bracket->seeding;
        $randomDraw = false; // Swiss round 1: seeded draws pair top half v bottom half
        $seedLate = false;   // hand-ordered draw: late entrants get the next seed numbers
        if ($seeding === 'manual' || $seeding === 'glicko2-manual') {
            // Seeded entrants in seed order; a late entrant (seed 0) is drawn after them,
            // in the order they were added.
            $seedLate = true;
            usort($participants, function ($a, $b) {
                $sa = (int)$a['Seed'];
                $sb = (int)$b['Seed'];
                return (($sa <= 0) <=> ($sb <= 0)) ?: ($sa <=> $sb) ?: ((int)$a['ParticipantId'] <=> (int)$b['ParticipantId']);
            });
        } elseif ($seeding === 'warrior') {
            // Order of the Warrior seeding.
            // Teams: sorted by cumulative WarriorLevel descending (higher = seed 1).
            // Individuals: sorted by warrior_seed_rank() descending (12=Sword Knight, 0=unranked).
            if ($this->Bracket->participants === 'team') {
                usort($participants, fn ($a, $b) => (int)$b['WarriorLevel'] <=> (int)$a['WarriorLevel']);
            } else {
                usort($participants, function ($a, $b) {
                    return $this->warrior_seed_rank($b) - $this->warrior_seed_rank($a);
                });
            }
        } elseif ($seeding === 'glicko2') {
            // Performance Score seeding: order by the Glicko-2 rating snapshot, highest
            // rating = top seed. Glicko-2 ratings are stored per org unit (ork_glicko2 is
            // keyed by park/kingdom/unit/team, NOT per player), so individuals are seeded by
            // their park's Performance Score as the best available proxy. Any participant
            // without a rating falls back to a DETERMINISTIC seed order — never a shuffle —
            // so this mode can no longer silently randomize.
            $this->seedByPerformanceScore($participants);
        } elseif ($seeding === 'random-manual' && $this->seedsWereReordered($bracket_id)) {
            // Random + Manual Adjust: once a reeve has dragged the roster into an order
            // (ReorderSeeds saves it to participant.seed and logs 'seeds_reordered'),
            // that order is the draw. Never adjusted: shuffle, as plain random does.
            $seedLate = true;
            usort($participants, function ($a, $b) {
                $sa = (int)$a['Seed'];
                $sb = (int)$b['Seed'];
                return (($sa <= 0) <=> ($sb <= 0)) ?: ($sa <=> $sb) ?: ((int)$a['ParticipantId'] <=> (int)$b['ParticipantId']);
            });
        } else {
            // random, random-manual with no saved order, and any unknown mode: randomize
            shuffle($participants);
            $randomDraw = true;
        }

        // A new draw always uses the current losers-bracket drop mapping.
        $this->dropMapMemo[$bracket_id] = self::TN_DROP_MAP;

        // Delete any previously generated matches for this bracket, and the per-draw
        // flags a previous draw left behind.
        $this->q("DELETE FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id");
        $this->q("UPDATE " . DB_PREFIX . "participant SET eliminated = 0 WHERE bracket_id = $bracket_id");
        $this->q("UPDATE " . DB_PREFIX . "bracket SET tiebreaker_declined = 0 WHERE bracket_id = $bracket_id");

        // #96: Re-freeze each individual entrant's warrior/griffon snapshot from current
        // awards at the moment seeding locks, using the same source as the rest of the
        // module (fetchAwardsForMundanes + warriorLevelFromAwards/griffonLevelFromAwards),
        // so standings/reports read an authoritative lock-time value rather than a stale
        // registration-time one. Teams keep their assign-time summed snapshot. This runs
        // after the in-memory seeding sort above, so it never alters seed order.
        if (!$genTeam) {
            $genMids = [];
            foreach ($participants as $gp) {
                $gmid = (int)($gp['MundaneId'] ?? 0);
                if ($gmid > 0) {
                    $genMids[$gmid] = true;
                }
            }
            if (!empty($genMids)) {
                $genAwards = $this->fetchAwardsForMundanes(array_keys($genMids));
                // Collect the frozen snapshot per participant, then flush it as a single
                // CASE-based bulk UPDATE (chunked) rather than one round trip per entrant —
                // a large field otherwise costs 128-256 sequential UPDATEs inside this tx.
                $snap = [];
                foreach ($participants as $gp) {
                    $gmid = (int)($gp['MundaneId'] ?? 0);
                    $gpid = (int)($gp['ParticipantId'] ?? 0);
                    if ($gmid <= 0 || $gpid <= 0) {
                        continue;
                    }
                    $snap[$gpid] = [
                        'wl' => isset($genAwards[$gmid]) ? (int)$this->warriorLevelFromAwards($genAwards[$gmid]) : 0,
                        'gl' => isset($genAwards[$gmid]) ? (int)$this->griffonLevelFromAwards($genAwards[$gmid]) : 0,
                    ];
                }
                // participant_id keys and level values are all (int)-cast above, so inlining
                // them here is injection-safe (mysql_real_escape_string is a no-op shim).
                foreach (array_chunk($snap, 200, true) as $chunk) {
                    $wlCase = '';
                    $glCase = '';
                    $ids    = [];
                    foreach ($chunk as $pid => $lv) {
                        $pid     = (int)$pid;
                        $wlCase .= " WHEN $pid THEN " . (int)$lv['wl'];
                        $glCase .= " WHEN $pid THEN " . (int)$lv['gl'];
                        $ids[]   = $pid;
                    }
                    $this->q(
                        "UPDATE " . DB_PREFIX . "participant
							 SET warrior_level = CASE participant_id$wlCase ELSE warrior_level END,
							     griffon_level = CASE participant_id$glCase ELSE griffon_level END
							 WHERE participant_id IN (" . implode(',', $ids) . ")"
                    );
                }
            }
        }

        // A late entrant in a hand-ordered draw (seed 0) is drawn after the seeded
        // fighters: give them the next seed numbers so their seed shows as a number.
        if ($seedLate) {
            $nextSeed = 0;
            foreach ($participants as $sp) {
                $nextSeed = max($nextSeed, (int)($sp['Seed'] ?? 0));
            }
            foreach ($participants as $sp) {
                if ((int)($sp['Seed'] ?? 0) <= 0 && (int)($sp['ParticipantId'] ?? 0) > 0) {
                    $this->q("UPDATE " . DB_PREFIX . "participant SET seed = " . (++$nextSeed) . " WHERE participant_id = " . (int)$sp['ParticipantId'] . " AND bracket_id = $bracket_id");
                }
            }
        }

        // Dispatch on method (bracket format: single, double, swiss, round-robin, ironman)
        $method = $genMethod;
        $rings  = $genRings;

        if ($method === 'single') {
            $this->generate_single_elim($bracket_id, $tournament_id, $participants);
        } elseif ($method === 'double') {
            $this->generate_double_elim($bracket_id, $tournament_id, $participants);
        } elseif ($method === 'swiss') {
            $this->generate_swiss($bracket_id, $tournament_id, $participants, $rings, $randomDraw);
        } elseif ($method === 'round-robin') {
            $this->generate_round_robin($bracket_id, $tournament_id, $participants);
        } elseif ($method === 'ironman') {
            $this->generate_ironman($bracket_id, $tournament_id, $participants, $rings);
        } elseif ($method === 'points') {
            $this->generate_points($bracket_id, $tournament_id, $participants);
        } else {
            // unknown: single elim as fallback
            $this->generate_single_elim($bracket_id, $tournament_id, $participants);
        }

        // Mark bracket active — conditional on it still being in setup. 0 affected rows means
        // a concurrent writer moved it out of setup after our lock check (belt-and-suspenders
        // against the FOR UPDATE above); treat that as a conflict and roll back.
        $flip = $this->q("UPDATE " . DB_PREFIX . "bracket SET status = 'active' WHERE bracket_id = $bracket_id AND status IN ('setup','')");
        if (!$flip || $flip->size() === 0) {
            return InvalidParameter('Cannot regenerate matches for an active bracket');
        }

        // Single/double: settle byes (and any cascade) so the board opens ready to play.
        if ($method === 'single' || $method === 'double') {
            $sErr = $this->settleElimination($bracket_id, $tournament_id);
            if ($sErr !== null) {
                return InvalidParameter($sErr);
            }
        }

        $actor_id  = (int)Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? '');
        $action_id = $this->requestActionId($request);
        $seq = $this->tnEmitEvent($tournament_id, $bracket_id, 'matches_generated', [
            'bracket_id' => $bracket_id,
            'drop_map'   => self::TN_DROP_MAP,
            'left_out'   => $leftOut,
        ], $actor_id, $action_id);
        return Success($bracket_id);
    }

    /**
     * PostMatchResult($request)
     * Records a match result, advances winner to next round slot, routes loser
     * in double-elim, marks participants eliminated, and checks bracket completion.
     *
     * Request: Token, TournamentId, MatchId, Score, and Result — one of:
     *   1-wins | 2-wins | tie | forfeit | disqualified |
     *   1-forfeits | 2-forfeits | 1-is-disqualified | 2-is-disqualified
     * (directional forfeit/DQ forms are resolved by resolveWinnerLoser).
     */
    public function PostMatchResult($request)
    {
        if (!$this->can_run_brackets($request)) {
            return NoAuthorization();
        }

        $match_id      = (int)$request['MatchId'];
        $tournament_id = (int)$request['TournamentId'];
        $result        = trim($request['Result'] ?? '');
        $score         = substr(trim($request['Score']  ?? ''), 0, 64);
        $action_id = $this->requestActionId($request);
        $actor_id  = (int)Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? '');
        // The two fighters the reeve was looking at (optional for older clients). A mismatch
        // means another device changed the match since this screen was drawn.
        $seen1 = isset($request['Participant1Id']) && $request['Participant1Id'] !== '' ? (int)$request['Participant1Id'] : null;
        $seen2 = isset($request['Participant2Id']) && $request['Participant2Id'] !== '' ? (int)$request['Participant2Id'] : null;

        if (!in_array($result, ['1-wins', '2-wins', 'tie', 'forfeit', 'disqualified', '1-forfeits', '2-forfeits', '1-is-disqualified', '2-is-disqualified'], true)) {
            return InvalidParameter('Invalid result value');
        }

        // Sanitize and store bout series
        $bouts_raw = trim($request['Bouts'] ?? '');
        $bouts_arr = json_decode($bouts_raw, true);
        if (!is_array($bouts_arr)) {
            $bouts_arr = [];
        }
        $bouts_count_pre = count($bouts_arr);
        $bouts_arr = array_values(array_filter(array_map(function ($b) {
            return ($b === '1' || $b === '2' || $b === 1 || $b === 2) ? (string)$b : null;
        }, $bouts_arr)));
        // Reject input that contained bout entries but none were valid '1'/'2' values.
        // An explicitly empty array ([]) is still accepted — it just records no bouts.
        if ($bouts_count_pre > 0 && count($bouts_arr) === 0) {
            return InvalidParameter('Bouts data contained no valid entries');
        }
        $seq = 0;
        $out = $this->tnTransaction($tournament_id, function () use (
            $match_id,
            $tournament_id,
            $result,
            $score,
            $bouts_arr,
            $seen1,
            $seen2,
            $actor_id,
            $action_id,
            &$seq
        ) {
            $r = $this->q("SELECT * FROM " . DB_PREFIX . "match WHERE match_id = $match_id AND tournament_id = $tournament_id");
            if (!$r || !$r->next()) {
                return InvalidParameter('Match not found');
            }
            $bracket_id = (int)$r->bracket_id;
            $p1_id      = (int)$r->participant_1_id;
            $p2_id      = (int)$r->participant_2_id;

            $bstat = $this->q("SELECT status, method, best_of FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id");
            if (!$bstat || !$bstat->next()) {
                return InvalidParameter('Bracket not found');
            }
            $bracket_method = (string)$bstat->method;
            // The bouts entered must agree with the result (a forfeit or DQ carries no bout rule).
            $boutsWrong = self::boutsContradiction($result, $bouts_arr, (int)$bstat->best_of);
            if ($boutsWrong !== '') {
                return InvalidParameter($boutsWrong);
            }
            if ((string)$bstat->status === 'finalized') {
                return InvalidParameter('Cannot record results on a finalized bracket');
            }
            if ((string)$bstat->status === 'complete') {
                return InvalidParameter('This bracket is complete. Reset a match to reopen it before recording.');
            }

            // A tie leaves no winner to advance, so it is only valid where advancement does not
            // depend on a winner (round-robin/swiss/points).
            if ($result === 'tie' && !in_array($bracket_method, ['round-robin', 'swiss', 'points'], true)) {
                return InvalidParameter('A tie cannot be recorded in an elimination bracket — it would leave no winner to advance.');
            }

            if ((string)$r->result !== '') {
                return InvalidParameter('Match result has already been recorded');
            }
            if ((int)$r->voided === 1) {
                return $this->staleMatch('This match was voided. Check the fighters and record again.');
            }
            // Both sides must hold a fighter, and the fighters the reeve saw must still be there.
            if ($p1_id <= 0 || $p2_id <= 0) {
                return $this->staleMatch('This match is still waiting for a fighter. Nothing was saved.');
            }
            if (($seen1 !== null && $seen1 !== $p1_id) || ($seen2 !== null && $seen2 !== $p2_id)) {
                return $this->staleMatch('This match changed. Check the fighters and record again.');
            }
            if ($p1_id === $p2_id) {
                return InvalidParameter('Invalid match: same participant on both sides');
            }

            // Verify neither participant is withdrawn or disqualified
            $status_r = $this->q("SELECT participant_id, status FROM " . DB_PREFIX . "participant WHERE participant_id IN ($p1_id, $p2_id) AND status NOT IN ('active', '')");
            $outIds = [];
            while ($status_r && $status_r->next()) {
                $outIds[(int)$status_r->participant_id] = (string)$status_r->status;
            }
            if ($outIds) {
                // A match left open against a withdrawn / disqualified fighter (an older
                // tiebreaker drawn with them in it, or any match the automatic pass missed):
                // settle it now, as the status change would have, instead of a dead end.
                if ($bracket_method === 'round-robin') {
                    $this->resolveRoundRobinWithdrawals($bracket_id, $tournament_id);
                } elseif (in_array($bracket_method, ['single', 'double', 'swiss'], true)) {
                    if ($bracket_method === 'swiss' && count($outIds) === 2) {
                        $this->q("UPDATE " . DB_PREFIX . "match SET voided = 1 WHERE match_id = $match_id AND (result IS NULL OR result = '')");
                        $this->swissAdvance($bracket_id, $tournament_id, (int)$r->round);
                    }
                    $wErr = $this->resolveEliminationWalkovers($bracket_id, $tournament_id);
                    if ($wErr !== null) {
                        return InvalidParameter($wErr);
                    }
                }
                $names = implode(' and ', array_map(fn ($pid) => $this->participantName($pid) . ' is ' . $outIds[$pid], array_keys($outIds)));
                $now = $this->q("SELECT result, voided FROM " . DB_PREFIX . "match WHERE match_id = $match_id");
                if ($now && $now->next() && ((string)$now->result !== '' || (int)$now->voided === 1)) {
                    if ((int)$now->voided === 1) {
                        $msg = "Not recorded: $names, so this match does not count (void).";
                    } else {
                        [$w] = $this->resolveWinnerLoser((string)$now->result, $p1_id, $p2_id);
                        $msg = "Not recorded as entered: $names, so " . ($w > 0 ? $this->participantName($w) . ' wins this match automatically.' : 'this match was settled automatically.');
                    }
                    $seq = $this->tnEmitEvent($tournament_id, $bracket_id, 'match_settled', [
                        'match_id' => $match_id,
                    ], $actor_id, $action_id);
                    return Success(['MatchId' => $match_id, 'Seq' => $seq, 'Settled' => $msg]);
                }
                return $this->staleMatch("Cannot record this match: $names. Set them back to Active first, or leave the match to be settled.");
            }

            $upd = $this->q(
                "UPDATE " . DB_PREFIX . "match SET result = :result, score = :score, bouts = :bouts, auto_resolved = 0 WHERE match_id = :match_id AND (result IS NULL OR result = '')",
                [':result' => $result, ':score' => $score, ':bouts' => json_encode($bouts_arr) ?: '[]', ':match_id' => $match_id]
            );
            if (!$upd || (int)$upd->size() === 0) {
                return InvalidParameter('Match result has already been recorded');
            }

            // Run the shared bracket-advancement engine for the recorded result.
            $advErr = $this->applyAdvancement($bracket_id, $tournament_id, $match_id);
            if ($advErr !== null) {
                return InvalidParameter($advErr);
            }

            // Elimination/Swiss: walkovers, byes and completion after the advancement.
            if (in_array($bracket_method, ['single', 'double', 'swiss'], true)) {
                $wErr = $this->resolveEliminationWalkovers($bracket_id, $tournament_id);
                if ($wErr !== null) {
                    return InvalidParameter($wErr);
                }
            }

            $seq = $this->tnEmitEvent($tournament_id, $bracket_id, 'match_result', [
                'match_id' => $match_id,
                'result'   => $result,
                'score'    => $score,
            ], $actor_id, $action_id);
            return Success(['MatchId' => $match_id, 'Seq' => $seq]);
        });

        if ((int)($out['Status'] ?? 1) === 0) {
            $this->bustTournamentReportCache();
            $this->tnPublishSeq($tournament_id, $seq);
        }
        return $out;
    }

    /**
     * Why the bouts entered contradict the result, or '' when they agree. A plain win needs
     * the winner ahead on bouts, and no more bout wins than the best-of takes to clinch
     * (best of 3: 2); a tie needs level bouts. No bouts at all is the reeve's call (Quick
     * Win), and a series still short of the clinch (time ran out at 1-0) stands. Forfeit and
     * disqualification results carry no bout rule. Mirrored in the Record Result sheet.
     */
    private static function boutsContradiction(string $result, array $bouts, int $bestOf): string
    {
        if (!$bouts) {
            return '';
        }
        $b1 = count(array_filter($bouts, fn ($b) => (string)$b === '1'));
        $b2 = count($bouts) - $b1;
        if ($result === 'tie') {
            return $b1 === $b2 ? ''
                : 'The bouts entered show a winner (' . max($b1, $b2) . '-' . min($b1, $b2) . '), not a tie. Pick the winner, or clear the bouts to record a tie.';
        }
        if ($result !== '1-wins' && $result !== '2-wins') {
            return '';
        }
        [$w, $l] = ($result === '1-wins') ? [$b1, $b2] : [$b2, $b1];
        if ($l > $w) {
            return 'The bouts entered show the other fighter winning ' . $l . '-' . $w . '. Clear the bouts or pick the other fighter.';
        }
        if ($l === $w) {
            return 'The bouts entered are level (' . $w . '-' . $l . '), so they do not show a winner. Add the deciding bout, or clear the bouts to record the winner without them.';
        }
        $need = intdiv(max(1, $bestOf), 2) + 1;
        if ($w > $need) {
            return 'Best of ' . max(1, $bestOf) . ' is won with ' . $need . ' bout' . ($need === 1 ? '' : 's') . ', but the bouts entered give the winner ' . $w . '. Check the bouts, or clear them.';
        }
        return '';
    }

    /**
     * Refusal for a result posted against a match that changed under the reeve (another
     * device reset or re-recorded it, or a slot is empty). 'Stale' tells the client to
     * close its result bar and redraw the bracket; nothing was saved.
     */
    private function staleMatch(string $message): array
    {
        $r = InvalidParameter($message);
        $r['Stale'] = true;
        return $r;
    }

    // =========================================================================
    // Elimination bracket shape: where winners and losers go, and which slots are dead
    // =========================================================================

    /** Per-request memo of each bracket's losers-bracket drop mapping (1 = legacy, 2, 3 = current). */
    private array $dropMapMemo = [];

    /** Drop mapping every new double-elimination draw is made with (see elimLoserDest). */
    public const TN_DROP_MAP = 3;

    /**
     * Losers-bracket drop mapping a double-elimination draw was generated with. Draws made
     * before version 2 pair winners-round-1 losers as (1 v last, 2 v last-1, ...), which
     * makes losers round 2 replay winners round 1 (S4 v S5 again). Version 2 pairs adjacent
     * winners-round-1 matches (1 v 2, 3 v 4, ...), so the reversed round-2 drop never meets a
     * round-1 opponent again, but it reverses every later drop too, and two reversals cancel
     * out: from 17 fighters a winners-round-2 pairing can meet again in losers round 4.
     * Version 3 alternates the later drops (elimLoserDest). Recorded in the matches_generated
     * event so a draw already in play keeps the mapping it started with.
     */
    private function bracketDropMap(int $bracket_id): int
    {
        if (isset($this->dropMapMemo[$bracket_id])) {
            return $this->dropMapMemo[$bracket_id];
        }
        $r = $this->q("SELECT payload FROM " . DB_PREFIX . "tournament_event
			WHERE bracket_id = $bracket_id AND type = 'matches_generated' ORDER BY seq DESC LIMIT 1");
        $p = ($r && $r->next()) ? json_decode((string)$r->payload, true) : null;
        $v = is_array($p) ? max(1, min(self::TN_DROP_MAP, (int)($p['drop_map'] ?? 1))) : 1;
        return $this->dropMapMemo[$bracket_id] = $v;
    }

    /** Shape of a single/double bracket: winners round-1 size, round counts, drop mapping. */
    private function elimLayout(int $bracket_id, string $method): array
    {
        $r   = $this->q("SELECT COUNT(*) AS cnt FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'winners' AND round = 1");
        $wr1 = max(1, ($r && $r->next()) ? (int)$r->cnt : 1);
        $wrRounds = max(1, (int)round(log($wr1 * 2, 2)));
        return [
            'method'    => $method,
            'wr1'       => $wr1,
            'wr_rounds' => $wrRounds,
            'lb_total'  => ($method === 'double') ? ($wrRounds - 1) * 2 : 0,
            'drop'      => ($method === 'double') ? $this->bracketDropMap($bracket_id) : 1,
        ];
    }

    /** Where the winner of (side, round, match) goes: [side, round, match, slot 1|2], or null. */
    private function elimWinnerDest(array $L, string $side, int $round, int $m): ?array
    {
        if ($side === 'winners') {
            if ($round < $L['wr_rounds']) {
                return ['winners', $round + 1, (int)ceil($m / 2), ($m % 2 === 1) ? 1 : 2];
            }
            return ($L['method'] === 'double') ? ['grand-final', 1, 1, 1] : null;
        }
        if ($side === 'losers' && $L['method'] === 'double') {
            if ($round < $L['lb_total']) {
                if ($round % 2 === 1) {
                    return ['losers', $round + 1, $m, 1];
                }
                return ['losers', $round + 1, (int)ceil($m / 2), ($m % 2 === 1) ? 1 : 2];
            }
            return ['grand-final', 1, 1, 2];
        }
        return null;
    }

    /** Where the loser of winners (round, match) drops in a double elimination: [side, round, match, slot]. */
    private function elimLoserDest(array $L, int $round, int $m): ?array
    {
        if ($L['method'] !== 'double') {
            return null;
        }
        if ($round === 1) {
            if ($L['drop'] >= 2) {
                return ['losers', 1, (int)ceil($m / 2), ($m % 2 === 1) ? 1 : 2];
            }
            $half = intdiv($L['wr1'], 2);
            return ($m <= $half) ? ['losers', 1, $m, 1] : ['losers', 1, $L['wr1'] - $m + 1, 2];
        }
        $lbRound = ($round - 1) * 2;
        $lbm     = max(1, intdiv($L['wr1'], 2 ** ($round - 1)));
        if ($L['drop'] >= 3 && $round >= 3 && $lbm >= 2) {
            // Version 3: winners round 2 drops reversed; later rounds alternate a half turn
            // (round 3, 5, ...) and a reversed half turn (round 4, 6, ...), so a fighter meets
            // the same part of the losers bracket as late as the draw allows.
            $h = intdiv($lbm, 2);
            $dm = ($round % 2 === 1) ? (($m - 1 + $h) % $lbm) + 1 : (($lbm - $m + $h) % $lbm) + 1;
            return ['losers', $lbRound, $dm, 2];
        }
        return ['losers', $lbRound, max(1, $lbm - $m + 1), 2];
    }

    /**
     * Rows of an elimination bracket keyed by match_id, each with the state of its two slots:
     * 'filled' (a participant sits there), 'awaiting' (the feeding match is still open) or
     * 'bye' (nobody will ever arrive: a seeding bye, a void feeder, or the loser of a bye).
     * 3rd-place and Grand Final reset matches sit outside the feeder tree: an empty slot there
     * reads 'awaiting'. $rows: [{id, side, round, match, p1, p2, result, voided}].
     */
    private function elimSlotStates(array $rows, array $L): array
    {
        $byKey = [];
        foreach ($rows as $row) {
            $byKey[$row['side'] . '|' . $row['round'] . '|' . $row['match']] = $row['id'];
        }
        $feed = []; // "side|round|match" => [slot => feeder match id]
        foreach ($rows as $row) {
            if (!in_array($row['side'], ['winners', 'losers'], true)) {
                continue;
            }
            $w = $this->elimWinnerDest($L, $row['side'], $row['round'], $row['match']);
            if ($w !== null) {
                $feed[$w[0] . '|' . $w[1] . '|' . $w[2]][$w[3]] = $row['id'];
            }
            if ($row['side'] === 'winners') {
                $l = $this->elimLoserDest($L, $row['round'], $row['match']);
                if ($l !== null) {
                    $feed[$l[0] . '|' . $l[1] . '|' . $l[2]][$l[3]] = $row['id'];
                }
            }
        }
        $out = [];
        foreach ($rows as $row) {
            $key     = $row['side'] . '|' . $row['round'] . '|' . $row['match'];
            $inTree  = in_array($row['side'], ['winners', 'losers'], true)
                || ($row['side'] === 'grand-final' && $row['round'] === 1);
            $states  = [];
            foreach ([1, 2] as $slot) {
                $pid = $slot === 1 ? $row['p1'] : $row['p2'];
                if ($pid > 0) {
                    $states[$slot] = 'filled';
                    continue;
                }
                if (!$inTree) {
                    $states[$slot] = 'awaiting';
                    continue;
                }
                $src = $feed[$key][$slot] ?? null;
                if ($src === null) {
                    // No feeder: a seeding bye in winners round 1 (or a malformed row).
                    $states[$slot] = 'bye';
                    continue;
                }
                $s = $rows[$src] ?? null;
                if ($s === null) {
                    $states[$slot] = 'awaiting';
                } elseif ($s['voided']) {
                    $states[$slot] = 'bye';
                } elseif ($s['result'] !== '') {
                    // The feeder is decided yet nobody sits here: it delivered no one
                    // (the loser of a bye). That slot stays empty for good.
                    $states[$slot] = 'bye';
                } else {
                    $states[$slot] = 'awaiting';
                }
            }
            $out[$row['id']] = $states;
        }
        return $out;
    }

    /** Matches of one bracket as rows for elimSlotStates, keyed by match_id, with participant statuses. */
    private function elimRows(int $bracket_id): array
    {
        $r = $this->q("SELECT m.match_id, m.bracket_side, m.round, m.`match`, m.`order`, m.participant_1_id, m.participant_2_id,
				m.result, m.voided, m.auto_resolved, p1.status AS s1, p2.status AS s2
			FROM " . DB_PREFIX . "match m
				LEFT JOIN " . DB_PREFIX . "participant p1 ON p1.participant_id = m.participant_1_id
				LEFT JOIN " . DB_PREFIX . "participant p2 ON p2.participant_id = m.participant_2_id
			WHERE m.bracket_id = $bracket_id
			ORDER BY m.`order`, m.match_id");
        $rows = [];
        if ($r) {
            while ($r->next()) {
                $id = (int)$r->match_id;
                $rows[$id] = [
                    'id'     => $id,
                    'side'   => (string)$r->bracket_side,
                    'round'  => (int)$r->round,
                    'match'  => (int)$r->match,
                    'p1'     => (int)$r->participant_1_id,
                    'p2'     => (int)$r->participant_2_id,
                    'result' => (string)$r->result,
                    'voided' => (int)$r->voided === 1,
                    'auto'   => (int)$r->auto_resolved === 1,
                    's1'     => (string)$r->s1,
                    's2'     => (string)$r->s2,
                ];
            }
        }
        return $rows;
    }

    /**
     * settleElimination($bracket_id, $tournament_id)
     * Brings a single/double-elimination bracket to its settled state after any change:
     *  - a fighter facing a withdrawn/disqualified opponent wins by walkover;
     *  - two withdrawn/disqualified fighters meeting: the match is void, and whoever would have
     *    met its winner advances unopposed;
     *  - a fighter whose other slot can never be filled (seeding bye, void feeder, the loser of a
     *    bye) advances as a bye; a withdrawn fighter in that position is voided instead;
     *  - a match with two dead slots is void.
     * Every match is considered (not only the lowest open one), so byes cascade as soon as their
     * feeders are known, in both brackets. Then the bracket's complete/active status is synced.
     * Runs inside the caller's transaction. Returns null, or an error string.
     */
    private function settleElimination(int $bracket_id, int $tournament_id): ?string
    {
        $bm     = $this->q("SELECT method FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id");
        $method = ($bm && $bm->next()) ? (string)$bm->method : '';
        if ($method !== 'single' && $method !== 'double') {
            return null;
        }
        $L = $this->elimLayout($bracket_id, $method);
        $inactive = fn (string $s) => !($s === 'active' || $s === '');
        for ($guard = 0; $guard < 2000; $guard++) {
            $rows   = $this->elimRows($bracket_id);
            $states = $this->elimSlotStates($rows, $L);
            $acted  = false;
            foreach ($rows as $id => $row) {
                if ($row['result'] !== '' || $row['voided']) {
                    continue;
                }
                [$a, $b] = [$states[$id][1], $states[$id][2]];
                $action = null;
                if ($a === 'filled' && $b === 'filled') {
                    $n1 = $inactive($row['s1']);
                    $n2 = $inactive($row['s2']);
                    if ($n1 && $n2) {
                        $action = 'void';
                    } elseif ($n1 || $n2) {
                        $action = $n1 ? '2-wins' : '1-wins';
                    }
                } elseif ($a === 'filled' && $b === 'bye') {
                    $action = $inactive($row['s1']) ? 'void' : '1-wins';
                } elseif ($a === 'bye' && $b === 'filled') {
                    $action = $inactive($row['s2']) ? 'void' : '2-wins';
                } elseif ($a === 'bye' && $b === 'bye') {
                    $action = 'void';
                }
                if ($action === null) {
                    continue;
                }
                if ($action === 'void') {
                    $this->q("UPDATE " . DB_PREFIX . "match SET voided = 1 WHERE match_id = $id AND (result IS NULL OR result = '')");
                } else {
                    $this->q("UPDATE " . DB_PREFIX . "match SET result = '$action', auto_resolved = 1
						WHERE match_id = $id AND (result IS NULL OR result = '')");
                    $err = $this->applyAdvancement($bracket_id, $tournament_id, $id);
                    if ($err !== null) {
                        return $err;
                    }
                }
                $acted = true;
                break; // the board changed: rescan from fresh rows
            }
            if (!$acted) {
                break;
            }
        }
        $this->syncElimCompletion($bracket_id);
        return null;
    }

    /**
     * An elimination bracket is complete exactly when no match that is not void is still
     * without a result; otherwise a 'complete' bracket goes back to 'active' (a reactivated
     * fighter or a reset reopened play). Finalized and setup brackets are left alone.
     */
    private function syncElimCompletion(int $bracket_id): void
    {
        $u = $this->q("SELECT COUNT(*) AS cnt FROM " . DB_PREFIX . "match
			WHERE bracket_id = $bracket_id AND (result IS NULL OR result = '') AND voided = 0");
        $open = ($u && $u->next()) ? (int)$u->cnt : 0;
        if ($open === 0) {
            $this->q("UPDATE " . DB_PREFIX . "bracket SET status = 'complete' WHERE bracket_id = $bracket_id AND status = 'active'");
        } else {
            $this->q("UPDATE " . DB_PREFIX . "bracket SET status = 'active' WHERE bracket_id = $bracket_id AND status = 'complete'");
        }
    }

    /** Ids of the matches that take this match's winner or loser (elimination tree only). */
    private function elimDependents(array $rows, array $L, int $match_id): array
    {
        $m = $rows[$match_id] ?? null;
        if ($m === null || !in_array($m['side'], ['winners', 'losers'], true)) {
            return [];
        }
        $dests = [$this->elimWinnerDest($L, $m['side'], $m['round'], $m['match'])];
        if ($m['side'] === 'winners') {
            $dests[] = $this->elimLoserDest($L, $m['round'], $m['match']);
        }
        $out = [];
        foreach ($dests as $d) {
            if ($d === null) {
                continue;
            }
            foreach ($rows as $row) {
                if ($row['side'] === $d[0] && $row['round'] === $d[1] && $row['match'] === $d[2]) {
                    $out[] = $row['id'];
                }
            }
        }
        return $out;
    }

    /**
     * Undo the automatic results (byes, walkovers) and voids that sit downstream of a match,
     * deepest first, so the match itself can be reset. A real (fought) downstream result is
     * left alone: resetMatchInternal's downstream guard then refuses with its usual message.
     * settleElimination afterwards re-applies whatever still holds. Returns null or an error.
     */
    private function undoAutoDependents(int $bracket_id, int $tournament_id, array $L, int $match_id, array $request = [], int $depth = 0): ?string
    {
        if ($depth > 64) {
            return 'Cannot reset: the bracket is too deeply linked.';
        }
        $rows = $this->elimRows($bracket_id);
        foreach ($this->elimDependents($rows, $L, $match_id) as $dep) {
            $d = $rows[$dep];
            if ($d['voided']) {
                $err = $this->undoAutoDependents($bracket_id, $tournament_id, $L, $dep, $request, $depth + 1);
                if ($err !== null) {
                    return $err;
                }
                $this->q("UPDATE " . DB_PREFIX . "match SET voided = 0 WHERE match_id = $dep AND (result IS NULL OR result = '')");
                continue;
            }
            if ($d['result'] !== '' && $d['auto']) {
                $err = $this->undoAutoDependents($bracket_id, $tournament_id, $L, $dep, $request, $depth + 1);
                if ($err !== null) {
                    return $err;
                }
                $resp = $this->resetMatchInternal($dep, $tournament_id, $request);
                if (($resp['Status'] ?? 1) != 0) {
                    return (string)($resp['Detail'] ?? $resp['Error'] ?? 'Cannot reset a later automatic result.');
                }
            }
        }
        return null;
    }

    /**
     * applyAdvancement($bracket_id, $tournament_id, $match_id)
     * Runs winner advancement, loser routing/elimination, bracket completion, and
     * Swiss next-round population for a match that ALREADY has a result recorded.
     * Shared by PostMatchResult and resolveEliminationWalkovers so the bracket engine
     * lives in one place. Returns null on success, or an error-message string on a
     * double-elimination routing failure (caller should ROLLBACK and surface it).
     * Assumes it runs inside a transaction managed by the caller.
     */
    private function applyAdvancement($bracket_id, $tournament_id, $match_id)
    {
        $mr = $this->q("SELECT participant_1_id, participant_2_id, round, `match`, bracket_side, result
			FROM " . DB_PREFIX . "match WHERE match_id = $match_id LIMIT 1");
        if (!$mr || !$mr->next()) {
            return null;
        }
        $p1_id        = (int)$mr->participant_1_id;
        $p2_id        = (int)$mr->participant_2_id;
        $round        = (int)$mr->round;
        $match_num    = (int)$mr->match;
        $bracket_side = (string)$mr->bracket_side;
        $result       = (string)$mr->result;

        [$winner_id, $loser_id] = $this->resolveWinnerLoser($result, $p1_id, $p2_id);

        $bm     = $this->q("SELECT method FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id");
        $method = ($bm && $bm->next()) ? (string)$bm->method : '';
        $isElim = ($method === 'single' || $method === 'double');
        $layout = $isElim ? $this->elimLayout((int)$bracket_id, $method) : null;

        // -- Winner advancement (winners bracket, losers bracket, into the Grand Final) --
        if ($isElim && $winner_id > 0 && in_array($bracket_side, ['winners', 'losers'], true)) {
            $dest = $this->elimWinnerDest($layout, $bracket_side, $round, $match_num);
            if ($dest !== null) {
                [$dSide, $dRound, $dMatch, $dSlot] = $dest;
                $this->q("UPDATE " . DB_PREFIX . "match SET participant_{$dSlot}_id = $winner_id
					WHERE bracket_id = $bracket_id AND bracket_side = '$dSide' AND round = $dRound AND `match` = $dMatch");
            }
        }

        // -- Winners-bracket loser drops into the losers bracket (double elimination) --
        if ($method === 'double' && $loser_id > 0 && $bracket_side === 'winners') {
            $dest = $this->elimLoserDest($layout, $round, $match_num);
            if ($dest !== null) {
                [$dSide, $dRound, $dMatch, $dSlot] = $dest;
                $slot_chk = $this->q("SELECT match_id, result FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND round = $dRound AND `match` = $dMatch AND bracket_side = 'losers'");
                if (!$slot_chk || !$slot_chk->next()) {
                    return "Double-elimination routing error: no losers bracket slot found for round $dRound match $dMatch";
                }
                // Never overwrite an already-resolved LB match: re-recording a reset winners
                // match would otherwise change a played LB match's entrant and dangle its prior
                // occupant. Block with an explicit routing-conflict error instead.
                if ($slot_chk->result !== null && $slot_chk->result !== '') {
                    return "Double-elimination routing conflict: losers bracket round $dRound match $dMatch already has a recorded result. Reset that match before re-recording this one.";
                }
                $this->q("UPDATE " . DB_PREFIX . "match SET participant_{$dSlot}_id = $loser_id
					WHERE bracket_id = $bracket_id AND round = $dRound AND `match` = $dMatch AND bracket_side = 'losers' AND (result IS NULL OR result = '')");
            }
        }

        // -- Grand Final: Second-Chance (LB champ) wins GF1 → mandatory bracket reset --
        // The Grand Final is stored as round 1 with participant_1 = winners-bracket champ,
        // participant_2 = losers-bracket champ. If the LB champ wins GF1 the WB champ has
        // only taken their FIRST loss, so the tournament is NOT over: auto-create the reset
        // match (GF2, round 2, same participants) and clear the WB champ's premature
        // elimination flag. Finalization happens only when GF2 (the true final) is decided.
        $gf_reset = false;
        if ($method === 'double' && $bracket_side === 'grand-final' && $round === 1
            && $loser_id > 0 && $loser_id === $p1_id) {
            $gf_reset = true;
            $exists = $this->q("SELECT match_id FROM " . DB_PREFIX . "match
				WHERE bracket_id = $bracket_id AND bracket_side = 'grand-final' AND round = 2 LIMIT 1");
            if (!$exists || !$exists->next()) {
                $maxOrd = $this->q("SELECT MAX(`order`) AS m FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id");
                $next_order = ($maxOrd && $maxOrd->next() && $maxOrd->m !== null) ? (int)$maxOrd->m + 1 : 1;
                $this->insert_match($bracket_id, $tournament_id, 2, 1, $next_order, $p1_id, $p2_id, 'grand-final');
            }
            // WB champ is still alive for GF2 — undo any prior/premature elimination.
            $this->q("UPDATE " . DB_PREFIX . "participant SET eliminated = 0 WHERE participant_id = $p1_id");
        }

        // -- Eliminations --
        $shouldEliminate = !$gf_reset && $loser_id > 0 && (
            $method === 'single' ||
            ($method === 'double' && in_array($bracket_side, ['losers', 'grand-final']))
        );
        if ($shouldEliminate) {
            $this->q("UPDATE " . DB_PREFIX . "participant SET eliminated = 1 WHERE participant_id = $loser_id");
        }

        // Completion. Elimination: complete only when every match that is not void has a
        // result (byes and dead slots are settled to a result or void by settleElimination),
        // so an unplayed final or Grand Final always keeps the bracket open.
        if ($isElim) {
            $this->syncElimCompletion((int)$bracket_id);
        } else {
            $unresolved = $this->q("SELECT COUNT(*) AS cnt FROM " . DB_PREFIX . "match
				WHERE bracket_id = $bracket_id AND (result IS NULL OR result = '') AND participant_1_id > 0 AND participant_2_id > 0 AND voided = 0");
            if ($unresolved && $unresolved->next() && (int)$unresolved->cnt === 0) {
                $this->q("UPDATE " . DB_PREFIX . "bracket SET status = 'complete' WHERE bracket_id = $bracket_id AND status != 'finalized' AND method != 'swiss'");
            }
        }

        // Swiss: when all real matches in this round are done, populate the next round's pairings
        if ($method === 'swiss') {
            $this->swissAdvance((int)$bracket_id, (int)$tournament_id, $round);
        }

        return null;
    }

    /**
     * Swiss: once every real match of $round (and before) is decided, pair the next round,
     * and keep going while a freshly paired round holds nothing to fight; complete the
     * bracket when the last round is resolved, or when fewer than two fighters are left to
     * pair (populate_swiss_round then voids the rounds nobody can fight). Runs in the
     * caller's transaction.
     */
    private function swissAdvance(int $bracket_id, int $tournament_id, int $round): void
    {
        // Repair a bye whose win was cleared by an older reset (byes can no longer be reset).
        $this->q("UPDATE " . DB_PREFIX . "match SET result = '1-wins' WHERE bracket_id = $bracket_id AND bracket_side = 'winners'
				AND participant_1_id > 0 AND participant_2_id = 0 AND (result IS NULL OR result = '') AND voided = 0");
        $unresolved_cur = $this->q("SELECT COUNT(*) AS cnt FROM " . DB_PREFIX . "match
				WHERE bracket_id = $bracket_id AND round = $round AND voided = 0
				  AND (result IS NULL OR result = '') AND participant_1_id > 0 AND participant_2_id > 0");
        if ($unresolved_cur && $unresolved_cur->next() && (int)$unresolved_cur->cnt === 0) {
            // The last configured round is the highest generated round (generate_swiss
            // creates every round up front: rings, or ceil(log2 N) when rings <= 1).
            // Once it is fully resolved the swiss bracket is complete. Tiebreaker rows sit
            // above the last round and are not rounds to pair.
            $maxR = $this->q("SELECT MAX(round + 0) AS mr FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'winners'");
            $lastRound = ($maxR && $maxR->next()) ? (int)$maxR->mr : 0;
            // A freshly paired round can hold no real match (withdrawals leave only the
            // bye's auto-win); no result entry would ever re-trigger this check, so keep
            // advancing until a round needs play or the last round is resolved.
            $cur = $round;
            while (true) {
                if ($cur >= $lastRound) {
                    // Complete only when no two-sided match is open in ANY round (an earlier
                    // match reset and not yet re-recorded keeps the bracket live).
                    $open = $this->q("SELECT COUNT(*) AS cnt FROM " . DB_PREFIX . "match
							WHERE bracket_id = $bracket_id AND voided = 0 AND (result IS NULL OR result = '')
							  AND participant_1_id > 0 AND participant_2_id > 0");
                    if ($open && $open->next() && (int)$open->cnt === 0) {
                        $this->q("UPDATE " . DB_PREFIX . "bracket SET status = 'complete' WHERE bracket_id = $bracket_id AND status != 'finalized'");
                    }
                    break;
                }
                // Pair the next round only once every earlier round is fully resolved.
                $openAny = $this->q("SELECT COUNT(*) AS cnt FROM " . DB_PREFIX . "match
						WHERE bracket_id = $bracket_id AND voided = 0 AND (result IS NULL OR result = '')
						  AND participant_1_id > 0 AND participant_2_id > 0 AND round + 0 <= $cur");
                if (!$openAny || !$openAny->next() || (int)$openAny->cnt > 0) {
                    break;
                }
                $cur++;
                $this->populate_swiss_round($bracket_id, $tournament_id, $cur);
                $nr = $this->q("SELECT
						SUM(CASE WHEN participant_1_id > 0 OR participant_2_id > 0 THEN 1 ELSE 0 END) AS filled,
						SUM(CASE WHEN (result IS NULL OR result = '') AND participant_1_id > 0 AND participant_2_id > 0 THEN 1 ELSE 0 END) AS open
						FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND round = $cur");
                if (!($nr && $nr->next()) || (int)$nr->open > 0) {
                    break;
                }
                if ((int)$nr->filled === 0) {
                    // Nobody could be paired (fewer than two fighters left): the rounds left
                    // were voided, so the bracket is over once nothing else is open.
                    $open = $this->q("SELECT COUNT(*) AS cnt FROM " . DB_PREFIX . "match
							WHERE bracket_id = $bracket_id AND voided = 0 AND (result IS NULL OR result = '')
							  AND participant_1_id > 0 AND participant_2_id > 0");
                    if ($open && $open->next() && (int)$open->cnt === 0) {
                        $this->q("UPDATE " . DB_PREFIX . "bracket SET status = 'complete' WHERE bracket_id = $bracket_id AND status = 'active'");
                    }
                    break;
                }
            }
        }
    }

    /**
     * resolveEliminationWalkovers($bracket_id, $tournament_id)
     * Single/double elimination: settleElimination (walkovers, void pairs, byes, completion).
     * Swiss: repeatedly finds a pending match where exactly one participant is non-active
     * (withdrawn/disqualified) and the other is active, and auto-resolves it as a forfeit win
     * for the active opponent (auto_resolved=1), running the shared advancement engine; the
     * loop re-scans after each wave so walkovers cascade into newly paired rounds.
     * Returns null on success or an error string. Runs inside the caller's transaction.
     */
    private function resolveEliminationWalkovers($bracket_id, $tournament_id)
    {
        $bm      = $this->q("SELECT method FROM " . DB_PREFIX . "bracket WHERE bracket_id = " . (int)$bracket_id);
        $method  = ($bm && $bm->next()) ? (string)$bm->method : '';
        if ($method === 'single' || $method === 'double') {
            return $this->settleElimination((int)$bracket_id, (int)$tournament_id);
        }
        $guard = 0;
        while ($guard++ < 500) {
            // Wave scan: collect EVERY currently-resolvable walkover (a pending match with
            // both participants known where exactly one is non-active) in a single pass, then
            // resolve + advance them all before rescanning.
            $r = $this->q("SELECT m.match_id, p1.status AS s1, p2.status AS s2
				FROM " . DB_PREFIX . "match m
				LEFT JOIN " . DB_PREFIX . "participant p1 ON p1.participant_id = m.participant_1_id
				LEFT JOIN " . DB_PREFIX . "participant p2 ON p2.participant_id = m.participant_2_id
				WHERE m.bracket_id = $bracket_id
				  AND (m.result IS NULL OR m.result = '')
				  AND m.voided = 0
				  AND m.participant_1_id > 0 AND m.participant_2_id > 0
				ORDER BY m.`order` ASC
				LIMIT 300");
            $targets = [];
            if ($r) {
                while ($r->next()) {
                    $s1 = (string)$r->s1;
                    $s2 = (string)$r->s2;
                    $w1 = !($s1 === 'active' || $s1 === '');
                    $w2 = !($s2 === 'active' || $s2 === '');
                    if ($w1 xor $w2) {
                        $targets[] = ['mid' => (int)$r->match_id, 'side' => $w1 ? 1 : 2];
                    }
                }
            }
            if (empty($targets)) {
                break;
            }
            foreach ($targets as $t) {
                // Opponent of the withdrawn participant wins by forfeit.
                $res = ($t['side'] === 1) ? '2-wins' : '1-wins';
                $this->q("UPDATE " . DB_PREFIX . "match SET result = '$res', auto_resolved = 1
					WHERE match_id = " . $t['mid'] . " AND (result IS NULL OR result = '')");
                $advErr = $this->applyAdvancement($bracket_id, $tournament_id, $t['mid']);
                if ($advErr !== null) {
                    return $advErr;
                }
            }
        }
        return null;
    }

    /**
     * reverseEliminationWithdrawal($bracket_id, $tournament_id, $participant_id, $request)
     * Undo for an elimination/Swiss reactivation. Only what this participant FORFEITED is
     * undone: automatic results they lost (walkovers) and void matches they were in. Byes and
     * walkovers they won stay. Matches are undone latest first, together with any automatic
     * results downstream of them; settleElimination (run by the caller) then re-applies what
     * still holds (another withdrawn fighter still forfeits). Returns null, or an error string
     * when a fought result downstream depends on a forfeited match (it must be reset first).
     * Runs in the caller's transaction.
     */
    private function reverseEliminationWithdrawal($bracket_id, $tournament_id, $participant_id, $request)
    {
        $bracket_id     = (int)$bracket_id;
        $participant_id = (int)$participant_id;
        $bm     = $this->q("SELECT method FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id");
        $method = ($bm && $bm->next()) ? (string)$bm->method : '';
        $isElim = ($method === 'single' || $method === 'double');
        $p1Loses = TournamentReport::sqlP2Wins();
        $p2Loses = TournamentReport::sqlP1Wins();
        $r = $this->q("SELECT match_id, voided, round + 0 AS rnd FROM " . DB_PREFIX . "match
			WHERE bracket_id = $bracket_id
			  AND (
			        (auto_resolved = 1 AND voided = 0 AND (
			              (participant_1_id = $participant_id AND result IN ($p1Loses))
			           OR (participant_2_id = $participant_id AND result IN ($p2Loses))))
			     OR (" . ($isElim ? "1" : "0") . " = 1 AND voided = 1 AND (result IS NULL OR result = '')
			           AND (participant_1_id = $participant_id OR participant_2_id = $participant_id))
			  )
			ORDER BY `order` DESC, match_id DESC");
        $todo = [];
        if ($r) {
            while ($r->next()) {
                $todo[] = [(int)$r->match_id, (int)$r->voided === 1, (int)$r->rnd];
            }
        }
        $layout  = $isElim ? $this->elimLayout($bracket_id, $method) : null;
        $req     = ['Token' => $request['Token'] ?? '', 'TournamentId' => $tournament_id];
        $refusalFor = function (int $mid, string $why = '') use ($bracket_id, $layout, $isElim, $participant_id): string {
            return $this->reactivationRefusal($bracket_id, $layout, $isElim, $participant_id, $mid, $why);
        };
        foreach ($todo as [$mid, $isVoid, $rnd]) {
            // Swiss: a walkover can only reopen while the rounds after it are unfought (they
            // are redrawn with this fighter back in). Once a later round was fought, the
            // walkovers stand and the fighter rejoins at the next round still to be paired.
            if ($method === 'swiss' && is_string($this->swissClearLaterRounds($bracket_id, $rnd))) {
                break;
            }
            if ($isElim) {
                $err = $this->undoAutoDependents($bracket_id, (int)$tournament_id, $layout, $mid, $req);
                if ($err !== null) {
                    return $refusalFor($mid, $err);
                }
            }
            if ($isVoid) {
                $this->q("UPDATE " . DB_PREFIX . "match SET voided = 0 WHERE match_id = $mid AND (result IS NULL OR result = '')");
                continue;
            }
            // Clearing later Swiss rounds also drops automatic tiebreaker rows: nothing to undo.
            $still = $this->q("SELECT match_id FROM " . DB_PREFIX . "match WHERE match_id = $mid AND result IS NOT NULL AND result != ''");
            if (!($still && $still->next())) {
                continue;
            }
            // Internal reset: the actor was authorized by the UpdateParticipantStatus caller.
            $resp = $this->resetMatchInternal($mid, (int)$tournament_id, $req);
            if (!is_array($resp) || ($resp['Status'] ?? 1) != 0) {
                return $refusalFor($mid, is_array($resp) ? (string)($resp['Detail'] ?? '') : '');
            }
        }
        return null;
    }

    /**
     * Why a fighter cannot be set back to Active yet, naming what to act on: the fought
     * matches downstream of the match they forfeited (reset those, latest first), and any
     * other withdrawn fighter whose walkover sits in the way.
     */
    private function reactivationRefusal(int $bracket_id, ?array $layout, bool $isElim, int $participant_id, int $mid, string $why): string
    {
        $who = $this->participantName($participant_id);
        $rows = $this->elimRows($bracket_id);
        $label = function (array $m): string {
            $a = $m['p1'] > 0 ? $this->participantName($m['p1']) : 'empty';
            $b = $m['p2'] > 0 ? $this->participantName($m['p2']) : 'empty';
            $where = $m['side'] === 'losers' ? 'losers round ' . $m['round'] : ($m['side'] === 'grand-final' ? ($m['round'] > 1 ? 'Grand Final rematch' : 'Grand Final') : 'round ' . $m['round']);
            return "$a v $b ($where)";
        };
        $fought = [];
        $others = [];
        $blockers = [];
        if ($isElim && $layout !== null) {
            $seen = [];
            $queue = [$mid];
            while ($queue) {
                $id = array_shift($queue);
                foreach ($this->elimDependents($rows, $layout, $id) as $d) {
                    if (isset($seen[$d])) {
                        continue;
                    }
                    $seen[$d] = true;
                    $dm = $rows[$d];
                    if ($dm['result'] !== '' && !$dm['auto'] && !$dm['voided']) {
                        $fought[$d] = $label($dm);
                        // A fought result whose fighter is out now cannot be reset until they are back.
                        foreach (['p1' => 's1', 'p2' => 's2'] as $pk => $sk) {
                            if ($dm[$pk] > 0 && $dm[$pk] !== $participant_id && !in_array($dm[$sk], ['active', ''], true)) {
                                $blockers[$dm[$pk]] = $this->participantName($dm[$pk]);
                            }
                        }
                        continue;
                    }
                    if ($dm['auto'] || $dm['voided'] || $dm['result'] !== '') {
                        foreach (['p1' => 's1', 'p2' => 's2'] as $pk => $sk) {
                            if ($dm[$pk] > 0 && $dm[$pk] !== $participant_id && !in_array($dm[$sk], ['active', ''], true)) {
                                $others[$dm[$pk]] = $this->participantName($dm[$pk]);
                            }
                        }
                        $queue[] = $d;
                    }
                }
            }
            if ($this->bracketMethodOf($bracket_id) === 'double') {
                // A fought Grand Final with any fighter of these matches must be reset first too.
                $involved = isset($rows[$mid]) ? array_filter([$rows[$mid]['p1'], $rows[$mid]['p2']]) : [];
                foreach (array_keys($fought) as $fid) {
                    $involved = array_merge($involved, array_filter([$rows[$fid]['p1'], $rows[$fid]['p2']]));
                }
                foreach ($rows as $g) {
                    if ($g['side'] === 'grand-final' && $g['id'] !== $mid && $g['result'] !== '' && !$g['auto'] && !$g['voided']
                        && array_intersect($involved, [$g['p1'], $g['p2']])) {
                        $fought[$g['id']] = $label($g);
                        foreach (['p1' => 's1', 'p2' => 's2'] as $pk => $sk) {
                            if ($g[$pk] > 0 && $g[$pk] !== $participant_id && !in_array($g[$sk], ['active', ''], true)) {
                                $blockers[$g[$pk]] = $this->participantName($g[$pk]);
                            }
                        }
                    }
                }
            }
        }
        if ($fought) {
            // Latest first: the order the resets must happen in.
            $pos = array_flip(array_keys($rows));
            uksort($fought, fn ($a, $b) => ($pos[$b] ?? 0) <=> ($pos[$a] ?? 0));
            $list = array_values($fought);
            $msg = "Cannot set $who back to Active yet: the match they forfeited fed " . (count($list) === 1 ? 'a match that has' : 'matches that have')
                . ' since been fought: ' . implode(', ', $list) . '. Reset ' . (count($list) === 1 ? 'it' : 'them, latest first') . ", then set $who back to Active.";
            if ($blockers) {
                $msg .= ' To reset ' . (count($list) === 1 ? 'it' : 'them') . ', first set ' . implode(', ', $blockers) . ' back to Active (they withdrew too).';
            } elseif ($others) {
                $msg .= ' (' . implode(', ', $others) . ' also withdrew; if a reset is refused, set them back to Active first.)';
            }
            return $msg;
        }
        if ($others) {
            return "Cannot set $who back to Active yet: " . implode(', ', $others) . ' also withdrew after them, and their automatic results depend on this one. Set '
                . implode(', ', $others) . " back to Active first (latest first), then $who.";
        }
        return "Cannot set $who back to Active yet: " . ($why !== '' ? rtrim($why, '.') . '.' : 'a later result depends on the match they forfeited. Reset the later matches first (latest first).');
    }

    private function bracketMethodOf(int $bracket_id): string
    {
        $r = $this->q("SELECT method FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id");
        return ($r && $r->next()) ? (string)$r->method : '';
    }

    /**
     * swissClearLaterRounds($bracket_id, $round)
     * Swiss pairings after $round were drawn from the standings $round produced. When a
     * result in $round (or earlier) changes, every later round that holds no fought result
     * (only pairings, byes and automatic walkovers) goes back to "awaiting pairing", and is
     * redrawn once the corrected result is in. Unfought tiebreaker rows go too.
     * Returns the round numbers that held pairings (possibly []), or a refusal naming the
     * latest round with a fought result. Runs in the caller's transaction.
     */
    private function swissClearLaterRounds(int $bracket_id, int $round)
    {
        $f = $this->q("SELECT MAX(round + 0) AS r FROM " . DB_PREFIX . "match
			WHERE bracket_id = $bracket_id AND bracket_side = 'winners' AND round + 0 > $round AND voided = 0
			  AND result IS NOT NULL AND result != '' AND auto_resolved = 0
			  AND participant_1_id > 0 AND participant_2_id > 0");
        $fought = ($f && $f->next()) ? (int)$f->r : 0;
        if ($fought > 0) {
            return "Round $fought already has results. Reset the later rounds first (latest round first), then this match.";
        }
        $cleared = [];
        $c = $this->q("SELECT DISTINCT round + 0 AS r FROM " . DB_PREFIX . "match
			WHERE bracket_id = $bracket_id AND bracket_side = 'winners' AND round + 0 > $round
			  AND (participant_1_id > 0 OR participant_2_id > 0) ORDER BY r");
        while ($c && $c->next()) {
            $cleared[] = (int)$c->r;
        }
        $this->q("UPDATE " . DB_PREFIX . "match SET participant_1_id = 0, participant_2_id = 0, result = NULL, score = NULL,
				bouts = '', auto_resolved = 0, voided = 0
			WHERE bracket_id = $bracket_id AND bracket_side = 'winners' AND round + 0 > $round");
        $this->q("DELETE FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'tiebreaker' AND (result IS NULL OR result = '' OR auto_resolved = 1 OR voided = 1)");
        return $cleared;
    }

    /**
     * ResetMatch($request)
     * Clears a match result and reverses all downstream effects (winner advancement,
     * loser routing, elimination, bracket completion), in one checked transaction.
     * Elimination brackets: automatic results downstream (byes, walkovers) are undone with
     * it and re-applied afterwards; a fought result downstream blocks the reset. Resetting a
     * semifinal removes an unplayed 3rd place match (a played one must be reset first), and
     * resetting Grand Final 1 removes an unplayed reset match (Grand Final 2).
     * Refused for automatic results (a bye or a walkover: change the fighter's status) and
     * for a match with an empty side (a bye has nothing to undo).
     *
     * Request: Token, TournamentId, MatchId
     */
    public function ResetMatch($request)
    {
        if (!$this->can_run_brackets($request)) {
            return NoAuthorization();
        }

        $match_id      = (int)($request['MatchId']      ?? 0);
        $tournament_id = (int)($request['TournamentId'] ?? 0);
        if (!valid_id($match_id) || !valid_id($tournament_id)) {
            return InvalidParameter('MatchId and TournamentId required');
        }

        $action_id = $this->requestActionId($request);
        $actor_id  = (int)Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? '');
        $seq = 0;

        $out = $this->tnTransaction($tournament_id, function () use ($match_id, $tournament_id, $request, $action_id, $actor_id, &$seq) {
            $mr = $this->q("SELECT m.bracket_id, m.participant_1_id, m.participant_2_id, m.result, m.auto_resolved, m.voided, m.round, m.bracket_side, b.method
				FROM " . DB_PREFIX . "match m JOIN " . DB_PREFIX . "bracket b ON b.bracket_id = m.bracket_id
				WHERE m.match_id = $match_id AND m.tournament_id = $tournament_id");
            if (!$mr || !$mr->next()) {
                return InvalidParameter('Match not found');
            }
            $bracket_id = (int)$mr->bracket_id;
            $method     = (string)$mr->method;
            $mRound     = (int)$mr->round;
            $mSide      = (string)$mr->bracket_side;
            if ((string)$mr->result === '') {
                return InvalidParameter('Match has no result to reset');
            }
            // The same rules GetMatches publishes as ResetBlock, so a refusal never surprises.
            foreach (($this->GetMatches(['BracketId' => $bracket_id])['Detail'] ?? []) as $gm) {
                if ((int)$gm['MatchId'] === $match_id && (string)($gm['ResetBlock'] ?? '') !== '') {
                    return InvalidParameter((string)$gm['ResetBlock']);
                }
            }
            if ($method === 'ironman') {
                return InvalidParameter('An ironman fight is taken back with Undo last fight on its ring.');
            }
            if ((int)$mr->participant_1_id <= 0 || (int)$mr->participant_2_id <= 0) {
                return InvalidParameter('A bye has nothing to reset.');
            }
            if ((int)$mr->auto_resolved === 1) {
                return InvalidParameter('This result was automatic (a fighter withdrew or was disqualified). To undo it, set that fighter back to Active.');
            }

            if ($method === 'single' || $method === 'double') {
                $err = $this->undoAutoDependents($bracket_id, $tournament_id, $this->elimLayout($bracket_id, $method), $match_id, $request);
                if ($err !== null) {
                    return InvalidParameter($err);
                }
            }
            // Swiss: later rounds were paired from this result. Unfought ones are cleared and
            // redrawn once the corrected result is in; a fought later round must be reset first.
            $redrawn = [];
            if ($method === 'swiss' && $mSide === 'winners') {
                $cl = $this->swissClearLaterRounds($bracket_id, $mRound);
                if (is_string($cl)) {
                    return InvalidParameter($cl);
                }
                $redrawn = $cl;
            }

            $resp = $this->resetMatchInternal($match_id, $tournament_id, $request);
            if (!is_array($resp) || (int)($resp['Status'] ?? 1) !== 0) {
                return is_array($resp) ? $resp : InvalidParameter('Cannot reset this match');
            }

            if ($method === 'single' || $method === 'double') {
                $err = $this->settleElimination($bracket_id, $tournament_id);
                if ($err !== null) {
                    return InvalidParameter($err);
                }
            }

            $seq = $this->tnEmitEvent($tournament_id, $bracket_id, 'match_reset', [
                'match_id' => $match_id,
                'redrawn'  => $redrawn,
            ], $actor_id, $action_id);
            return Success(['MatchId' => $match_id, 'Seq' => $seq, 'RedrawnRounds' => $redrawn]);
        });

        if ((int)($out['Status'] ?? 1) === 0) {
            $this->bustTournamentReportCache();
            $this->tnPublishSeq($tournament_id, $seq);
        }
        return $out;
    }

    /** Why a round robin / Swiss tiebreaker result in $round cannot be reset ('' = it can). */
    public const TN_LATER_TIEBREAKER = 'A later tiebreaker round already has a result. Reset its matches first (latest first), then this one.';

    /**
     * TN_LATER_TIEBREAKER when a tiebreaker round after $round has a fought (not automatic,
     * not void) result, else ''. Mirrored by resetInfoForBracket.
     */
    private function laterFoughtTiebreaker(int $bracket_id, int $round): string
    {
        $r = $this->q("SELECT COUNT(*) AS n FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'tiebreaker'
				AND round + 0 > $round AND result IS NOT NULL AND result != '' AND auto_resolved = 0 AND voided = 0");
        return ($r && $r->next() && (int)$r->n > 0) ? self::TN_LATER_TIEBREAKER : '';
    }

    /**
     * Core match-reset logic WITHOUT the can_run_brackets auth gate, run inside the caller's
     * transaction. Callable from ResetMatch (after auth) and from already-authorized internal
     * flows (reactivation, undoing automatic results downstream). The optional $request only
     * carries the Token used by the privileged finalized-bracket re-open path.
     */
    private function resetMatchInternal(int $match_id, int $tournament_id, array $request = [])
    {
        // Load match
        $sql = "SELECT * FROM " . DB_PREFIX . "match WHERE match_id = $match_id AND tournament_id = $tournament_id";
        $r = $this->q($sql);
        if (!$r || !$r->next()) {
            return InvalidParameter('Match not found');
        }

        $bracket_id   = (int)$r->bracket_id;
        $round        = (int)$r->round;
        $match_num    = (int)$r->match;
        $bracket_side = $r->bracket_side;
        $_allowed_sides = ['winners','losers','grand-final','tiebreaker','tiebreaker-3rd',''];
        if (!in_array($bracket_side, $_allowed_sides, true)) {
            $bracket_side = 'winners';
        }
        $result       = $r->result;
        $p1_id        = (int)$r->participant_1_id;
        $p2_id        = (int)$r->participant_2_id;

        if ($result === null || $result === '') {
            return InvalidParameter('Match has no result to reset');
        }

        // Determine winner/loser from current result
        [$winner_id, $loser_id] = $this->resolveWinnerLoser($result, $p1_id, $p2_id);
        // Ties produce [0,0] — reversal logic below is guarded by $winner_id > 0 / $loser_id > 0,
        // so no advancement or elimination is reversed for a tie result.

        $br = $this->q("SELECT method, status FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id");
        if (!$br || !$br->next()) {
            return InvalidParameter('Bracket not found');
        }
        $method = (string)$br->method;
        $isElim = ($method === 'single' || $method === 'double');

        // A *finalized* bracket is only re-opened by a reset through the stronger
        // organizer-level gate (finalize is an explicit, privileged step). The
        // run-brackets gate at the top is not enough on its own — block the reset
        // unless the caller also holds edit authority, and audit the re-open below.
        $wasFinalized = ((string)$br->status === 'finalized');
        if ($wasFinalized && !$this->check_auth($request)) {
            return NoAuthorization();
        }

        // Check: no later-round match on the same bracket_side involving either participant
        // may already be resolved. Scoping to the same bracket_side ensures (e.g.) a WR2
        // reset isn't falsely blocked by an LB2 result — the LB-loser-slot clearing below
        // guards LB matches that the routed loser has not yet played.
        // Round robin: nothing depends on a regular result, so any of them can be corrected.
        // Swiss: ResetMatch has already cleared the unfought later rounds (swissClearLaterRounds).
        // Round robin / Swiss tiebreaker: a later tiebreaker round was drawn from this round's
        // outcome. A fought one must be reset first (latest first); an unfought one is removed
        // (with any automatic forfeits in it), so a stale round can never decide first place.
        $rrTiebreak = ($bracket_side === 'tiebreaker' && ($method === 'round-robin' || $method === 'swiss'));
        if ($rrTiebreak) {
            $later = $this->laterFoughtTiebreaker($bracket_id, $round);
            if ($later !== '') {
                return InvalidParameter($later);
            }
            $this->q("DELETE FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'tiebreaker' AND round + 0 > $round");
        } elseif (($p1_id > 0 || $p2_id > 0) && !($method === 'round-robin' && $bracket_side === 'winners')) {
            $ids = implode(',', array_filter([$p1_id, $p2_id]));
            $check = $this->q("SELECT COUNT(*) AS cnt FROM " . DB_PREFIX . "match
				WHERE bracket_id = $bracket_id AND round > $round AND bracket_side = '$bracket_side'
				  AND (result IS NOT NULL AND result != '') AND voided = 0
				  AND NOT (bracket_side = 'grand-final' AND auto_resolved = 1)
				  AND (participant_1_id IN ($ids) OR participant_2_id IN ($ids))");
            if ($check && $check->next() && (int)$check->cnt > 0) {
                return InvalidParameter('Cannot reset: a downstream match has already been played');
            }
        }

        // Grand Final guard (double-elim): the same-bracket_side check above never sees the
        // cross-side Grand Final that a WR/LB participant was routed into. Resetting an early
        // WR/LB match after either participant already PLAYED the Grand Final would orphan a
        // GF slot. Block the reset unless the reset match IS the Grand Final (handled by the
        // same-side round>round check) so the organizer resets the Grand Final first.
        if ($method === 'double' && $bracket_side !== 'grand-final' && ($p1_id > 0 || $p2_id > 0)) {
            $gfIds = implode(',', array_filter([$p1_id, $p2_id]));
            $gf_chk = $this->q("SELECT COUNT(*) AS cnt FROM " . DB_PREFIX . "match
				WHERE bracket_id = $bracket_id AND bracket_side = 'grand-final'
				  AND (result IS NOT NULL AND result != '') AND auto_resolved = 0
				  AND (participant_1_id IN ($gfIds) OR participant_2_id IN ($gfIds))");
            if ($gf_chk && $gf_chk->next() && (int)$gf_chk->cnt > 0) {
                return InvalidParameter('Cannot reset: the Grand Final involving this participant has already been played. Reset the Grand Final first.');
            }
        }

        // Double elimination: the loser of a winners match dropped into the losers bracket. If
        // that losers match has been fought, it must be reset first (automatic results there
        // were already undone by the caller), or re-recording would hit a routing conflict.
        if ($method === 'double' && $bracket_side === 'winners' && $loser_id > 0) {
            $ld = $this->elimLoserDest($this->elimLayout($bracket_id, $method), $round, $match_num);
            if ($ld !== null) {
                $lr = $this->q("SELECT result FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'losers'
					AND round = {$ld[1]} AND `match` = {$ld[2]} AND participant_{$ld[3]}_id = $loser_id");
                if ($lr && $lr->next() && (string)$lr->result !== '') {
                    return InvalidParameter("Cannot reset: the loser already fought in losers round {$ld[1]}. Reset that match first.");
                }
            }
        }

        // Block reset of a regular (winners) match once a tiebreaker round has been played —
        // the tiebreaker must be reset first or its results would be orphaned.
        if ($bracket_side === 'winners') {
            $tb_chk = $this->q("SELECT COUNT(*) AS cnt FROM " . DB_PREFIX . "match
				WHERE bracket_id = $bracket_id AND bracket_side = 'tiebreaker' AND (result IS NOT NULL AND result != '') AND auto_resolved = 0 AND voided = 0");
            if ($tb_chk && $tb_chk->next() && (int)$tb_chk->cnt > 0) {
                return InvalidParameter('Cannot reset — a tiebreaker round has already been played; reset the tiebreaker first.');
            }
            // A pending (unfought) tiebreaker was built on the old result: remove it. The tie
            // is evaluated again once the corrected result is in.
            if ($method === 'round-robin' || $method === 'swiss') {
                $this->q("DELETE FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'tiebreaker' AND (result IS NULL OR result = '' OR auto_resolved = 1 OR voided = 1)");
            }
        }
        // Any correction re-opens the question of joint winners: offer the tiebreaker again.
        if ($method === 'round-robin' || $method === 'swiss') {
            $this->q("UPDATE " . DB_PREFIX . "bracket SET tiebreaker_declined = 0 WHERE bracket_id = $bracket_id");
        }

        // Single elimination: a semifinal decides who meets in the 3rd place match. Resetting
        // one removes an unplayed 3rd place match (it is offered again once both semifinals
        // have results); a played one must be reset first, or it would keep the old pairing.
        if ($method === 'single' && $bracket_side === 'winners') {
            $mx = $this->q("SELECT MAX(round + 0) AS r FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'winners'");
            $maxRound = ($mx && $mx->next()) ? (int)$mx->r : 0;
            if ($maxRound >= 2 && $round === $maxRound - 1) {
                $t3 = $this->q("SELECT match_id, result, auto_resolved FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'tiebreaker-3rd'");
                $t3Ids = [];
                while ($t3 && $t3->next()) {
                    // An automatic 3rd place result (a semifinal loser withdrew) was never fought.
                    if ((string)$t3->result !== '' && (int)$t3->auto_resolved !== 1) {
                        return InvalidParameter('Reset the 3rd place match first: it was fought between the old semifinal losers.');
                    }
                    $t3Ids[] = (int)$t3->match_id;
                }
                if ($t3Ids) {
                    $this->q("DELETE FROM " . DB_PREFIX . "match WHERE match_id IN (" . implode(',', $t3Ids) . ") AND (result IS NULL OR result = '' OR auto_resolved = 1)");
                }
            }
        }

        // Double elimination: Grand Final 1 created the reset match (Grand Final 2) when the
        // losers-bracket champion won it. Correcting Grand Final 1 removes that reset match if it
        // has not been fought, or was settled automatically (a fought one is caught by the downstream guard above).
        if ($method === 'double' && $bracket_side === 'grand-final' && $round === 1) {
            $this->q("DELETE FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'grand-final' AND round > 1 AND (result IS NULL OR result = '' OR auto_resolved = 1)");
        }

        // Clear match result; a re-fought result is never automatic.
        $this->q("UPDATE " . DB_PREFIX . "match SET result = NULL, score = NULL, bouts = '', auto_resolved = 0 WHERE match_id = $match_id");

        // ── Reverse winner advancement and loser routing (elimination tree) ──────
        if ($isElim && in_array($bracket_side, ['winners', 'losers'], true)) {
            $layout = $this->elimLayout($bracket_id, $method);
            if ($winner_id > 0) {
                $dest = $this->elimWinnerDest($layout, $bracket_side, $round, $match_num);
                if ($dest !== null) {
                    [$dSide, $dRound, $dMatch, $dSlot] = $dest;
                    $this->q("UPDATE " . DB_PREFIX . "match SET participant_{$dSlot}_id = 0
						WHERE bracket_id = $bracket_id AND bracket_side = '$dSide' AND round = $dRound AND `match` = $dMatch
						  AND participant_{$dSlot}_id = $winner_id AND (result IS NULL OR result = '')");
                }
            }
            if ($method === 'double' && $loser_id > 0 && $bracket_side === 'winners') {
                $dest = $this->elimLoserDest($layout, $round, $match_num);
                if ($dest !== null) {
                    [$dSide, $dRound, $dMatch, $dSlot] = $dest;
                    $this->q("UPDATE " . DB_PREFIX . "match SET participant_{$dSlot}_id = 0
						WHERE bracket_id = $bracket_id AND bracket_side = '$dSide' AND round = $dRound AND `match` = $dMatch
						  AND participant_{$dSlot}_id = $loser_id AND (result IS NULL OR result = '')");
                }
            }
        }

        // ── Reverse eliminations ─────────────────────────────────────────────────
        if ($method === 'double' && $loser_id > 0 && ($bracket_side === 'losers' || $bracket_side === 'grand-final')) {
            $this->q("UPDATE " . DB_PREFIX . "participant SET eliminated = 0 WHERE participant_id = $loser_id");
        }

        if ($method === 'single' && $loser_id > 0 && $bracket_side === 'winners') {
            $this->q("UPDATE " . DB_PREFIX . "participant SET eliminated = 0 WHERE participant_id = $loser_id");
        }

        // Reopen bracket if it was marked complete/finalized. A finalized re-open is a
        // privileged, audited action (auth already enforced above); a plain 'complete'
        // bracket reopens silently under the run-brackets gate. Same transaction as the reset.
        if ($wasFinalized) {
            $actor_id  = (int)Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? '');
            // Derived id: ResetMatch emits match_reset with the request's own ActionId
            // right after this, and the (tournament_id, action_id) unique key would
            // otherwise drop that second row while its seq was already consumed. The
            // client treats '<id>:reopen' as its own action (tnIsOwnAction).
            $action_id = substr(trim($request['ActionId'] ?? ''), 0, 29);
            $this->q("UPDATE " . DB_PREFIX . "bracket SET status = 'active' WHERE bracket_id = $bracket_id AND status = 'finalized'");
            $this->tnEmitEvent($tournament_id, $bracket_id, 'bracket_reopened', [
                'bracket_id' => $bracket_id,
                'match_id'   => $match_id,
            ], $actor_id, $action_id !== '' ? $action_id . ':reopen' : null);
        } else {
            $this->q("UPDATE " . DB_PREFIX . "bracket SET status = 'active' WHERE bracket_id = $bracket_id AND status = 'complete'");
        }

        return Success($match_id);
    }

    /**
     * GetStandings($request)
     * Aggregates wins/losses/byes/points per participant from ork_match.
     * Request: BracketId (required)
     */
    public function GetStandings($request)
    {
        $bracket_id = (int)($request['BracketId'] ?? 0);
        if (!valid_id($bracket_id)) {
            return InvalidParameter('BracketId required');
        }

        // Look up bracket type (method, participants) to branch standings logic.
        $bpRow = $this->q("SELECT participants, method, status FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id LIMIT 1");
        $bpRow && $bpRow->next();
        $bracketParticipants = $bpRow ? (string)$bpRow->participants : 'individual';
        $bracketMethodGs     = $bpRow ? (string)$bpRow->method : '';
        // Places are final only once the bracket is complete or finalized; before that every
        // row carries Provisional=true and no one is champion yet.
        $provisional = !in_array($bpRow ? (string)$bpRow->status : '', ['complete', 'finalized'], true);

        if ($bracketMethodGs === 'points') {
            // Points rows carry Place (null for non-active); expose it as Rank, with
            // non-active participants numbered after the active ones, so standings
            // consumers (leaderboard place points) can rank points brackets too.
            $ps = $this->GetPointStandings(['BracketId' => $bracket_id]);
            if (($ps['Status'] ?? 1) == 0 && is_array($ps['Detail'] ?? null)) {
                // Identity fields match-standings rows carry (leaderboard keys people by
                // MundaneId; profile link / park column). Team brackets have no single mundane.
                $ident = [];
                $isTeamGs = ($bracketParticipants === 'team');
                $ir = $this->q("SELECT p.participant_id, p.park_id,
						" . ($isTeamGs ? "pk.name" : "COALESCE(pk.name, MIN(mpark.name))") . " AS park_name,
						" . ($isTeamGs ? "0" : "COALESCE(MIN(pm.mundane_id), 0)") . " AS mundane_id
					FROM " . DB_PREFIX . "participant p
						" . ($isTeamGs ? "" : "LEFT JOIN " . DB_PREFIX . "participant_mundane pm ON pm.participant_id = p.participant_id
						LEFT JOIN " . DB_PREFIX . "mundane mn ON mn.mundane_id = pm.mundane_id
						LEFT JOIN " . DB_PREFIX . "park mpark ON mpark.park_id = mn.park_id") . "
						LEFT JOIN " . DB_PREFIX . "park pk ON pk.park_id = p.park_id
					WHERE p.bracket_id = $bracket_id
					GROUP BY p.participant_id, p.park_id, pk.name");
                if ($ir) {
                    while ($ir->next()) {
                        $ident[(int)$ir->participant_id] = [(int)$ir->park_id, $ir->park_name, (int)$ir->mundane_id];
                    }
                }
                foreach ($ps['Detail'] as $i => &$row) {
                    $row['Rank'] = ($row['Place'] !== null) ? (int)$row['Place'] : $i + 1;
                    $row['Placed'] = ($row['Place'] !== null);
                    $row['Provisional'] = $provisional;
                    [$row['ParkId'], $row['ParkName'], $row['MundaneId']] = $ident[(int)$row['ParticipantId']] ?? [0, null, 0];
                    $row['IsTeam'] = $isTeamGs;
                    // Match-standings keys the placement list groups on (no W/L/T/B here).
                    $row['Points'] = (float)$row['Total'];
                    $row['Wins']   = 0;
                    $row['Losses'] = 0;
                    $row['Ties']   = 0;
                    $row['Byes']   = 0;
                }
                unset($row);
            }
            return $ps;
        }

        // Win/loss result codes come from the single shared mapping (directional
        // forfeit/DQ + legacy codes), identical to ResolveWinnerId.
        $p1Wins = TournamentReport::sqlP1Wins();
        $p2Wins = TournamentReport::sqlP2Wins();

        if ($bracketParticipants === 'team') {
            // Team brackets: group only by participant (not by mundane_id) so each team
            // yields exactly one standings row. No per-member award decoration.
            $sql = "SELECT
					p.participant_id,
					p.participant_number,
					p.alias,
					p.park_id,
					pk.name AS park_name,
					p.warrior_level,
					COUNT(CASE WHEN (m.participant_1_id = p.participant_id AND m.result IN ($p1Wins)) OR (m.participant_2_id = p.participant_id AND m.result IN ($p2Wins)) THEN 1 END) AS wins,
					COUNT(CASE WHEN (m.participant_1_id = p.participant_id AND m.result IN ($p2Wins)) OR (m.participant_2_id = p.participant_id AND m.result IN ($p1Wins)) THEN 1 END) AS losses,
					COUNT(CASE WHEN (m.participant_1_id = p.participant_id OR m.participant_2_id = p.participant_id) AND m.result = 'tie' THEN 1 END) AS ties,
					COUNT(CASE WHEN m.result IS NULL OR m.result = '' THEN NULL
					            WHEN m.participant_1_id = p.participant_id AND m.participant_2_id = 0 THEN 1
					            WHEN m.participant_2_id = p.participant_id AND m.participant_1_id = 0 THEN 1 END) AS byes,
					p.im_wins, p.im_current_streak, p.im_max_streak,
					p.status, p.withdraw_mode
				FROM " . DB_PREFIX . "participant p
					LEFT JOIN " . DB_PREFIX . "match m ON (m.participant_1_id = p.participant_id OR m.participant_2_id = p.participant_id) AND m.bracket_id = $bracket_id AND m.voided = 0
					LEFT JOIN " . DB_PREFIX . "park pk ON pk.park_id = p.park_id
				WHERE p.bracket_id = $bracket_id
				GROUP BY p.participant_id, p.participant_number, p.alias, p.park_id, p.warrior_level, pk.name, p.status, p.withdraw_mode
				ORDER BY wins DESC, losses ASC, p.participant_id ASC";

            $r = $this->q($sql);
            $standings = [];
            $roster = $this->teamRoster($bracket_id);
            if ($r !== false && $r->size() > 0) {
                while ($r->next()) {
                    $wins   = (int)$r->wins;
                    $losses = (int)$r->losses;
                    $ties   = (int)$r->ties;
                    $pid    = (int)$r->participant_id;
                    $standings[] = [
                        'ParticipantId'    => $pid,
                        'ParticipantNumber' => (int)$r->participant_number,
                        'Alias'            => $r->alias,
                        'ParkId'           => (int)$r->park_id,
                        'ParkName'         => $r->park_name,
                        'MundaneId'        => 0,
                        'IsTeam'           => true,
                        'TeamWarriorLevel' => (int)$r->warrior_level,
                        'Members'          => $roster[$pid] ?? [],
                        'Wins'             => $wins,
                        'Losses'           => $losses,
                        'Ties'             => $ties,
                        'Byes'             => (int)$r->byes,
                        'Points'           => ($wins * 3) + ($ties * 1),
                        'ImWins'           => (int)$r->im_wins,
                        'ImCurStreak'      => (int)$r->im_current_streak,
                        'ImMaxStreak'      => (int)$r->im_max_streak,
                        'Status'           => (string)$r->status,
                        'WithdrawMode'     => (string)$r->withdraw_mode,
                    ];
                }
            }
        } else {
            // Individual bracket path (unchanged)
            $sql = "SELECT
					p.participant_id,
					p.participant_number,
					p.alias,
					p.park_id,
					COALESCE(pk.name, mpark.name) AS park_name,
					pm.mundane_id,
					COUNT(CASE WHEN (m.participant_1_id = p.participant_id AND m.result IN ($p1Wins)) OR (m.participant_2_id = p.participant_id AND m.result IN ($p2Wins)) THEN 1 END) AS wins,
					COUNT(CASE WHEN (m.participant_1_id = p.participant_id AND m.result IN ($p2Wins)) OR (m.participant_2_id = p.participant_id AND m.result IN ($p1Wins)) THEN 1 END) AS losses,
					COUNT(CASE WHEN (m.participant_1_id = p.participant_id OR m.participant_2_id = p.participant_id) AND m.result = 'tie' THEN 1 END) AS ties,
					COUNT(CASE WHEN m.result IS NULL OR m.result = '' THEN NULL
					            WHEN m.participant_1_id = p.participant_id AND m.participant_2_id = 0 THEN 1
					            WHEN m.participant_2_id = p.participant_id AND m.participant_1_id = 0 THEN 1 END) AS byes,
					p.im_wins, p.im_current_streak, p.im_max_streak,
					p.status, p.withdraw_mode
				FROM " . DB_PREFIX . "participant p
					LEFT JOIN " . DB_PREFIX . "participant_mundane pm ON pm.participant_id = p.participant_id
						LEFT JOIN " . DB_PREFIX . "mundane mn ON mn.mundane_id = pm.mundane_id
							LEFT JOIN " . DB_PREFIX . "park mpark ON mpark.park_id = mn.park_id
					LEFT JOIN " . DB_PREFIX . "match m ON (m.participant_1_id = p.participant_id OR m.participant_2_id = p.participant_id) AND m.bracket_id = $bracket_id AND m.voided = 0
					LEFT JOIN " . DB_PREFIX . "park pk ON pk.park_id = p.park_id
				WHERE p.bracket_id = $bracket_id
				GROUP BY p.participant_id, p.participant_number, p.alias, p.park_id, pm.mundane_id, park_name, p.status, p.withdraw_mode
				ORDER BY wins DESC, losses ASC, p.participant_id ASC";

            $r = $this->q($sql);
            $standings = [];
            $std_mids = [];
            if ($r !== false && $r->size() > 0) {
                while ($r->next()) {
                    $wins   = (int)$r->wins;
                    $losses = (int)$r->losses;
                    $ties   = (int)$r->ties;
                    $mid = (int)$r->mundane_id;
                    if ($mid > 0) {
                        $std_mids[$mid] = true;
                    }
                    $standings[] = [
                        'ParticipantId' => (int)$r->participant_id,
                        'ParticipantNumber' => (int)$r->participant_number,
                        'Alias'         => $r->alias,
                        'ParkId'        => (int)$r->park_id,
                        'ParkName'      => $r->park_name,
                        'MundaneId'     => $mid,
                        'WarriorCount'  => 0,
                        'WarriorRank'   => 0,
                        'IsWarlord'     => false,
                        'IsKnightSword' => false,
                        'Wins'          => $wins,
                        'Losses'        => $losses,
                        'Ties'          => $ties,
                        'Byes'          => (int)$r->byes,
                        'Points'        => ($wins * 3) + ($ties * 1),
                        'ImWins'        => (int)$r->im_wins,
                        'ImCurStreak'   => (int)$r->im_current_streak,
                        'ImMaxStreak'   => (int)$r->im_max_streak,
                        'Status'        => (string)$r->status,
                        'WithdrawMode'  => (string)$r->withdraw_mode,
                    ];
                }
            }

            // Batched award decoration (replaces 4 correlated subqueries per row)
            if (!empty($std_mids)) {
                $awards_map = $this->fetchAwardsForMundanes(array_keys($std_mids));
                foreach ($standings as &$s) {
                    $mid = (int)$s['MundaneId'];
                    if ($mid > 0 && isset($awards_map[$mid])) {
                        $s['WarriorCount']  = $awards_map[$mid]['warrior_count'];
                        $s['WarriorRank']   = $awards_map[$mid]['warrior_rank'];
                        $s['IsWarlord']     = $awards_map[$mid]['is_warlord'];
                        $s['IsKnightSword'] = $awards_map[$mid]['is_knight_sword'];
                    }
                }
                unset($s);
            }
        }

        // Assign competition ranking: tied participants share a rank, next rank skips
        // Prefer the already-loaded $this->Bracket->method when it matches the requested
        // bracket_id (mirrors getRoundRobinTopTied) — falls back to a query otherwise.
        // Look up the bracket method by id. $this->Bracket may have no active record
        // in this call path (e.g. standings for a tournament with no participants),
        // and reading its fields would throw "no active record set".
        // Reuse the bracket method already loaded at the top of GetStandings
        // ($bracketMethodGs) instead of re-querying the same bracket row.
        $bracketMethod = $bracketMethodGs;

        if ($bracketMethod === 'ironman') {
            // Wins and streaks are denormalized onto ork_participant (maintained incrementally
            // by RecordIronmanWin) and are GLOBAL across rings. Defensively rebuild them from
            // ork_match here so standings self-heal from any drift left by the incremental
            // maintenance (whose transaction is a no-op on MyISAM). Only drifted rows are written.
            $imStats = $this->RecomputeIronmanStats($bracket_id);
            foreach ($standings as &$s) {
                $pid = (int)$s['ParticipantId'];
                $st  = $imStats[$pid] ?? ['wins' => (int)$s['ImWins'], 'current' => (int)$s['ImCurStreak'], 'max' => (int)$s['ImMaxStreak']];
                $s['Wins']          = $st['wins'];
                $s['Losses']        = 0; // losses are not tracked in an ironman (owner)
                $s['Ties']          = 0;
                $s['Byes']          = 0; // a fight recorded without its loser is not a bye
                $s['Points']        = $st['wins'] * 3;
                $s['MaxStreak']     = $st['max'];
                $s['CurrentStreak'] = $st['current'];
            }
            unset($s);
            // Re-sort and re-rank by the ironman rule (owner): total Wins, then best streak
            // (MaxStreak). Fighters level on both share the place.
            usort($standings, function ($a, $b) {
                if ($b['Wins'] !== $a['Wins']) {
                    return $b['Wins'] - $a['Wins'];
                }
                return ($b['MaxStreak'] ?? 0) - ($a['MaxStreak'] ?? 0);
            });
            $rank = 1;
            $count = count($standings);
            for ($i = 0; $i < $count;) {
                $j = $i;
                while ($j < $count
                    && $standings[$j]['Wins'] === $standings[$i]['Wins']
                    && ($standings[$j]['MaxStreak'] ?? 0) === ($standings[$i]['MaxStreak'] ?? 0)) {
                    $j++;
                }
                for ($k = $i; $k < $j; $k++) {
                    $standings[$k]['Rank'] = $rank;
                }
                $rank += ($j - $i);
                $i = $j;
            }
        } elseif ($bracketMethod === 'single' || $bracketMethod === 'double') {
            // Elimination placement is derived from BRACKET DEPTH (how far each competitor
            // advanced before being eliminated), not a raw win-count proxy: champion (never
            // eliminated) = 1st, the final's loser = 2nd, semifinal losers tie for 3rd, etc.
            // Byes count as advancement (they record a win, never an elimination). Win count
            // survives only as a display/secondary tiebreak inside a shared depth.
            $this->assignEliminationRanks($standings, $bracket_id, $bracketMethod);
        } elseif ($bracketMethod === 'round-robin' || $bracketMethod === 'swiss') {
            // Main record without tiebreaker matches, Swiss tiebreaks, shared ranks.
            $this->rankNonElim($standings, $bracketMethod, $this->recordTable($bracket_id));
        } else {
            // Order by points then fewest losses so the competition-ranking loop
            // below (which groups consecutive equal Points+Losses) sees the array
            // in the order it assumes. The SQL ORDER BY (wins DESC) diverges from
            // points order when ties exist, so re-sort here.
            usort($standings, function ($a, $b) {
                if ($b['Points'] !== $a['Points']) {
                    return $b['Points'] - $a['Points'];
                }
                return $a['Losses'] - $b['Losses'];
            });
            $rank = 1;
            $count = count($standings);
            for ($i = 0; $i < $count;) {
                $j = $i;
                while ($j < $count && $standings[$j]['Points'] === $standings[$i]['Points'] && $standings[$j]['Losses'] === $standings[$i]['Losses']) {
                    $j++;
                }
                for ($k = $i; $k < $j; $k++) {
                    $standings[$k]['Rank'] = $rank;
                }
                $rank += ($j - $i);
                $i = $j;
            }
        }

        // Who is placed. Withdrawal keeps the place earned (elimination: by how far they got,
        // their walkovers counting as losses; round-robin forfeit / Swiss / ironman: by the
        // record they hold). Unplaced, listed last with Placed=false: disqualified fighters,
        // round-robin annulled withdrawals, and in a drawn format (single, double, Swiss,
        // round-robin) anyone who is in no match at all (left out of the draw as a no-show).
        // Relative order inside each group is kept; ranks are renumbered so ties still share.
        $drawn = in_array($bracketMethod, ['single', 'double', 'swiss', 'round-robin'], true) ? $this->drawnParticipants($bracket_id) : [];
        $tiers = [[], []];
        foreach ($standings as $s) {
            $unplaced = self::isUnplacedRow($s, $drawn, $bracketMethod);
            $s['Placed'] = !$unplaced;
            $tiers[$unplaced ? 1 : 0][] = $s;
        }
        $standings = [];
        $pos = 0;
        foreach ($tiers as $group) {
            $prevOrig = null;
            $rank = 0;
            foreach ($group as $s) {
                $pos++;
                $orig = $s['Rank'] ?? null;
                if ($rank === 0 || $orig === null || $orig !== $prevOrig) {
                    $rank = $pos;
                }
                $prevOrig = $orig;
                $s['Rank'] = $rank;
                $s['Provisional'] = $provisional;
                $standings[] = $s;
            }
        }
        return Success($standings);
    }

    /**
     * assignEliminationRanks(&$standings, $bracket_id, $method)
     * Sorts and ranks single/double-elimination standings by bracket depth: the round in
     * which each competitor was finally eliminated. Deeper = better place; equal depth =
     * tied place (both semifinal losers share 3rd). Never-eliminated competitors (the
     * champion, or everyone still alive mid-bracket) rank first. For double-elim only a
     * losers-bracket or grand-final loss eliminates a competitor (a winners-bracket loss
     * just drops them to the losers bracket). A resolved 3rd place match between the two
     * semifinal losers splits them: its winner takes 3rd, its loser 4th — depths are scaled
     * ×2 so the winner can sit half a round above the shared semifinal depth without
     * colliding with the finals loser.
     * Withdrawal keeps the place earned: a walkover loss counts like any loss, and a fighter
     * whose last match was voided (two withdrawn fighters met, or a withdrawn fighter's bye)
     * is placed as a loser of that round. Mutates $standings, assigning each a 'Rank'.
     */
    private function assignEliminationRanks(array &$standings, $bracket_id, $method)
    {
        if (empty($standings)) {
            return;
        }
        $bracket_id = (int)$bracket_id;

        // Load resolved, non-voided matches; track the deepest losers-bracket round so the
        // grand final scores just below it (its loser is the runner-up).
        $rows = [];
        $voids = [];
        $maxLbRound = 0;
        $maxGfRound = 0;
        $maxWrRound = 0;
        $mr = $this->q("SELECT participant_1_id, participant_2_id, round, bracket_side, result, voided
			FROM " . DB_PREFIX . "match
			WHERE bracket_id = $bracket_id AND ((result IS NOT NULL AND result != '' AND voided = 0) OR voided = 1 OR bracket_side IN ('winners','losers'))");
        if ($mr) {
            while ($mr->next()) {
                $side = (string)$mr->bracket_side;
                $rnd  = (int)$mr->round;
                if ($side === 'winners') {
                    $maxWrRound = max($maxWrRound, $rnd);
                }
                if ($method === 'double' && $side === 'losers') {
                    $maxLbRound = max($maxLbRound, $rnd);
                }
                if ((int)$mr->voided === 1) {
                    $voids[] = [(int)$mr->participant_1_id, (int)$mr->participant_2_id, $rnd, $side];
                    continue;
                }
                if ((string)$mr->result === '') {
                    continue;
                }
                if ($method === 'double' && $side === 'grand-final') {
                    $maxGfRound = max($maxGfRound, $rnd);
                }
                $rows[] = [(int)$mr->participant_1_id, (int)$mr->participant_2_id, $rnd, $side, (string)$mr->result];
            }
        }
        $gfDepth = ($maxLbRound + 1) * 2;

        // depth[participant_id] = round at which they were finally eliminated (deeper = further).
        $depth = [];
        $tbWinner = 0;
        $tbLoser  = 0;
        foreach ($rows as [$p1, $p2, $rnd, $side, $result]) {
            [$w, $l] = $this->resolveWinnerLoser($result, $p1, $p2);
            if ($l <= 0) {
                continue;
            } // tie or bye — no elimination
            if ($side === 'tiebreaker-3rd') {
                // The 3rd-place playoff is not an elimination — it only orders the two
                // semifinal losers (winner=3rd, loser=4th), applied after the loop.
                $tbWinner = $w;
                $tbLoser  = $l;
                continue;
            }
            if ($method === 'double') {
                if ($side === 'losers') {
                    $d = $rnd * 2;
                } elseif ($side === 'grand-final') {
                    // After a Grand-Final reset there are two grand-final rows (GF1 round 1,
                    // GF2 round 2). Only the highest-round resolved GF decides eliminations.
                    if ($rnd < $maxGfRound) {
                        continue;
                    }
                    $d = $gfDepth;
                } else {
                    continue;
                } // winners-bracket loss only drops to LB
            } else {
                $d = $rnd * 2; // single-elim: the round of the (only) loss
            }
            if (!isset($depth[$l]) || $d > $depth[$l]) {
                $depth[$l] = $d;
            }
        }

        // Void matches: a withdrawn fighter who never got a result there is placed as a loser
        // of that round (in double elimination a void winners match drops them to where the
        // losers bracket would have taken them, and they forfeit from there).
        foreach ($voids as [$p1, $p2, $rnd, $side]) {
            foreach ([$p1, $p2] as $pid) {
                if ($pid <= 0 || isset($depth[$pid])) {
                    continue;
                }
                if ($method === 'double') {
                    if ($side === 'losers') {
                        $d = $rnd * 2;
                    } elseif ($side === 'grand-final') {
                        $d = $gfDepth;
                    } else {
                        $d = (($rnd <= 1) ? 1 : ($rnd - 1) * 2) * 2;
                    }
                } else {
                    $d = $rnd * 2;
                }
                $depth[$pid] = $d;
            }
        }

        // The 3rd place match only orders the two semifinal losers; it never lifts anyone else
        // (a stale pairing after a corrected semifinal cannot outrank the final's winner).
        $semiDepth = max(0, $maxWrRound - 1) * 2;
        if ($tbWinner > 0 && $method === 'single'
            && ($depth[$tbWinner] ?? -1) === $semiDepth && ($depth[$tbLoser] ?? -1) === $semiDepth) {
            $depth[$tbWinner] = $semiDepth + 1;
        }

        $INF = PHP_INT_MAX; // never eliminated → champion / still alive
        foreach ($standings as &$s) {
            $s['_elimDepth'] = $depth[(int)$s['ParticipantId']] ?? $INF;
        }
        unset($s);

        // Deepest first; win count / fewest losses only orders WITHIN an equal depth (display).
        usort($standings, function ($a, $b) {
            if ($a['_elimDepth'] !== $b['_elimDepth']) {
                return $b['_elimDepth'] <=> $a['_elimDepth'];
            }
            if ($b['Points'] !== $a['Points']) {
                return $b['Points'] - $a['Points'];
            }
            return $a['Losses'] - $b['Losses'];
        });

        // Competition ranks group strictly by elimination depth so tied depths share a place.
        $rank = 1;
        $count = count($standings);
        for ($i = 0; $i < $count;) {
            $j = $i;
            while ($j < $count && $standings[$j]['_elimDepth'] === $standings[$i]['_elimDepth']) {
                $j++;
            }
            for ($k = $i; $k < $j; $k++) {
                $standings[$k]['Rank'] = $rank;
            }
            $rank += ($j - $i);
            $i = $j;
        }
        foreach ($standings as &$s) {
            unset($s['_elimDepth']);
        }
        unset($s);
    }

    /** Result codes meaning participant 1 / participant 2 won (mirrors TournamentReport::sqlP1Wins). */
    private const P1_WIN_CODES = ['1-wins', '2-forfeits', '2-is-disqualified', '2-is-bye'];
    private const P2_WIN_CODES = ['2-wins', 'forfeit', 'disqualified', '1-forfeits', '1-is-disqualified', '1-is-bye'];

    /**
     * recordTable($bracket_id)
     * The main record of every fighter in a round-robin or Swiss bracket, read from its
     * non-void matches. Tiebreaker matches (bracket_side 'tiebreaker') never change the
     * record: they only order fighters still level after every other rule (TbPoints).
     *
     * Match points: win 3, draw 1, loss 0; a bye is a win (3), a round-robin bye (no result)
     * is not. Swiss tiebreaks (owner spec):
     *  - Buchholz: the match points of every opponent met (a rematch counts each time);
     *  - Sonneborn-Berger: match points of the opponents beaten plus half of those drawn;
     *  - a bye has no opponent, so it adds nothing to Buchholz or Sonneborn-Berger;
     *  - a walkover or forfeit is a meeting (the withdrawn opponent's points count);
     *  - FoughtWins: wins from a fought result (not a bye, walkover, forfeit or DQ).
     * Returns ['rows' => [pid => stats], 'h2h' => [a][b] => match points a took from b,
     *          'met' => [a][b] => meetings].
     */
    private function recordTable(int $bracket_id): array
    {
        $rows = [];
        $h2h  = [];
        $met  = [];
        $blank = ['wins' => 0, 'losses' => 0, 'ties' => 0, 'byes' => 0, 'points' => 0, 'opps' => [], 'beaten' => [], 'drawn' => [], 'fw' => 0, 'tb' => 0];
        $pr = $this->q("SELECT participant_id FROM " . DB_PREFIX . "participant WHERE bracket_id = $bracket_id");
        while ($pr && $pr->next()) {
            $rows[(int)$pr->participant_id] = $blank;
        }
        $mr = $this->q("SELECT participant_1_id AS a, participant_2_id AS b, result, bracket_side, auto_resolved
				FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND voided = 0");
        while ($mr && $mr->next()) {
            $a = (int)$mr->a;
            $b = (int)$mr->b;
            $res = (string)$mr->result;
            if ($a <= 0 && $b <= 0) {
                continue;
            }
            if ($a <= 0 || $b <= 0) {
                $p = $a > 0 ? $a : $b;
                if (!isset($rows[$p])) {
                    continue;
                }
                $rows[$p]['byes']++;
                $pWins = ($a > 0) ? in_array($res, self::P1_WIN_CODES, true) : in_array($res, self::P2_WIN_CODES, true);
                if ($pWins && (string)$mr->bracket_side !== 'tiebreaker') {
                    $rows[$p]['wins']++;
                    $rows[$p]['points'] += 3;
                }
                continue;
            }
            $pts = self::matchPoints($res);
            if ($pts === null || !isset($rows[$a], $rows[$b])) {
                continue;
            }
            [$pa, $pb] = $pts;
            if ((string)$mr->bracket_side === 'tiebreaker') {
                $rows[$a]['tb'] += $pa;
                $rows[$b]['tb'] += $pb;
                continue;
            }
            $fought = (int)$mr->auto_resolved === 0 && in_array($res, ['1-wins', '2-wins'], true);
            foreach ([[$a, $b, $pa], [$b, $a, $pb]] as [$x, $y, $px]) {
                $rows[$x]['points'] += $px;
                $rows[$x]['opps'][] = $y;
                $h2h[$x][$y] = ($h2h[$x][$y] ?? 0) + $px;
                $met[$x][$y] = ($met[$x][$y] ?? 0) + 1;
                if ($px === 3) {
                    $rows[$x]['wins']++;
                    $rows[$x]['beaten'][] = $y;
                    if ($fought) {
                        $rows[$x]['fw']++;
                    }
                } elseif ($px === 1) {
                    $rows[$x]['ties']++;
                    $rows[$x]['drawn'][] = $y;
                } else {
                    $rows[$x]['losses']++;
                }
            }
        }
        foreach ($rows as $pid => $r) {
            $buch = 0;
            foreach ($r['opps'] as $o) {
                $buch += $rows[$o]['points'] ?? 0;
            }
            $sb = 0.0;
            foreach ($r['beaten'] as $o) {
                $sb += $rows[$o]['points'] ?? 0;
            }
            foreach ($r['drawn'] as $o) {
                $sb += ($rows[$o]['points'] ?? 0) / 2;
            }
            $rows[$pid]['buchholz'] = $buch;
            $rows[$pid]['sb'] = $sb;
        }
        return ['rows' => $rows, 'h2h' => $h2h, 'met' => $met];
    }

    /**
     * rankNonElim(&$standings, $method, $table)
     * Sorts and competition-ranks round-robin / Swiss standings rows (each with
     * ParticipantId) using recordTable(). Overwrites Wins/Losses/Ties/Byes/Points with the
     * main record (tiebreaker matches excluded) and adds TiebreakPoints; Swiss rows also get
     * Buchholz, SonnebornBerger, HeadToHead (null unless every fighter in the tied group met
     * every other) and FoughtWins.
     *  - Round robin: Points, then fewest Losses, then tiebreaker match points.
     *  - Swiss: Points, Buchholz, Sonneborn-Berger, head-to-head among the tied (only when all
     *    of them have met), FoughtWins, then tiebreaker match points.
     * Rows still level on every key share a Rank. Optional 'Seed' orders inside a shared rank.
     */
    private function rankNonElim(array &$standings, string $method, array $table): void
    {
        $swiss = ($method === 'swiss');
        foreach ($standings as &$s) {
            $t = $table['rows'][(int)$s['ParticipantId']] ?? null;
            if ($t === null) {
                $t = ['wins' => 0, 'losses' => 0, 'ties' => 0, 'byes' => 0, 'points' => 0, 'tb' => 0, 'buchholz' => 0, 'sb' => 0.0, 'fw' => 0];
            }
            $s['Wins']   = $t['wins'];
            $s['Losses'] = $t['losses'];
            $s['Ties']   = $t['ties'];
            $s['Byes']   = $t['byes'];
            $s['Points'] = $t['points'];
            $s['TiebreakPoints'] = $t['tb'];
            if ($swiss) {
                $s['Buchholz']        = $t['buchholz'];
                $s['SonnebornBerger'] = $t['sb'];
                $s['FoughtWins']      = $t['fw'];
                $s['HeadToHead']      = null;
            }
        }
        unset($s);

        if ($swiss) {
            $outer = fn ($a, $b) => [$b['Points'], $b['Buchholz'], $b['SonnebornBerger']] <=> [$a['Points'], $a['Buchholz'], $a['SonnebornBerger']];
            usort($standings, $outer);
            // Head-to-head inside each group level on points, Buchholz and SB, only when every
            // fighter in the group has met every other one.
            $n = count($standings);
            for ($i = 0; $i < $n;) {
                $j = $i + 1;
                while ($j < $n && $outer($standings[$i], $standings[$j]) === 0) {
                    $j++;
                }
                if ($j - $i >= 2) {
                    $ids = array_map(fn ($r) => (int)$r['ParticipantId'], array_slice($standings, $i, $j - $i));
                    $allMet = true;
                    foreach ($ids as $x) {
                        foreach ($ids as $y) {
                            if ($x !== $y && empty($table['met'][$x][$y])) {
                                $allMet = false;
                                break 2;
                            }
                        }
                    }
                    if ($allMet) {
                        for ($k = $i; $k < $j; $k++) {
                            $x = (int)$standings[$k]['ParticipantId'];
                            $h = 0;
                            foreach ($ids as $y) {
                                $h += ($x !== $y) ? ($table['h2h'][$x][$y] ?? 0) : 0;
                            }
                            $standings[$k]['HeadToHead'] = $h;
                        }
                    }
                }
                $i = $j;
            }
            $key = fn ($r) => [$r['Points'], $r['Buchholz'], $r['SonnebornBerger'], (int)($r['HeadToHead'] ?? 0), $r['FoughtWins'], $r['TiebreakPoints']];
        } else {
            $key = fn ($r) => [$r['Points'], -$r['Losses'], $r['TiebreakPoints']];
        }
        usort($standings, function ($a, $b) use ($key) {
            return ($key($b) <=> $key($a))
                ?: (((int)($a['Seed'] ?? 0) <= 0) <=> ((int)($b['Seed'] ?? 0) <= 0))
                ?: ((int)($a['Seed'] ?? 0) <=> (int)($b['Seed'] ?? 0))
                ?: ((int)$a['ParticipantId'] <=> (int)$b['ParticipantId']);
        });
        $rank = 1;
        $n = count($standings);
        for ($i = 0; $i < $n;) {
            $j = $i;
            while ($j < $n && $key($standings[$j]) == $key($standings[$i])) {
                $j++;
            }
            for ($k = $i; $k < $j; $k++) {
                $standings[$k]['Rank'] = $rank;
            }
            $rank += ($j - $i);
            $i = $j;
        }
    }

    /**
     * GetPlayerHistory($request)
     * A player's tournament history (sourced from the Report lib) decorated with each
     * entry's Placement. Standings are resolved ONCE per distinct bracket (batched
     * via a memo) rather than once per row — keeping this placement orchestration in the
     * lib layer instead of the thin model. Request: MundaneId.
     * Placement is final only when the bracket is complete/finalized; for any other
     * bracket it is the current live rank and 'Provisional' is true.
     * Returns Success([...rows, each with an added integer|null 'Placement' and bool 'Provisional'...]).
     */
    public function GetPlayerHistory($request)
    {
        $mundane_id = (int)($request['MundaneId'] ?? 0);
        if (!valid_id($mundane_id)) {
            return Success([]);
        }

        $report = Ork3::$Lib->report->GetPlayerTournamentHistory(['MundaneId' => $mundane_id]);
        $rows = (isset($report['Detail']) && is_array($report['Detail'])) ? $report['Detail'] : [];
        if (empty($rows)) {
            return Success([]);
        }

        // Live bracket statuses, fetched fresh in one query (the Report history rows are
        // cached for up to 30 minutes, so a status carried there could be stale).
        $bracketIds = array_unique(array_map(function ($r) {
            return (int)$r['BracketId'];
        }, $rows));
        $bracketStatus = [];
        $bs = $this->q("SELECT bracket_id, status FROM " . DB_PREFIX . "bracket WHERE bracket_id IN (" . implode(',', $bracketIds) . ")");
        if ($bs !== false) {
            while ($bs->next()) {
                $bracketStatus[(int)$bs->bracket_id] = (string)$bs->status;
            }
        }

        // Memoize standings per BracketId so each bracket's standings are computed at most
        // once, then map each history row's participant to its competition Rank.
        $bracketStandings = [];
        foreach ($rows as &$row) {
            $bid = (int)$row['BracketId'];
            if (!array_key_exists($bid, $bracketStandings)) {
                $s = $this->GetStandings(['BracketId' => $bid]);
                $bracketStandings[$bid] = (isset($s['Detail']) && is_array($s['Detail'])) ? $s['Detail'] : [];
            }
            $row['Placement'] = null;
            $row['Provisional'] = !in_array($bracketStatus[$bid] ?? '', ['complete', 'finalized'], true);
            foreach ($bracketStandings[$bid] as $st) {
                if ((int)$st['ParticipantId'] === (int)$row['ParticipantId']) {
                    // The standings' own verdict: a row they leave unplaced (disqualified,
                    // annulled, never scored, left out of the draw) has no place here either.
                    if (($st['Placed'] ?? true) !== false && (int)($st['Rank'] ?? 0) > 0) {
                        $row['Placement'] = (int)$st['Rank'];
                    }
                    break;
                }
            }
        }
        unset($row);
        return Success($rows);
    }

    /**
     * DeleteBracket($request)
     * Deletes a bracket in any state, with its entrants, teams, matches and every result
     * recorded in it. Tournament registrations stay.
     *
     * Request: Token, TournamentId, BracketId
     */
    public function DeleteBracket($request)
    {
        if (!$this->check_auth($request)) {
            return NoAuthorization();
        }

        $bracket_id    = (int)($request['BracketId']    ?? 0);
        $tournament_id = (int)($request['TournamentId'] ?? 0);
        if (!valid_id($bracket_id)) {
            return InvalidParameter('BracketId required');
        }
        if (!valid_id($tournament_id)) {
            return InvalidParameter('TournamentId required');
        }

        $chk = $this->q("SELECT bracket_id FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id AND tournament_id = $tournament_id");
        if (!$chk || !$chk->next()) {
            return InvalidParameter('Bracket not found in this tournament');
        }

        // Delete all related data in dependency order
        $seq = 0;
        $txOut = $this->tnTransaction((int)$tournament_id, function () use ($tournament_id, $bracket_id, $request, &$seq) {
            $this->deleteTeamRows('bracket_id', $bracket_id);
            $this->q('DELETE pm FROM ' . DB_PREFIX . 'participant_mundane pm'
                . ' INNER JOIN ' . DB_PREFIX . 'participant p ON pm.participant_id = p.participant_id'
                . ' WHERE p.bracket_id = ' . $bracket_id);
            $this->q('DELETE FROM ' . DB_PREFIX . 'match              WHERE bracket_id = ' . $bracket_id);
            $this->q('DELETE FROM ' . DB_PREFIX . 'participant        WHERE bracket_id = ' . $bracket_id);
            $this->q('DELETE FROM ' . DB_PREFIX . 'bracket_officiant  WHERE bracket_id = ' . $bracket_id);
            $this->q('DELETE FROM ' . DB_PREFIX . 'seed               WHERE bracket_id = ' . $bracket_id);
            $this->q('DELETE FROM ' . DB_PREFIX . 'bracket            WHERE bracket_id = ' . $bracket_id);
            $actor_id  = (int)Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? '');
            $action_id = $this->requestActionId($request);
            $seq = $this->tnEmitEvent($tournament_id, $bracket_id, 'bracket_deleted', [
                'bracket_id' => $bracket_id,
            ], $actor_id, $action_id);
            return Success(true);
        });
        if ((int)($txOut['Status'] ?? 1) !== 0) {
            return $txOut;
        }

        $this->bustTournamentReportCache();
        $this->tnPublishSeq($tournament_id, $seq);
        return Success($bracket_id);
    }

    public function ClearBracketMatches($request)
    {
        if (!$this->check_auth($request)) {
            return NoAuthorization();
        }

        $bracket_id    = (int)($request['BracketId']    ?? 0);
        $tournament_id = (int)($request['TournamentId'] ?? 0);
        if (!valid_id($bracket_id)) {
            return InvalidParameter('BracketId required');
        }
        if (!valid_id($tournament_id)) {
            return InvalidParameter('TournamentId required');
        }

        $chk = $this->q("SELECT bracket_id FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id AND tournament_id = $tournament_id");
        if (!$chk || !$chk->next()) {
            return InvalidParameter('Bracket not found in this tournament');
        }

        $actor_id  = (int)Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? '');
        $action_id = $this->requestActionId($request);

        $seq = 0;
        $txOut = $this->tnTransaction((int)$tournament_id, function () use ($tournament_id, $bracket_id, $actor_id, $action_id, &$seq) {
            $err = $this->clearBracketLocked($tournament_id, $bracket_id, $actor_id, $action_id);
            if ($err !== null) {
                return $err;
            }
            $seq = $this->tnEmitEvent($tournament_id, $bracket_id, 'matches_cleared', [
                'bracket_id' => $bracket_id,
            ], $actor_id, $action_id);
            return Success(true);
        });
        if ((int)($txOut['Status'] ?? 1) !== 0) {
            return $txOut;
        }

        $this->bustTournamentReportCache();
        $this->tnPublishSeq($tournament_id, $seq);
        return Success($bracket_id);
    }

    /**
     * Erases a bracket's matches and everything derived from them, and returns it to setup
     * (inside the caller's transaction). Returns null, or the refusal.
     */
    private function clearBracketLocked(int $tournament_id, int $bracket_id, int $actor_id, ?string $action_id): ?array
    {
        $bm = $this->q('SELECT method, status, duration_minutes FROM ' . DB_PREFIX . 'bracket WHERE bracket_id = ' . $bracket_id);
        $cMethod = '';
        $cStatus = '';
        $cDur    = 0;
        if ($bm && $bm->next()) {
            $cMethod = (string)$bm->method;
            $cStatus = (string)$bm->status;
            $cDur    = (int)$bm->duration_minutes * 60;
        }
        // Clearing an ironman erases every fight: never on a finalized result.
        if ($cMethod === 'ironman' && $cStatus === 'finalized') {
            return InvalidParameter('This ironman is finalized. Reopen it first if its fights really must be erased.');
        }
        // A Swiss ended early (EndSwissAfterRound) gets back the rounds it was set up
        // with: the first early end since this draw was made recorded them.
        if ($cMethod === 'swiss') {
            $ev = $this->q("SELECT payload FROM " . DB_PREFIX . "tournament_event WHERE bracket_id = $bracket_id AND type = 'swiss_ended'
						AND seq > COALESCE((SELECT MAX(seq) FROM " . DB_PREFIX . "tournament_event WHERE bracket_id = $bracket_id AND type = 'matches_generated'), 0)
						ORDER BY seq ASC LIMIT 1");
            $pl = ($ev && $ev->next()) ? json_decode((string)$ev->payload, true) : null;
            if (is_array($pl) && isset($pl['rings_before'])) {
                $this->q("UPDATE " . DB_PREFIX . "bracket SET rings = " . max(1, (int)$pl['rings_before']) . " WHERE bracket_id = $bracket_id");
            }
        }
        $this->q('DELETE FROM ' . DB_PREFIX . 'match WHERE bracket_id = ' . $bracket_id . ' AND tournament_id = ' . $tournament_id);
        // A new draw gets a fresh tie decision.
        $this->q('UPDATE ' . DB_PREFIX . 'bracket SET tiebreaker_declined = 0 WHERE bracket_id = ' . $bracket_id);
        if ($cMethod === 'ironman') {
            // The shared clock goes back to idle with the fights.
            $this->tnEmitEvent($tournament_id, $bracket_id, 'ironman_timer', ['state' => 'idle', 'duration' => $cDur, 'elapsed' => 0, 'since' => null, 'op' => 'clear'], $actor_id, $action_id !== null ? substr($action_id, 0, 29) . ':timer' : null);
        }
        // Return the bracket to setup so it can be re-generated. Ironman is
        // unaffected: RecordIronmanWin re-flips status to 'active' when the next
        // fight is recorded (see the guarded UPDATE there).
        $this->q('UPDATE ' . DB_PREFIX . 'bracket SET status = \'setup\' WHERE bracket_id = ' . $bracket_id);
        // Ironman denormalized stats are derived from matches — reset them too.
        $this->q('UPDATE ' . DB_PREFIX . 'participant SET im_wins = 0, im_current_streak = 0, im_max_streak = 0 WHERE bracket_id = ' . $bracket_id);
        return null;
    }

    // -------------------------------------------------------------------------
    // Private generation algorithms
    // -------------------------------------------------------------------------

    /**
     * populate_swiss_round($bracket_id, $tournament_id, $target_round)
     * Pairs a Swiss round into its placeholder (0 v 0) rows. Owner rules:
     *  - fighters are ranked like the standings (match points, Buchholz, Sonneborn-Berger,
     *    head-to-head, fought wins), then by seed;
     *  - bye (odd field): the lowest-ranked fighter among those with the fewest byes, so
     *    nobody gets a second bye while someone has none; a higher one of them only when
     *    that avoids a rematch the lowest would force;
     *  - pairing minimises, over the whole round: rematches first (fewest repeat meetings),
     *    then the sum of squared match-point differences, then the distance from the Dutch
     *    order inside a score group (top half v bottom half). Not first-fit.
     * Rows left over (fewer active fighters than at the draw) are voided; extra rows are
     * added when more fighters are active than the draw made room for. Only active fighters
     * are paired. Returns the number of rematches in the round (0 when none).
     * $exclude: participant ids already placed in this round (their fought matches stand);
     * the rest of the round is paired among the others.
     */
    private function populate_swiss_round($bracket_id, $tournament_id, $target_round, array $exclude = [])
    {
        $bracket_id   = (int)$bracket_id;
        $target_round = (int)$target_round;
        $ph = $this->q(
            "SELECT match_id FROM " . DB_PREFIX . "match
			 WHERE bracket_id = $bracket_id AND round = $target_round AND bracket_side = 'winners'
			   AND participant_1_id = 0 AND participant_2_id = 0 AND (result IS NULL OR result = '')
			 ORDER BY `match` + 0 ASC, match_id ASC"
        );
        $placeholders = [];
        while ($ph && $ph->next()) {
            $placeholders[] = (int)$ph->match_id;
        }
        if (!$placeholders) {
            return 0;
        }

        // Active fighters in standings order (seed breaks a shared rank).
        $table = $this->recordTable($bracket_id);
        $rows  = [];
        $pr = $this->q("SELECT participant_id, seed FROM " . DB_PREFIX . "participant WHERE bracket_id = $bracket_id AND status IN ('active','')");
        while ($pr && $pr->next()) {
            if (!in_array((int)$pr->participant_id, $exclude, true)) {
                $rows[] = ['ParticipantId' => (int)$pr->participant_id, 'Seed' => (int)$pr->seed];
            }
        }
        if (count($rows) < 2 && $exclude) {
            // Only part of a round is re-paired and one fighter is left: the bye, if a row is free.
            if ($rows) {
                $this->q("UPDATE " . DB_PREFIX . "match SET participant_1_id = " . (int)$rows[0]['ParticipantId'] . ", participant_2_id = 0, result = '1-wins', auto_resolved = 0, voided = 0 WHERE match_id = " . $placeholders[0]);
                if (count($placeholders) > 1) {
                    $this->q("UPDATE " . DB_PREFIX . "match SET voided = 1 WHERE match_id IN (" . implode(',', array_slice($placeholders, 1)) . ")");
                }
            }
            return 0;
        }
        if (count($rows) < 2) {
            // One fighter (or none) left: nobody can be paired in this round or any later
            // one. Void the waiting rows so the bracket can finish; a reactivation clears
            // them again (swissClearLaterRounds) and they are redrawn.
            $this->q("UPDATE " . DB_PREFIX . "match SET voided = 1 WHERE bracket_id = $bracket_id AND bracket_side = 'winners'
				AND round + 0 >= $target_round AND participant_1_id = 0 AND participant_2_id = 0 AND (result IS NULL OR result = '')");
            return 0;
        }
        $this->rankNonElim($rows, 'swiss', $table);
        $ranked = array_map(fn ($r) => (int)$r['ParticipantId'], $rows);
        $points = [];
        foreach ($rows as $r) {
            $points[(int)$r['ParticipantId']] = (int)$r['Points'];
        }
        $met = $table['met'];

        // Byes so far (a one-sided row with a result).
        $byes = [];
        $bh = $this->q("SELECT participant_1_id AS a, participant_2_id AS b FROM " . DB_PREFIX . "match
			WHERE bracket_id = $bracket_id AND voided = 0 AND result IS NOT NULL AND result != ''
			  AND ((participant_1_id > 0 AND participant_2_id = 0) OR (participant_1_id = 0 AND participant_2_id > 0))");
        while ($bh && $bh->next()) {
            $p = (int)$bh->a > 0 ? (int)$bh->a : (int)$bh->b;
            $byes[$p] = ($byes[$p] ?? 0) + 1;
        }
        // A round a fighter sat out entirely (a late entrant, or a return after that round was
        // all fought) counts as a bye already had, so the next bye goes to someone who was there.
        if ($target_round > 1) {
            $played = [];
            $pr2 = $this->q("SELECT participant_1_id AS a, participant_2_id AS b, round + 0 AS r FROM " . DB_PREFIX . "match
				WHERE bracket_id = $bracket_id AND bracket_side = 'winners' AND voided = 0 AND round + 0 < $target_round");
            while ($pr2 && $pr2->next()) {
                foreach ([(int)$pr2->a, (int)$pr2->b] as $x) {
                    if ($x > 0) {
                        $played[$x][(int)$pr2->r] = true;
                    }
                }
            }
            foreach ($ranked as $p) {
                $missed = ($target_round - 1) - count($played[$p] ?? []);
                if ($missed > 0) {
                    $byes[$p] = ($byes[$p] ?? 0) + $missed;
                }
            }
        }

        $bye_pid = null;
        if (count($ranked) % 2 !== 0) {
            $fewest = min(array_map(fn ($p) => $byes[$p] ?? 0, $ranked));
            $cands  = array_values(array_filter(array_reverse($ranked), fn ($p) => ($byes[$p] ?? 0) === $fewest));
            $best = null;
            foreach (array_slice($cands, 0, 8) as $cand) {
                $rest = array_values(array_filter($ranked, fn ($x) => $x !== $cand));
                [$pairs, $rematches] = $this->swissPairRound($rest, $points, $met);
                if ($best === null || $rematches < $best[2]) {
                    $best = [$cand, $pairs, $rematches];
                }
                if ($rematches === 0) {
                    break;
                }
            }
            [$bye_pid, $pairs, $rematches] = $best;
        } else {
            [$pairs, $rematches] = $this->swissPairRound($ranked, $points, $met);
        }

        $needed = count($pairs) + ($bye_pid !== null ? 1 : 0);
        if ($needed > count($placeholders)) {
            $mx = $this->q("SELECT MAX(CASE WHEN round = $target_round THEN `match` + 0 END) AS mm, MAX(`order`) AS mo FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id");
            $mm = 0;
            $mo = 0;
            if ($mx && $mx->next()) {
                $mm = (int)$mx->mm;
                $mo = (int)$mx->mo;
            }
            for ($k = count($placeholders); $k < $needed; $k++) {
                $this->insert_match($bracket_id, $tournament_id, $target_round, ++$mm, ++$mo, 0, 0, 'winners');
                $placeholders[] = (int)$this->db->GetLastInsertId();
            }
        }

        $slot = 0;
        foreach ($pairs as [$p1, $p2]) {
            $mid = $placeholders[$slot++];
            $this->q("UPDATE " . DB_PREFIX . "match SET participant_1_id = " . (int)$p1 . ", participant_2_id = " . (int)$p2 . ", voided = 0 WHERE match_id = $mid");
        }
        if ($bye_pid !== null) {
            $mid = $placeholders[$slot++];
            $this->q("UPDATE " . DB_PREFIX . "match SET participant_1_id = $bye_pid, participant_2_id = 0, result = '1-wins', auto_resolved = 0, voided = 0 WHERE match_id = $mid");
        }
        // Rows nobody needs this round (fewer active fighters than at the draw).
        $left = array_slice($placeholders, $slot);
        if ($left) {
            $this->q("UPDATE " . DB_PREFIX . "match SET voided = 1 WHERE match_id IN (" . implode(',', array_map('intval', $left)) . ")");
        }
        return $rematches;
    }

    /**
     * swissPairRound($ranked, $points, $met)
     * Best pairing of an even list of fighters (in rank order): branch and bound over
     * cost = rematches (prior meetings of each pair) >> sum of squared match-point
     * differences >> distance from the Dutch top-half v bottom-half order within a score
     * group. The squared-difference part is bounded below by pairing the rest in rank order
     * (optimal for 1-D values), which prunes almost everything once a good round is found.
     * A step budget keeps result entry fast on huge fields (the best round found is used).
     * Returns [pairs, rematch count].
     */
    private function swissPairRound(array $ranked, array $points, array $met): array
    {
        $n = count($ranked);
        if ($n < 2) {
            return [[], 0];
        }
        // Position inside the score group, and the group size, for the Dutch preference.
        $gPos = [];
        $gSize = [];
        $byPts = [];
        foreach ($ranked as $p) {
            $byPts[$points[$p] ?? 0][] = $p;
        }
        foreach ($byPts as $grp) {
            foreach ($grp as $i => $p) {
                $gPos[$p] = $i;
                $gSize[$p] = count($grp);
            }
        }
        $R = 1000000000000; // rematch weight
        $S = 1000000;       // squared point difference weight
        $pairCost = function (int $a, int $b) use ($points, $met, $gPos, $gSize, $R, $S): int {
            $pa = $points[$a] ?? 0;
            $pb = $points[$b] ?? 0;
            $c = ($met[$a][$b] ?? 0) * $R + ($pa - $pb) * ($pa - $pb) * $S;
            if ($pa === $pb) {
                $c += abs(abs($gPos[$b] - $gPos[$a]) - intdiv($gSize[$a], 2));
            }
            return $c;
        };
        $lbSq = function (array $rest) use ($points, $S): int {
            $lb = 0;
            for ($i = 0; $i + 1 < count($rest); $i += 2) {
                $d = ($points[$rest[$i]] ?? 0) - ($points[$rest[$i + 1]] ?? 0);
                $lb += $d * $d * $S;
            }
            return $lb;
        };
        $best = PHP_INT_MAX;
        $bestPairs = null;
        $budget = 60000;
        $search = function (array $rest, int $cost, array $pairs) use (&$search, &$best, &$bestPairs, &$budget, $pairCost, $lbSq) {
            if (!$rest) {
                if ($cost < $best) {
                    $best = $cost;
                    $bestPairs = $pairs;
                }
                return;
            }
            if ($budget-- <= 0 && $bestPairs !== null) {
                return;
            }
            if ($cost + $lbSq($rest) >= $best) {
                return;
            }
            $first = array_shift($rest);
            $opts = [];
            foreach ($rest as $i => $c) {
                $opts[] = [$pairCost($first, $c), $i];
            }
            usort($opts, fn ($x, $y) => ($x[0] <=> $y[0]) ?: ($x[1] <=> $y[1]));
            foreach ($opts as [$pc, $i]) {
                if ($cost + $pc >= $best) {
                    break;
                }
                $sub = $rest;
                $partner = $sub[$i];
                array_splice($sub, $i, 1);
                $pairs[] = [$first, $partner];
                $search($sub, $cost + $pc, $pairs);
                array_pop($pairs);
                if ($budget <= 0 && $bestPairs !== null) {
                    return;
                }
            }
        };
        $search(array_values($ranked), 0, []);
        $rematches = 0;
        foreach ($bestPairs ?? [] as [$a, $b]) {
            $rematches += ($met[$a][$b] ?? 0) > 0 ? 1 : 0;
        }
        return [$bestPairs ?? [], $rematches];
    }

    private function insert_match($bracket_id, $tournament_id, $round, $match_num, $order, $p1_id, $p2_id, $bracket_side = 'winners')
    {
        $p1  = (int)$p1_id;
        $p2  = (int)$p2_id;
        $this->q(
            "INSERT INTO " . DB_PREFIX . "match
			(tournament_id, bracket_id, round, `match`, `order`, participant_1_id, participant_2_id, bracket_side, created)
			VALUES (:tid, :bid, :round, :match_num, :order, :p1, :p2, :bside, NOW())",
            [':tid' => (int)$tournament_id, ':bid' => (int)$bracket_id, ':round' => (int)$round, ':match_num' => (int)$match_num, ':order' => (int)$order, ':p1' => $p1, ':p2' => $p2, ':bside' => $bracket_side]
        );
    }

    /**
     * Bulk-insert match rows via chunked multi-row INSERTs (one round-trip per ~200
     * rows) instead of one INSERT per match. Column set and per-value casting mirror
     * insert_match() exactly, so the rows written are byte-for-byte identical.
     * Each $row is an ordered tuple matching insert_match()'s argument order:
     * [$bracket_id, $tournament_id, $round, $match_num, $order, $p1_id, $p2_id, $bracket_side].
     */
    private function insert_matches_batch(array $rows)
    {
        if (empty($rows)) {
            return;
        }
        $cols = "(tournament_id, bracket_id, round, `match`, `order`, participant_1_id, participant_2_id, bracket_side, created)";
        foreach (array_chunk($rows, 200) as $chunk) {
            $placeholders = [];
            $params = [];
            $i = 0;
            foreach ($chunk as $r) {
                $placeholders[] = "(:tid$i, :bid$i, :round$i, :mnum$i, :order$i, :p1$i, :p2$i, :bside$i, NOW())";
                $params[":tid$i"]   = (int)$r[1];
                $params[":bid$i"]   = (int)$r[0];
                $params[":round$i"] = (int)$r[2];
                $params[":mnum$i"]  = (int)$r[3];
                $params[":order$i"] = (int)$r[4];
                $params[":p1$i"]    = (int)$r[5];
                $params[":p2$i"]    = (int)$r[6];
                $params[":bside$i"] = $r[7];
                $i++;
            }
            $this->q(
                "INSERT INTO " . DB_PREFIX . "match $cols VALUES " . implode(', ', $placeholders),
                $params
            );
        }
    }

    /**
     * Returns the warrior seeding rank (0-12) for a participant.
     * 12 = Sword Knight (strongest), 11 = Warlord, 1-10 = OotW rank, 0 = unranked.
     */
    private function warrior_seed_rank(array $p): int
    {
        if (!empty($p['IsKnightSword'])) {
            return 12;
        }
        if (!empty($p['IsWarlord'])) {
            return 11;
        }
        return min(10, max(0, (int)($p['WarriorRank'] ?? 0)));
    }

    /**
     * seedByPerformanceScore(&$participants)
     * Sorts $participants in place by their Glicko-2 (Performance Score) rating, highest
     * first. ork_glicko2 is keyed by org unit (no per-player row), so each participant is
     * scored by their park's overall (non-style-specific) rating. Participants with no
     * rating fall back to a deterministic Seed order, so this seeding never randomizes.
     */
    private function seedByPerformanceScore(array &$participants): void
    {
        $parkIds = [];
        foreach ($participants as $p) {
            $pid = (int)($p['ParkId'] ?? 0);
            if ($pid > 0) {
                $parkIds[$pid] = true;
            }
        }
        $ratings = [];
        if (!empty($parkIds)) {
            $idlist = implode(',', array_map('intval', array_keys($parkIds)));
            $rr = $this->q("SELECT park_id, MAX(mu) AS mu FROM " . DB_PREFIX . "glicko2
				WHERE park_id IN ($idlist) AND style_specific = 0 GROUP BY park_id");
            if ($rr) {
                while ($rr->next()) {
                    $ratings[(int)$rr->park_id] = (float)$rr->mu;
                }
            }
        }
        usort($participants, function ($a, $b) use ($ratings) {
            $ra = $ratings[(int)($a['ParkId'] ?? 0)] ?? -INF; // unrated sinks to the bottom
            $rb = $ratings[(int)($b['ParkId'] ?? 0)] ?? -INF;
            if ($ra != $rb) {
                return $rb <=> $ra;
            }               // higher rating = higher seed
            return (int)($a['Seed'] ?? 0) <=> (int)($b['Seed'] ?? 0); // deterministic fallback
        });
    }

    /**
     * Single-elimination bracket generator.
     * Pads participant list to next power-of-2 with byes (0).
     * Seeds 1 vs N, 2 vs N-1, ... pairing style.
     */
    private function generate_single_elim($bracket_id, $tournament_id, $participants)
    {
        $n     = count($participants);
        $slots = $this->next_power_of_two($n);

        // Pad with byes (byes land on the lowest seeds, opposite the top seeds).
        $pids = array_map(fn ($p) => (int)$p['ParticipantId'], $participants);
        while (count($pids) < $slots) {
            $pids[] = 0;
        }

        // Round 1 via the standard recursive bracket-seed ordering so that adjacent
        // match-pairs converge correctly (seeds 1 and 2 cannot meet before the final).
        $round1_pairs = $this->build_round1_pairs($pids, $slots);

        $total_rounds = (int)round(log($slots, 2));
        $order = 1;
        $rows = [];
        for ($m = 0; $m < count($round1_pairs); $m++) {
            $rows[] = [$bracket_id, $tournament_id, 1, $m + 1, $order++,
                $round1_pairs[$m][0], $round1_pairs[$m][1], 'winners'];
        }

        // Placeholder matches for rounds 2+
        $matches_in_round = $slots / 2;
        for ($round = 2; $round <= $total_rounds; $round++) {
            $matches_in_round = $matches_in_round / 2;
            for ($m = 1; $m <= $matches_in_round; $m++) {
                $rows[] = [$bracket_id, $tournament_id, $round, $m, $order++, 0, 0, 'winners'];
            }
        }
        $this->insert_matches_batch($rows);

        // Auto-resolve first-round byes so a non-power-of-two field advances and completes.
        $this->autoResolveElimByes($bracket_id, $tournament_id);
    }

    /**
     * Double-elimination bracket generator.
     * Winners bracket: same as single-elim.
     * Losers bracket: LR1 has same # matches as WR1, subsequent rounds halve then halve.
     * Grand Final: 1 match between winners bracket winner and losers bracket winner.
     */
    private function generate_double_elim($bracket_id, $tournament_id, $participants)
    {
        $n     = count($participants);
        $slots = $this->next_power_of_two($n);
        $pids  = array_map(fn ($p) => (int)$p['ParticipantId'], $participants);
        while (count($pids) < $slots) {
            $pids[] = 0;
        }

        // Winners bracket round 1 via the standard recursive bracket-seed ordering so
        // adjacent match-pairs converge correctly (seeds 1 and 2 cannot meet early).
        $round1_pairs = $this->build_round1_pairs($pids, $slots);

        $wr_rounds  = (int)round(log($slots, 2));
        $order = 1;
        $wr1_count = count($round1_pairs);
        $rows = [];

        for ($m = 0; $m < $wr1_count; $m++) {
            $rows[] = [$bracket_id, $tournament_id, 1, $m + 1, $order++,
                $round1_pairs[$m][0], $round1_pairs[$m][1], 'winners'];
        }

        // Winners bracket rounds 2+
        $mpr = $wr1_count;
        for ($round = 2; $round <= $wr_rounds; $round++) {
            $mpr = $mpr / 2;
            for ($m = 1; $m <= $mpr; $m++) {
                $rows[] = [$bracket_id, $tournament_id, $round, $m, $order++, 0, 0, 'winners'];
            }
        }

        // Losers bracket:
        // LBR1:  wr1_count/2 matches  — WR1 losers play each other (cross-seeded)
        // LBR2:  wr1_count/2 matches  — LBR1 winners vs WR2 losers
        // LBR3+: halves every even round until 1 match (LB Final)
        $lr_matches = (int)($wr1_count / 2);
        for ($lr_round = 1; $lr_round <= ($wr_rounds - 1) * 2; $lr_round++) {
            for ($m = 1; $m <= $lr_matches; $m++) {
                $rows[] = [$bracket_id, $tournament_id, $lr_round, $m, $order++, 0, 0, 'losers'];
            }
            if ($lr_round % 2 === 0) {
                $lr_matches = max(1, $lr_matches / 2);
            }
        }

        // Grand final
        $rows[] = [$bracket_id, $tournament_id, 1, 1, $order, 0, 0, 'grand-final'];
        $this->insert_matches_batch($rows);

        // Auto-resolve first-round byes so a non-power-of-two field advances and completes.
        // (Byes route no loser into the losers bracket, so this only advances the present seed.)
        $this->autoResolveElimByes($bracket_id, $tournament_id);
    }

    /**
     * Swiss-system bracket generator.
     * Round 1: random pairings. Subsequent rounds: pair by score proximity.
     * Number of rounds = $rings (or ceil(log2(N)) if rings = 1).
     */
    private function generate_swiss($bracket_id, $tournament_id, $participants, $rounds, bool $randomDraw = true)
    {
        $n = count($participants);
        $rounds = self::swiss_round_count((int)$rounds, $n);

        $pids = array_map(fn ($p) => (int)$p['ParticipantId'], $participants);
        $bye = ($n % 2 !== 0); // need a bye if odd

        $order = 1;
        $rows = [];
        $has_bye_match = false;
        if ($randomDraw) {
            // Round 1, random seeding: the caller shuffled the field; pair it in that order.
            if ($bye) {
                $pids[] = 0;
            }
            $pairs = array_chunk($pids, 2);
        } else {
            // Round 1, any other seeding: top half against bottom half (1 v n/2+1, 2 v n/2+2,
            // ...); in an odd field the lowest seed takes the bye.
            $byePid = $bye ? array_pop($pids) : 0;
            $half   = intdiv(count($pids), 2);
            $pairs  = [];
            for ($i = 0; $i < $half; $i++) {
                $pairs[] = [$pids[$i], $pids[$i + $half]];
            }
            if ($bye) {
                $pairs[] = [$byePid, 0];
                $pids[] = $byePid;
                $pids[] = 0;
            }
        }
        $match_num = 1;
        foreach ($pairs as $pair) {
            $p1 = $pair[0] ?? 0;
            $p2 = $pair[1] ?? 0;
            $rows[] = [$bracket_id, $tournament_id, 1, $match_num++, $order++, $p1, $p2, 'winners'];
            if ($p1 > 0 && $p2 === 0) {
                $has_bye_match = true;
            }
        }

        // Rounds 2+ are placeholder matches (pairings computed dynamically on result entry)
        for ($round = 2; $round <= $rounds; $round++) {
            $match_num = 1;
            $per_round = (int)floor(($bye ? count($pids) : $n) / 2);
            for ($m = 0; $m < $per_round; $m++) {
                $rows[] = [$bracket_id, $tournament_id, $round, $match_num++, $order++, 0, 0, 'winners'];
            }
        }
        $this->insert_matches_batch($rows);

        // Auto-complete round-1 bye matches so they count in standings from round 1.
        // Round-1 byes are the only matches with participant_1_id > 0 AND participant_2_id = 0
        // (rounds 2+ are all 0-vs-0 placeholders), so this set-based update targets exactly
        // the rows the former per-row GetLastInsertId UPDATE did.
        if ($has_bye_match) {
            $bid = (int)$bracket_id;
            $this->q(
                "UPDATE " . DB_PREFIX . "match SET result = '1-wins'
				 WHERE bracket_id = $bid AND round = 1 AND participant_1_id > 0 AND participant_2_id = 0"
            );
        }
    }

    /**
     * Round-robin generator using the circle method.
     * Produces N*(N-1)/2 matches distributed across rounds.
     */
    private function generate_round_robin($bracket_id, $tournament_id, $participants)
    {
        $n    = count($participants);
        $pids = array_map(fn ($p) => (int)$p['ParticipantId'], $participants);
        if ($n % 2 !== 0) {
            $pids[] = 0;
        } // bye

        $cnt   = count($pids);
        $fixed = $pids[0];
        $rot   = array_slice($pids, 1);
        $order = 1;
        $rows  = [];

        for ($round = 1; $round < $cnt; $round++) {
            $current = array_merge([$fixed], $rot);
            $match_num = 1;
            for ($i = 0; $i < $cnt / 2; $i++) {
                $p1 = $current[$i];
                $p2 = $current[$cnt - 1 - $i];
                if ($p1 === 0 || $p2 === 0) {
                    // Odd field: write a real bye match (participant_2_id = 0) so the Byes
                    // column in GetStandings is populated. Left unresolved so it does NOT
                    // count as a win (round-robin byes are not wins); the completion check
                    // ignores it since it requires both participants > 0.
                    $real = ($p1 !== 0) ? $p1 : $p2;
                    $rows[] = [$bracket_id, $tournament_id, $round, $match_num++, $order++, $real, 0, 'winners'];
                    continue;
                }
                $rows[] = [$bracket_id, $tournament_id, $round, $match_num++, $order++, $p1, $p2, 'winners'];
            }
            // Rotate: move last element of $rot to front
            array_unshift($rot, array_pop($rot));
        }
        $this->insert_matches_batch($rows);
    }

    /**
     * Ironman / King of the Hill generator.
     * No pre-generated matches — the bracket activates immediately and fights are
     * recorded live one by one via RecordIronmanWin().
     */
    private function generate_ironman($bracket_id, $tournament_id, $participants, $rings)
    {
        // Ironman fights are recorded live via RecordIronmanWin — no pre-generated matches.
    }

    /**
     * Points bracket: no matches are written. The scoring grid is built from
     * ork_point_score rows keyed (bracket_id, participant_id, round). The bracket
     * just needs to exist with status=active so the grid renders. The caller
     * (GenerateMatches) flips status to 'active' after this returns.
     */
    private function generate_points($bracket_id, $tournament_id, $participants)
    {
        // Intentionally empty. ork_match stays empty for Points brackets.
    }

    // Ironman bracket advancement is driven by the front-end (per-fight POST via RecordIronmanWin).

    private function next_power_of_two($n)
    {
        $p = 1;
        while ($p < $n) {
            $p *= 2;
        }
        return $p;
    }

    /**
     * Standard recursive bracket-seed ordering for a field of $slots (a power of two).
     * Returns the 1-indexed seed positions laid out so that adjacent match-pairs
     * converge correctly — i.e. the top two seeds cannot meet before the final and
     * byes (padded onto the lowest seeds) fall opposite the highest seeds. For 8
     * slots this yields [1,8,5,4,3,6,7,2] ... (seedOrder), consumed two-at-a-time as
     * round-1 match pairings.
     */
    private function bracket_seed_order($slots)
    {
        $rounds = (int)round(log(max(1, $slots), 2));
        $seeds = [1];
        for ($r = 0; $r < $rounds; $r++) {
            $next = [];
            $sum = count($seeds) * 2 + 1;
            foreach ($seeds as $s) {
                $next[] = $s;
                $next[] = $sum - $s;
            }
            $seeds = $next;
        }
        return $seeds; // 1-indexed seed positions, length $slots
    }

    /**
     * Builds round-1 [p1, p2] pairings from a seed-ordered, bye-padded participant id
     * list using the standard bracket-seed ordering (see bracket_seed_order). $pids is
     * indexed by seed-1 (index 0 = the top seed), padded to a power of two with 0 (byes).
     */
    private function build_round1_pairs(array $pids, $slots)
    {
        $order = $this->bracket_seed_order($slots);
        $pairs = [];
        for ($i = 0; $i < count($order); $i += 2) {
            $a = $order[$i] - 1;      // seed position → 0-based index into $pids
            $b = $order[$i + 1] - 1;
            $pairs[] = [$pids[$a] ?? 0, $pids[$b] ?? 0];
        }
        return $pairs;
    }

    /**
     * autoResolveElimByes($bracket_id, $tournament_id)
     * Auto-resolves every first-round elimination bye (a winners-round-1 match with
     * exactly one real participant and a 0/bye on the other side): records the win for
     * the present participant and runs the shared advancement engine so the byed seed
     * moves into round 2. Mirrors the Swiss bye auto-win so non-power-of-two single/
     * double-elim fields can complete. Standard bracket seeding guarantees byes never
     * meet each other in round 1, so a single round-1 pass is sufficient (every later
     * slot is fed by a match that produces a real winner). Runs inside the generation
     * transaction managed by GenerateMatches.
     */
    private function autoResolveElimByes($bracket_id, $tournament_id)
    {
        $r = $this->q("SELECT match_id, participant_1_id, participant_2_id
			FROM " . DB_PREFIX . "match
			WHERE bracket_id = $bracket_id AND bracket_side = 'winners' AND round = 1
			  AND (result IS NULL OR result = '')
			  AND ((participant_1_id > 0 AND participant_2_id = 0)
			    OR (participant_1_id = 0 AND participant_2_id > 0))");
        $byes = [];
        if ($r && $r->size() > 0) {
            while ($r->next()) {
                $byes[] = [(int)$r->match_id, (int)$r->participant_1_id, (int)$r->participant_2_id];
            }
        }
        foreach ($byes as [$mid, $p1, $p2]) {
            $res = ($p1 > 0) ? '1-wins' : '2-wins';
            $this->q("UPDATE " . DB_PREFIX . "match SET result = '$res', auto_resolved = 1
				WHERE match_id = $mid AND (result IS NULL OR result = '')");
            // loser_id is 0 for a bye, so applyAdvancement only advances the present seed
            // (no losers-bracket routing, no elimination).
            $this->applyAdvancement($bracket_id, $tournament_id, $mid);
        }
    }

    /**
     * CreateConfirmationMatch($request)
     * In double-elimination, when the Second Chance (LB) winner wins the Grand Final
     * (result = '2-wins'), creates a second Grand Final match so the WB champion
     * has an opportunity to lose twice before being eliminated.
     *
     * Request: Token, TournamentId, BracketId
     */
    public function CreateConfirmationMatch($request)
    {
        if (!$this->check_auth($request)) {
            return NoAuthorization();
        }

        $bracket_id = (int)($request['BracketId'] ?? 0);
        if (!valid_id($bracket_id)) {
            return InvalidParameter('BracketId required');
        }
        if (!$this->bracketBelongsTo($bracket_id, (int)($request['TournamentId'] ?? 0))) {
            return InvalidParameter('Bracket does not belong to this tournament.');
        }
        $tournament_id = (int)($request['TournamentId'] ?? 0);
        $actor_id  = (int)Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? '');
        $action_id = $this->requestActionId($request);
        $seq = 0;

        $out = $this->tnTransaction($tournament_id, function () use ($bracket_id, $tournament_id, $actor_id, $action_id, &$seq) {
            $b = $this->q("SELECT method, status FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id");
            if (!$b || !$b->next()) {
                return InvalidParameter('Bracket not found');
            }
            if ((string)$b->method !== 'double') {
                return InvalidParameter('Not a double-elimination bracket');
            }
            if ((string)$b->status === 'finalized') {
                return InvalidParameter('This bracket is finalized. Reset the Grand Final to reopen it.');
            }

            $existing = $this->q('SELECT COUNT(*) AS cnt FROM ' . DB_PREFIX . 'match WHERE bracket_id = ' . $bracket_id . ' AND bracket_side = \'grand-final\' AND round > 1');
            if ($existing && $existing->next() && (int)$existing->cnt > 0) {
                return InvalidParameter('Confirmation match already exists');
            }

            $gfr = $this->q('SELECT * FROM ' . DB_PREFIX . 'match WHERE bracket_id = ' . $bracket_id . ' AND bracket_side = \'grand-final\' AND round = 1 LIMIT 1');
            if (!$gfr || !$gfr->next()) {
                return InvalidParameter('Grand Final match not found');
            }
            $gf_p1 = (int)$gfr->participant_1_id;
            $gf_p2 = (int)$gfr->participant_2_id;
            if ((string)$gfr->result !== '2-wins') {
                return InvalidParameter('Grand Final result is not 2-wins');
            }
            if (!$gf_p1 || !$gf_p2) {
                return InvalidParameter('Grand Final participants are not fully resolved');
            }

            $maxOrd = $this->q('SELECT MAX(`order`) AS m FROM ' . DB_PREFIX . 'match WHERE bracket_id = ' . $bracket_id);
            $next_order = ($maxOrd && $maxOrd->next() && $maxOrd->m !== null) ? (int)$maxOrd->m + 1 : 1;
            $this->db->Clear();
            $this->insert_match($bracket_id, $tournament_id, 2, 1, $next_order, $gf_p1, $gf_p2, 'grand-final');
            $nr = $this->q("SELECT match_id FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'grand-final' AND round = 2 LIMIT 1");
            $new_id = ($nr && $nr->next()) ? (int)$nr->match_id : 0;
            if (!valid_id($new_id)) {
                return InvalidParameter('Failed to create match record');
            }

            $this->q('UPDATE ' . DB_PREFIX . 'bracket SET status = \'active\' WHERE bracket_id = ' . $bracket_id);
            $err = $this->settleElimination($bracket_id, $tournament_id);
            if ($err !== null) {
                return InvalidParameter($err);
            }
            $seq = $this->tnEmitEvent($tournament_id, $bracket_id, 'tiebreaker_created', [
                'bracket_id' => $bracket_id,
                'match_id'   => $new_id,
                'kind'       => 'grand-final-reset',
            ], $actor_id, $action_id);
            return Success($new_id);
        });

        if ((int)($out['Status'] ?? 1) === 0) {
            $this->tnPublishSeq($tournament_id, $seq);
        }
        return $out;
    }

    /**
     * RecordIronmanWin($request)
     * Records a single ironman/king-of-the-hill fight directly.
     * No pre-generated matches; each fight is appended live.
     *
     * Request: Token, TournamentId, BracketId, WinnerId, [RingNumber], [LastFightNum, LastFightId], [ActionId]
     */
    public function RecordIronmanWin($request)
    {
        if (!$this->can_run_brackets($request)) {
            return NoAuthorization();
        }

        $bracket_id    = (int)($request['BracketId']    ?? 0);
        $tournament_id = (int)($request['TournamentId'] ?? 0);
        $winner_id     = (int)($request['WinnerId']     ?? 0);
        // Losses are not tracked in an ironman (owner): no loser is stored, so participant_2_id
        // is always 0 and a LoserId sent by an older screen is ignored.
        // Do NOT clamp the ring here: clamping (min(8,…)) silently mis-attributes rings 9-20
        // to ring 8. Validate against the bracket's ACTUAL configured ring count below instead.
        $ring_number   = max(1, (int)($request['RingNumber']  ?? 1));
        // The ring as the scorer saw it: the number of its latest fight (0 = no fight yet).
        // Optional for older clients. A different latest fight means another scorer recorded
        // this ring meanwhile, so this tap is refused as stale instead of saved twice.
        $seenFight     = (isset($request['LastFightNum']) && $request['LastFightNum'] !== '' && $request['LastFightNum'] !== null)
            ? max(0, (int)$request['LastFightNum']) : null;
        // The same, by the latest fight's match id (0 = none): unlike a fight number it never
        // repeats, so a tap from a screen that missed an undo + re-record is still caught.
        $seenFightId   = (isset($request['LastFightId']) && $request['LastFightId'] !== '' && $request['LastFightId'] !== null)
            ? max(0, (int)$request['LastFightId']) : null;

        if (!valid_id($bracket_id)) {
            return InvalidParameter('BracketId required');
        }
        if (!valid_id($tournament_id)) {
            return InvalidParameter('TournamentId required');
        }
        if (!valid_id($winner_id)) {
            return InvalidParameter('WinnerId required');
        }
        if (!$this->bracketBelongsTo($bracket_id, $tournament_id)) {
            return InvalidParameter('Bracket does not belong to this tournament.');
        }

        $action_id = $this->requestActionId($request);
        $actor_id  = (int)Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? '');

        // One checked transaction per fight (tnTransaction): fights recorded at the same moment
        // on other rings queue on the tournament lock for a few milliseconds, so fight numbers
        // and the denormalized wins/streaks stay consistent and a lost save is reported (and
        // retried) instead of vanishing. Participant rows are updated in ascending id order.
        $seq = 0;
        $fight_num = 0;
        $win_total = 0;
        $win_streak = 0;
        $dethroned = 0;
        $prev_king = 0;
        $fight_id = 0;
        $out = $this->tnTransaction($tournament_id, function () use ($bracket_id, $tournament_id, $winner_id, $ring_number, $seenFight, $seenFightId, $actor_id, $action_id, &$seq, &$fight_num, &$fight_id, &$win_total, &$win_streak, &$dethroned, &$prev_king) {
            // Recording is only open while the bracket runs: never on a finished bracket (the
            // organizer reopens it first), and setup needs two fighters to fight.
            // A retried request (same ActionId, e.g. after a client timeout when the server had
            // in fact saved) returns the fight already recorded instead of a second win.
            if ($action_id !== null) {
                $dup = $this->q("SELECT payload FROM " . DB_PREFIX . "tournament_event WHERE tournament_id = $tournament_id AND action_id = :aid AND type = 'ironman_win'", [':aid' => $action_id]);
                if ($dup && $dup->next()) {
                    $pl = json_decode((string)$dup->payload, true) ?: [];
                    $fight_num = (int)($pl['fight_num'] ?? 0);
                    $fight_id  = (int)($pl['match_id'] ?? 0);
                    // Saved, but since taken back with Undo last fight (on any device)?
                    $ex = $fight_id > 0
                        ? $this->q("SELECT match_id FROM " . DB_PREFIX . "match WHERE match_id = $fight_id AND bracket_id = $bracket_id")
                        : $this->q("SELECT match_id FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND `order` = $fight_num
								AND ring_number = " . (int)($pl['ring'] ?? $ring_number) . " AND participant_1_id = " . (int)($pl['winner_id'] ?? $winner_id));
                    if (!($ex && $ex->next())) {
                        $st = $this->staleMatch('Fight #' . $fight_num . ' was saved, then undone (Undo last fight, perhaps on another device). Nothing was recorded again: check ring '
                            . (int)($pl['ring'] ?? $ring_number) . ', and record the fight again if it stands.');
                        $st['RingFightNum'] = $fight_num;
                        $st['Undone'] = true;
                        return $st;
                    }
                    $seq = -1;
                    return Success(true);
                }
            }
            // Everything below is read under the tournament lock: a finalize, a withdrawal or a
            // clock change may have landed since the scorer tapped.
            $bs = $this->q("SELECT method, status, rings, duration_minutes FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id");
            if (!$bs || !$bs->next()) {
                return InvalidParameter('Bracket not found');
            }
            if ((string)$bs->method !== 'ironman') {
                return InvalidParameter('Only an ironman bracket records fights this way.');
            }
            $bstatus = (string)$bs->status;
            $bdur = (int)$bs->duration_minutes;
            if ($ring_number > max(1, (int)$bs->rings)) {
                return InvalidParameter('RingNumber exceeds bracket ring count');
            }
            $vp = $this->q("SELECT status FROM " . DB_PREFIX . "participant WHERE participant_id = $winner_id AND bracket_id = $bracket_id");
            if (!$vp || !$vp->next()) {
                return InvalidParameter('WinnerId is not a participant in this bracket');
            }
            if (!in_array((string)$vp->status, ['active', ''], true)) {
                return InvalidParameter('This fighter is ' . (string)$vp->status . ' and cannot record wins. Set them back to Active first.');
            }
            if (in_array($bstatus, ['complete', 'finalized'], true)) {
                return InvalidParameter('This bracket is finalized. Reopen it to record more fights.');
            }
            $clock = $bdur > 0 ? ($this->ironmanTimerStates((int)$tournament_id, [$bracket_id])[$bracket_id] ?? []) : [];
            if (($clock['state'] ?? '') === 'paused') {
                return InvalidParameter('The timer is paused. Resume it to record fights.');
            }
            if (($clock['state'] ?? '') === 'running' && !empty($clock['since'])) {
                $ran = (int)($clock['elapsed'] ?? 0) + time() - (int)$clock['since'];
                if ($ran > (int)($clock['duration'] ?? 0) + self::IRONMAN_TIME_UP_GRACE) {
                    return InvalidParameter('Time is up, so this fight was not recorded. An organizer can add time to keep fighting.');
                }
            }
            $pc = $this->q("SELECT COUNT(*) AS n FROM " . DB_PREFIX . "participant WHERE bracket_id = $bracket_id AND status IN ('active','')");
            if (!($pc && $pc->next() && (int)$pc->n >= 2)) {
                return InvalidParameter('An ironman needs at least two active fighters.');
            }
            if ($seenFight !== null || $seenFightId !== null) {
                $lf = $this->q("SELECT `order` AS ord, match_id FROM " . DB_PREFIX . "match
						WHERE bracket_id = $bracket_id AND ring_number = $ring_number AND voided = 0 AND result IS NOT NULL AND result != ''
						ORDER BY `order` DESC, match_id DESC LIMIT 1");
                $latest = 0;
                $latestId = 0;
                if ($lf && $lf->next()) {
                    $latest = (int)$lf->ord;
                    $latestId = (int)$lf->match_id;
                }
                if (($seenFight !== null && $latest !== $seenFight) || ($seenFightId !== null && $latestId !== $seenFightId)) {
                    $st = $this->staleMatch($latest > 0
                        ? 'Another scorer just recorded ring ' . $ring_number . ' (fight #' . $latest . '). Check who holds it, then record again.'
                        : 'Another scorer just changed ring ' . $ring_number . ' (its fights were undone). Check who holds it, then record again.');
                    $st['RingFightNum'] = $latest;
                    $st['RingFightId'] = $latestId;
                    return $st;
                }
            }
            // A fighter holding one ring cannot win a fight in another at the same time.
            $kings = $this->ironmanRingKings($bracket_id);
            foreach ($kings as $kRing => $kPid) {
                if ($kPid === $winner_id && $kRing !== $ring_number) {
                    return InvalidParameter('This fighter is holding ring ' . $kRing . '. Record their fights there.');
                }
            }
            $cnt_r     = $this->q("SELECT COALESCE(MAX(`order`),0)+1 AS next_ord FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id");
            $fight_num = ($cnt_r && $cnt_r->next()) ? (int)$cnt_r->next_ord : 1;

            // Previous king of this ring = its holder (ironmanReplay: the last winner there,
            // unless they left it). A different winner now dethrones them, ending that
            // fighter's current streak (their best streak stays).
            $prev_king = $kings[$ring_number] ?? 0;
            $dethroned = ($prev_king > 0 && $prev_king !== $winner_id) ? $prev_king : 0;

            $this->q("INSERT INTO " . DB_PREFIX . "match
				(tournament_id, bracket_id, round, `match`, `order`, participant_1_id, participant_2_id, bracket_side, result, ring_number, resolution_order, created)
				VALUES ($tournament_id, $bracket_id, 1, $fight_num, $fight_num, $winner_id, 0, 'winners', '1-wins', $ring_number, $fight_num, NOW())");

            $winnerSql = "UPDATE " . DB_PREFIX . "participant
				SET im_wins = im_wins + 1, im_current_streak = im_current_streak + 1,
				    im_max_streak = GREATEST(im_max_streak, im_current_streak)
				WHERE participant_id = $winner_id";
            $dethroneSql = $dethroned > 0
                ? "UPDATE " . DB_PREFIX . "participant SET im_current_streak = 0 WHERE participant_id = $dethroned"
                : null;
            // Update in ascending participant_id order to avoid deadlocks.
            if ($dethroneSql !== null && $dethroned < $winner_id) {
                $this->q($dethroneSql);
                $this->q($winnerSql);
            } else {
                $this->q($winnerSql);
                if ($dethroneSql !== null) {
                    $this->q($dethroneSql);
                }
            }

            $fi = $this->q("SELECT match_id FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND `order` = $fight_num AND ring_number = $ring_number
					AND participant_1_id = $winner_id ORDER BY match_id DESC LIMIT 1");
            $fight_id = ($fi && $fi->next()) ? (int)$fi->match_id : 0;

            $ws = $this->q("SELECT im_wins, im_current_streak FROM " . DB_PREFIX . "participant WHERE participant_id = $winner_id");
            $win_total = 0;
            $win_streak = 0;
            if ($ws && $ws->next()) {
                $win_total = (int)$ws->im_wins;
                $win_streak = (int)$ws->im_current_streak;
            }

            // A fight has now been recorded, so the bracket is under way — flip it out of
            // setup. Guarded so a bracket already 'active'/'complete'/'paused' is untouched.
            $this->q("UPDATE " . DB_PREFIX . "bracket SET status = 'active' WHERE bracket_id = $bracket_id AND status IN ('setup','')");

            $seq = $this->tnEmitEvent($tournament_id, $bracket_id, 'ironman_win', [
                'winner_id' => $winner_id,
                'fight_num' => $fight_num,
                'ring'      => $ring_number,
                'match_id'  => $fight_id,
            ], $actor_id, $action_id);

            return Success(true);
        });
        if ((int)($out['Status'] ?? 1) !== 0) {
            return $out;
        }
        if ($seq === -1) {
            // Same ActionId seen before: that fight is already saved; nothing new was written.
            return Success(['FightNum' => $fight_num, 'FightId' => $fight_id, 'WinnerId' => $winner_id, 'RingNumber' => $ring_number, 'Duplicate' => 1, 'Seq' => 0]);
        }

        $this->tnPublishSeq($tournament_id, $seq);
        return Success([
            'FightNum'     => $fight_num,
            'FightId'      => $fight_id,
            'WinnerId'     => $winner_id,
            'WinnerWins'   => $win_total,
            'WinnerStreak' => $win_streak,
            'DethronedId'  => $dethroned,
            'KingChanged'  => ($prev_king !== $winner_id) ? 1 : 0,
            'RingNumber'   => $ring_number,
            'Seq'          => $seq,
        ]);
    }

    /**
     * RecomputeIronmanStats($bracket_id)
     * Authoritatively rebuilds the denormalized im_wins / im_current_streak / im_max_streak
     * columns for every participant in an Ironman bracket by replaying ork_match
     * (ironmanReplay: the same rules RecordIronmanWin applies one fight at a time). This is
     * the self-heal path, and the one undo, "change winner" and a vacated ring use.
     * Only rows whose stored values differ are written. Returns
     * [participant_id => ['wins'=>int, 'current'=>int, 'max'=>int]].
     */
    private function RecomputeIronmanStats($bracket_id)
    {
        $bracket_id = (int)$bracket_id;
        $stats = $this->ironmanReplay($bracket_id)['stats'];

        // Persist, self-healing only rows that drifted. Load current stored values first so we
        // touch the minimum number of rows (and never zero-out a participant with no fights unless
        // they actually carry stale non-zero stats).
        $cur = $this->q("SELECT participant_id, im_wins, im_current_streak, im_max_streak
			FROM " . DB_PREFIX . "participant WHERE bracket_id = $bracket_id");
        if ($cur) {
            while ($cur->next()) {
                $pid = (int)$cur->participant_id;
                $want = $stats[$pid] ?? ['wins' => 0, 'current' => 0, 'max' => 0];
                $stats[$pid] = $want; // ensure the returned map covers every participant
                if ((int)$cur->im_wins === $want['wins']
                    && (int)$cur->im_current_streak === $want['current']
                    && (int)$cur->im_max_streak === $want['max']) {
                    continue;
                }
                $this->q("UPDATE " . DB_PREFIX . "participant
					SET im_wins = " . (int)$want['wins'] . ", im_current_streak = " . (int)$want['current'] . ", im_max_streak = " . (int)$want['max'] . "
					WHERE participant_id = $pid");
            }
        }
        return $stats;
    }

    /**
     * Replays an ironman bracket's fights in recorded order (`order`, match_id). Rules (owner),
     * the same ones RecordIronmanWin applies one fight at a time:
     *  - each win adds to the winner's wins and current streak (best streak follows);
     *  - a current streak ends when another fighter beats the holder in that ring, and on
     *    withdrawal or disqualification; the best streak is never reduced. Losses are not
     *    tracked: a loser stored by an older version is ignored;
     *  - a fighter out before the log begins (first logged change is a return, or nothing logged
     *    and withdrawn / disqualified now: before the start or before the last Erase) is out
     *    from the first fight;
     *  - status changes are replayed where they happened in the log (ironmanStatusLog): a
     *    fighter withdrawn or disqualified leaves the ring they hold (nobody holds it until
     *    its next fight). Set Active again they join the line: no ring is given back;
     *  - a fight won by a fighter who was out at that point in the log (a Change winner that
     *    names them) counts for them, then they leave the ring as at a withdrawal;
     *  - a fighter who wins on another ring no longer holds the old one (old data only:
     *    recording refuses it).
     * $override [match_id => winner id] replays a proposed "change winner" without saving it.
     * Returns ['stats' => [pid => ['wins','current','max']], 'kings' => [ring => pid],
     *          'clashes' => [match_id => other ring the winner held at that moment]].
     */
    private function ironmanReplay(int $bracket_id, array $override = []): array
    {
        $log = $this->ironmanStatusLog($bracket_id); // [[after_id, pid, out], ...] in order
        $vi = 0;
        $stats = [];
        $kings = [];
        $clashes = [];
        $out = []; // pid => true while withdrawn / disqualified at this point of the log
        // Out from the start: a fighter whose first logged change is a return was out before it;
        // one with nothing logged (withdrawn before the start, or before the last Erase) is out
        // if their status says so now.
        $first = [];
        foreach ($log as [, $lp, $lo]) {
            $first[$lp] ??= $lo;
        }
        $sr = $this->q("SELECT participant_id, status FROM " . DB_PREFIX . "participant WHERE bracket_id = $bracket_id");
        while ($sr && $sr->next()) {
            $sp = (int)$sr->participant_id;
            if (isset($first[$sp]) ? $first[$sp] === 0 : in_array((string)$sr->status, ['withdrawn', 'disqualified'], true)) {
                $out[$sp] = true;
            }
        }
        $leave = function (int $pid) use (&$kings, &$stats) {
            $ring = array_search($pid, $kings, true);
            if ($ring !== false) {
                unset($kings[$ring]);
            }
            if (isset($stats[$pid])) {
                $stats[$pid]['current'] = 0;
            }
        };
        // Status changes apply in the order they happened, each once every fight recorded
        // before it is replayed: before the first fight with a higher match id (ids only grow,
        // and a fight recorded later always replays after every fight that existed then).
        $applyStatus = function (?int $beforeId) use (&$vi, $log, &$out, $leave) {
            while ($vi < count($log) && ($beforeId === null || $log[$vi][0] < $beforeId)) {
                [, $pid, $isOut] = $log[$vi++];
                if ($isOut) {
                    $out[$pid] = true;
                    $leave($pid);
                } else {
                    unset($out[$pid]);
                }
            }
        };
        $mr = $this->q("SELECT match_id, `order` AS ord, participant_1_id, ring_number FROM " . DB_PREFIX . "match
			WHERE bracket_id = $bracket_id AND bracket_side = 'winners' AND result = '1-wins' AND voided = 0
			ORDER BY `order` ASC, match_id ASC");
        while ($mr && $mr->next()) {
            $mid    = (int)$mr->match_id;
            $winner = (int)($override[$mid] ?? $mr->participant_1_id);
            $ring   = max(1, (int)$mr->ring_number);
            $applyStatus($mid);
            if ($winner <= 0) {
                continue;
            }
            $holder = $kings[$ring] ?? 0;
            foreach ($kings as $kRing => $kPid) {
                if ($kPid === $winner && $kRing !== $ring) {
                    $clashes[$mid] = $kRing;
                    unset($kings[$kRing]);
                }
            }
            if (!isset($stats[$winner])) {
                $stats[$winner] = ['wins' => 0, 'current' => 0, 'max' => 0];
            }
            $stats[$winner]['wins']++;
            $stats[$winner]['current']++;
            if ($stats[$winner]['current'] > $stats[$winner]['max']) {
                $stats[$winner]['max'] = $stats[$winner]['current'];
            }
            if ($holder > 0 && $holder !== $winner && isset($stats[$holder])) {
                $stats[$holder]['current'] = 0;
            }
            $kings[$ring] = $winner;
            if (isset($out[$winner])) {
                $leave($winner);
            }
        }
        $applyStatus(null);
        return ['stats' => $stats, 'kings' => $kings, 'clashes' => $clashes];
    }

    /**
     * Status changes of a running ironman, placed in the fight log, from the participant_status
     * change log: [[after_id, participant_id, out (1 = withdrawn/disqualified, 0 = active)]],
     * in the order they happened. after_id is the bracket's highest match id at the time (a
     * fight recorded later always has a higher id). Changes logged before this existed (no
     * after_id) and before the latest Erase (matches_cleared) are ignored.
     */
    private function ironmanStatusLog(int $bracket_id): array
    {
        $out = [];
        $r = $this->q("SELECT type, payload FROM " . DB_PREFIX . "tournament_event
			WHERE tournament_id = (SELECT tournament_id FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id)
			  AND bracket_id = $bracket_id AND type IN ('participant_status', 'matches_cleared')
			ORDER BY seq ASC, event_id ASC");
        while ($r && $r->next()) {
            if ((string)$r->type === 'matches_cleared') {
                $out = [];
                continue;
            }
            $pl = json_decode((string)$r->payload, true);
            if (!is_array($pl) || !isset($pl['im_after_id'])) {
                continue;
            }
            $out[] = [(int)$pl['im_after_id'], (int)($pl['participant_id'] ?? 0), ((string)($pl['status'] ?? '') === 'active') ? 0 : 1];
        }
        // Kept in the order they happened (not sorted): after an undo a later change can carry a
        // lower after_id, and every fight between the two ids was undone, so it waits harmlessly.
        return $out;
    }

    /**
     * Where a status change of a running ironman sits in its fight log (an extra field of the
     * participant_status event, inside the caller's transaction): the bracket's highest match
     * id now. The replay decides what it does (ironmanReplay).
     */
    private function ironmanStatusAnchor(int $bracket_id): array
    {
        $r = $this->q("SELECT MAX(match_id) AS mid FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id");
        return ['im_after_id' => ($r && $r->next()) ? (int)$r->mid : 0];
    }

    /** Current holder of each ring of an ironman bracket: [ring_number => participant_id]. */
    private function ironmanRingKings(int $bracket_id): array
    {
        return $this->ironmanReplay($bracket_id)['kings'];
    }

    /** Status changes placed in the fight log, for the client's replay: [{AfterId, ParticipantId, Out}]. */
    private function ironmanStatusLogList(int $bracket_id): array
    {
        return array_map(fn ($o) => ['AfterId' => $o[0], 'ParticipantId' => $o[1], 'Out' => $o[2]], $this->ironmanStatusLog($bracket_id));
    }

    // =========================================================================
    // Ironman clock, shared by every device (no schema: the state is the latest
    // 'ironman_timer' event of the bracket)
    // =========================================================================

    /**
     * Stored clock of each listed ironman bracket: [bracket_id => ['state' => idle|running|
     * paused|ended, 'duration' => seconds incl. added time, 'elapsed' => seconds run before
     * the current run, 'since' => unix start of the current run (running only)]]. Brackets
     * whose clock was never touched are absent.
     */
    private function ironmanTimerStates(int $tournament_id, array $bracket_ids): array
    {
        $ids = array_values(array_filter(array_map('intval', $bracket_ids), fn ($b) => $b > 0));
        if (!$ids) {
            return [];
        }
        $out = [];
        $r = $this->q("SELECT bracket_id, payload FROM " . DB_PREFIX . "tournament_event
			WHERE tournament_id = " . (int)$tournament_id . " AND type = 'ironman_timer' AND bracket_id IN (" . implode(',', $ids) . ")
			ORDER BY seq ASC, event_id ASC");
        while ($r && $r->next()) {
            $p = json_decode((string)$r->payload, true);
            if (is_array($p) && isset($p['state'])) {
                $out[(int)$r->bracket_id] = $p;
            }
        }
        return $out;
    }

    /**
     * An ironman's time limit was edited (inside UpdateBracket's transaction). An idle clock
     * simply shows the new limit. Otherwise: no limit before or after = the clock goes back
     * to idle (a run from before the limit was turned off never comes back, already expired);
     * a new limit keeps the run and any added time, and is refused if the clock has already
     * run that long. An ended clock (a reopened bracket) with time left becomes paused.
     * Returns an error message or null.
     */
    private function ironmanClockForNewLimit(int $tournament_id, int $bracket_id, int $oldMin, int $newMin, int $actor_id): ?string
    {
        $st = $this->ironmanTimerStates($tournament_id, [$bracket_id])[$bracket_id] ?? null;
        if (!$st || ($st['state'] ?? 'idle') === 'idle') {
            return null;
        }
        if ($oldMin <= 0 || $newMin <= 0) {
            $new = ['state' => 'idle', 'duration' => $newMin * 60, 'elapsed' => 0, 'since' => null];
        } else {
            $el = (int)($st['elapsed'] ?? 0);
            if ($st['state'] === 'running' && !empty($st['since'])) {
                $el += max(0, time() - (int)$st['since']);
            }
            $added = max(0, (int)($st['duration'] ?? 0) - $oldMin * 60);
            $dur = $newMin * 60 + $added;
            if ($dur <= $el) {
                if ($st['state'] === 'ended') {
                    return null;
                }
                return 'The clock has already run ' . intdiv($el, 60) . ' min ' . ($el % 60) . ' s, past a limit of ' . $newMin
                    . ' min. Set a longer limit, or use End early to finish.';
            }
            $new = $st;
            $new['duration'] = $dur;
            if ($st['state'] === 'ended') {
                $new = ['state' => 'paused', 'duration' => $dur, 'elapsed' => $el, 'since' => null];
            }
        }
        $this->tnEmitEvent($tournament_id, $bracket_id, 'ironman_timer', $new + ['op' => 'limit'], $actor_id, null);
        return null;
    }

    /**
     * Client view of an ironman clock. State idle|running|paused|ended; DurationSeconds
     * includes added time; ElapsedSeconds / RemainingSeconds are as of ServerNow (unix
     * seconds: clients offset their own clock by it); StartedAt = unix start of the current
     * run (running only); Expired = running with no time left (any device may then call
     * the 'expire' op, which finalizes). A paused clock never runs out.
     */
    private function ironmanTimerView(?array $st, int $durationMinutes): array
    {
        $now = time();
        $st = $st ?? ['state' => 'idle', 'duration' => $durationMinutes * 60, 'elapsed' => 0, 'since' => null];
        // An idle clock always shows the bracket's current time limit (it may have been edited).
        $dur = ($st['state'] === 'idle') ? $durationMinutes * 60 : (int)($st['duration'] ?? $durationMinutes * 60);
        $el  = (int)($st['elapsed'] ?? 0);
        if (($st['state'] ?? '') === 'running' && !empty($st['since'])) {
            $el += max(0, $now - (int)$st['since']);
        }
        $el = min($el, $dur);
        return [
            'State'            => (string)$st['state'],
            'DurationSeconds'  => $dur,
            'ElapsedSeconds'   => $el,
            'RemainingSeconds' => max(0, $dur - $el),
            'StartedAt'        => ($st['state'] === 'running') ? (int)$st['since'] : null,
            'ServerNow'        => $now,
            'Expired'          => ($st['state'] === 'running' && $el >= $dur),
        ];
    }

    /**
     * IronmanTimer($request)
     * Runs the shared clock of a timed ironman. Every device reads the same clock from
     * GetBrackets (Timer) and is told about changes by the 'ironman_timer' event.
     * Request: Token, TournamentId, BracketId, Op, [Seconds], [ActionId]. Ops:
     *  - start   idle -> running (bracket must be generated). Running already: no change.
     *  - pause   running -> paused (the clock stops; a paused clock never runs out).
     *  - resume  paused -> running.
     *  - expire  running with no time left -> ended, and the bracket is finalized. Refused
     *            while paused or with time left (the caller's clock was off: refetch).
     *  - addtime (organizer) Seconds 1-3600 (default 60). An ended clock on a reopened
     *            bracket becomes paused with that much time left.
     *  - reset   (organizer) back to idle with the configured duration; fights are kept.
     *  - end     (organizer) End early / Finish: ended, and the bracket is finalized. Also
     *            finishes an ironman without a time limit.
     * start/pause/resume/expire need bracket-runner rights; the rest organizer rights.
     * Returns Success(['Timer' => view, 'Finalized' => bool, 'Seq' => int]).
     */
    public function IronmanTimer($request)
    {
        $op = trim((string)($request['Op'] ?? ''));
        if (!in_array($op, ['start', 'pause', 'resume', 'expire', 'addtime', 'reset', 'end'], true)) {
            return InvalidParameter('Unknown timer action.');
        }
        $organizerOp = in_array($op, ['addtime', 'reset', 'end'], true);
        if ($organizerOp ? !$this->check_auth($request) : !$this->can_run_brackets($request)) {
            return NoAuthorization();
        }
        $bracket_id    = (int)($request['BracketId'] ?? 0);
        $tournament_id = (int)($request['TournamentId'] ?? 0);
        if (!valid_id($bracket_id) || !$this->bracketBelongsTo($bracket_id, $tournament_id)) {
            return InvalidParameter('Bracket does not belong to this tournament.');
        }
        $seconds   = (int)($request['Seconds'] ?? 60);
        $actor_id  = (int)Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? '');
        $action_id = $this->requestActionId($request);
        $seq = 0;
        $view = null;
        $finalized = false;

        $out = $this->tnTransaction($tournament_id, function () use ($op, $bracket_id, $tournament_id, $seconds, $actor_id, $action_id, &$seq, &$view, &$finalized) {
            $b = $this->q("SELECT method, status, duration_minutes FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id");
            if (!$b || !$b->next()) {
                return InvalidParameter('Bracket not found');
            }
            if ((string)$b->method !== 'ironman') {
                return InvalidParameter('Only an ironman bracket has a clock.');
            }
            $bstatus = (string)$b->status;
            $durMin  = (int)$b->duration_minutes;
            $st = $this->ironmanTimerStates($tournament_id, [$bracket_id])[$bracket_id]
                ?? ['state' => 'idle', 'duration' => $durMin * 60, 'elapsed' => 0, 'since' => null];
            if ($st['state'] === 'idle') {
                $st['duration'] = $durMin * 60;
            }
            $now = time();
            $runNow = function (array $s) use ($now): int {
                $e = (int)$s['elapsed'] + (($s['state'] === 'running' && !empty($s['since'])) ? max(0, $now - (int)$s['since']) : 0);
                return min($e, (int)$s['duration']);
            };
            $finished = in_array($bstatus, ['complete', 'finalized'], true);
            if ($finished) {
                if ($op === 'expire' || $op === 'end') {
                    $view = $this->ironmanTimerView($st, $durMin);
                    $finalized = true;
                    return Success(true); // already over (another device got there first)
                }
                return InvalidParameter('This bracket is finalized. Reopen it to run the clock again.');
            }
            if (in_array($bstatus, ['setup', ''], true) && $op !== 'reset') {
                return InvalidParameter('Generate the bracket before starting the clock.');
            }
            if ($durMin <= 0 && $op !== 'end') {
                return InvalidParameter('This ironman has no time limit. Use Finish to end it.');
            }

            $new = $st;
            $changed = true;
            switch ($op) {
                case 'start':
                    if ($st['state'] === 'running') {
                        $changed = false;
                    } elseif ($st['state'] !== 'idle') {
                        return InvalidParameter($st['state'] === 'paused' ? 'The clock is paused. Resume it instead.' : 'The clock has ended. Add time or reset it first.');
                    } else {
                        $new = ['state' => 'running', 'duration' => (int)$st['duration'], 'elapsed' => 0, 'since' => $now];
                    }
                    break;
                case 'pause':
                    if ($st['state'] === 'paused') {
                        $changed = false;
                    } elseif ($st['state'] !== 'running') {
                        return InvalidParameter('The clock is not running.');
                    } else {
                        $new = ['state' => 'paused', 'duration' => (int)$st['duration'], 'elapsed' => $runNow($st), 'since' => null];
                    }
                    break;
                case 'resume':
                    if ($st['state'] === 'running') {
                        $changed = false;
                    } elseif ($st['state'] !== 'paused') {
                        return InvalidParameter('The clock is not paused.');
                    } else {
                        $new = ['state' => 'running', 'duration' => (int)$st['duration'], 'elapsed' => (int)$st['elapsed'], 'since' => $now];
                    }
                    break;
                case 'addtime':
                    if ($st['state'] === 'idle') {
                        return InvalidParameter('Start the clock first, or edit the time limit.');
                    }
                    if ($seconds < 1 || $seconds > 3600) {
                        return InvalidParameter('Add between 1 second and 60 minutes.');
                    }
                    $new = $st;
                    $new['duration'] = (int)$st['duration'] + $seconds;
                    if ($st['state'] === 'ended') {
                        $new = ['state' => 'paused', 'duration' => (int)$st['elapsed'] + $seconds, 'elapsed' => (int)$st['elapsed'], 'since' => null];
                    }
                    break;
                case 'reset':
                    $new = ['state' => 'idle', 'duration' => $durMin * 60, 'elapsed' => 0, 'since' => null];
                    break;
                case 'expire':
                    if ($st['state'] === 'paused') {
                        return InvalidParameter('The clock is paused, so time has not run out.');
                    }
                    if ($st['state'] !== 'running' || $runNow($st) < (int)$st['duration'] - 2) {
                        return InvalidParameter('Time is not up yet.');
                    }
                    $new = ['state' => 'ended', 'duration' => (int)$st['duration'], 'elapsed' => (int)$st['duration'], 'since' => null];
                    break;
                case 'end':
                    $new = ['state' => 'ended', 'duration' => (int)$st['duration'], 'elapsed' => $runNow($st), 'since' => null];
                    break;
            }
            $view = $this->ironmanTimerView($new, $durMin);
            if (!$changed) {
                return Success(true);
            }
            $seq = $this->tnEmitEvent($tournament_id, $bracket_id, 'ironman_timer', $new + ['op' => $op], $actor_id, $action_id);
            if ($op === 'expire' || $op === 'end') {
                $this->q("UPDATE " . DB_PREFIX . "bracket SET status = 'finalized' WHERE bracket_id = $bracket_id");
                $seq = $this->tnEmitEvent($tournament_id, $bracket_id, 'bracket_finalized', [
                    'bracket_id' => $bracket_id,
                    'waived'     => false,
                    'timer'      => $op,
                ], $actor_id, $action_id !== null ? substr($action_id, 0, 29) . ':final' : null);
                $finalized = true;
            }
            return Success(true);
        });
        if ((int)($out['Status'] ?? 1) !== 0) {
            return $out;
        }
        if ($seq > 0) {
            if ($finalized) {
                $this->bustTournamentReportCache();
            }
            $this->tnPublishSeq($tournament_id, $seq);
        }
        return Success(['Timer' => $view, 'Finalized' => $finalized, 'Seq' => $seq]);
    }

    /**
     * UndoIronmanFight($request)
     * Takes back the latest fight of one ring (a mis-tap): the fight row is removed, wins and
     * streaks are replayed from the fights left, and the ring's holder is whoever won the
     * fight before it. Refused on a finished bracket (reopen it first).
     * Request: Token, TournamentId, BracketId, RingNumber, [FightNum] (the fight the reeve saw
     * as the latest on that ring: if another fight landed since, nothing is undone and the
     * response is Stale), [ActionId] (a retried undo never takes back a second fight).
     * Returns Success(['FightNum','RingNumber','WinnerId','KingId','Seq']).
     */
    public function UndoIronmanFight($request)
    {
        if (!$this->can_run_brackets($request)) {
            return NoAuthorization();
        }
        $bracket_id    = (int)($request['BracketId'] ?? 0);
        $tournament_id = (int)($request['TournamentId'] ?? 0);
        $ring          = max(1, (int)($request['RingNumber'] ?? 1));
        $seen          = (isset($request['FightNum']) && $request['FightNum'] !== '') ? (int)$request['FightNum'] : null;
        if (!valid_id($bracket_id) || !$this->bracketBelongsTo($bracket_id, $tournament_id)) {
            return InvalidParameter('Bracket does not belong to this tournament.');
        }
        $actor_id  = (int)Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? '');
        $action_id = $this->requestActionId($request);
        $seq = 0;
        $res = [];
        $out = $this->tnTransaction($tournament_id, function () use ($bracket_id, $tournament_id, $ring, $seen, $actor_id, $action_id, &$seq, &$res) {
            if ($action_id !== null) {
                $dup = $this->q("SELECT payload FROM " . DB_PREFIX . "tournament_event WHERE tournament_id = $tournament_id AND action_id = :aid AND type = 'ironman_undo'", [':aid' => $action_id]);
                if ($dup && $dup->next()) {
                    $pl = json_decode((string)$dup->payload, true) ?: [];
                    $res = ['FightNum' => (int)($pl['fight_num'] ?? 0), 'RingNumber' => $ring, 'WinnerId' => (int)($pl['winner_id'] ?? 0), 'KingId' => (int)($pl['king_id'] ?? 0), 'Duplicate' => 1];
                    return Success(true);
                }
            }
            $b = $this->q("SELECT method, status FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id");
            if (!$b || !$b->next() || (string)$b->method !== 'ironman') {
                return InvalidParameter('Not an ironman bracket.');
            }
            if (in_array((string)$b->status, ['complete', 'finalized'], true)) {
                return InvalidParameter('This bracket is finalized. Reopen it to change its fights.');
            }
            $f = $this->q("SELECT match_id, `order` AS ord, participant_1_id FROM " . DB_PREFIX . "match
				WHERE bracket_id = $bracket_id AND ring_number = $ring AND voided = 0 AND result IS NOT NULL AND result != ''
				ORDER BY `order` DESC, match_id DESC LIMIT 1");
            $found = $f && $f->next();
            // The fight the reeve saw is gone and an undo of it is on record (a retry after a
            // lost reply, or another device undid it first): say exactly that.
            if ($seen !== null && $seen > ($found ? (int)$f->ord : 0) && $this->ironmanFightUndone($tournament_id, $bracket_id, $ring, $seen)) {
                return $this->staleMatch('Fight #' . $seen . ' on ring ' . $ring . ' was already undone. Nothing else was taken back.');
            }
            if (!$found) {
                return InvalidParameter('There is no fight on ring ' . $ring . ' to undo.');
            }
            $mid = (int)$f->match_id;
            $fightNum = (int)$f->ord;
            $winner = (int)$f->participant_1_id;
            if ($seen !== null && $seen !== $fightNum) {
                return $this->staleMatch('Another fight was recorded on ring ' . $ring . ' since. Check the fight history and try again.');
            }
            $this->q("DELETE FROM " . DB_PREFIX . "match WHERE match_id = $mid");
            $this->RecomputeIronmanStats($bracket_id);
            $king = $this->ironmanRingKings($bracket_id)[$ring] ?? 0;
            $seq = $this->tnEmitEvent($tournament_id, $bracket_id, 'ironman_undo', [
                'ring'      => $ring,
                'fight_num' => $fightNum,
                'winner_id' => $winner,
                'king_id'   => $king,
            ], $actor_id, $action_id);
            $res = ['FightNum' => $fightNum, 'RingNumber' => $ring, 'WinnerId' => $winner, 'KingId' => $king];
            return Success(true);
        });
        if ((int)($out['Status'] ?? 1) !== 0) {
            return $out;
        }
        if ($seq > 0) {
            $this->bustTournamentReportCache();
            $this->tnPublishSeq($tournament_id, $seq);
        }
        return Success($res + ['Seq' => $seq]);
    }

    /** True when the change log holds an undo of this fight number on this ring. */
    private function ironmanFightUndone(int $tournament_id, int $bracket_id, int $ring, int $fight_num): bool
    {
        $r = $this->q("SELECT payload FROM " . DB_PREFIX . "tournament_event WHERE tournament_id = $tournament_id AND bracket_id = $bracket_id AND type = 'ironman_undo'");
        while ($r && $r->next()) {
            $pl = json_decode((string)$r->payload, true) ?: [];
            if ((int)($pl['ring'] ?? 0) === $ring && (int)($pl['fight_num'] ?? 0) === $fight_num) {
                return true;
            }
        }
        return false;
    }

    /**
     * CorrectIronmanFight($request)
     * "Change winner": fixes who won a past fight where it stands in the log (its number and
     * place are kept), then replays every fighter's wins and streaks. Undo + re-record would
     * put the fight after everything recorded since on the other rings, so streaks would
     * replay in an order that never happened.
     * No loser is kept (losses are not tracked). A withdrawn fighter can be named (they won it
     * before leaving); the replay then leaves their ring open. Refused when the change would have a fighter win
     * on one ring while holding another, on a finished bracket (reopen it first), and as stale
     * when SeenWinnerId (the winner the screen showed) is no longer the recorded one.
     * Request: Token, TournamentId, BracketId, MatchId, WinnerId, [SeenWinnerId], [ActionId].
     * Returns Success(['MatchId','FightNum','RingNumber','WinnerId','OldWinnerId','Seq']).
     */
    public function CorrectIronmanFight($request)
    {
        if (!$this->can_run_brackets($request)) {
            return NoAuthorization();
        }
        $bracket_id    = (int)($request['BracketId'] ?? 0);
        $tournament_id = (int)($request['TournamentId'] ?? 0);
        $match_id      = (int)($request['MatchId'] ?? 0);
        $new_winner    = (int)($request['WinnerId'] ?? 0);
        $seen          = (isset($request['SeenWinnerId']) && $request['SeenWinnerId'] !== '' && $request['SeenWinnerId'] !== null)
            ? (int)$request['SeenWinnerId'] : null;
        if (!valid_id($bracket_id) || !$this->bracketBelongsTo($bracket_id, $tournament_id)) {
            return InvalidParameter('Bracket does not belong to this tournament.');
        }
        if (!valid_id($match_id)) {
            return InvalidParameter('MatchId required');
        }
        if (!valid_id($new_winner)) {
            return InvalidParameter('Pick the fighter who won.');
        }
        $actor_id  = (int)Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? '');
        $action_id = $this->requestActionId($request);
        $seq = 0;
        $res = [];
        $out = $this->tnTransaction($tournament_id, function () use ($bracket_id, $tournament_id, $match_id, $new_winner, $seen, $actor_id, $action_id, &$seq, &$res) {
            if ($action_id !== null) {
                $dup = $this->q("SELECT payload FROM " . DB_PREFIX . "tournament_event WHERE tournament_id = $tournament_id AND action_id = :aid AND type = 'ironman_correct'", [':aid' => $action_id]);
                if ($dup && $dup->next()) {
                    $pl = json_decode((string)$dup->payload, true) ?: [];
                    // A retry only while the change it made still stands: if the fight was
                    // changed again since, this is a new change (the id was reused).
                    $cw = $this->q("SELECT participant_1_id FROM " . DB_PREFIX . "match WHERE match_id = " . (int)($pl['match_id'] ?? 0) . " AND bracket_id = $bracket_id");
                    $stillStands = ($cw && $cw->next() && (int)$cw->participant_1_id === (int)($pl['winner_id'] ?? -1));
                    if ($stillStands && (int)($pl['match_id'] ?? 0) === $match_id && (int)($pl['winner_id'] ?? 0) === $new_winner) {
                        $res = ['MatchId' => (int)($pl['match_id'] ?? 0), 'FightNum' => (int)($pl['fight_num'] ?? 0), 'RingNumber' => (int)($pl['ring'] ?? 0),
                            'WinnerId' => (int)($pl['winner_id'] ?? 0), 'OldWinnerId' => (int)($pl['old_winner_id'] ?? 0), 'Duplicate' => 1];
                        return Success(true);
                    }
                    $action_id = null; // the event log keeps one row per id
                }
            }
            $b = $this->q("SELECT method, status FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id");
            if (!$b || !$b->next() || (string)$b->method !== 'ironman') {
                return InvalidParameter('Not an ironman bracket.');
            }
            if (in_array((string)$b->status, ['complete', 'finalized'], true)) {
                return InvalidParameter('This bracket is finalized. Reopen it to change its fights.');
            }
            $f = $this->q("SELECT match_id, `order` AS ord, ring_number, participant_1_id FROM " . DB_PREFIX . "match
				WHERE match_id = $match_id AND bracket_id = $bracket_id AND bracket_side = 'winners' AND result = '1-wins' AND voided = 0");
            if (!$f || !$f->next()) {
                return $this->staleMatch('That fight is no longer in the log (it was undone, perhaps on another device). Check the fight history.');
            }
            $order = (int)$f->ord;
            $ring  = max(1, (int)$f->ring_number);
            $old   = (int)$f->participant_1_id;
            if ($seen !== null && $seen !== $old) {
                $st = $this->staleMatch('That fight now shows ' . $this->participantName($old) . ' as the winner (changed on another device). Check it, then try again.');
                $st['WinnerId'] = $old;
                return $st;
            }
            if ($new_winner === $old) {
                return InvalidParameter($this->participantName($old) . ' is already the winner of that fight.');
            }
            $vp = $this->q("SELECT participant_id FROM " . DB_PREFIX . "participant WHERE participant_id = $new_winner AND bracket_id = $bracket_id");
            if (!$vp || !$vp->next()) {
                return InvalidParameter('That fighter is not in this bracket.');
            }
            $before = $this->ironmanReplay($bracket_id);
            $after  = $this->ironmanReplay($bracket_id, [$match_id => $new_winner]);
            $newClash = array_diff_key($after['clashes'], $before['clashes']);
            if ($newClash) {
                $cMid  = (int)array_key_first($newClash);
                $cRow  = $this->q("SELECT participant_1_id, ring_number FROM " . DB_PREFIX . "match WHERE match_id = $cMid");
                $cWho  = ($cRow && $cRow->next()) ? ($cMid === $match_id ? $new_winner : (int)$cRow->participant_1_id) : $new_winner;
                $cRing = ($cMid === $match_id) ? $ring : (int)($cRow->ring_number ?? 0);
                return InvalidParameter('That cannot be right: ' . $this->participantName($cWho) . ' would be holding ring ' . (int)$newClash[$cMid]
                    . ' while winning a fight on ring ' . $cRing . '. Check the fight history of both rings.');
            }
            // No loser is kept (losses are not tracked): one recorded by an older version goes too.
            $this->q("UPDATE " . DB_PREFIX . "match SET participant_1_id = $new_winner, participant_2_id = 0 WHERE match_id = $match_id");
            $this->RecomputeIronmanStats($bracket_id);
            $seq = $this->tnEmitEvent($tournament_id, $bracket_id, 'ironman_correct', [
                'match_id'      => $match_id,
                'fight_num'     => $order,
                'ring'          => $ring,
                'winner_id'     => $new_winner,
                'old_winner_id' => $old,
            ], $actor_id, $action_id);
            $res = ['MatchId' => $match_id, 'FightNum' => $order, 'RingNumber' => $ring, 'WinnerId' => $new_winner, 'OldWinnerId' => $old];
            return Success(true);
        });
        if ((int)($out['Status'] ?? 1) !== 0) {
            return $out;
        }
        if ($seq > 0) {
            $this->bustTournamentReportCache();
            $this->tnPublishSeq($tournament_id, $seq);
        }
        return Success($res + ['Seq' => $seq]);
    }

    /**
     * PoolsToBracket($request)
     * Create a new single/double-elimination "playoff" bracket from the top X of an
     * Ironman bracket's standings. Reuses AddBracket (create) and GenerateMatches
     * (seed + build) rather than re-implementing them.
     *
     * Request: Token, TournamentId, BracketId (source ironman), Method (single|double),
     *          TopX (int >= 2), SeedMethod (standing|warrior|glicko2|random)
     */
    public function PoolsToBracket($request)
    {
        if (!$this->check_auth($request)) {
            return NoAuthorization();
        }

        $tid        = (int)($request['TournamentId'] ?? 0);
        $src        = (int)($request['BracketId']    ?? 0);
        $method     = (string)($request['Method']    ?? '');
        $topX       = (int)($request['TopX']         ?? 0);
        $seedMethod = (string)($request['SeedMethod'] ?? 'standing');

        if (!valid_id($tid)) {
            return InvalidParameter('TournamentId required');
        }
        if (!valid_id($src)) {
            return InvalidParameter('Source bracket required');
        }
        if (!in_array($method, ['single', 'double'], true)) {
            return InvalidParameter('Choose Single or Double Elimination');
        }
        if ($topX < 2) {
            return InvalidParameter('Top X must be at least 2');
        }

        // Source must be a ranked-pool bracket (ironman, round-robin, or swiss) in this
        // tournament — every one of these produces a ranked GetStandings order we can seed from.
        $poolMethods = ['ironman', 'round-robin', 'swiss'];
        $sb = $this->q("SELECT style, style_note, method, status, participants FROM " . DB_PREFIX . "bracket WHERE bracket_id = $src AND tournament_id = $tid");
        if (!$sb || !$sb->next()) {
            return InvalidParameter('Source bracket not found');
        }
        $srcMethod = (string)$sb->method;
        if (!in_array($srcMethod, $poolMethods, true)) {
            return InvalidParameter('Pools to Brackets is only available for Ironman, Round Robin, or Swiss brackets');
        }
        // The pool's order is only final once it is over.
        if (!in_array((string)$sb->status, ['complete', 'finalized'], true)) {
            return InvalidParameter('Finish the pool first: its places are not final while it is still running.');
        }
        $srcStyle = $sb->style;
        $srcTeam  = ((string)$sb->participants === 'team');
        $srcLabel = ['ironman' => 'Ironman', 'round-robin' => 'Round Robin', 'swiss' => 'Swiss'][$srcMethod] ?? 'Pool';
        // Full source label (method + the pool's own note) so sibling playoffs from
        // different pools stay distinguishable, e.g. 'Top 2 from Ironman (Pool A)'.
        $srcNote = trim((string)$sb->style_note);
        if ($srcNote !== '') {
            $srcLabel .= ' (' . $srcNote . ')';
        }

        // Ranked pool standings (GetStandings is the one ranking authority).
        $st = $this->GetStandings(['BracketId' => $src, 'TournamentId' => $tid]);
        if ($st['Status'] != 0) {
            return $st;
        }
        $rows = $st['Detail'];
        usort($rows, function ($a, $b) {
            return ((int)($a['Rank'] ?? 9999)) - ((int)($b['Rank'] ?? 9999));
        });
        // Only active, placed fighters move on. Left out (and named in LeftOut): disqualified,
        // withdrawn, annulled, and Legends (a Legend is not promoted; the next in rank moves up).
        $legends = $this->participantsWithLegend(array_column($rows, 'ParticipantId'));
        // A fighter withdrawn (or disqualified) on the tournament roster after the pool
        // finished keeps their pool place, but is out of the event: not promoted either.
        $roster = [];
        $rs = $this->q("SELECT participant_number, status FROM " . DB_PREFIX . "participant
				WHERE tournament_id = $tid AND bracket_id IS NULL AND participant_number > 0");
        while ($rs && $rs->next()) {
            $roster[(int)$rs->participant_number] = (string)$rs->status;
        }
        $pids    = [];
        $ranks   = [];
        $leftOut = [];
        foreach ($rows as $r) {
            $pid = (int)$r['ParticipantId'];
            if ($pid <= 0) {
                continue;
            }
            $stt = (string)($r['Status'] ?? '');
            $rst = $roster[(int)($r['ParticipantNumber'] ?? 0)] ?? '';
            if (in_array($rst, ['withdrawn', 'disqualified'], true) && in_array($stt, ['active', ''], true)) {
                $stt = $rst;
            }
            if (isset($legends[$pid]) || ($r['Placed'] ?? true) === false || !in_array($stt, ['active', ''], true)) {
                $leftOut[$pid] = isset($legends[$pid]) ? 'legend' : ($stt !== '' && $stt !== 'active' ? $stt : 'unplaced');
                continue;
            }
            $pids[]  = $pid;
            $ranks[] = (int)($r['Rank'] ?? 9999);
        }
        if (count($pids) < 2) {
            return InvalidParameter('Not enough active fighters in the pool (' . count($pids) . ').');
        }
        // Refuse to cut through a tie: if the last promoted slot shares its Rank with the
        // first excluded one, row order alone would decide who advances.
        if ($topX < count($pids) && $ranks[$topX - 1] === $ranks[$topX]) {
            // Who shares the tied place (every placed fighter at that rank), and the Top X
            // choices nearest this one that do not cut through a tie.
            $cutRank = $ranks[$topX - 1];
            $names = [];
            foreach ($rows as $r) {
                if (($r['Placed'] ?? true) !== false && (int)($r['Rank'] ?? 0) === $cutRank) {
                    $names[] = trim((string)($r['Alias'] ?? '')) !== '' ? (string)$r['Alias'] : $this->participantName((int)$r['ParticipantId']);
                }
            }
            $fits = [];
            for ($x = 2; $x <= count($pids); $x++) {
                if ($x === count($pids) || $ranks[$x - 1] !== $ranks[$x]) {
                    $fits[] = $x;
                }
            }
            $below = array_values(array_filter($fits, fn ($x) => $x < $topX));
            $above = array_values(array_filter($fits, fn ($x) => $x > $topX));
            $alt = array_merge($below ? [end($below)] : [], $above ? [$above[0]] : []);
            $canBreak = in_array($srcMethod, ['round-robin', 'swiss'], true);
            $who = count($names) > 1 ? implode(', ', array_slice($names, 0, -1)) . ' and ' . end($names) : implode('', $names);
            $res = InvalidParameter($who . ' are tied for place ' . $cutRank . ', so Top ' . $topX . ' would cut through the tie. '
                . ($canBreak ? 'Run a tiebreaker for place ' . $cutRank . ($alt ? ', or take Top ' . implode(' or Top ', $alt) . ' instead.' : '.')
                    : ($alt ? 'Take Top ' . implode(' or Top ', $alt) . ' instead.' : 'Choose a different Top X.')));
            $res['CutTie'] = ['Rank' => $cutRank, 'Names' => $names, 'CanBreak' => $canBreak, 'TopX' => $alt];
            return $res;
        }
        $pids = array_slice($pids, 0, min($topX, count($pids)));
        if ($method === 'double' && count($pids) < 3) {
            return InvalidParameter('Double elimination needs at least 3 players');
        }
        $leftNames = [];
        if ($leftOut) {
            $nr = $this->q("SELECT p.participant_id, COALESCE(NULLIF(p.alias,''), (SELECT mn.persona FROM " . DB_PREFIX . "participant_mundane pm
					JOIN " . DB_PREFIX . "mundane mn ON mn.mundane_id = pm.mundane_id WHERE pm.participant_id = p.participant_id ORDER BY pm.mundane_id LIMIT 1)) AS nm
				FROM " . DB_PREFIX . "participant p WHERE p.participant_id IN (" . implode(',', array_map('intval', array_keys($leftOut))) . ")");
            while ($nr && $nr->next()) {
                $leftNames[] = ['ParticipantId' => (int)$nr->participant_id, 'Name' => (string)$nr->nm, 'Reason' => $leftOut[(int)$nr->participant_id] ?? ''];
            }
        }

        $seedingMap = ['standing' => 'manual', 'warrior' => 'warrior', 'glicko2' => 'glicko2', 'random' => 'random'];
        $seeding    = $seedingMap[$seedMethod] ?? 'manual';

        // Create, fill and draw the playoff in one transaction: a failure leaves nothing behind.
        $new_bid = 0;
        $out = $this->tnTransaction($tid, function () use ($request, $tid, $srcStyle, $srcLabel, $srcTeam, $method, $seeding, $pids, $src, &$new_bid) {
            $br = $this->AddBracket([
                'Token'           => $request['Token'] ?? '',
                'TournamentId'    => $tid,
                'Style'           => $srcStyle,
                'StyleNote'       => mb_substr('Top ' . count($pids) . ' from ' . $srcLabel, 0, 255),
                'Method'          => $method,
                'Participants'    => $srcTeam ? 'team' : 'individual',
                'Rings'           => 1,
                'Seeding'         => $seeding,
                'DurationMinutes' => 0,
                'BestOf'          => 1,
            ]);
            if ($br['Status'] != 0) {
                return $br;
            }
            $new_bid = (int)$br['Detail'];
            $i = 0;
            foreach ($pids as $pid) {
                $i++;
                $seedVal = ($seeding === 'manual') ? $i : 0;
                $this->q("INSERT INTO " . DB_PREFIX . "participant
					(tournament_id, bracket_id, alias, unit_id, park_id, kingdom_id, participant_number, seed, warrior_level, griffon_level, status)
					SELECT tournament_id, $new_bid, alias, unit_id, park_id, kingdom_id, participant_number, $seedVal, warrior_level, griffon_level, 'active'
					FROM " . DB_PREFIX . "participant WHERE participant_id = $pid AND tournament_id = $tid");
                $new_pid = (int)$this->db->GetLastInsertId();
                if ($new_pid <= 0) {
                    return ProcessingError(null, self::TN_NOT_SAVED);
                }
                $this->q("INSERT INTO " . DB_PREFIX . "participant_mundane (participant_id, mundane_id, tournament_id, bracket_id)
					SELECT $new_pid, mundane_id, tournament_id, $new_bid
					FROM " . DB_PREFIX . "participant_mundane WHERE participant_id = $pid");
                if ($srcTeam) {
                    // The team and its roster come along, keeping its tournament team number
                    // (unique per bracket: without it every team after the first collided).
                    $tr = $this->q("SELECT team_id, name, team_number FROM " . DB_PREFIX . "participant_teams WHERE participant_id = $pid AND bracket_id = $src");
                    $teams = [];
                    while ($tr && $tr->next()) {
                        $teams[] = [(int)$tr->team_id, (string)$tr->name, (int)$tr->team_number];
                    }
                    foreach ($teams as [$oldTeam, $tname, $tnum]) {
                        $this->q("INSERT INTO " . DB_PREFIX . "participant_teams (tournament_id, bracket_id, participant_id, name, team_number) VALUES ($tid, $new_bid, $new_pid, :nm, $tnum)", [':nm' => $tname]);
                        $newTeam = (int)$this->db->GetLastInsertId();
                        if ($newTeam <= 0) {
                            return ProcessingError(null, self::TN_NOT_SAVED);
                        }
                        $this->q("INSERT INTO " . DB_PREFIX . "participant_team_members (team_id, mundane_id, tournament_id)
							SELECT $newTeam, mundane_id, tournament_id FROM " . DB_PREFIX . "participant_team_members WHERE team_id = $oldTeam");
                    }
                }
            }
            // Generate the elimination matches (applies the seeding sort); joins this transaction.
            return $this->GenerateMatches(['Token' => $request['Token'] ?? '', 'TournamentId' => $tid, 'BracketId' => $new_bid]);
        });
        if ((int)($out['Status'] ?? 1) !== 0) {
            return $out;
        }
        $this->bustTournamentReportCache();
        $res = Success($new_bid);
        $res['LeftOut'] = $leftNames;
        return $res;
    }


    /**
     * CreateTiebreakerMatch($request)
     * In single-elimination, when the bracket is complete, creates a 3rd-place
     * tiebreaker match between the two semifinal losers.
     *
     * Request: Token, TournamentId, BracketId
     */
    public function CreateTiebreakerMatch($request)
    {
        if (!$this->check_auth($request)) {
            return NoAuthorization();
        }

        $bracket_id = (int)($request['BracketId'] ?? 0);
        if (!valid_id($bracket_id)) {
            return InvalidParameter('BracketId required');
        }
        if (!$this->bracketBelongsTo($bracket_id, (int)($request['TournamentId'] ?? 0))) {
            return InvalidParameter('Bracket does not belong to this tournament.');
        }

        $tournament_id = (int)($request['TournamentId'] ?? 0);
        $actor_id  = (int)Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? '');
        $action_id = $this->requestActionId($request);
        $seq = 0;

        // Locked and re-checked inside one transaction: two reeves pressing the banner
        // together create one match; the second is told it already exists.
        $out = $this->tnTransaction($tournament_id, function () use ($bracket_id, $tournament_id, $actor_id, $action_id, &$seq) {
            $b = $this->q("SELECT method, status FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id");
            if (!$b || !$b->next()) {
                return InvalidParameter('Bracket not found');
            }
            if ((string)$b->method !== 'single') {
                return InvalidParameter('Not a single-elimination bracket');
            }
            if ((string)$b->status === 'finalized') {
                return InvalidParameter('This bracket is finalized. Reopen it before adding a 3rd place match.');
            }

            $existing = $this->q('SELECT COUNT(*) AS cnt FROM ' . DB_PREFIX . 'match WHERE bracket_id = ' . $bracket_id . ' AND bracket_side = \'tiebreaker-3rd\'');
            if ($existing && $existing->next() && (int)$existing->cnt > 0) {
                return InvalidParameter('The 3rd place match already exists.');
            }

            // Find the final round (max winners round)
            $maxRndR = $this->q('SELECT MAX(round + 0) AS r FROM ' . DB_PREFIX . 'match WHERE bracket_id = ' . $bracket_id . ' AND bracket_side = \'winners\'');
            if (!$maxRndR || !$maxRndR->next()) {
                return InvalidParameter('No matches found');
            }
            $max_round = (int)$maxRndR->r;
            if ($max_round < 2) {
                return InvalidParameter('Not enough rounds for a 3rd place match');
            }
            $semi_round = $max_round - 1;

            // The two semifinals and their losers. A semifinal decided by a bye or left void
            // has no loser, so there is nobody to fight for 3rd.
            $sfR = $this->q(
                'SELECT participant_1_id, participant_2_id, result, voided FROM ' . DB_PREFIX . 'match
				WHERE bracket_id = ' . $bracket_id . ' AND bracket_side = \'winners\' AND round = ' . $semi_round . '
				ORDER BY `match` LIMIT 2'
            );
            $losers = [];
            while ($sfR && $sfR->next()) {
                $p1 = (int)$sfR->participant_1_id;
                $p2 = (int)$sfR->participant_2_id;
                if ((int)$sfR->voided === 1 || (((string)$sfR->result !== '') && (!$p1 || !$p2))) {
                    return InvalidParameter('No 3rd place match: a semifinal was a bye, so it has no loser.');
                }
                if ((string)$sfR->result === '' || !$p1 || !$p2) {
                    return InvalidParameter('Semifinal matches are not fully resolved');
                }
                [, $loser] = $this->resolveWinnerLoser((string)$sfR->result, $p1, $p2);
                if (!valid_id($loser)) {
                    return InvalidParameter('Could not determine a semifinal loser');
                }
                $losers[] = $loser;
            }
            if (count($losers) !== 2) {
                return InvalidParameter('Expected exactly two semifinal losers');
            }

            $maxOrd = $this->q('SELECT MAX(`order`) AS m FROM ' . DB_PREFIX . 'match WHERE bracket_id = ' . $bracket_id);
            $next_order = ($maxOrd && $maxOrd->next() && $maxOrd->m !== null) ? (int)$maxOrd->m + 1 : 1;
            $this->db->Clear();
            $this->insert_match($bracket_id, $tournament_id, $max_round, 1, $next_order, $losers[0], $losers[1], 'tiebreaker-3rd');
            $nr = $this->q("SELECT match_id FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'tiebreaker-3rd' ORDER BY match_id DESC LIMIT 1");
            $new_id = ($nr && $nr->next()) ? (int)$nr->match_id : 0;
            if (!valid_id($new_id)) {
                return InvalidParameter('Failed to create match record');
            }

            // Reopen the bracket for play; a withdrawn semifinal loser forfeits it at once.
            $this->q("UPDATE " . DB_PREFIX . "bracket SET status = 'active' WHERE bracket_id = $bracket_id AND status = 'complete'");
            $err = $this->settleElimination($bracket_id, $tournament_id);
            if ($err !== null) {
                return InvalidParameter($err);
            }
            $seq = $this->tnEmitEvent($tournament_id, $bracket_id, 'tiebreaker_created', [
                'bracket_id' => $bracket_id,
                'match_id'   => $new_id,
                'kind'       => '3rd',
            ], $actor_id, $action_id);
            return Success($new_id);
        });

        if ((int)($out['Status'] ?? 1) === 0) {
            $this->bustTournamentReportCache();
            $this->tnPublishSeq($tournament_id, $seq);
        }
        return $out;
    }

    /**
 * CompleteBracket($request)
     * Marks a bracket as finalized — used when the organizer waives the confirmation
     * match and declares the tournament over.
     *
     * Request: Token, TournamentId, BracketId
     */
    public function CompleteBracket($request)
    {
        if (!$this->check_auth($request)) {
            return NoAuthorization();
        }

        $bracket_id = (int)($request['BracketId'] ?? 0);
        if (!valid_id($bracket_id)) {
            return InvalidParameter('BracketId required');
        }
        $tournament_id = (int)($request['TournamentId'] ?? 0);
        if (!$this->bracketBelongsTo($bracket_id, $tournament_id)) {
            return InvalidParameter('Bracket does not belong to this tournament.');
        }

        $waive     = !empty($request['WaiveReset']);
        $actor_id  = (int)Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? '');
        $action_id = $this->requestActionId($request);
        $seq = 0;

        $out = $this->tnTransaction($tournament_id, function () use ($bracket_id, $tournament_id, $waive, $actor_id, $action_id, &$seq) {
            $b = $this->q("SELECT status, method FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id");
            if (!$b || !$b->next()) {
                return InvalidParameter('Bracket not found');
            }
            $bstatus = (string)$b->status;
            $method  = (string)$b->method;
            if ($bstatus === 'finalized') {
                return Success($bracket_id);
            }
            if (in_array($bstatus, ['setup', ''], true)) {
                return InvalidParameter('Generate the bracket before finalizing it.');
            }

            // Elimination: every match that is not void must have a result (an open slot means
            // a fighter is still to come). Other formats: every match with two fighters.
            $isElim = in_array($method, ['single', 'double'], true);
            $openSql = $isElim
                ? "(result IS NULL OR result = '') AND voided = 0"
                : "(result IS NULL OR result = '') AND participant_1_id > 0 AND participant_2_id > 0 AND voided = 0";
            $unresolved = $this->q("SELECT COUNT(*) AS cnt FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND $openSql");
            $unresolvedCnt = ($unresolved && $unresolved->next()) ? (int)$unresolved->cnt : 0;

            // When the LB champ wins Grand-Final 1, applyAdvancement auto-creates the reset match
            // (GF2, round 2, grand-final). Normally that must be played. But the organizer may WAIVE
            // the reset and declare the tournament over on the GF1 result. Delete the GF2 row and
            // re-mark the GF1 loser as eliminated so the GF1 result stands, then finalize.
            $didWaive = false;
            if ($unresolvedCnt > 0) {
                $blocked = true;
                if ($waive) {
                    $nonReset = $this->q("SELECT COUNT(*) AS cnt FROM " . DB_PREFIX . "match
						WHERE bracket_id = $bracket_id AND $openSql AND NOT (bracket_side = 'grand-final' AND round = 2)");
                    $nonResetCnt = ($nonReset && $nonReset->next()) ? (int)$nonReset->cnt : $unresolvedCnt;
                    if ($nonResetCnt === 0) {
                        $blocked = false;
                        $didWaive = true;
                    }
                }
                if ($blocked) {
                    return InvalidParameter('Cannot finalize bracket with unresolved matches (' . $unresolvedCnt . ' remaining)');
                }
            }

            // Round robin / Swiss tied for first, joint winners not accepted yet: finishing must
            // not skip that choice. The bracket becomes complete (not finalized) and the reply
            // carries the tie, so the screen shows "Run Tiebreaker / Joint Winners".
            if (($method === 'round-robin' || $method === 'swiss')) {
                $dq = $this->q("SELECT tiebreaker_declined FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id");
                $declined = ($dq && $dq->next()) ? (int)$dq->tiebreaker_declined === 1 : false;
                if (!$declined) {
                    // Standings read the status: complete first, so the tie is the final one.
                    $this->q("UPDATE " . DB_PREFIX . "bracket SET status = 'complete' WHERE bracket_id = $bracket_id");
                    $tied = $this->getRoundRobinTopTied($bracket_id);
                    if (count($tied) >= 2) {
                        $names = array_map(fn ($pid) => $this->participantName($pid), $tied);
                        $seq = $this->tnEmitEvent($tournament_id, $bracket_id, 'bracket_completed', [
                            'bracket_id' => $bracket_id,
                            'tied'       => $tied,
                        ], $actor_id, $action_id);
                        return Success(['BracketId' => $bracket_id, 'Status' => 'complete', 'Tied' => $names,
                            'Note' => implode(', ', $names) . ' are tied for first. Choose: run a tiebreaker, or accept joint winners.']);
                    }
                }
            }

            if ($didWaive) {
                $gf1 = $this->q("SELECT participant_1_id, participant_2_id, result FROM " . DB_PREFIX . "match
					WHERE bracket_id = $bracket_id AND bracket_side = 'grand-final' AND round = 1 AND result IS NOT NULL AND result != '' LIMIT 1");
                if ($gf1 && $gf1->next()) {
                    [, $gf1Loser] = $this->resolveWinnerLoser((string)$gf1->result, (int)$gf1->participant_1_id, (int)$gf1->participant_2_id);
                    if ($gf1Loser > 0) {
                        $this->q("UPDATE " . DB_PREFIX . "participant SET eliminated = 1 WHERE participant_id = $gf1Loser");
                    }
                }
                $this->q("DELETE FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'grand-final' AND round = 2");
            }
            $this->q('UPDATE ' . DB_PREFIX . 'bracket SET status = \'finalized\' WHERE bracket_id = ' . $bracket_id);
            // Ironman finished this way: its shared clock stops too.
            if ($method === 'ironman') {
                $ts = $this->ironmanTimerStates($tournament_id, [$bracket_id])[$bracket_id] ?? null;
                if ($ts !== null && in_array($ts['state'] ?? '', ['running', 'paused'], true)) {
                    $el = (int)$ts['elapsed'] + (($ts['state'] === 'running' && !empty($ts['since'])) ? max(0, time() - (int)$ts['since']) : 0);
                    $this->tnEmitEvent($tournament_id, $bracket_id, 'ironman_timer', [
                        'state' => 'ended', 'duration' => (int)$ts['duration'], 'elapsed' => min($el, (int)$ts['duration']), 'since' => null, 'op' => 'complete',
                    ], $actor_id, $action_id !== null ? substr($action_id, 0, 29) . ':timer' : null);
                }
            }
            $seq = $this->tnEmitEvent($tournament_id, $bracket_id, 'bracket_finalized', [
                'bracket_id' => $bracket_id,
                'waived'     => $didWaive,
            ], $actor_id, $action_id);
            return Success($bracket_id);
        });

        if ((int)($out['Status'] ?? 1) === 0 && $seq > 0) {
            $this->bustTournamentReportCache();
            $this->tnPublishSeq($tournament_id, $seq);
        }
        return $out;
    }

    /**
     * ReopenBracket($request)
     * Organizer action: takes a complete or finalized bracket back to 'active' so its
     * results can be corrected (Points: scores and rounds; Ironman: more fights; others: a
     * status change). Keeps every recorded result. Emits 'bracket_reopened'.
     * Request: Token, TournamentId, BracketId, [ActionId]
     */
    public function ReopenBracket($request)
    {
        if (!$this->check_auth($request)) {
            return NoAuthorization();
        }
        $bracket_id    = (int)($request['BracketId'] ?? 0);
        $tournament_id = (int)($request['TournamentId'] ?? 0);
        if (!valid_id($bracket_id) || !$this->bracketBelongsTo($bracket_id, $tournament_id)) {
            return InvalidParameter('Bracket does not belong to this tournament.');
        }
        $actor_id  = (int)Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? '');
        $action_id = $this->requestActionId($request);
        $seq = 0;
        $out = $this->tnTransaction($tournament_id, function () use ($bracket_id, $tournament_id, $actor_id, $action_id, &$seq) {
            $st = $this->bracketStatusNow($bracket_id);
            if (!in_array($st, ['complete', 'finalized'], true)) {
                return InvalidParameter('Only a complete or finalized bracket can be reopened.');
            }
            $this->q("UPDATE " . DB_PREFIX . "bracket SET status = 'active' WHERE bracket_id = $bracket_id");
            $seq = $this->tnEmitEvent($tournament_id, $bracket_id, 'bracket_reopened', [
                'bracket_id' => $bracket_id,
            ], $actor_id, $action_id);
            return Success($bracket_id);
        });
        if ((int)($out['Status'] ?? 1) === 0) {
            $this->bustTournamentReportCache();
            $this->tnPublishSeq($tournament_id, $seq);
        }
        return $out;
    }

    /**
     * EndSwissAfterRound($request)
     * Organizer action: a running Swiss stops after the round in play. The last round is the
     * latest paired round that has a fought result; a freshly paired round nobody has fought
     * yet (rounds pair as soon as the one before ends) is dropped, so the event ends after the
     * round just finished. Every later round is removed and the bracket's round count set to
     * the last round. With nothing left to fight it is complete (Finish then records it, or
     * asks about a tie for first); otherwise it completes when the last round is done.
     * Not undone by Reopen: the removed rounds are gone (Re-generate starts again).
     * Request: Token, TournamentId, BracketId, [ActionId]
     * Returns Success(['Round' => last round, 'Status' => bracket status, 'Note' => text]).
     */
    public function EndSwissAfterRound($request)
    {
        if (!$this->check_auth($request)) {
            return NoAuthorization();
        }
        $bracket_id    = (int)($request['BracketId'] ?? 0);
        $tournament_id = (int)($request['TournamentId'] ?? 0);
        if (!valid_id($bracket_id) || !$this->bracketBelongsTo($bracket_id, $tournament_id)) {
            return InvalidParameter('Bracket does not belong to this tournament.');
        }
        $actor_id  = (int)Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? '');
        $action_id = $this->requestActionId($request);
        $seq = 0;
        $out = $this->tnTransaction($tournament_id, function () use ($bracket_id, $tournament_id, $actor_id, $action_id, &$seq) {
            $b = $this->q("SELECT method, status, rings FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id");
            if (!$b || !$b->next()) {
                return InvalidParameter('Bracket not found');
            }
            if ((string)$b->method !== 'swiss') {
                return InvalidParameter('Only a Swiss bracket can end after a round.');
            }
            $ringsBefore = (int)$b->rings;
            if ((string)$b->status !== 'active') {
                return InvalidParameter(in_array((string)$b->status, ['complete', 'finalized'], true)
                    ? 'Every round of this Swiss is already over.' : 'Generate the draw first.');
            }
            $t = $this->q("SELECT COUNT(*) AS n FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'tiebreaker'");
            if ($t && $t->next() && (int)$t->n > 0) {
                return InvalidParameter('The rounds are already over: a tiebreaker is under way. Play it, then Finish the bracket.');
            }
            $paired = 0;
            $fought = [];
            $rr = $this->q("SELECT round + 0 AS r, participant_1_id AS a, participant_2_id AS b, result, auto_resolved, voided
					FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'winners'");
            while ($rr && $rr->next()) {
                $r = (int)$rr->r;
                if ((int)$rr->voided === 1) {
                    continue;
                }
                if ((int)$rr->a > 0 || (int)$rr->b > 0) {
                    $paired = max($paired, $r);
                }
                if ((string)$rr->result !== '' && (int)$rr->auto_resolved === 0 && (int)$rr->a > 0 && (int)$rr->b > 0) {
                    $fought[$r] = true;
                }
            }
            if ($paired === 0) {
                return InvalidParameter('No round is paired yet.');
            }
            $last = ($paired > 1 && empty($fought[$paired])) ? $paired - 1 : $paired;
            $removed = $this->q("SELECT COUNT(DISTINCT round + 0) AS n FROM " . DB_PREFIX . "match
					WHERE bracket_id = $bracket_id AND bracket_side = 'winners' AND round + 0 > $last");
            $removedRounds = ($removed && $removed->next()) ? (int)$removed->n : 0;
            $this->q("DELETE FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'winners' AND round + 0 > $last");
            $this->q("UPDATE " . DB_PREFIX . "bracket SET rings = " . max(1, $last) . " WHERE bracket_id = $bracket_id");
            $this->swissSettleStatus($bracket_id);
            $status = $this->bracketStatusNow($bracket_id);
            // rings_before: the rounds the organizer set, restored when the draw is cleared
            // (Re-generate), so a new draw is not cut short by an early end.
            $seq = $this->tnEmitEvent($tournament_id, $bracket_id, 'swiss_ended', [
                'bracket_id'   => $bracket_id,
                'round'        => $last,
                'rings_before' => $ringsBefore,
            ], $actor_id, $action_id);
            $note = 'This Swiss ends after round ' . $last . ($removedRounds > 0 ? ' (' . $removedRounds . ' later round' . ($removedRounds === 1 ? '' : 's') . ' removed)' : '') . '. '
                . ($status === 'complete' ? 'Nothing is left to fight: Finish the bracket to record the final standings.' : 'Finish the matches left in round ' . $last . '; the bracket is then complete.');
            return Success(['Round' => $last, 'Status' => $status, 'Note' => $note]);
        });
        if ((int)($out['Status'] ?? 1) === 0) {
            $this->bustTournamentReportCache();
            $this->tnPublishSeq($tournament_id, $seq);
        }
        return $out;
    }

    /** Unfought, not void tiebreaker matches of a round robin / Swiss bracket. */
    private function pendingTiebreakers(int $bracket_id): int
    {
        $r = $this->q("SELECT COUNT(*) AS n FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'tiebreaker'
				AND voided = 0 AND (result IS NULL OR result = '')");
        return ($r && $r->next()) ? (int)$r->n : 0;
    }

    /**
     * Returns the participant IDs currently tied at rank 1 in a Round Robin
     * bracket, considering every resolved match in the bracket (regular +
     * any prior tiebreaker rounds). Used by the RR tiebreaker flow to
     * decide whether to surface the banner and which players to pair up.
     *
     * Returns [] if fewer than 2 players are tied at the top, or if the
     * bracket isn't a round robin. $rank > 1: the placed fighters sharing
     * that place instead (a tie at a Pools to Brackets cut).
     */
    private function getRoundRobinTopTied($bracket_id, int $rank = 1)
    {
        $bracket_id = (int)$bracket_id;
        // Look up by id; $this->Bracket may have no active record in this path.
        $mr = $this->q("SELECT method, tournament_id FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id");
        if (!$mr || !$mr->next() || !in_array((string)$mr->method, ['round-robin', 'swiss'], true)) {
            return [];
        }
        $tid = (int)$mr->tournament_id;

        $resp = $this->GetStandings(['BracketId' => $bracket_id, 'TournamentId' => $tid]);
        if ($resp['Status'] != 0) {
            return [];
        }
        // GetStandings ranks (shared ranks for fighters level on every key) and marks who is
        // placed; only placed fighters can share a place (the same rule the status-change
        // check applies). Rank 1 = the tie for first; a higher rank = a tie lower down.
        $groups = $this->tiedGroups($resp['Detail'], [], (string)$mr->method, max(1, $rank));
        if (!$groups) {
            return [];
        }
        // Standings order inside the group (seeding order, as before).
        $in = array_flip($groups[0]);
        $tied = [];
        foreach ($resp['Detail'] as $s) {
            if (isset($in[(int)$s['ParticipantId']])) {
                $tied[] = (int)$s['ParticipantId'];
            }
        }
        return $tied;
    }

    /**
     * CreateRoundRobinTiebreaker($request)
     * For a Round Robin bracket where 2+ players are tied at rank 1, generates
     * a mini round-robin among the tied players. Each pair plays one match
     * inheriting the parent bracket's Best-of-N. Tiebreaker matches use
     * bracket_side='tiebreaker' and round = max(round)+1, so cascading
     * tiebreakers stack without any extra schema.
     *
     * Request: Token, TournamentId, BracketId, [ForRank]
     * ForRank (Pools to Brackets): break the tie among the fighters sharing that place, e.g.
     * at a cut line. Allowed on a complete or finalized bracket (it runs again until the
     * tiebreaker is fought) and after joint winners were accepted.
     */
    public function CreateRoundRobinTiebreaker($request)
    {
        if (!$this->check_auth($request)) {
            return NoAuthorization();
        }

        $bracket_id = (int)($request['BracketId'] ?? 0);
        if (!valid_id($bracket_id)) {
            return InvalidParameter('BracketId required');
        }
        if (!$this->bracketBelongsTo($bracket_id, (int)($request['TournamentId'] ?? 0))) {
            return InvalidParameter('Bracket does not belong to this tournament.');
        }

        $tournament_id = (int)($request['TournamentId'] ?? 0);
        // ForRank given (Pools to Brackets): break the tie at that place, even the tie for
        // first after joint winners were accepted, and on a finished bracket.
        $cut       = array_key_exists('ForRank', $request) && (int)$request['ForRank'] >= 1;
        $forRank   = $cut ? (int)$request['ForRank'] : 1;
        $actor_id  = (int)Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? '');
        $action_id = $this->requestActionId($request);
        $seq = 0;

        // Locked and re-checked in one transaction: two reeves pressing "Yes, Run Tiebreaker"
        // together start one tiebreaker; the second sees the open matches and is refused.
        $out = $this->tnTransaction($tournament_id, function () use ($bracket_id, $tournament_id, $cut, $forRank, $actor_id, $action_id, &$seq) {
            $b = $this->q("SELECT method, status, tiebreaker_declined FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id");
            if (!$b || !$b->next()) {
                return InvalidParameter('Bracket not found');
            }
            if (!in_array((string)$b->method, ['round-robin', 'swiss'], true)) {
                return InvalidParameter('A tiebreaker round is only for round robin and Swiss brackets.');
            }
            if (!$cut && (int)$b->tiebreaker_declined === 1) {
                return $this->staleMatch('Joint winners were already accepted for this bracket. Reset a match to reopen it first.');
            }
            // Two reeves pressing "Run Tiebreaker" together: the second one is told the truth.
            if ($this->pendingTiebreakers($bracket_id) > 0) {
                return $this->staleMatch('A tiebreaker was already started (perhaps on another device). Play it from Run Tournament.');
            }
            // A tie at a Pools to Brackets cut can be broken on a finished bracket too.
            if ((string)$b->status === 'finalized' && !$cut) {
                return InvalidParameter('This bracket is finalized. Reopen it before running a tiebreaker.');
            }
            if (!in_array((string)$b->status, $cut ? ['complete', 'finalized'] : ['complete'], true)) {
                return InvalidParameter('Finish every match first: a tiebreaker is only for a tie that remains at the end.');
            }

            // All matches must be resolved (no in-progress matches anywhere in the bracket)
            $unresolved = $this->q("SELECT COUNT(*) AS cnt FROM " . DB_PREFIX . "match
				WHERE bracket_id = $bracket_id AND (result IS NULL OR result = '') AND participant_1_id > 0 AND participant_2_id > 0 AND voided = 0");
            if ($unresolved && $unresolved->next() && (int)$unresolved->cnt > 0) {
                return InvalidParameter('A tiebreaker is already under way, or ' . (int)$unresolved->cnt . ' match(es) are still unresolved.');
            }

            $tied = $this->getRoundRobinTopTied($bracket_id, $forRank);
            if (count($tied) < 2) {
                return InvalidParameter(!$cut ? 'No first-place tie to break' : 'Nobody is tied for place ' . $forRank . ' now, so there is no tie to break.');
            }
            // Only active fighters can fight. A withdrawn fighter in the tie forfeits the
            // tiebreaker (their remaining matches count as losses): an automatic loss to each
            // active tied fighter, no row at all against another withdrawn one. With one
            // active fighter left in the tie, they win it outright.
            $act = [];
            $sr = $this->q("SELECT participant_id FROM " . DB_PREFIX . "participant WHERE bracket_id = $bracket_id AND status IN ('active','')");
            while ($sr && $sr->next()) {
                $act[(int)$sr->participant_id] = true;
            }
            $activeTied = array_values(array_filter($tied, fn ($pid) => isset($act[$pid])));
            if (!$activeTied) {
                return InvalidParameter('Every fighter tied for ' . ($forRank === 1 ? 'first' : 'place ' . $forRank) . ' (' . implode(', ', array_map(fn ($pid) => $this->participantName($pid), $tied))
                    . ') has withdrawn, so no tiebreaker can be fought.' . (!$cut ? ' Accept them as joint winners (No, Joint Winners).' : ''));
            }

            $maxRR = $this->q("SELECT MAX(round + 0) AS r, MAX(`order`) AS o FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id");
            if (!$maxRR || !$maxRR->next()) {
                return InvalidParameter('No matches found in bracket');
            }
            $next_round = (int)$maxRR->r + 1;
            $next_order = (int)$maxRR->o + 1;

            // One match per pair of tied players; best-of applies at result-recording time.
            $this->db->Clear();
            $match_num = 1;
            $count = count($tied);
            $playable = 0;
            for ($i = 0; $i < $count; $i++) {
                for ($j = $i + 1; $j < $count; $j++) {
                    $ai = isset($act[$tied[$i]]);
                    $aj = isset($act[$tied[$j]]);
                    if (!$ai && !$aj) {
                        continue;
                    }
                    $this->insert_match($bracket_id, $tournament_id, $next_round, $match_num, $next_order, $tied[$i], $tied[$j], 'tiebreaker');
                    if ($ai && $aj) {
                        $playable++;
                    } else {
                        $this->q("UPDATE " . DB_PREFIX . "match SET result = '" . ($ai ? '1-wins' : '2-wins') . "', auto_resolved = 1
								WHERE bracket_id = $bracket_id AND bracket_side = 'tiebreaker' AND round + 0 = $next_round AND `match` = $match_num");
                    }
                    $match_num++;
                    $next_order++;
                }
            }

            // Reopen the bracket so the tiebreaker can be fought; with nothing to fight (one
            // active fighter left in the tie) it is complete again at once.
            // A finalized bracket (a tie lower down) with nothing to fight stays finalized.
            $this->q("UPDATE " . DB_PREFIX . "bracket SET status = '" . ($playable > 0 ? 'active' : ((string)$b->status === 'finalized' ? 'finalized' : 'complete')) . "' WHERE bracket_id = $bracket_id");
            $outright = count($activeTied) === 1 ? $this->participantName($activeTied[0]) : '';
            $seq = $this->tnEmitEvent($tournament_id, $bracket_id, 'tiebreaker_created', [
                'bracket_id' => $bracket_id,
                'round'      => $next_round,
                'kind'       => 'round-robin',
                'rank'       => $forRank,
                'outright'   => $outright,
            ], $actor_id, $action_id);
            $out = $tied;
            $withdrawn = array_values(array_filter($out, fn ($pid) => !isset($act[$pid])));
            return Success([
                'Round' => $next_round, 'TiedCount' => $count, 'MatchesCreated' => $playable,
                'Outright' => $outright,
                'Note' => $outright !== ''
                    ? $outright . ' wins ' . ($forRank === 1 ? 'first place' : 'place ' . $forRank) . ' outright: ' . implode(', ', array_map(fn ($pid) => $this->participantName($pid), $withdrawn)) . ' withdrew, so there is no one left to fight.'
                    : ($withdrawn ? implode(', ', array_map(fn ($pid) => $this->participantName($pid), $withdrawn)) . (count($withdrawn) === 1 ? ' is out and forfeits' : ' are out and forfeit') . ' the tiebreaker.' : ''),
            ]);
        });

        if ((int)($out['Status'] ?? 1) === 0) {
            $this->bustTournamentReportCache();
            $this->tnPublishSeq($tournament_id, $seq);
        }
        return $out;
    }

    /**
     * DeclineRoundRobinTiebreaker($request)
     * Organizer accepts joint winners. Sets a sticky flag so the banner
     * doesn't re-surface on reload, and finalizes the bracket. The standings
     * function already produces shared rank-1 with next rank skipping, so
     * no rank rewrite is needed here.
     *
     * Request: Token, TournamentId, BracketId
     */
    public function DeclineRoundRobinTiebreaker($request)
    {
        if (!$this->check_auth($request)) {
            return NoAuthorization();
        }

        $bracket_id = (int)($request['BracketId'] ?? 0);
        if (!valid_id($bracket_id)) {
            return InvalidParameter('BracketId required');
        }
        $tournament_id = (int)($request['TournamentId'] ?? 0);
        if (!$this->bracketBelongsTo($bracket_id, $tournament_id)) {
            return InvalidParameter('Bracket does not belong to this tournament.');
        }
        $actor_id  = (int)Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? '');
        $action_id = $this->requestActionId($request);
        $seq = 0;

        $out = $this->tnTransaction($tournament_id, function () use ($bracket_id, $tournament_id, $actor_id, $action_id, &$seq) {
            $b = $this->q("SELECT method, status FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id");
            if (!$b || !$b->next()) {
                return InvalidParameter('Bracket not found');
            }
            if (!in_array((string)$b->method, ['round-robin', 'swiss'], true)) {
                return InvalidParameter('Joint winners are only for round robin and Swiss brackets.');
            }
            if ($this->pendingTiebreakers($bracket_id) > 0) {
                return $this->staleMatch('A tiebreaker was already started (perhaps on another device), so joint winners cannot be accepted now. Play the tiebreaker, or reset a match to cancel it.');
            }
            if ((string)$b->status !== 'complete' && (string)$b->status !== 'finalized') {
                return InvalidParameter('Finish every match first: joint winners can only be accepted at the end.');
            }

            // All matches must be resolved before declining
            $unresolved = $this->q("SELECT COUNT(*) AS cnt FROM " . DB_PREFIX . "match
				WHERE bracket_id = $bracket_id AND (result IS NULL OR result = '') AND participant_1_id > 0 AND participant_2_id > 0 AND voided = 0");
            if ($unresolved && $unresolved->next() && (int)$unresolved->cnt > 0) {
                return InvalidParameter('Cannot decline tiebreaker with unresolved matches (' . (int)$unresolved->cnt . ' remaining)');
            }
            if (count($this->getRoundRobinTopTied($bracket_id)) < 2) {
                return InvalidParameter('Nobody is tied for first, so there are no joint winners to accept.');
            }

            $this->q("UPDATE " . DB_PREFIX . "bracket SET tiebreaker_declined = 1, status = 'finalized' WHERE bracket_id = $bracket_id");
            $seq = $this->tnEmitEvent($tournament_id, $bracket_id, 'tiebreaker_declined', [
                'bracket_id' => $bracket_id,
            ], $actor_id, $action_id);
            return Success($bracket_id);
        });

        if ((int)($out['Status'] ?? 1) === 0) {
            $this->bustTournamentReportCache();
            $this->tnPublishSeq($tournament_id, $seq);
        }
        return $out;
    }

    // =========================================================================
    // Tournament-detail / management helpers (relocated from controllers)
    // =========================================================================

    /**
     * SaveStandingsPoints($request)
     * Persists the standings-points scoring array on the tournament record.
     * Request: Token, TournamentId, Points (exactly 8 place scores, 1st to 8th, each 0 or more)
     */
    public function SaveStandingsPoints($request)
    {
        if (!$this->check_auth($request)) {
            return NoAuthorization();
        }

        $tournament_id = (int)($request['TournamentId'] ?? 0);
        if (!valid_id($tournament_id)) {
            return InvalidParameter('TournamentId required');
        }

        // Exactly the 8 places GetStandingsPoints reads (1st to 8th): any other list would be
        // stored and then silently replaced by the defaults.
        $points = $request['Points'] ?? null;
        if (!is_array($points) || count($points) !== 8
            || array_filter($points, fn ($v) => !is_numeric($v) || (float)$v < 0)) {
            return InvalidParameter('Standings points need exactly 8 values (1st to 8th place), each a number of 0 or more.');
        }
        $points = array_values($points);
        // Round to the nearest half point; keep whole values as ints so the stored JSON stays clean.
        $points_clean = array_map(function ($v) {
            $n = max(0, round(((float)$v) * 2) / 2);
            return ($n == (int)$n) ? (int)$n : $n;
        }, $points);

        $out = $this->tnTransaction($tournament_id, function () use ($tournament_id, $points_clean, $request) {
            $this->q(
                "UPDATE " . DB_PREFIX . "tournament SET standings_points = :points WHERE tournament_id = :tid",
                [':points' => json_encode($points_clean), ':tid' => $tournament_id]
            );
            $this->tnSetupEvent($tournament_id, 0, 'standings_points', ['points' => $points_clean], $request);
            return Success($points_clean);
        });
        if ((int)($out['Status'] ?? 1) === 0) {
            $this->bustTournamentReportCache();
        }
        return $out;
    }

    /**
     * ReorderSeeds($request)
     * Reassigns seed order for the participants of a bracket. Blocked when the
     * bracket is active/complete/finalized. Per-row updates run in a transaction.
     * Request: Token, TournamentId, BracketId, Order (array seedIndex => participantId)
     */
    /** True once ReorderSeeds has saved a dragged seed order for this bracket. */
    private function seedsWereReordered(int $bracket_id): bool
    {
        $r = $this->q(
            "SELECT 1 AS hit FROM " . DB_PREFIX . "tournament_event WHERE bracket_id = :bid AND type = 'seeds_reordered' LIMIT 1",
            [':bid' => $bracket_id]
        );
        return (bool)($r && $r->next());
    }

    public function ReorderSeeds($request)
    {
        if (!$this->check_auth($request)) {
            return NoAuthorization();
        }

        $bracket_id = (int)($request['BracketId'] ?? 0);
        if (!valid_id($bracket_id)) {
            return InvalidParameter('BracketId required');
        }
        if (!$this->bracketBelongsTo($bracket_id, (int)($request['TournamentId'] ?? 0))) {
            return InvalidParameter('Bracket does not belong to this tournament.');
        }

        $order = $request['Order'] ?? null;
        if (!is_array($order)) {
            return InvalidParameter('Invalid order data.');
        }

        // Block reordering on brackets that are already active, complete, or finalized
        $bstatus_r = $this->q(
            "SELECT status FROM " . DB_PREFIX . "bracket WHERE bracket_id = :bid",
            [':bid' => $bracket_id]
        );
        if (!$bstatus_r || !$bstatus_r->next()) {
            return InvalidParameter('Bracket not found.');
        }
        $bstatus = $bstatus_r->status ?? '';
        if (in_array($bstatus, ['active', 'complete', 'finalized'], true)) {
            return InvalidParameter('Cannot reorder seeds on an active or completed bracket.');
        }

        // Resolve the valid participant IDs that belong to this bracket
        $validPids = [];
        $pRows = $this->q(
            "SELECT participant_id FROM " . DB_PREFIX . "participant WHERE bracket_id = :bid",
            [':bid' => $bracket_id]
        );
        if ($pRows) {
            while ($pRows->next()) {
                $validPids[(int)$pRows->participant_id] = true;
            }
        }

        $seq = 0;
        $txOut = $this->tnTransaction((int)$request['TournamentId'], function () use ($request, $order, $validPids, $bracket_id, &$seq) {
            foreach ($order as $seed => $participant_id) {
                $pid = (int)$participant_id;
                $s   = (int)$seed + 1;
                if (valid_id($pid) && isset($validPids[$pid])) {
                    $this->q(
                        "UPDATE " . DB_PREFIX . "participant SET seed = :s WHERE participant_id = :pid AND bracket_id = :bid",
                        [':s' => $s, ':pid' => $pid, ':bid' => $bracket_id]
                    );
                }
            }
            $actor_id  = (int)Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? '');
            $action_id = $this->requestActionId($request);
            $seq = $this->tnEmitEvent((int)$request['TournamentId'], $bracket_id, 'seeds_reordered', [
                'bracket_id' => $bracket_id,
            ], $actor_id, $action_id);
            return Success(true);
        });
        if ((int)($txOut['Status'] ?? 1) !== 0) {
            return $txOut;
        }

        $this->bustTournamentReportCache();
        $this->tnPublishSeq((int)$request['TournamentId'], $seq);
        return Success($bracket_id);
    }

    /**
     * UpdateParticipantStatus($request)
     * Sets a participant's status (active/withdrawn/disqualified), validating that
     * the participant belongs to the supplied bracket.
     * Request: Token, TournamentId, BracketId, ParticipantId, Status
     */
    public function UpdateParticipantStatus($request)
    {
        if (!$this->check_auth($request)) {
            return NoAuthorization();
        }

        $bracket_id     = (int)($request['BracketId'] ?? 0);
        $participant_id = (int)($request['ParticipantId'] ?? 0);
        $tournament_id  = (int)($request['TournamentId'] ?? 0);
        if (!valid_id($bracket_id)) {
            return InvalidParameter('BracketId required');
        }
        if (!valid_id($participant_id)) {
            return InvalidParameter('ParticipantId required');
        }

        $action_id = $this->requestActionId($request);
        $actor_id  = (int)Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? '');

        $status  = trim($request['Status'] ?? '');
        $allowed = ['active', 'withdrawn', 'disqualified'];
        if (!in_array($status, $allowed, true)) {
            return InvalidParameter('Invalid status. Allowed: ' . implode(', ', $allowed));
        }
        // Legend status: withdrawing is always allowed; reactivating is new participation.
        if ($status === 'active' && $this->participantsWithLegend([$participant_id])) {
            return NoAuthorization(Legend::REFUSED);
        }

        // Withdrawal resolution mode (round-robin only): 'forfeit' | 'annul'.
        $mode = trim($request['Mode'] ?? '');
        if (!in_array($mode, ['forfeit', 'annul'], true)) {
            $mode = '';
        }

        // Guard against cross-tournament IDOR: check_auth authorized against the request
        // TournamentId, so the bracket that actually owns this participant must match it.
        $brow = $this->q("SELECT tournament_id FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id LIMIT 1");
        $b_tid = ($brow && $brow->next()) ? (int)$brow->tournament_id : 0;
        if ($b_tid !== $tournament_id) {
            return InvalidParameter('Bracket does not belong to this tournament.');
        }

        $seq = 0;
        $out = $this->tnTransaction($b_tid, function () use ($bracket_id, $b_tid, $participant_id, $status, $mode, $request, $actor_id, $action_id, &$seq) {
            $r = $this->applyParticipantStatus($bracket_id, $b_tid, $participant_id, $status, $mode, $request, $actor_id, $action_id);
            $seq = (int)($r['Detail']['Seq'] ?? 0);
            return $r;
        });

        if ((int)($out['Status'] ?? 1) === 0) {
            $this->bustTournamentReportCache();
            if ($seq > 0) {
                $this->tnPublishSeq($b_tid, $seq);
            }
        }
        return $out;
    }

    /** Refusal for a status change that would rewrite a finished bracket's results. */
    public const TN_FINISHED_STATUS = 'This bracket is finished, so its results are locked. Reopen the bracket first (Reopen bracket in its menu), then change the status.';

    /**
     * applyParticipantStatus(...)
     * One bracket's status change, inside the caller's transaction (UpdateParticipantStatus,
     * UpdateRegistrationStatus). Rules:
     *  - same status (and same round-robin mode) again: nothing changes ('Unchanged' => true);
     *  - complete/finalized bracket: refused (TN_FINISHED_STATUS), nothing touched;
     *  - setup bracket: status only (Generate leaves non-active fighters out of the draw);
     *  - running elimination: withdrawn/disqualified forfeits what remains (walkovers, void
     *    pairs, byes); Active undoes only what this fighter forfeited, then settles again;
     *  - running Swiss: walkovers; round-robin: forfeit/annul resolution; ironman/points: status.
     * Returns Success(['ParticipantId','Status','Mode','Seq','Unchanged']) or an error.
     */
    private function applyParticipantStatus(int $bracket_id, int $tournament_id, int $participant_id, string $status, string $mode, array $request, int $actor_id, ?string $action_id): array
    {
        $pr = $this->q("SELECT status, withdraw_mode FROM " . DB_PREFIX . "participant WHERE participant_id = $participant_id AND bracket_id = $bracket_id");
        if (!$pr || !$pr->next()) {
            return InvalidParameter('Participant not found in this bracket.');
        }
        $cur     = ((string)$pr->status === '') ? 'active' : (string)$pr->status;
        $curMode = (string)$pr->withdraw_mode;
        $br = $this->q("SELECT status, method FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id");
        if (!$br || !$br->next()) {
            return InvalidParameter('Bracket not found');
        }
        $bstatus = (string)$br->status;
        $method  = (string)$br->method;
        if ($method !== 'round-robin') {
            $mode = '';
        }

        if ($cur === $status && ($status === 'active' || $method !== 'round-robin' || $mode === '' || $mode === $curMode)) {
            return Success(['ParticipantId' => $participant_id, 'Status' => $status, 'Mode' => $curMode, 'Seq' => 0, 'Unchanged' => true]);
        }
        if (in_array($bstatus, ['complete', 'finalized'], true)) {
            return InvalidParameter(self::TN_FINISHED_STATUS);
        }

        $isElim   = in_array($method, ['single', 'double'], true);
        $running  = !in_array($bstatus, ['setup', ''], true);
        $mode_sql = ($method === 'round-robin' && $mode !== '') ? "'" . $mode . "'" : 'NULL';
        $note     = '';
        // Standings change with any status change: a joint-winners decision is open again.
        if ($running && ($method === 'round-robin' || $method === 'swiss')) {
            $this->q("UPDATE " . DB_PREFIX . "bracket SET tiebreaker_declined = 0 WHERE bracket_id = $bracket_id");
        }

        if ($status === 'active') {
            // Left out of the draw (withdrawn or disqualified when it was generated)?
            $inDraw = true;
            if ($running && in_array($method, ['single', 'double', 'swiss', 'round-robin'], true)) {
                $dr = $this->q("SELECT COUNT(*) AS n FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND (participant_1_id = $participant_id OR participant_2_id = $participant_id)");
                $inDraw = ($dr && $dr->next() && (int)$dr->n > 0);
            }
            $this->q("UPDATE " . DB_PREFIX . "participant SET status = 'active', withdraw_mode = NULL, eliminated = 0 WHERE participant_id = $participant_id AND bracket_id = $bracket_id");
            if ($running && $method === 'round-robin') {
                if (!$inDraw) {
                    $note = $this->roundRobinAddLateFighter($bracket_id, $tournament_id, $participant_id);
                }
                $this->resolveRoundRobinWithdrawals($bracket_id, $tournament_id);
            } elseif ($running && ($isElim || $method === 'swiss')) {
                $revErr = $this->reverseEliminationWithdrawal($bracket_id, $tournament_id, $participant_id, $request);
                if ($revErr !== null) {
                    return InvalidParameter($revErr);
                }
                $wErr = $this->resolveEliminationWalkovers($bracket_id, $tournament_id);
                if ($wErr !== null) {
                    return InvalidParameter($wErr);
                }
                if ($method === 'swiss') {
                    $note = $this->swissRejoin($bracket_id, $tournament_id, $participant_id);
                } elseif (!$inDraw) {
                    $note = $this->participantName($participant_id) . ' was left out of the draw, so they have no matches in this bracket. An elimination draw cannot take a fighter late: to include them, Re-generate the draw (this erases its results).';
                }
            }
        } else {
            $this->q("UPDATE " . DB_PREFIX . "participant SET status = '" . $status . "', withdraw_mode = $mode_sql WHERE participant_id = $participant_id AND bracket_id = $bracket_id");
            if ($running && $method === 'round-robin') {
                // Recompute match voiding/forfeits so the bracket can complete in place.
                $this->resolveRoundRobinWithdrawals($bracket_id, $tournament_id);
            } elseif ($running && ($isElim || $method === 'swiss')) {
                // The withdrawn player forfeits what remains: walkovers for their opponents,
                // void pairs when both are out, byes cascading forward.
                $this->q("UPDATE " . DB_PREFIX . "participant SET eliminated = 1 WHERE participant_id = $participant_id AND bracket_id = $bracket_id");
                // Swiss: a later round nobody has fought yet is paired again without them, so
                // the order two withdrawals are entered in never changes the next round.
                if ($method === 'swiss') {
                    $note = $this->swissRepairWithout($bracket_id, $tournament_id, $participant_id);
                }
                $wErr = $this->resolveEliminationWalkovers($bracket_id, $tournament_id);
                if ($wErr !== null) {
                    return InvalidParameter($wErr);
                }
            }
            // Points / ironman: status only.
        }
        // A fought tiebreaker must still be about the tie it settled (refused otherwise, and
        // the caller's transaction rolls the whole change back); stale unfought ones go.
        if ($running && ($method === 'round-robin' || $method === 'swiss')) {
            $tbErr = $this->settleTiebreakersAfterStatusChange($bracket_id, $method);
            if ($tbErr !== null) {
                return InvalidParameter($tbErr);
            }
            if ($method === 'round-robin') {
                $this->rrSettleStatus($bracket_id);
            } else {
                $this->swissSettleStatus($bracket_id);
            }
        }

        // Ironman: the change is placed in the fight log. Out, a fighter leaves the ring they
        // hold and their current streak ends (best streak kept); back Active they join the
        // line and get no ring back (ironmanReplay).
        $imRing = ($running && $method === 'ironman') ? $this->ironmanStatusAnchor($bracket_id) : [];
        $seq = $this->tnEmitEvent($tournament_id, $bracket_id, 'participant_status', [
            'participant_id' => $participant_id,
            'status'         => $status,
            'mode'           => $mode,
            'note'           => $note,
        ] + $imRing, $actor_id, $action_id);
        if ($imRing) {
            $this->RecomputeIronmanStats($bracket_id);
        }
        return Success(['ParticipantId' => $participant_id, 'Status' => $status, 'Mode' => $mode, 'Seq' => $seq, 'Unchanged' => false, 'Note' => $note]);
    }

    /** Display name of a participant: alias, else the linked player's persona. */
    private function participantName(int $participant_id): string
    {
        $r = $this->q("SELECT COALESCE(NULLIF(p.alias, ''), (SELECT mnd.persona FROM " . DB_PREFIX . "participant_mundane pm
					JOIN " . DB_PREFIX . "mundane mnd ON mnd.mundane_id = pm.mundane_id
					WHERE pm.participant_id = p.participant_id ORDER BY pm.mundane_id LIMIT 1)) AS nm
				FROM " . DB_PREFIX . "participant p WHERE p.participant_id = $participant_id");
        $n = ($r && $r->next()) ? trim((string)$r->nm) : '';
        return $n !== '' ? $n : 'This fighter';
    }

    /**
     * A round-robin fighter set Active after the draw left them out gets their matches: in an
     * odd field they take the bye seat of every round (one match against each fighter); in an
     * even field one new round per opponent is added. An unfought pending tiebreaker is
     * dropped (the table changes). Runs in the caller's transaction. Returns the note.
     */
    private function roundRobinAddLateFighter(int $bracket_id, int $tournament_id, int $participant_id): string
    {
        $r = $this->q("SELECT match_id, round + 0 AS rnd, `order` AS ord, participant_1_id AS a, participant_2_id AS b, result, voided
				FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'winners'");
        $opp = [];
        $byeRows = [];
        $maxRound = 0;
        $maxOrder = 0;
        while ($r && $r->next()) {
            $a = (int)$r->a;
            $b = (int)$r->b;
            $maxRound = max($maxRound, (int)$r->rnd);
            $maxOrder = max($maxOrder, (int)$r->ord);
            foreach ([$a, $b] as $x) {
                if ($x > 0 && $x !== $participant_id) {
                    $opp[$x] = true;
                }
            }
            if ((($a > 0) xor ($b > 0)) && (string)$r->result === '' && (int)$r->voided === 0) {
                $byeRows[(int)$r->match_id] = $a > 0 ? $a : $b;
            }
        }
        $o = $this->q("SELECT MAX(`order`) AS mo FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id");
        if ($o && $o->next()) {
            $maxOrder = max($maxOrder, (int)$o->mo);
        }
        $opp = array_keys($opp);
        sort($opp);
        if (!$opp) {
            return '';
        }
        $byeFighters = array_values($byeRows);
        sort($byeFighters);
        if ($byeFighters === $opp) {
            foreach ($byeRows as $mid => $holder) {
                $this->q("UPDATE " . DB_PREFIX . "match SET participant_1_id = $holder, participant_2_id = $participant_id
						WHERE match_id = $mid AND (result IS NULL OR result = '')");
            }
            $how = 'take the bye seat in every round';
        } else {
            foreach ($opp as $k => $x) {
                $this->insert_match($bracket_id, $tournament_id, $maxRound + $k + 1, 1, $maxOrder + $k + 1, $x, $participant_id, 'winners');
            }
            $how = count($opp) === 1 ? 'get a new round ' . ($maxRound + 1) : 'get new rounds ' . ($maxRound + 1) . '-' . ($maxRound + count($opp));
        }
        $this->q("DELETE FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'tiebreaker' AND (result IS NULL OR result = '' OR auto_resolved = 1 OR voided = 1)");
        return $this->participantName($participant_id) . ' was left out of the draw and now joins it: they ' . $how . ', ' . count($opp) . ' match' . (count($opp) === 1 ? '' : 'es') . ' in all.';
    }

    /**
     * A reactivated Swiss fighter with nothing left to fight rejoins at the first round with
     * no fought result: unfought later pairings are redrawn with them in (once the round
     * before is finished). Returns a note saying where they rejoin, or why they cannot.
     * Runs in the caller's transaction, after the walkovers were undone.
     */
    private function swissRejoin(int $bracket_id, int $tournament_id, int $participant_id): string
    {
        $nm = $this->participantName($participant_id);
        $open = $this->q("SELECT MIN(round + 0) AS r FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND voided = 0
				AND (result IS NULL OR result = '') AND participant_1_id > 0 AND participant_2_id > 0
				AND (participant_1_id = $participant_id OR participant_2_id = $participant_id)");
        $openRound = ($open && $open->next()) ? (int)$open->r : 0;
        if ($openRound > 0) {
            return "$nm is back in round $openRound.";
        }
        // The round under way (it has results, so it is not redrawn whole below) without them:
        // its unfought part (open pairings, the bye, walkovers) is paired again with them in;
        // fought results stand. When every match of it is fought they sit it out.
        $cr = $this->q("SELECT MAX(round + 0) AS r FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'winners'
				AND voided = 0 AND (participant_1_id > 0 OR participant_2_id > 0)");
        $cur = ($cr && $cr->next()) ? (int)$cr->r : 0;
        if ($cur >= 2) {
            $q = $this->q("SELECT match_id, participant_1_id AS a, participant_2_id AS b, result, auto_resolved, voided
					FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'winners' AND round + 0 = $cur");
            $in = false;
            $foughtIds = [];
            $foughtPids = [];
            $rest = [];
            $restLive = 0; // unfought rows with a fighter in them: an open pairing, a bye, a walkover
            while ($q && $q->next()) {
                $a = (int)$q->a;
                $b = (int)$q->b;
                if ((int)$q->voided === 0 && ($a === $participant_id || $b === $participant_id)) {
                    $in = true;
                }
                if ((int)$q->voided === 0 && $a > 0 && $b > 0 && (string)$q->result !== '' && (int)$q->auto_resolved === 0) {
                    $foughtIds[] = (int)$q->match_id;
                    $foughtPids[] = $a;
                    $foughtPids[] = $b;
                } else {
                    $rest[] = (int)$q->match_id;
                    if ((int)$q->voided === 0 && ($a > 0 || $b > 0)) {
                        $restLive++;
                    }
                }
            }
            $earlier = $this->q("SELECT COUNT(*) AS n FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND voided = 0
					AND round + 0 < $cur AND (result IS NULL OR result = '') AND participant_1_id > 0 AND participant_2_id > 0");
            $earlierOpen = ($earlier && $earlier->next()) ? (int)$earlier->n : 0;
            if (!$in && $foughtIds && $earlierOpen === 0) {
                // Nothing of the round left to pair (only spare rows): they sit it out, with no
                // free bye in a round everyone else fought.
                if ($restLive === 0) {
                    $lr = $this->q("SELECT MAX(round + 0) AS r FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'winners'");
                    $lastR = ($lr && $lr->next()) ? (int)$lr->r : $cur;
                    return "$nm is active again, but every match of round $cur has already been fought, so $nm sits out round $cur (no points for it)"
                        . ($cur >= $lastR ? ' and, as it is the last round, has no more matches in this bracket.' : ' and is paired again from round ' . ($cur + 1) . '.');
                }
                if ($rest) {
                    $this->q("UPDATE " . DB_PREFIX . "match SET participant_1_id = 0, participant_2_id = 0, result = NULL, score = NULL,
							bouts = '', auto_resolved = 0, voided = 0 WHERE match_id IN (" . implode(',', $rest) . ")");
                }
                $this->populate_swiss_round($bracket_id, $tournament_id, $cur, $foughtPids);
                $this->swissAdvance($bracket_id, $tournament_id, $cur);
                $w = $this->q("SELECT participant_1_id AS a, participant_2_id AS b FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id
						AND bracket_side = 'winners' AND round + 0 = $cur AND voided = 0 AND (participant_1_id = $participant_id OR participant_2_id = $participant_id) LIMIT 1");
                if ($w && $w->next()) {
                    $opp = (int)$w->a === $participant_id ? (int)$w->b : (int)$w->a;
                    return "$nm is back in round $cur: " . ($opp > 0 ? 'the matches of that round not fought yet were paired again, and ' . $nm . ' meets ' . $this->participantName($opp) . '.' : $nm . ' has the bye (the matches not fought yet were paired again).')
                        . ' Results already recorded in round ' . $cur . ' stand.';
                }
                return "$nm is active again, but every match of round $cur has already been fought, so $nm sits out round $cur (no points for it) and is paired again from round " . ($cur + 1) . '.';
            }
        }
        $f = $this->q("SELECT MAX(round + 0) AS r FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'winners'
				AND voided = 0 AND result IS NOT NULL AND result != '' AND auto_resolved = 0 AND participant_1_id > 0 AND participant_2_id > 0");
        $lastFought = ($f && $f->next()) ? (int)$f->r : 0;
        $l = $this->q("SELECT MAX(round + 0) AS r FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'winners'");
        $lastRound = ($l && $l->next()) ? (int)$l->r : 0;
        if ($lastFought >= $lastRound) {
            return "$nm is active again, but every round already has results, so they have no more matches in this bracket.";
        }
        // Round 1 is the draw itself: never redrawn here (Re-generate does that).
        $from = max(1, $lastFought);
        $paired = $this->q("SELECT COUNT(*) AS n FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'winners'
				AND round + 0 = " . ($from + 1) . " AND voided = 0 AND (participant_1_id = $participant_id OR participant_2_id = $participant_id)");
        $already = ($paired && $paired->next() && (int)$paired->n > 0);
        if (!$already) {
            $cl = $this->swissClearLaterRounds($bracket_id, $from);
            if (is_string($cl)) {
                return "$nm is active again. $cl";
            }
            $this->swissAdvance($bracket_id, $tournament_id, $from);
        }
        $in = $this->q("SELECT MIN(round + 0) AS r FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'winners'
				AND round + 0 > $from AND voided = 0 AND (participant_1_id = $participant_id OR participant_2_id = $participant_id)");
        $at = ($in && $in->next()) ? (int)$in->r : 0;
        if ($at > 0) {
            return "$nm rejoins in round $at.";
        }
        return "$nm rejoins from round " . ($from + 1) . ', paired once round ' . $from . ' is finished.';
    }

    /**
     * A Swiss fighter just withdrawn or disqualified (status already saved) who sits in the
     * latest paired round, when nobody in that round has fought yet: the round is cleared and
     * paired again from the standings without them, exactly as if they had left before it was
     * paired. Round 1 is the draw itself and keeps its walkover. Returns a note, or '' when
     * nothing was re-paired. Runs in the caller's transaction, before the walkovers.
     */
    private function swissRepairWithout(int $bracket_id, int $tournament_id, int $participant_id): string
    {
        $l = $this->q("SELECT MAX(round + 0) AS r FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'winners'
				AND voided = 0 AND (participant_1_id > 0 OR participant_2_id > 0)");
        $cur = ($l && $l->next()) ? (int)$l->r : 0;
        if ($cur < 2) {
            return '';
        }
        $c = $this->q("SELECT
				SUM(CASE WHEN round + 0 = $cur AND (participant_1_id = $participant_id OR participant_2_id = $participant_id) THEN 1 ELSE 0 END) AS mine,
				SUM(CASE WHEN round + 0 = $cur AND result IS NOT NULL AND result != '' AND auto_resolved = 0
				          AND participant_1_id > 0 AND participant_2_id > 0 THEN 1 ELSE 0 END) AS fought,
				SUM(CASE WHEN round + 0 < $cur AND (result IS NULL OR result = '') AND participant_1_id > 0 AND participant_2_id > 0 THEN 1 ELSE 0 END) AS earlier
			FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'winners' AND voided = 0");
        if (!$c || !$c->next() || (int)$c->mine === 0 || (int)$c->fought > 0 || (int)$c->earlier > 0) {
            return '';
        }
        $cl = $this->swissClearLaterRounds($bracket_id, $cur - 1);
        if (is_string($cl)) {
            return '';
        }
        $this->swissAdvance($bracket_id, $tournament_id, $cur - 1);
        return 'Nobody in round ' . $cur . ' had fought yet, so it was paired again without ' . $this->participantName($participant_id) . '.';
    }

    /**
     * Swiss: complete once nothing is left to fight (no open two-fighter match and no round
     * still waiting for its pairings), else active again. Runs in the caller's transaction.
     */
    private function swissSettleStatus(int $bracket_id): void
    {
        $r = $this->q("SELECT
				SUM(CASE WHEN (result IS NULL OR result = '') AND participant_1_id > 0 AND participant_2_id > 0 THEN 1 ELSE 0 END) AS open,
				SUM(CASE WHEN bracket_side = 'winners' AND participant_1_id = 0 AND participant_2_id = 0 AND (result IS NULL OR result = '') THEN 1 ELSE 0 END) AS unpaired
			FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND voided = 0");
        if (!$r || !$r->next()) {
            return;
        }
        if ((int)$r->open === 0 && (int)$r->unpaired === 0) {
            $this->q("UPDATE " . DB_PREFIX . "bracket SET status = 'complete' WHERE bracket_id = $bracket_id AND status = 'active'");
        } elseif ((int)$r->open > 0) {
            $this->q("UPDATE " . DB_PREFIX . "bracket SET status = 'active' WHERE bracket_id = $bracket_id AND status = 'complete'");
        }
    }

    /**
     * After a status change in a running round robin / Swiss bracket (inside the caller's
     * transaction): every tiebreaker round must still be the tie it was drawn for. Replays the
     * tiebreaker rounds in order against the standings as they are now: a round holds while
     * its fighters are exactly one group of placed fighters level on every key (counting only
     * the earlier rounds that still hold): the tie for first, or a tie lower down broken for a
     * Pools to Brackets cut. A round that no longer matches a tied group is stale, and so is
     * every round after it.
     *  - A stale round with a fought result, or any fought tiebreaker while regular matches are
     *    open again (a late return, forfeits taken back): returns the refusal, so the caller's
     *    transaction rolls the status change back. Its points would decide a different tie.
     *  - Otherwise unfought stale rounds (and, with regular matches open, every unfought
     *    tiebreaker) are removed: the tie is put to the organizer again at the finish.
     * Returns null when the change can stand.
     */
    private function settleTiebreakersAfterStatusChange(int $bracket_id, string $method): ?string
    {
        $tr = $this->q("SELECT round + 0 AS rnd, participant_1_id AS a, participant_2_id AS b, result, auto_resolved, voided
				FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'tiebreaker' ORDER BY round + 0, `match`");
        $rounds = [];
        while ($tr && $tr->next()) {
            $rounds[(int)$tr->rnd][] = [(int)$tr->a, (int)$tr->b, (string)$tr->result, (int)$tr->auto_resolved, (int)$tr->voided];
        }
        if (!$rounds) {
            return null;
        }
        $fought = fn (array $m) => $m[2] !== '' && $m[3] === 0 && $m[4] === 0;
        $open = $this->q("SELECT COUNT(*) AS n FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'winners'
				AND (result IS NULL OR result = '') AND participant_1_id > 0 AND participant_2_id > 0 AND voided = 0");
        $mainOpen = ($open && $open->next() && (int)$open->n > 0);

        // The regular record, with no tiebreaker points; earlier valid rounds add theirs.
        $table = $this->recordTable($bracket_id);
        foreach ($table['rows'] as $pid => $row) {
            $table['rows'][$pid]['tb'] = 0;
        }
        $base = [];
        $pr = $this->q("SELECT participant_id, status, withdraw_mode, seed FROM " . DB_PREFIX . "participant WHERE bracket_id = $bracket_id");
        while ($pr && $pr->next()) {
            $base[] = ['ParticipantId' => (int)$pr->participant_id, 'Status' => (string)$pr->status,
                'WithdrawMode' => (string)$pr->withdraw_mode, 'Seed' => (int)$pr->seed];
        }
        $drawn = $this->drawnParticipants($bracket_id);

        $stale = false;
        $staleFought = [];
        $staleRounds = [];
        $anyFought = [];
        foreach ($rounds as $rnd => $ms) {
            $who = [];
            foreach ($ms as $m) {
                foreach ([$m[0], $m[1]] as $x) {
                    if ($x > 0) {
                        $who[$x] = $x;
                    }
                }
                if ($fought($m)) {
                    $anyFought[] = $m;
                }
            }
            sort($who);
            if (!$stale) {
                $rows = $base;
                $this->rankNonElim($rows, $method, $table);
                $stale = !in_array(array_values($who), $this->tiedGroups($rows, $drawn, $method), true);
            }
            if ($stale) {
                $staleRounds[] = $rnd;
                foreach ($ms as $m) {
                    if ($fought($m)) {
                        $staleFought[] = $m;
                    }
                }
                continue;
            }
            // Still the tie it was drawn for: its points count towards the next round's tie.
            foreach ($ms as $m) {
                [$a, $b, $res, , $void] = $m;
                $pts = self::matchPoints($res);
                if ($void || $pts === null || $a <= 0 || $b <= 0 || !isset($table['rows'][$a], $table['rows'][$b])) {
                    continue;
                }
                $table['rows'][$a]['tb'] += $pts[0];
                $table['rows'][$b]['tb'] += $pts[1];
            }
        }

        $blocking = $staleFought ?: ($mainOpen ? $anyFought : []);
        if ($blocking) {
            $pairs = [];
            foreach ($blocking as $m) {
                $pairs[] = $this->participantName($m[0]) . ' v ' . $this->participantName($m[1]);
            }
            $pairs = array_values(array_unique($pairs));
            $why = $staleFought
                ? 'it changes who is tied, so the tiebreaker already fought (' . implode(', ', $pairs) . ') would decide a different tie'
                : 'it reopens regular matches, so the places are not settled until they are fought, and the tiebreaker already fought (' . implode(', ', $pairs) . ') would no longer fit';
            return 'This status change cannot be made yet: ' . $why . '. Reset the tiebreaker results first (Run Tournament, Reset on each tiebreaker match, latest first), then change the status again. Any tie is offered again when the bracket is finished.';
        }
        if ($mainOpen) {
            $this->q("DELETE FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'tiebreaker'
					AND (result IS NULL OR result = '' OR auto_resolved = 1 OR voided = 1)");
        } elseif ($staleRounds) {
            $this->q("DELETE FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'tiebreaker'
					AND round + 0 IN (" . implode(',', array_map('intval', $staleRounds)) . ")");
        }
        return null;
    }

    /**
     * Match points of one result for [participant 1, participant 2]: a win 3, a tie 1, a loss
     * 0; null for an empty or unknown result. The one points rule of round robin and Swiss.
     */
    private static function matchPoints(string $res): ?array
    {
        if (in_array($res, self::P1_WIN_CODES, true)) {
            return [3, 0];
        }
        if (in_array($res, self::P2_WIN_CODES, true)) {
            return [0, 3];
        }
        return $res === 'tie' ? [1, 1] : null;
    }

    /** Participant ids that appear in any match of a bracket (were drawn), as a set. */
    private function drawnParticipants(int $bracket_id): array
    {
        $drawn = [];
        $dr = $this->q("SELECT participant_1_id AS a, participant_2_id AS b FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id");
        while ($dr && $dr->next()) {
            $drawn[(int)$dr->a] = true;
            $drawn[(int)$dr->b] = true;
        }
        return $drawn;
    }

    /**
     * Whether a standings row (Status, WithdrawMode, ParticipantId) gets no place: a
     * disqualified fighter, a round-robin annulled withdrawal, and in a drawn format anyone
     * in no match at all (left out of the draw); with no draw yet, anyone not active (ironman
     * excepted). $drawn: drawnParticipants() ([] for formats without a draw).
     */
    private static function isUnplacedRow(array $s, array $drawn, string $method): bool
    {
        $st = (string)($s['Status'] ?? '');
        return $st === 'disqualified'
            || ($st === 'withdrawn' && ($s['WithdrawMode'] ?? '') === 'annul')
            || ($drawn !== [] && !isset($drawn[(int)$s['ParticipantId']]))
            || ($drawn === [] && $method !== 'ironman' && $st !== '' && $st !== 'active');
    }

    /**
     * Groups (sorted participant ids, two or more) of placed fighters sharing a Rank in
     * $rows, which rankNonElim (or GetStandings) has ranked: the ties a tiebreaker can break.
     * $rank > 0: only the group at that rank. Placed is the GetStandings rule (isUnplacedRow).
     */
    private function tiedGroups(array $rows, array $drawn, string $method, int $rank = 0): array
    {
        $by = [];
        foreach ($rows as $s) {
            if (isset($s['Placed']) ? $s['Placed'] === false : self::isUnplacedRow($s, $drawn, $method)) {
                continue;
            }
            $by[(int)$s['Rank']][] = (int)$s['ParticipantId'];
        }
        $out = [];
        foreach ($by as $r => $ids) {
            if (count($ids) >= 2 && ($rank <= 0 || $r === $rank)) {
                sort($ids);
                $out[] = $ids;
            }
        }
        return $out;
    }

    /**
     * Recompute round-robin match resolution from the current withdrawn set.
     * Idempotent: derives every match's state from participant status/withdraw_mode,
     * so it is safe to call on each status change (multiple withdrawals, re-activation).
     *
     *  - annul-withdrawn participant: ALL their matches voided=1 (excluded everywhere).
     *  - forfeit-withdrawn participant: their UNPLAYED matches vs an ACTIVE opponent get
     *    the opponent-win result written (auto_resolved=1); already-played matches stay.
     *  - a match between two non-active participants is voided (no rightful winner).
     *  - re-activation: prior auto-written forfeits revert to unplayed; voids fall away
     *    because everything is recomputed from scratch each call.
     */
    private function resolveRoundRobinWithdrawals(int $bracket_id, int $tournament_id)
    {
        // 1) Reset derived state: clear all voids; revert ONLY auto-written results.
        $this->q("UPDATE " . DB_PREFIX . "match SET voided = 0 WHERE bracket_id = $bracket_id");
        $this->q("UPDATE " . DB_PREFIX . "match SET result = NULL, score = NULL, auto_resolved = 0 WHERE bracket_id = $bracket_id AND auto_resolved = 1");

        // 2) Current non-active participants by mode.
        $pr = $this->q("SELECT participant_id, status, withdraw_mode FROM " . DB_PREFIX . "participant WHERE bracket_id = $bracket_id AND status NOT IN ('active','')");
        $annul = [];
        $forfeit = [];
        if ($pr) {
            while ($pr->next()) {
                $pid = (int)$pr->participant_id;
                $wm  = (string)$pr->withdraw_mode;
                if ($wm === 'annul') {
                    $annul[] = $pid;
                } else {
                    $forfeit[] = $pid;
                } // default (incl. disqualified / no mode) = forfeit
            }
        }

        // 3) Annul: void every match touching an annulled participant (played + unplayed).
        if (!empty($annul)) {
            $list = implode(',', array_map('intval', $annul));
            $this->q("UPDATE " . DB_PREFIX . "match SET voided = 1
				WHERE bracket_id = $bracket_id AND (participant_1_id IN ($list) OR participant_2_id IN ($list))");
        }

        // 4) Void UNPLAYED matches between two non-active participants (no rightful winner).
        //    MUST run before the forfeit-win pass so those matches are excluded from it.
        $nonActive = array_merge($annul, $forfeit);
        if (!empty($nonActive)) {
            $na = implode(',', array_map('intval', $nonActive));
            $this->q("UPDATE " . DB_PREFIX . "match SET voided = 1
				WHERE bracket_id = $bracket_id AND (result IS NULL OR result = '')
				  AND participant_1_id IN ($na) AND participant_2_id IN ($na)");
        }

        // 5) Forfeit: write opponent-win on each forfeited participant's UNPLAYED,
        //    non-voided matches (opponent is now guaranteed active).
        foreach ($forfeit as $pid) {
            $ms = $this->q("SELECT match_id, participant_1_id, participant_2_id FROM " . DB_PREFIX . "match
				WHERE bracket_id = $bracket_id AND voided = 0 AND (result IS NULL OR result = '')
				  AND (participant_1_id = $pid OR participant_2_id = $pid)
				  AND participant_1_id > 0 AND participant_2_id > 0");
            $rows = [];
            if ($ms) {
                while ($ms->next()) {
                    $rows[] = [(int)$ms->match_id, (int)$ms->participant_1_id, (int)$ms->participant_2_id];
                }
            }
            foreach ($rows as $row) {
                [$mid, $p1, $p2] = $row;
                $res = ($p1 === $pid) ? '2-wins' : '1-wins'; // the OTHER side (opponent) wins
                $this->q("UPDATE " . DB_PREFIX . "match SET result = '$res', auto_resolved = 1
					WHERE match_id = $mid AND (result IS NULL OR result = '')");
            }
        }

        // 6) Completion / reopen based on remaining non-voided, unplayed real matches.
        $this->rrSettleStatus($bracket_id);
    }

    /** Round robin: complete when no two-fighter match is left to fight, else active again. */
    private function rrSettleStatus(int $bracket_id): void
    {
        $unresolved = $this->q("SELECT COUNT(*) AS cnt FROM " . DB_PREFIX . "match
			WHERE bracket_id = $bracket_id AND (result IS NULL OR result = '') AND participant_1_id > 0 AND participant_2_id > 0 AND voided = 0");
        if ($unresolved && $unresolved->next() && (int)$unresolved->cnt === 0) {
            $this->q("UPDATE " . DB_PREFIX . "bracket SET status = 'complete' WHERE bracket_id = $bracket_id AND status NOT IN ('finalized','setup')");
        } else {
            // Re-activation may have re-opened matches -> bring a completed bracket back to active.
            $this->q("UPDATE " . DB_PREFIX . "bracket SET status = 'active' WHERE bracket_id = $bracket_id AND status = 'complete'");
        }
    }

    /**
     * UpdateAlias($request)
     * Renames a participant's alias. Because each bracket keeps its own copy of a
     * participant row, the rename propagates to every row sharing this person's
     * tournament-wide participant_number, so the alias stays consistent across all
     * brackets. Falls back to the single row when no stable number is assigned.
     * Request: Token, TournamentId, BracketId, ParticipantId, Alias
     */
    public function UpdateAlias($request)
    {
        if (!$this->check_auth($request)) {
            return NoAuthorization();
        }

        $tournament_id  = (int)($request['TournamentId'] ?? 0);
        $bracket_id     = (int)($request['BracketId'] ?? 0);
        $participant_id = (int)($request['ParticipantId'] ?? 0);
        if (!valid_id($tournament_id)) {
            return InvalidParameter('TournamentId required');
        }
        if (!valid_id($bracket_id)) {
            return InvalidParameter('BracketId required');
        }
        if (!valid_id($participant_id)) {
            return InvalidParameter('ParticipantId required');
        }

        $alias = trim($request['Alias'] ?? '');
        if ($alias === '') {
            return InvalidParameter('Alias cannot be empty.');
        }
        if (mb_strlen($alias) > 100) {
            $alias = mb_substr($alias, 0, 100);
        }

        // Confirm the participant belongs to this bracket/tournament and grab its
        // tournament-wide participant_number (stable per person across brackets).
        $row = $this->q(
            "SELECT participant_number FROM " . DB_PREFIX . "participant
			 WHERE participant_id = :pid AND bracket_id = :bid AND tournament_id = :tid LIMIT 1",
            [':pid' => $participant_id, ':bid' => $bracket_id, ':tid' => $tournament_id]
        );
        if (!$row || !$row->next()) {
            return InvalidParameter('Participant not found in this bracket.');
        }
        $pnum = (int)$row->participant_number;

        // Rename every row sharing this participant_number in the tournament so the
        // alias stays consistent across brackets. Fall back to the single row when no
        // stable number is assigned (legacy/edge rows with participant_number = 0).
        $actor_id  = (int)Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? '');
        $action_id = $this->requestActionId($request);

        $seq = 0;
        $txOut = $this->tnTransaction($tournament_id, function () use ($pnum, $alias, $tournament_id, $participant_id, $bracket_id, $actor_id, $action_id, &$seq) {
            // Two entrants must stay distinguishable: a name another entrant already uses is
            // refused when either of the two has no linked player (two different linked
            // players may share a name, as at registration).
            if ($pnum > 0) {
                $own = $this->q("SELECT pm.mundane_id FROM " . DB_PREFIX . "participant_mundane pm
					JOIN " . DB_PREFIX . "participant p ON p.participant_id = pm.participant_id
					WHERE p.tournament_id = $tournament_id AND p.participant_number = $pnum LIMIT 1");
                $linked = ($own && $own->next());
                $other = $this->q(
                    "SELECT p.participant_number, MAX(pm.mundane_id) AS mid FROM " . DB_PREFIX . "participant p
					 LEFT JOIN " . DB_PREFIX . "participant_mundane pm ON pm.participant_id = p.participant_id
					 WHERE p.tournament_id = :tid AND p.participant_number > 0 AND p.participant_number <> :pnum
					   AND LOWER(TRIM(p.alias)) = LOWER(:a)
					 GROUP BY p.participant_number ORDER BY p.participant_number",
                    [':tid' => $tournament_id, ':pnum' => $pnum, ':a' => $alias]
                );
                while ($other && $other->next()) {
                    if (!$linked || (int)$other->mid <= 0) {
                        return InvalidParameter($alias . ' is already the name of #' . (int)$other->participant_number
                            . '. Give this fighter a different name.');
                    }
                }
            }
            if ($pnum > 0) {
                $this->q(
                    "UPDATE " . DB_PREFIX . "participant SET alias = :alias
					 WHERE tournament_id = :tid AND participant_number = :pnum",
                    [':alias' => $alias, ':tid' => $tournament_id, ':pnum' => $pnum]
                );
            } else {
                $this->q(
                    "UPDATE " . DB_PREFIX . "participant SET alias = :alias WHERE participant_id = :pid",
                    [':alias' => $alias, ':pid' => $participant_id]
                );
            }
            $seq = $this->tnEmitEvent($tournament_id, $bracket_id, 'alias_updated', [
                'participant_id' => $participant_id,
                'alias'          => $alias,
            ], $actor_id, $action_id);
            return Success(true);
        });
        if ((int)($txOut['Status'] ?? 1) !== 0) {
            return $txOut;
        }

        $this->bustTournamentReportCache();
        $this->tnPublishSeq($tournament_id, $seq);
        return Success(['ParticipantId' => $participant_id, 'Alias' => $alias]);
    }

    /**
     * SearchParks($query)
     * Park autocomplete: name LIKE match, joined to kingdom. Read-only.
     */
    public function SearchParks($query)
    {
        $q = trim((string)$query);
        if (strlen($q) < 2) {
            return Success([]);
        }

        $rows = $this->q(
            "SELECT p.park_id, p.name AS park_name, k.kingdom_id, k.name AS kingdom_name "
            . "FROM " . DB_PREFIX . "park p "
            . "LEFT JOIN " . DB_PREFIX . "kingdom k ON k.kingdom_id = p.kingdom_id "
            . "WHERE p.name LIKE :q "
            . "ORDER BY p.name LIMIT 12",
            [':q' => '%' . $q . '%']
        );
        $results = [];
        if ($rows) {
            while ($rows->next()) {
                $results[] = [
                    'ParkId'      => (int)$rows->park_id,
                    'ParkName'    => $rows->park_name,
                    'KingdomId'   => (int)$rows->kingdom_id,
                    'KingdomName' => $rows->kingdom_name,
                ];
            }
        }
        return Success($results);
    }

    /**
     * SearchEvents($query, $kingdom_id = 0, $recent_days = 0, $token = '')
     * Event autocomplete: event name LIKE match, joined to calendar detail,
     * kingdom and park for the display abbreviation. Read-only. A kingdom_id > 0
     * limits results to that kingdom's events (directly or via one of its parks).
     * recent_days > 0 (1-365) keeps only occurrences that start no more than that many
     * days ago or later, nearest to today first: the window for creating a new
     * tournament. 0 keeps every occurrence, newest first (linking an old record).
     * Unpublished (draft) events are listed only for a $token holder who can edit them.
     */
    public function SearchEvents($query, $kingdom_id = 0, $recent_days = 0, $token = '')
    {
        $q = trim((string)$query);
        if (strlen($q) < 2) {
            return Success([]);
        }
        $kingdom_id  = (int)$kingdom_id;
        $recent_days = max(0, min(365, (int)$recent_days));
        $params      = [':q' => '%' . $q . '%'];
        $scopeSql    = '';
        $orderSql    = 'ORDER BY cd.event_start DESC ';
        if ($recent_days > 0) {
            $scopeSql .= 'AND cd.event_start >= (NOW() - INTERVAL ' . $recent_days . ' DAY) ';
            $orderSql  = 'ORDER BY ABS(TIMESTAMPDIFF(MINUTE, NOW(), cd.event_start)) ASC ';
        }
        if ($kingdom_id > 0) {
            // Scope to the kingdom: kingdom-level events or events hosted by one of its parks.
            $scopeSql       .= "AND (e.kingdom_id = :kid OR p.kingdom_id = :kid2) ";
            $params[':kid']  = $kingdom_id;
            $params[':kid2'] = $kingdom_id;
        }

        // Drafts are left out in the query, so they never use up the limit: a player's own
        // editable ones are looked up first (few events are drafts at any time).
        $drafts    = [];
        $viewer_id = (string)$token !== '' ? (int)Ork3::$Lib->authorization->IsAuthorized($token) : 0;
        if (valid_id($viewer_id)) {
            $dr = $this->q(
                "SELECT event_id FROM " . DB_PREFIX . "event WHERE status <> 'published' AND name LIKE :q",
                [':q' => '%' . $q . '%']
            );
            while ($dr && $dr->next()) {
                $drafts[] = (int)$dr->event_id;
            }
            $drafts = array_filter($drafts, fn ($id) => Ork3::$Lib->authorization->HasAuthority($viewer_id, AUTH_EVENT, $id, AUTH_EDIT));
        }
        $scopeSql .= "AND (e.status IS NULL OR e.status = 'published'" . ($drafts ? ' OR e.event_id IN (' . implode(',', $drafts) . ')' : '') . ') ';

        $rows = $this->q(
            "SELECT cd.event_calendardetail_id, e.name AS event_name, "
            . "k.abbreviation AS kingdom_abbr, p.abbreviation AS park_abbr, "
            . "cd.event_start "
            . "FROM " . DB_PREFIX . "event_calendardetail cd "
            . "JOIN " . DB_PREFIX . "event e ON e.event_id = cd.event_id "
            . "LEFT JOIN " . DB_PREFIX . "kingdom k ON k.kingdom_id = e.kingdom_id "
            . "LEFT JOIN " . DB_PREFIX . "park p ON p.park_id = e.park_id "
            . "WHERE e.name LIKE :q "
            . $scopeSql
            . $orderSql . "LIMIT 12",
            $params
        );
        $results = [];
        if ($rows) {
            while ($rows->next()) {
                $abbr = '';
                if ($rows->kingdom_abbr) {
                    $abbr = $rows->kingdom_abbr;
                }
                if ($rows->park_abbr) {
                    $abbr .= ($abbr ? ':' : '') . $rows->park_abbr;
                }
                $dateStr = '';
                if ($rows->event_start && substr($rows->event_start, 0, 10) !== '0000-00-00') {
                    $dateStr = date('M j, Y', strtotime($rows->event_start));
                }
                $label = $rows->event_name;
                if ($abbr) {
                    $label .= ' ' . $abbr;
                }
                if ($dateStr) {
                    $label .= ' - ' . $dateStr;
                }
                $results[] = [
                    'EcdId'     => (int)$rows->event_calendardetail_id,
                    'Label'     => $label,
                    'EventName' => $rows->event_name,
                ];
            }
        }
        return Success($results);
    }

    /**
     * GetTournamentEventLabel($tournament_id)
     * Returns a formatted "Event KABBR:PABBR - Mon D, YYYY" label for the
     * tournament's linked event calendar detail (or '' if none).
     */
    public function GetTournamentEventLabel($tournament_id)
    {
        $tournament_id = (int)$tournament_id;
        if (!valid_id($tournament_id)) {
            return Success('');
        }

        $tr = $this->q(
            "SELECT event_calendardetail_id, name FROM " . DB_PREFIX . "tournament WHERE tournament_id = :tid",
            [':tid' => $tournament_id]
        );
        if (!$tr || !$tr->next()) {
            return Success('');
        }
        $ecd  = (int)$tr->event_calendardetail_id;
        $name = $tr->name ?? '';
        if (!valid_id($ecd)) {
            return Success('');
        }

        $r = $this->q(
            "SELECT k.abbreviation AS kabbr, p.abbreviation AS pabbr, d.event_start, e.name AS event_name "
            . "FROM " . DB_PREFIX . "event_calendardetail d "
            . "LEFT JOIN " . DB_PREFIX . "event e ON e.event_id = d.event_id "
            . "LEFT JOIN " . DB_PREFIX . "kingdom k ON k.kingdom_id = e.kingdom_id "
            . "LEFT JOIN " . DB_PREFIX . "park p ON p.park_id = e.park_id "
            . "WHERE d.event_calendardetail_id = :ecd",
            [':ecd' => $ecd]
        );
        if (!$r || !$r->next()) {
            return Success($name);
        }

        $abbr = '';
        if ($r->kabbr) {
            $abbr = $r->kabbr;
        }
        if ($r->pabbr) {
            $abbr .= ($abbr ? ':' : '') . $r->pabbr;
        }
        $ds = ($r->event_start && substr($r->event_start, 0, 10) !== '0000-00-00')
            ? date('M j, Y', strtotime($r->event_start)) : '';
        $lbl = $r->event_name ?? $name;
        if ($abbr) {
            $lbl .= ' ' . $abbr;
        }
        if ($ds) {
            $lbl .= ' - ' . $ds;
        }
        return Success($lbl);
    }

    /**
     * GetStandingsPoints($tournament_id)
     * Returns the persisted standings-points array (8-long) or the default
     * [5,4,3,2,1,0,0,0] when none is set / invalid. Bypasses report cache.
     */
    public function GetStandingsPoints($tournament_id)
    {
        $tournament_id = (int)$tournament_id;
        $default = [5, 4, 3, 2, 1, 0, 0, 0];
        if (!valid_id($tournament_id)) {
            return Success($default);
        }

        $r = $this->q(
            "SELECT standings_points FROM " . DB_PREFIX . "tournament WHERE tournament_id = :tid",
            [':tid' => $tournament_id]
        );
        if ($r && $r->next() && !empty($r->standings_points)) {
            $parsed = json_decode($r->standings_points, true);
            if (is_array($parsed) && count($parsed) === 8) {
                return Success($parsed);
            }
        }
        return Success($default);
    }

    /**
     * GetTournamentStandings($request)
     * Standings for every bracket that has them, with what the Standings tab needs.
     * Request: TournamentId (required); WithCounts (optional) adds the distinct-people
     * counts; Brackets, Matches, Participants and Registrants (optional: tournament-wide
     * GetBrackets/GetMatches/GetParticipants/GetRegistrants rows already loaded).
     * Detail: Standings {BracketId => GetStandings rows}, Points (standings-points table),
     * Brackets (meta), Leaderboard (see GetLeaderboard; null if unavailable) and, with
     * WithCounts, ParticipantCount (registered people) and BracketAssignedCount
     * (distinct bracket entrants; a team counts as one).
     */
    public function GetTournamentStandings($request)
    {
        $tournament_id = (int)($request['TournamentId'] ?? 0);
        $brackets      = $request['Brackets'] ?? null;
        if (!is_array($brackets)) {
            $br = $this->GetBrackets(['TournamentId' => $tournament_id]);
            if ($br['Status'] != 0) {
                return $br;
            }
            $brackets = $br['Detail'];
        } elseif (!valid_id($tournament_id)) {
            return InvalidParameter('TournamentId required');
        }
        $standings = $this->standingsByBracket($tournament_id, $brackets, $request['Matches'] ?? null);
        $lb        = $this->GetLeaderboard([
            'TournamentId' => $tournament_id,
            'Brackets'     => $brackets,
            'Standings'    => $standings,
        ]);
        $detail = [
            'Standings'   => $standings,
            'Points'      => $this->GetStandingsPoints($tournament_id)['Detail'],
            'Brackets'    => array_map(fn ($b) => [
                'BracketId' => (int)$b['BracketId'],
                'Style'     => $b['Style'] ?? '',
                'Method'    => $b['Method'] ?? '',
                'StyleNote' => $b['StyleNote'] ?? '',
                'Status'    => $b['Status'] ?? '',
            ], array_values($brackets)),
            'Leaderboard' => ($lb['Status'] == 0) ? $lb['Detail'] : null,
        ];

        if (!empty($request['WithCounts'])) {
            $participants = $request['Participants']
                ?? ($this->GetParticipants(['TournamentId' => $tournament_id])['Detail'] ?? []);
            $registrants = $request['Registrants']
                ?? ($this->GetRegistrants(['TournamentId' => $tournament_id])['Detail'] ?? []);
            // One person per player id, falling back to the alias for name-only entries.
            $personKey = fn (array $p) => ((int)($p['MundaneId'] ?? 0) > 0)
                ? 'mid:' . (int)$p['MundaneId']
                : 'alias:' . strtolower(trim($p['Alias'] ?? ''));
            $teamBracket = [];
            foreach ($brackets as $b) {
                $teamBracket[(int)$b['BracketId']] = (($b['Participants'] ?? 'individual') === 'team');
            }
            $assigned = [];
            foreach ($participants as $p) {
                $isTeam = $teamBracket[(int)$p['BracketId']] ?? null;
                if ($isTeam !== null) {
                    $assigned[$isTeam ? 'pid:' . (int)$p['ParticipantId'] : $personKey($p)] = true;
                }
            }
            $detail['ParticipantCount']     = count(array_unique(array_map($personKey, $registrants)));
            $detail['BracketAssignedCount'] = count($assigned);
        }

        return Success($detail);
    }

    /**
     * [BracketId => GetStandings rows] for the brackets that have standings: those with
     * matches, plus points brackets once underway (their scores live in point_score, so
     * they never have matches). $matches: tournament-wide GetMatches rows, or null to load.
     */
    private function standingsByBracket(int $tournament_id, array $brackets, ?array $matches = null): array
    {
        $matches ??= $this->GetMatches(['TournamentId' => $tournament_id])['Detail'] ?? [];
        $hasMatches = [];
        foreach ($matches as $m) {
            $hasMatches[(int)$m['BracketId']] = true;
        }
        $standings = [];
        foreach ($brackets as $b) {
            $bid          = (int)$b['BracketId'];
            $isLivePoints = ($b['Method'] ?? '') === 'points'
                && in_array($b['Status'] ?? '', ['active', 'complete', 'finalized'], true);
            if (!$isLivePoints && empty($hasMatches[$bid])) {
                continue;
            }
            $sr = $this->GetStandings(['BracketId' => $bid]);
            if ($sr['Status'] == 0) {
                $standings[$bid] = $sr['Detail'] ?? [];
            }
        }
        return $standings;
    }

    /**
     * GetLeaderboard($request)
     * Tournament-wide leaderboard from the standings-points table. Only complete or
     * finalized brackets earn points; unplaced rows earn none; individuals and teams
     * rank separately; tied points share a competition rank.
     * Request: TournamentId (required); Brackets and Standings (optional: GetBrackets
     * rows and [BracketId => GetStandings rows] the caller has already loaded).
     * Detail: Individuals, Teams, and Provisional {Entries, LiveBrackets, HasResults} — the
     * individual ranking if the running non-elimination brackets ended now. HasResults is
     * false until one of those brackets has a recorded result (everyone is still level).
     */
    public function GetLeaderboard($request)
    {
        $tournament_id = (int)($request['TournamentId'] ?? 0);
        if (!valid_id($tournament_id)) {
            return InvalidParameter('TournamentId required');
        }
        $brackets = $request['Brackets'] ?? null;
        if (!is_array($brackets)) {
            $br = $this->GetBrackets(['TournamentId' => $tournament_id]);
            if ($br['Status'] != 0) {
                return $br;
            }
            $brackets = $br['Detail'];
        }
        $byId = [];
        foreach ($brackets as $b) {
            $byId[(int)$b['BracketId']] = $b;
        }
        $standings = $request['Standings'] ?? null;
        if (!is_array($standings)) {
            $standings = $this->standingsByBracket($tournament_id, $byId);
        }
        ksort($standings);

        $settled = [];
        $live    = [];
        foreach ($standings as $bid => $rows) {
            $b = $byId[(int)$bid] ?? [];
            if (in_array($b['Status'] ?? '', ['complete', 'finalized'], true)) {
                $settled[] = $bid;
            } elseif (!empty($rows)
                && !in_array($b['Method'] ?? '', ['single', 'double'], true)
                && ($b['Participants'] ?? '') !== 'team') {
                // Elimination brackets have no places until their final is decided.
                $live[] = $bid;
            }
        }

        $hasResults = false;
        foreach ($live as $bid) {
            foreach ($standings[$bid] as $row) {
                // Points rows are Placed once scored; other formats once a match was fought.
                $hasResults = $hasResults || ((($byId[(int)$bid]['Method'] ?? '') === 'points')
                    ? !empty($row['Placed'])
                    : ((int)($row['Wins'] ?? 0) + (int)($row['Losses'] ?? 0) + (int)($row['Ties'] ?? 0)) > 0);
            }
        }

        $points = $this->GetStandingsPoints($tournament_id)['Detail'];
        $rank = fn (array $bids, bool $teams) => $this->rankLeaderboard($bids, $standings, $byId, $points, $teams);

        return Success([
            'Individuals' => $rank($settled, false),
            'Teams'       => $rank($settled, true),
            'Provisional' => [
                'Entries'      => $live ? $rank(array_merge($settled, $live), false) : [],
                'LiveBrackets' => count($live),
                'HasResults'   => $hasResults,
            ],
        ]);
    }

    /** Sums place points over $bids into one ranked row per real identity. */
    private function rankLeaderboard(array $bids, array $standings, array $brackets, array $points, bool $teams): array
    {
        sort($bids);
        $entries = [];
        foreach ($bids as $bid) {
            if ((($brackets[(int)$bid]['Participants'] ?? '') === 'team') !== $teams) {
                continue;
            }
            foreach ((array)$standings[$bid] as $row) {
                if (!empty($row['IsTeam']) !== $teams) {
                    continue;
                }
                // Unplaced rows (disqualified, annulled, never scored) earn no place points.
                $place = (int)($row['Rank'] ?? 0);
                $placed = ($row['Placed'] ?? true) !== false && $place > 0;
                $pts = $placed ? (float)($points[$place - 1] ?? 0) : 0.0;
                $mid = $teams ? 0 : (int)($row['MundaneId'] ?? 0);
                // One row per identity: a player by player id; a team by its roster (two
                // teams sharing a name stay apart); a name-only entrant by player number.
                if ($mid > 0) {
                    $key = 'mid:' . $mid;
                } elseif ($teams) {
                    $roster = array_filter(array_map(fn ($m) => (int)($m['MundaneId'] ?? 0), $row['Members'] ?? []));
                    sort($roster);
                    $key = $roster ? 'roster:' . implode(',', $roster) : 'team:' . $bid . ':' . ($row['ParticipantId'] ?? 0);
                } else {
                    $pnum = (int)($row['ParticipantNumber'] ?? 0);
                    $key = $pnum ? 'pnum:' . $pnum : 'alias:' . mb_strtolower(trim((string)($row['Alias'] ?? '')));
                }
                if (!isset($entries[$key])) {
                    $entries[$key] = [
                        'Alias'        => (string)($row['Alias'] ?? ''),
                        'MundaneId'    => $mid,
                        'Persona'      => (string)($row['Persona'] ?? ''),
                        'ParkName'     => (string)($row['ParkName'] ?? ''),
                        'Points'       => 0.0,
                        'BracketCount' => 0,
                        'Members'      => $teams ? ($row['Members'] ?? []) : [],
                    ];
                }
                $entries[$key]['Points'] += $pts;
                $entries[$key]['BracketCount']++;
            }
        }
        $list = array_values($entries);
        usort($list, fn ($a, $b) => ($b['Points'] <=> $a['Points']) ?: strcasecmp($a['Alias'], $b['Alias']));
        $rank = 1;
        foreach ($list as $i => &$e) {
            if ($i > 0 && $list[$i - 1]['Points'] !== $e['Points']) {
                $rank = $i + 1;
            }
            $e['Rank'] = $rank;
        }
        unset($e);
        return $list;
    }

    /**
     * List reeves for a tournament. Requires manage-level auth (check_auth).
     * Returns rows: { MundaneId, Persona, Role }.
     */
    public function GetReeves($request)
    {
        if (!$this->check_auth($request)) {
            return NoAuthorization();
        }

        $tournament_id = (int)($request['TournamentId'] ?? 0);
        if (!valid_id($tournament_id)) {
            return InvalidParameter('TournamentId required');
        }

        $sql = "SELECT r.mundane_id, r.role, m.persona
				FROM " . DB_PREFIX . "tournament_reeve r
				LEFT JOIN " . DB_PREFIX . "mundane m ON m.mundane_id = r.mundane_id
				WHERE r.tournament_id = $tournament_id
				ORDER BY r.role ASC, m.persona ASC";
        $r = $this->q($sql);
        $reeves = [];
        if ($r !== false && $r->size() > 0) {
            while ($r->next()) {
                $reeves[] = [
                    'MundaneId' => (int)$r->mundane_id,
                    'Persona'   => $r->persona,
                    'Role'      => $r->role,
                ];
            }
        }
        return Success($reeves);
    }

    /**
     * Add or update a reeve for a tournament. Organizer-level only (check_auth).
     * Upserts on (tournament_id, mundane_id) — re-adding a person updates their role.
     * Params: TournamentId, MundaneId, Role ('organizer' | 'bracket_runner').
     */
    public function AddReeve($request)
    {
        if (!$this->check_auth($request)) {
            return NoAuthorization();
        }

        $tournament_id = (int)($request['TournamentId'] ?? 0);
        $mundane_id    = (int)($request['MundaneId'] ?? 0);
        $role          = trim($request['Role'] ?? '');

        if (!valid_id($tournament_id)) {
            return InvalidParameter('TournamentId required');
        }
        if (!valid_id($mundane_id)) {
            return InvalidParameter('MundaneId required');
        }
        if (!in_array($role, ['organizer', 'bracket_runner'], true)) {
            return InvalidParameter('Invalid role');
        }
        // Legend status: no new appointments (RemoveReeve stays open).
        if (Legend::isLegend($mundane_id)) {
            return NoAuthorization(Legend::REFUSED);
        }

        // Verify the mundane exists.
        $mr = $this->q("SELECT mundane_id FROM " . DB_PREFIX . "mundane WHERE mundane_id = $mundane_id LIMIT 1");
        if (!$mr || $mr->size() === 0) {
            return InvalidParameter('Player not found');
        }

        $actor_id = (int)Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? '');
        $seq = 0;
        $txOut = $this->tnTransaction($tournament_id, function () use ($tournament_id, $mundane_id, $role, $actor_id, &$seq) {
            $this->q(
                "INSERT INTO " . DB_PREFIX . "tournament_reeve (tournament_id, mundane_id, role)
					VALUES (:tid, :mid, :role)
					ON DUPLICATE KEY UPDATE role = :role2",
                [':tid' => $tournament_id, ':mid' => $mundane_id, ':role' => $role, ':role2' => $role]
            );
            // Audit / live-collab change-log entry so peers see the reeve roster change.
            $seq = $this->tnEmitEvent($tournament_id, 0, 'reeve_added', [
                'mundane_id' => $mundane_id,
                'role'       => $role,
            ], $actor_id);
            return Success(true);
        });
        if ((int)($txOut['Status'] ?? 1) !== 0) {
            return $txOut;
        }
        $this->tnPublishSeq($tournament_id, $seq);
        return Success(['MundaneId' => $mundane_id, 'Role' => $role]);
    }

    /**
     * Remove a reeve from a tournament. Organizer-level only (check_auth).
     * Params: TournamentId, MundaneId.
     */
    public function RemoveReeve($request)
    {
        if (!$this->check_auth($request)) {
            return NoAuthorization();
        }

        $tournament_id = (int)($request['TournamentId'] ?? 0);
        $mundane_id    = (int)($request['MundaneId'] ?? 0);
        if (!valid_id($tournament_id)) {
            return InvalidParameter('TournamentId required');
        }
        if (!valid_id($mundane_id)) {
            return InvalidParameter('MundaneId required');
        }

        $actor_id = (int)Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? '');
        $seq = 0;
        $txOut = $this->tnTransaction($tournament_id, function () use ($tournament_id, $mundane_id, $actor_id, &$seq) {
            $this->q(
                "DELETE FROM " . DB_PREFIX . "tournament_reeve WHERE tournament_id = :tid AND mundane_id = :mid",
                [':tid' => $tournament_id, ':mid' => $mundane_id]
            );
            // Audit / live-collab change-log entry so peers see the reeve roster change.
            $seq = $this->tnEmitEvent($tournament_id, 0, 'reeve_removed', [
                'mundane_id' => $mundane_id,
            ], $actor_id);
            return Success(true);
        });
        if ((int)($txOut['Status'] ?? 1) !== 0) {
            return $txOut;
        }
        $this->tnPublishSeq($tournament_id, $seq);
        return Success(['MundaneId' => $mundane_id]);
    }

    /**
     * Returns the caller's own reeve role for a tournament (token-resolved).
     * No manage gate — a user may always see their own role. Returns
     * Success(['Role' => 'organizer'|'bracket_runner'|null]).
     */
    public function GetReeveRole($request)
    {
        $mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? '');
        $tournament_id = (int)($request['TournamentId'] ?? 0);
        if (!valid_id($mundane_id) || !valid_id($tournament_id)) {
            return Success(['Role' => null]);
        }
        return Success(['Role' => $this->get_reeve_role($mundane_id, $tournament_id)]);
    }

    /**
     * Append a change-log event and advance the tournament's seq cursor.
     * MUST be called inside a transaction owned by the caller — the cursor bump
     * and the event insert commit atomically with the mutation they describe.
     * Returns the new seq (int). Caller should refresh the Memcache mirror AFTER
     * its COMMIT via tnPublishSeq().
     *
     * $payload is an associative array (json-encoded here). $action_id is the
     * client-supplied UUID for echo-dedup/idempotency, or null.
     */
    private function tnEmitEvent($tournament_id, $bracket_id, $type, array $payload, $actor_id = 0, $action_id = null)
    {
        $this->q(
            "INSERT INTO " . DB_PREFIX . "tournament_seq (tournament_id, last_seq)
			 VALUES (:tid, 1)
			 ON DUPLICATE KEY UPDATE last_seq = last_seq + 1",
            [':tid' => $tournament_id]
        );
        $sr  = $this->q("SELECT last_seq FROM " . DB_PREFIX . "tournament_seq WHERE tournament_id = :tid", [':tid' => $tournament_id]);
        $seq = ($sr && $sr->next()) ? (int)$sr->last_seq : 0;

        $actor_name = $actor_id > 0 ? $this->tnActorName($actor_id) : '';

        // INSERT IGNORE: a retried request reuses its action_id; the (tournament_id,
        // action_id) unique key makes the duplicate a silent no-op. The cursor has
        // already advanced, so peers simply fetch and find nothing new for this seq.
        $this->q(
            "INSERT IGNORE INTO " . DB_PREFIX . "tournament_event
			   (tournament_id, bracket_id, seq, type, payload, actor_id, actor_name, action_id, created)
			 VALUES (:tid, :bid, :seq, :type, :payload, :aid, :aname, :actionid, NOW())",
            [
                ':tid'      => $tournament_id,
                ':bid'      => $bracket_id > 0 ? $bracket_id : null,
                ':seq'      => $seq,
                ':type'     => $type,
                ':payload'  => json_encode($payload) ?: '{}',
                ':aid'      => $actor_id > 0 ? $actor_id : null,
                ':aname'    => $actor_name,
                ':actionid' => $action_id,
            ]
        );
        return $seq;
    }

    // =========================================================================
    // Checked, serialized, retried transactions for every recording flow
    // =========================================================================

    /** Depth of the checked transaction opened by tnTransaction (0 = none). */
    private int $tnTxDepth = 0;

    /** What the reeve sees when a save could not be committed after the retries. */
    public const TN_NOT_SAVED = 'Not saved, try again.';

    /**
     * Runs one statement. Inside a tnTransaction a failed statement throws
     * TournamentTxFailure (PDO runs in warning mode and Yapo would otherwise hand back a
     * normal-looking result set), so the flow stops at the first failure instead of carrying
     * on in autocommit after the server rolled the transaction back. Outside one it behaves
     * exactly like $this->db->query().
     */
    private function q($sql, $params = null)
    {
        $r = is_array($params) ? $this->db->query($sql, $params) : $this->db->query($sql);
        if ($this->tnTxDepth > 0) {
            $err   = (is_object($r) && isset($r->__ERROR[0])) ? $r->__ERROR[0] : null;
            $state = $err[1] ?? '00000';
            if (!in_array($state, ['00000', null, ''], true)) {
                $info = is_array($err[2] ?? null) ? $err[2] : [];
                throw new TournamentTxFailure((string)($info[2] ?? $state), (int)($info[1] ?? 0), (string)$state);
            }
        }
        return $r;
    }

    /**
     * Saves a Yapo record. Yapo does not report a failed statement (PDO only raises a PHP
     * warning), so inside a tnTransaction that warning becomes a TournamentTxFailure, as q()
     * does for its own statements. It then checks the transaction is still open: a deadlock
     * ends it server-side, after which later statements would commit on their own (orphan
     * rows). Outside a transaction it is a plain save().
     */
    private function txSave($record): void
    {
        $failure = null;
        if ($this->tnTxDepth > 0) {
            $previous = set_error_handler(function (int $no, string $message, ...$rest) use (&$failure, &$previous) {
                if (preg_match('/SQLSTATE\[(\w{5})\][^:]*:(?:[^:]*:)? (\d+) (.*)/s', $message, $m)) {
                    $failure ??= new TournamentTxFailure($m[3], (int)$m[2], $m[1]);
                    return true;
                }
                return $previous ? $previous($no, $message, ...$rest) : false;
            });
        }
        try {
            $record->save();
        } finally {
            if ($this->tnTxDepth > 0) {
                restore_error_handler();
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
        if ($this->tnTxDepth > 0) {
            $open = $this->q('SELECT @@in_transaction AS t');
            if (!($open && $open->next() && (int)$open->t === 1)) {
                throw new TournamentTxFailure('transaction ended early', 1213, '40001', true);
            }
        }
    }

    /**
     * tnTransaction($tournament_id, $fn)
     * Runs $fn inside one transaction that is:
     *  - serialized per tournament: the first statement locks the tournament row, so two
     *    reeves recording in the same tournament queue for a few milliseconds instead of
     *    racing on the shared rows (seq cursor, bracket status, next-round slots);
     *  - READ COMMITTED: every read sees what the previous lock holder committed, and
     *    MariaDB's innodb_snapshot_isolation (error 1020) cannot fire whatever its setting;
     *  - checked: every statement run through q() is verified, and the COMMIT itself;
     *  - retried: a deadlock / lock timeout / 1020 rolls back and reruns $fn (up to 4 times).
     * $fn returns a service response array; a non-success response rolls the transaction
     * back and is returned as is. When the save cannot be committed the result is
     * ProcessingError(null, TN_NOT_SAVED) and nothing was written. Nested calls run $fn
     * inside the caller's transaction (its failure rolls back the whole outer flow).
     * Never START TRANSACTION inside $fn: MySQL would commit the work done so far.
     */
    private function tnTransaction(int $tournament_id, callable $fn): array
    {
        if ($this->tnTxDepth > 0) {
            return $fn();
        }
        $maxAttempts = 4;
        for ($attempt = 1; ; $attempt++) {
            $this->db->Clear();
            $this->db->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $this->db->query('START TRANSACTION');
            $this->tnTxDepth = 1;
            try {
                $this->q("SELECT tournament_id FROM " . DB_PREFIX . "tournament WHERE tournament_id = " . (int)$tournament_id . " FOR UPDATE");
                $out = $fn();
                if (!is_array($out) || (int)($out['Status'] ?? 1) !== 0) {
                    $this->tnTxDepth = 0;
                    $this->tnPendingSeq = [];
                    $this->db->query('ROLLBACK');
                    return is_array($out) ? $out : ProcessingError(null, self::TN_NOT_SAVED);
                }
                // A statement that bypassed q() (a Yapo save) may have hit a deadlock, which
                // ends the transaction server-side: never report that as saved.
                $open = $this->q('SELECT @@in_transaction AS t');
                if (!($open && $open->next() && (int)$open->t === 1)) {
                    throw new TournamentTxFailure('transaction ended early', 0, 'HY000', false);
                }
                $this->q('COMMIT');
                $this->tnTxDepth = 0;
                // Setup changes logged inside this transaction (tnSetupEvent) reach peers now.
                $pending = $this->tnPendingSeq;
                $this->tnPendingSeq = [];
                foreach ($pending as $ptid => $pseq) {
                    $this->tnPublishSeq($ptid, $pseq);
                }
                return $out;
            } catch (TournamentTxFailure $e) {
                $this->tnTxDepth = 0;
                $this->tnPendingSeq = [];
                $this->db->query('ROLLBACK');
                if ($e->retryable && $attempt < $maxAttempts) {
                    usleep(random_int(15000, 45000) * $attempt);
                    continue;
                }
                return ProcessingError(null, self::TN_NOT_SAVED);
            } catch (\Throwable $e) {
                $this->tnTxDepth = 0;
                $this->tnPendingSeq = [];
                $this->db->query('ROLLBACK');
                throw $e;
            }
        }
    }

    /** Change-feed cursors logged by tnSetupEvent inside the open transaction: published after COMMIT. */
    private array $tnPendingSeq = [];

    /**
     * Logs a setup change (bracket added, roster or team change, standings points) to the
     * change feed so other open screens refresh. Inside a tnTransaction the event joins it
     * and its cursor is published once the transaction commits; outside one it runs in its
     * own small transaction afterwards. Inside the caller's transaction the event is part of
     * the save: a failed event insert throws, so the caller's change is rolled back (and
     * retried like any statement in tnTransaction). Outside one, a failed event leaves the
     * already-saved change in place and only other screens stay stale.
     */
    private function tnSetupEvent(int $tournament_id, int $bracket_id, string $type, array $payload, $request): void
    {
        if (!valid_id($tournament_id)) {
            return;
        }
        $actor_id = (int)Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? '');
        $emit = function () use ($tournament_id, $bracket_id, $type, $payload, $actor_id) {
            // No ActionId: one request may log several setup events, and the (tournament,
            // action) key would silently drop all but the first.
            $this->tnPendingSeq[$tournament_id] = $this->tnEmitEvent($tournament_id, $bracket_id, $type, $payload, $actor_id, null);
            return Success(true);
        };
        if ($this->tnTxDepth > 0) {
            $emit();
            return;
        }
        $this->tnTransaction($tournament_id, $emit);
    }

    /** Status of a bracket read inside the current transaction ('' when missing). */
    private function bracketStatusNow(int $bracket_id): string
    {
        $r = $this->q("SELECT status FROM " . DB_PREFIX . "bracket WHERE bracket_id = " . (int)$bracket_id);
        return ($r && $r->next()) ? (string)$r->status : '';
    }

    /**
     * The request's client-supplied ActionId (echo-dedup/idempotency key for tnEmitEvent),
     * trimmed and clipped to 36 chars, or null when absent.
     */
    private function requestActionId($request): ?string
    {
        $action_id = substr(trim($request['ActionId'] ?? ''), 0, 36);
        return $action_id !== '' ? $action_id : null;
    }

    /** Mirror the current cursor to Memcache (call AFTER COMMIT). Best-effort. */
    private function tnPublishSeq($tournament_id, $seq)
    {
        try {
            if (isset(Ork3::$Lib->ghettocache)) {
                // Never move the mirror backwards: two saves committed as seq N and N+1 can
                // publish in the other order, which left the cursor at N and peers never
                // fetched N+1 (a points cell saved at the same moment stayed stale). Publish
                // the committed high-water mark, and only when it is ahead of the mirror.
                $tid  = (int)$tournament_id;
                $this->db->Clear();
                $sr   = $this->db->query("SELECT last_seq FROM " . DB_PREFIX . "tournament_seq WHERE tournament_id = $tid");
                $high = ($sr && $sr->next()) ? max((int)$seq, (int)$sr->last_seq) : (int)$seq;
                $cur  = Ork3::$Lib->ghettocache->counterGet('tnseq.' . $tid);
                if ($cur === false || $cur === null || (int)$cur < $high) {
                    Ork3::$Lib->ghettocache->counterSet('tnseq.' . $tid, $high, 60);
                }
            }
        } catch (\Throwable $e) { /* cache is an accelerator; DB is source of truth */
        }
    }

    /**
     * Persona of an actor (mundane) id, for change-log toasts and the presence badge. '' when
     * they have none: a legal name is never shown here.
     */
    private function tnActorName($mundane_id)
    {
        $r = $this->q("SELECT persona FROM " . DB_PREFIX . "mundane WHERE mundane_id = " . (int)$mundane_id . " LIMIT 1");
        return ($r && $r->next()) ? trim((string)$r->persona) : '';
    }

    /**
     * Ephemeral reeve-presence heartbeat (#36). Maintains a short-lived Memcache map of the
     * reeves currently viewing this tournament so the UI can render an "others here" badge on
     * each bracket. Purely an accelerator — the map lives only in Memcache, never the DB, and a
     * cache miss simply reports this caller alone.
     *
     * Params: TournamentId, BracketId (int, 0 if none), Token.
     * Each call prunes entries whose last heartbeat is older than 25s, upserts the caller with
     * a fresh timestamp, and rewrites the map with a 60s TTL.
     * Returns Success(['presence' => [ {ReeveId, Name, BracketId}, ... ]]).
     */
    public function ReevePresence($request)
    {
        $tid = (int)($request['TournamentId'] ?? 0);
        $bid = (int)($request['BracketId'] ?? 0);
        if (!valid_id($tid)) {
            return InvalidParameter('TournamentId required');
        }

        $actor_id = (int)Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? '');
        if ($actor_id <= 0) {
            return NoAuthorization();
        }
        $name = $this->tnActorName($actor_id);

        $now = time();
        $key = 'tnpresence.' . $tid;
        $map = [];
        try {
            if (isset(Ork3::$Lib->ghettocache) && isset(Ork3::$Lib->ghettocache->memcache)) {
                $mc  = Ork3::$Lib->ghettocache->memcache;
                $raw = $mc->get($key);
                if (is_string($raw) && $raw !== '') {
                    $decoded = json_decode($raw, true);
                    if (is_array($decoded)) {
                        $map = $decoded;
                    }
                }
                // Prune entries with no heartbeat in the last 25s.
                foreach ($map as $rid => $ent) {
                    if (!is_array($ent) || (int)($ent['ts'] ?? 0) < $now - 25) {
                        unset($map[$rid]);
                    }
                }
                // Upsert this actor and rewrite with a 60s TTL.
                $map[$actor_id] = ['name' => $name, 'bracket_id' => $bid, 'ts' => $now];
                $mc->set($key, json_encode($map) ?: '{}', 60);
            } else {
                $map[$actor_id] = ['name' => $name, 'bracket_id' => $bid, 'ts' => $now];
            }
        } catch (\Throwable $e) {
            // Cache is an accelerator only — on any failure just report this caller.
            $map = [$actor_id => ['name' => $name, 'bracket_id' => $bid, 'ts' => $now]];
        }

        $presence = [];
        foreach ($map as $rid => $ent) {
            if (!is_array($ent)) {
                continue;
            }
            $presence[] = [
                'ReeveId'   => (int)$rid,
                'Name'      => (string)($ent['name'] ?? ''),
                'BracketId' => (int)($ent['bracket_id'] ?? 0),
            ];
        }
        return Success(['presence' => $presence]);
    }

    /**
     * PUBLIC — no auth. Cheap heartbeat: the current per-tournament seq cursor.
     * Reads Memcache first; on miss, reads ork_tournament_seq and repopulates.
     * Param: TournamentId. Returns Success(['Seq' => int]).
     */
    public function GetSeq($request)
    {
        $tournament_id = (int)($request['TournamentId'] ?? 0);
        if (!valid_id($tournament_id)) {
            return InvalidParameter('TournamentId required');
        }
        // The client may pass its last-known seq so we can detect a counter that has gone
        // backwards (see the resync note below).
        $known = (int)($request['Known'] ?? 0);

        $seq = Ork3::$Lib->ghettocache->counterGet('tnseq.' . $tournament_id);
        if ($seq === false || $seq === null) {
            // Cache miss — cold start, TTL expiry, OR a global Memcache flush wiped the
            // mirror. The ork_tournament_seq row is the persistent source of truth and
            // survives a flush, so reload from it and repopulate the mirror; the cursor
            // itself is never lost to a cache flush.
            $sr  = $this->q("SELECT last_seq FROM " . DB_PREFIX . "tournament_seq WHERE tournament_id = $tournament_id");
            $seq = ($sr && $sr->next()) ? (int)$sr->last_seq : 0;
            Ork3::$Lib->ghettocache->counterSet('tnseq.' . $tournament_id, $seq, 60);
        }
        $seq = (int)$seq;

        // Self-heal signal: if the caller is already ahead of the authoritative cursor, the
        // seq was reset out from under it (e.g. the tournament's seq row was rebuilt after a
        // flush, or a stale-low cache value). Tell the client to fall back to a full resync
        // rather than silently stalling on events it can never receive. The tpl client acts
        // on this flag; older clients that don't send Known are unaffected.
        if ($known > 0 && $seq < $known) {
            return Success(['Seq' => $seq, 'Resync' => true]);
        }
        return Success(['Seq' => $seq]);
    }

    /**
     * PUBLIC — no auth (read-only delta feed). Ordered events with seq > Since. Who did it
     * (ActorId, ActorName) is only given to a caller with a valid Token, and the player a
     * reeve_* event is about (Payload.mundane_id) only to the tournament's managers.
     * If Since is ahead of the high-water mark, or behind the oldest retained
     * event, returns ['Resync' => true] so the client falls back to a full refresh.
     * Params: TournamentId, Since, [Token]. Returns Success(['Events' => [...], 'Seq' => int]).
     */
    public function GetChanges($request)
    {
        $tournament_id = (int)($request['TournamentId'] ?? 0);
        $since         = (int)($request['Since'] ?? 0);
        if (!valid_id($tournament_id)) {
            return InvalidParameter('TournamentId required');
        }

        $sr   = $this->q("SELECT last_seq FROM " . DB_PREFIX . "tournament_seq WHERE tournament_id = $tournament_id");
        $high = ($sr && $sr->next()) ? (int)$sr->last_seq : 0;

        if ($since > $high) {
            return Success(['Resync' => true, 'Seq' => $high]);
        }

        $mr     = $this->q("SELECT MIN(seq) AS m FROM " . DB_PREFIX . "tournament_event WHERE tournament_id = $tournament_id");
        $minSeq = ($mr && $mr->next() && $mr->m !== null) ? (int)$mr->m : 0;
        if ($since > 0 && $minSeq > 0 && $since < $minSeq - 1) {
            return Success(['Resync' => true, 'Seq' => $high]);
        }

        $token     = (string)($request['Token'] ?? '');
        $loggedIn  = $token !== '' && valid_id(Ork3::$Lib->authorization->IsAuthorized($token));
        $isManager = $loggedIn && $this->check_auth(['Token' => $token, 'TournamentId' => $tournament_id]);

        $limit = 500;
        $rows = $this->q(
            "SELECT seq, bracket_id, type, payload, actor_id, actor_name, action_id
			   FROM " . DB_PREFIX . "tournament_event
			  WHERE tournament_id = $tournament_id AND seq > $since
			  ORDER BY seq ASC LIMIT $limit"
        );
        $events  = [];
        $lastSeq = $since;
        if ($rows) {
            while ($rows->next()) {
                $lastSeq  = (int)$rows->seq;
                $payload  = json_decode((string)$rows->payload, true);
                if (!$isManager && is_array($payload) && str_starts_with((string)$rows->type, 'reeve_')) {
                    unset($payload['mundane_id']);
                }
                $events[] = [
                    'Seq'       => (int)$rows->seq,
                    'BracketId' => $rows->bracket_id !== null ? (int)$rows->bracket_id : null,
                    'Type'      => (string)$rows->type,
                    'Payload'   => $payload,
                    'ActorId'   => $loggedIn && $rows->actor_id !== null ? (int)$rows->actor_id : null,
                    'ActorName' => $loggedIn ? (string)$rows->actor_name : '',
                    'ActionId'  => (string)$rows->action_id,
                ];
            }
        }

        // Truncation guard: if this batch filled the LIMIT and more events remain past the
        // last one returned, report the last DELIVERED seq — NOT the high-water mark — so the
        // client's next poll resumes from there and picks up the remainder. Reporting $high
        // here would make the client believe it caught up and silently skip events 501+.
        $reportSeq = (count($events) >= $limit && $lastSeq < $high) ? $lastSeq : $high;
        return Success(['Events' => $events, 'Seq' => $reportSeq]);
    }


    /**
     * Upsert a single grid cell for a Points bracket. $request['Points'] may be
     * null to clear. Returns Success({ Cell, Standings }) so the client can
     * update Total + standings ribbon in a single round trip.
     */
    /** A withdrawn fighter keeps the score earned, and scoring stops (as the withdraw dialog says). */
    public const WITHDRAWN_SCORES_LOCKED = 'This fighter has withdrawn, so their scores are locked (they keep the score earned). Set them back to Active to score them.';

    public function SavePointScore($request)
    {
        if (!$this->can_run_brackets($request)) {
            return NoAuthorization();
        }

        $bracket_id     = (int)($request['BracketId'] ?? 0);
        $participant_id = (int)($request['ParticipantId'] ?? 0);
        $round          = (int)($request['Round'] ?? 0);
        $rawPoints      = $request['Points'] ?? null;

        if (!valid_id($bracket_id) || !valid_id($participant_id) || $round < 1) {
            return InvalidParameter('BracketId, ParticipantId, Round required.');
        }
        if (!$this->bracketBelongsTo($bracket_id, (int)($request['TournamentId'] ?? 0))) {
            return InvalidParameter('Bracket does not belong to this tournament.');
        }

        $this->Bracket->clear();
        $this->Bracket->bracket_id = $bracket_id;
        if (!$this->Bracket->find()) {
            return InvalidParameter('Bracket not found.');
        }
        if ($this->Bracket->method !== 'points') {
            return InvalidParameter('Bracket is not a Points bracket.');
        }
        if ($this->Bracket->status === 'finalized') {
            return InvalidParameter('Bracket is finalized.');
        }
        if (in_array((string)$this->Bracket->status, ['setup', ''], true)) {
            return InvalidParameter('Generate the bracket before scoring.');
        }
        $maxRound = (int)$this->Bracket->point_rounds;
        if ($round > $maxRound) {
            return InvalidParameter("Round $round exceeds configured $maxRound.");
        }

        $r = $this->q("SELECT status FROM " . DB_PREFIX . "participant WHERE participant_id = $participant_id AND bracket_id = $bracket_id LIMIT 1");
        if (!$r || !$r->next()) {
            return InvalidParameter('Participant not in this bracket.');
        }
        if ((string)$r->status === 'disqualified') {
            return InvalidParameter('This fighter is disqualified, so their scores are locked. Set them back to Active to score them.');
        }
        if ((string)$r->status === 'withdrawn') {
            return InvalidParameter(self::WITHDRAWN_SCORES_LOCKED);
        }

        // Typed by hand: allow a decimal comma ("8,5"), spaces, ".5" and "5.".
        if ($rawPoints !== null && !is_array($rawPoints)) {
            $typed = str_replace(' ', '', trim((string)$rawPoints));
            if (str_starts_with($typed, '-') || str_starts_with($typed, "\u{2212}")) {
                return InvalidParameter('Scores cannot be negative. Enter 0 or more.');
            }
            if (preg_match('/^[0-9.,]+$/', $typed) && substr_count($typed, ',') + substr_count($typed, '.') > 1) {
                return InvalidParameter('Use one decimal point and no thousands separators, like 12.5.');
            }
            // A separator alone ("." or ",") is not a score (it used to save as 0).
            if ($typed !== '' && !preg_match('/\d/', $typed)) {
                return InvalidParameter('Enter a number of 0 or more, like 12.5.');
            }
            $rawPoints = str_replace([',', ' '], ['.', ''], trim((string)$rawPoints));
            if ($rawPoints !== '' && $rawPoints[0] === '.') {
                $rawPoints = '0' . $rawPoints;
            }
            if (substr($rawPoints, -1) === '.') {
                $rawPoints = substr($rawPoints, 0, -1);
            }
        }
        $pointsValue = null;
        if ($rawPoints !== null && $rawPoints !== '') {
            if (preg_match('/^\d+\.\d{3,}$/', (string)$rawPoints)) {
                return InvalidParameter('Use at most 2 decimal places, like 12.25.');
            }
            if (!preg_match('/^\d+(\.\d{1,2})?$/', (string)$rawPoints)) {
                return InvalidParameter('Enter a number of 0 or more, like 12.5.');
            }
            $f = (float)$rawPoints;
            if ($f < 0 || $f > 999.99) {
                return InvalidParameter('Scores go up to 999.99. Enter a smaller number.');
            }

            if ($this->Bracket->point_mode === 'fixed') {
                $scaleRaw = (string)$this->Bracket->point_scale;
                $scale = array_map('trim', explode(',', $scaleRaw));
                $allowedKeys = array_map(fn ($v) => number_format((float)$v, 2, '.', ''), $scale);
                $thisKey = number_format($f, 2, '.', '');
                if (!in_array($thisKey, $allowedKeys, true)) {
                    return InvalidParameter("Points value not in the bracket's fixed scale.");
                }
            }
            $pointsValue = number_format($f, 2, '.', '');
        }

        // Resolve the actor from the auth token — the lib layer has no session accessor.
        $scoredBy = (int)Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? '');
        $scoredByClause = $scoredBy > 0 ? $scoredBy : 'NULL';
        $pointsClause = ($pointsValue === null) ? 'NULL' : "'$pointsValue'";

        $action_id = $this->requestActionId($request);
        $tournament_id = (int)($request['TournamentId'] ?? 0);

        // The value the scorer's screen showed in this cell before they typed (optional; ''
        // = empty). If another device changed the cell since, the save is refused with both
        // values so the scorer can choose; saving the value already stored is never refused.
        $previous = null;
        if (array_key_exists('Previous', $request) && $request['Previous'] !== null && !is_array($request['Previous'])) {
            $pv = str_replace([',', ' '], ['.', ''], trim((string)$request['Previous']));
            $previous = ($pv === '' || !is_numeric($pv)) ? '' : number_format((float)$pv, 2, '.', '');
        }

        // Wrap the score write + its change-log emit in one transaction: tnEmitEvent's
        // increment-then-read of the seq cursor must be atomic with the mutation, or two
        // concurrent scorers can read the same seq (see SaveMatchResult/RecordIronmanWin).
        $seq = 0;
        $txOut = $this->tnTransaction((int)$tournament_id, function () use ($tournament_id, $bracket_id, $participant_id, $round, $pointsClause, $pointsValue, $scoredByClause, $scoredBy, $action_id, $previous, &$seq) {
            // Re-checked under the tournament lock: a finalize, a removed round or a
            // disqualification may have landed meanwhile (a score saved into a round that is
            // gone would be reported saved, then hidden from every total).
            $now = $this->q("SELECT status, point_rounds FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id");
            if (!$now || !$now->next()) {
                return InvalidParameter('Bracket not found.');
            }
            if ((string)$now->status === 'finalized') {
                return InvalidParameter('Bracket is finalized.');
            }
            if (in_array((string)$now->status, ['setup', ''], true)) {
                return InvalidParameter('Generate the bracket before scoring.');
            }
            if ($round > (int)$now->point_rounds) {
                return InvalidParameter('Round ' . $round . ' was just removed on another device, so this score was not saved.');
            }
            $ps = $this->q("SELECT status FROM " . DB_PREFIX . "participant WHERE participant_id = $participant_id AND bracket_id = $bracket_id");
            if (!$ps || !$ps->next()) {
                return InvalidParameter('Participant not in this bracket.');
            }
            if ((string)$ps->status === 'disqualified') {
                return InvalidParameter('This fighter is disqualified, so their scores are locked. Set them back to Active to score them.');
            }
            if ((string)$ps->status === 'withdrawn') {
                return InvalidParameter(self::WITHDRAWN_SCORES_LOCKED);
            }
            if ($previous !== null) {
                $cur = $this->q("SELECT ps.points, ps.scored_by FROM " . DB_PREFIX . "point_score ps
						WHERE ps.bracket_id = $bracket_id AND ps.participant_id = $participant_id AND ps.round = $round");
                $stored = '';
                $by = 0;
                if ($cur && $cur->next() && $cur->points !== null && (string)$cur->points !== '') {
                    $stored = number_format((float)$cur->points, 2, '.', '');
                    $by = (int)$cur->scored_by;
                }
                $mine = $pointsValue ?? '';
                if ($stored !== $previous && $stored !== $mine) {
                    $who = $by > 0 ? $this->tnActorName($by) : '';
                    $r = InvalidParameter('Another scorer changed this score to ' . ($stored === '' ? 'empty' : $stored)
                        . ($who !== '' ? ' (' . $who . ')' : '') . ' while you were typing ' . ($mine === '' ? 'a blank' : $mine)
                        . '. Keep theirs, or save yours again.');
                    $r['Conflict'] = ['Current' => $stored === '' ? null : $stored, 'Yours' => $pointsValue, 'ScoredBy' => $who];
                    return $r;
                }
            }
            $this->db->Clear();
            $sql = "INSERT INTO " . DB_PREFIX . "point_score
					(bracket_id, participant_id, round, points, scored_at, scored_by)
					VALUES ($bracket_id, $participant_id, $round, $pointsClause, NOW(), $scoredByClause)
					ON DUPLICATE KEY UPDATE
					points = $pointsClause,
					scored_at = NOW(),
					scored_by = $scoredByClause";
            $this->q($sql);

            $seq = $this->tnEmitEvent($tournament_id, $bracket_id, 'point_score', [
                'participant_id' => $participant_id,
                'round'          => $round,
                'points'         => $pointsValue,
            ], $scoredBy, $action_id);
            return Success(true);
        });
        if ((int)($txOut['Status'] ?? 1) !== 0) {
            return $txOut;
        }

        $standings = $this->GetPointStandings(['BracketId' => $bracket_id]);
        $detail = [
            'Cell' => [
                'ParticipantId' => $participant_id,
                'Round'         => $round,
                'Points'        => $pointsValue,
            ],
            'Standings' => $standings['Detail'] ?? [],
            'Seq'       => $seq,
        ];
        $this->bustTournamentReportCache();
        $this->tnPublishSeq($tournament_id, $seq);
        return Success($detail);
    }

    /**
     * Append a new round (increments point_rounds by 1). Capped at 32.
     */
    public function AddPointsRound($request)
    {
        if (!$this->can_run_brackets($request)) {
            return NoAuthorization();
        }
        $bracket_id = (int)($request['BracketId'] ?? 0);
        if (!valid_id($bracket_id)) {
            return InvalidParameter('BracketId required.');
        }
        if (!$this->bracketBelongsTo($bracket_id, (int)($request['TournamentId'] ?? 0))) {
            return InvalidParameter('Bracket does not belong to this tournament.');
        }

        $this->Bracket->clear();
        $this->Bracket->bracket_id = $bracket_id;
        if (!$this->Bracket->find()) {
            return InvalidParameter('Bracket not found.');
        }
        if ($this->Bracket->method !== 'points') {
            return InvalidParameter('Not a Points bracket.');
        }
        if ($this->Bracket->status === 'finalized') {
            return InvalidParameter('Bracket is finalized.');
        }

        if ((int)$this->Bracket->point_rounds >= 32) {
            return InvalidParameter('Max 32 rounds.');
        }

        $action_id = $this->requestActionId($request);
        $actor_id  = (int)Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? '');
        $tournament_id = (int)($request['TournamentId'] ?? 0);

        // Wrap the increment + emit in one transaction (tnEmitEvent needs the caller to
        // hold a tx). Increment atomically in SQL with the cap in the WHERE so concurrent
        // callers can't both read the same value, lose an increment, or blow past the cap.
        $seq = 0;
        $txOut = $this->tnTransaction((int)$tournament_id, function () use ($tournament_id, $bracket_id, $actor_id, $action_id, &$seq, &$new) {
            // Re-checked under the tournament lock: a finalize may have landed meanwhile.
            if ($this->bracketStatusNow($bracket_id) === 'finalized') {
                return InvalidParameter('Bracket is finalized.');
            }
            $this->db->Clear();
            $this->q("UPDATE " . DB_PREFIX . "bracket SET point_rounds = point_rounds + 1 WHERE bracket_id = $bracket_id AND point_rounds < 32");
            $rr = $this->q("SELECT point_rounds FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id");
            $new = ($rr && $rr->next()) ? (int)$rr->point_rounds : 0;

            $seq = $this->tnEmitEvent($tournament_id, $bracket_id, 'points_round', [
                'point_rounds' => $new,
            ], $actor_id, $action_id);
            return Success(true);
        });
        if ((int)($txOut['Status'] ?? 1) !== 0) {
            return $txOut;
        }

        $this->bustTournamentReportCache();
        $this->tnPublishSeq($tournament_id, $seq);
        return Success(['PointRounds' => $new, 'Seq' => $seq]);
    }

    /**
     * RemovePointsRound($request)
     * Takes the last round off a Points bracket (an "Add round" pressed by mistake). Only an
     * empty round can go, and a bracket keeps at least one round; a finalized bracket is
     * reopened first. Emits 'points_round'.
     * Request: Token, TournamentId, BracketId, [ActionId]. Returns Success(['PointRounds','Seq']).
     */
    public function RemovePointsRound($request)
    {
        if (!$this->can_run_brackets($request)) {
            return NoAuthorization();
        }
        $bracket_id    = (int)($request['BracketId'] ?? 0);
        $tournament_id = (int)($request['TournamentId'] ?? 0);
        if (!valid_id($bracket_id) || !$this->bracketBelongsTo($bracket_id, $tournament_id)) {
            return InvalidParameter('Bracket does not belong to this tournament.');
        }
        $actor_id  = (int)Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? '');
        $action_id = $this->requestActionId($request);
        $seq = 0;
        $new = 0;
        $txOut = $this->tnTransaction($tournament_id, function () use ($tournament_id, $bracket_id, $actor_id, $action_id, &$seq, &$new) {
            $b = $this->q("SELECT method, status, point_rounds FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id");
            if (!$b || !$b->next() || (string)$b->method !== 'points') {
                return InvalidParameter('Not a Points bracket.');
            }
            if (in_array((string)$b->status, ['complete', 'finalized'], true)) {
                return InvalidParameter('This bracket is finalized. Reopen it to change its rounds.');
            }
            $cur = (int)$b->point_rounds;
            if ($cur <= 1) {
                return InvalidParameter('A Points bracket needs at least one round.');
            }
            $sc = $this->q("SELECT COUNT(*) AS n FROM " . DB_PREFIX . "point_score WHERE bracket_id = $bracket_id AND round = $cur AND points IS NOT NULL");
            if ($sc && $sc->next() && (int)$sc->n > 0) {
                return InvalidParameter('Round ' . $cur . ' has scores, so it cannot be removed. Clear its scores first.');
            }
            $this->q("DELETE FROM " . DB_PREFIX . "point_score WHERE bracket_id = $bracket_id AND round >= $cur AND points IS NULL");
            $this->q("UPDATE " . DB_PREFIX . "bracket SET point_rounds = " . ($cur - 1) . " WHERE bracket_id = $bracket_id");
            $new = $cur - 1;
            $seq = $this->tnEmitEvent($tournament_id, $bracket_id, 'points_round', [
                'point_rounds' => $new,
            ], $actor_id, $action_id);
            return Success(true);
        });
        if ((int)($txOut['Status'] ?? 1) !== 0) {
            return $txOut;
        }
        $this->bustTournamentReportCache();
        $this->tnPublishSeq($tournament_id, $seq);
        return Success(['PointRounds' => $new, 'Seq' => $seq]);
    }

    /**
     * Standings for a Points bracket. Returns rows ordered by total DESC, alias ASC
     * (alias is for stable display only - not a placement tiebreaker; ties share a place).
     *
     * Detail row shape: {
     *   ParticipantId, Alias, ParticipantNumber, Status,
     *   RoundScores: [string|null, ...],
     *   Total: string (formatted "0.00"),
     *   Place: int|null (null = unplaced: disqualified, or never scored),
     *   Placed: bool, Scored: bool (at least one score entered),
     *   Tied: bool,
     *   Members: [...] (team brackets only)
     * }
     */
    public function GetPointStandings($request)
    {
        $bracket_id = (int)($request['BracketId'] ?? 0);
        if (!valid_id($bracket_id)) {
            return InvalidParameter('BracketId required.');
        }

        $this->Bracket->clear();
        $this->Bracket->bracket_id = $bracket_id;
        if (!$this->Bracket->find()) {
            return InvalidParameter('Bracket not found.');
        }
        $rounds = max(0, (int)$this->Bracket->point_rounds);

        $participants = [];
        $pr = $this->q("SELECT participant_id, alias, participant_number, status, seed
			FROM " . DB_PREFIX . "participant
			WHERE bracket_id = $bracket_id
			ORDER BY seed ASC, participant_id ASC");
        if ($pr) {
            while ($pr->next()) {
                $participants[(int)$pr->participant_id] = [
                    'ParticipantId'     => (int)$pr->participant_id,
                    'Alias'             => (string)$pr->alias,
                    'ParticipantNumber' => (int)$pr->participant_number,
                    'Status'            => (string)$pr->status,
                    'RoundScores'       => array_fill(0, $rounds, null),
                    'Total'             => 0.0,
                ];
            }
        }

        // Defensive dedupe: GROUP BY (participant_id, round) so a duplicate cell (should the
        // UNIQUE(bracket_id, participant_id, round) constraint be missing) can't double-count
        // into Total. MAX(points) prefers a scored value over a NULL placeholder.
        $sr = $this->q("SELECT participant_id, round, MAX(points) AS points
			FROM " . DB_PREFIX . "point_score
			WHERE bracket_id = $bracket_id
			GROUP BY participant_id, round");
        if ($sr) {
            while ($sr->next()) {
                $pid = (int)$sr->participant_id;
                $rnd = (int)$sr->round;
                if (!isset($participants[$pid]) || $rnd < 1 || $rnd > $rounds) {
                    continue;
                }
                $val = ($sr->points === null) ? null : (float)$sr->points;
                $participants[$pid]['RoundScores'][$rnd - 1] = ($val === null) ? null : number_format($val, 2, '.', '');
                if ($val !== null) {
                    $participants[$pid]['Total'] += $val;
                }
            }
        }

        // Placed: active and withdrawn fighters (a withdrawal keeps the score earned) with at
        // least one score entered. Unplaced (Place null, listed last): disqualified fighters
        // and anyone never scored.
        $active   = [];
        $inactive = [];
        $roster   = ((string)$this->Bracket->participants === 'team') ? $this->teamRoster($bracket_id) : null;
        foreach ($participants as $row) {
            $row['Scored'] = count(array_filter($row['RoundScores'], fn ($v) => $v !== null)) > 0;
            $row['Total'] = number_format($row['Total'], 2, '.', '');
            if ($roster !== null) {
                $row['Members'] = $roster[$row['ParticipantId']] ?? [];
            }
            $placed = in_array($row['Status'], ['active', '', 'withdrawn'], true) && $row['Scored'];
            $row['Placed'] = $placed;
            if ($placed) {
                $active[] = $row;
            } else {
                $inactive[] = $row;
            }
        }
        $byTotal = function ($a, $b) {
            $cmp = ((float)$b['Total']) <=> ((float)$a['Total']);
            return $cmp !== 0 ? $cmp : strcasecmp($a['Alias'], $b['Alias']);
        };
        usort($active, $byTotal);
        usort($inactive, $byTotal);

        $lastTotal = null;
        $lastPlace = 0;
        foreach ($active as $i => &$row) {
            $pos = $i + 1;
            if ($lastTotal !== null && (float)$row['Total'] === (float)$lastTotal) {
                $row['Place'] = $lastPlace;
                $row['Tied']  = true;
                $active[$i - 1]['Tied'] = true;
            } else {
                $row['Place'] = $pos;
                $row['Tied']  = false;
                $lastPlace = $pos;
            }
            $lastTotal = $row['Total'];
        }
        unset($row);

        foreach ($inactive as &$row) {
            $row['Place'] = null;
            $row['Tied'] = false;
        }
        unset($row);

        return Success(array_values(array_merge($active, $inactive)));
    }

}

/**
 * A statement inside Tournament::tnTransaction failed. Retryable when the server reports
 * that another save got there first (deadlock 1213, lock wait timeout 1205, MariaDB
 * snapshot-isolation conflict 1020, SQLSTATE 40001); anything else is a plain failure.
 */
class TournamentTxFailure extends \RuntimeException
{
    public bool $retryable;
    public string $sqlState;

    public function __construct(string $message, int $driverCode, string $sqlState, ?bool $retryable = null)
    {
        parent::__construct($message, $driverCode);
        $this->sqlState  = $sqlState;
        $this->retryable = $retryable ?? (in_array($driverCode, [1020, 1205, 1213], true) || $sqlState === '40001');
    }
}

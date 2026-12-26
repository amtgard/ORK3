<?php

foreach (['Roster', 'Draw', 'Results', 'Finish', 'Withdrawals', 'Ironman', 'Points', 'Standings', 'Feed'] as $_part) {
    require_once __DIR__ . '/tournament/trait.Tournament' . $_part . '.php';
}
unset($_part);

/**
 * The tournament service. This file holds the tournament itself, its brackets, who may do what,
 * and the checked transaction every write runs in. The rest is in tournament/, one file per
 * area. Public methods are reachable through orkservice/Json: keep helpers private.
 */
class Tournament extends Ork3
{
    use TournamentRoster;
    use TournamentDraw;
    use TournamentResults;
    use TournamentFinish;
    use TournamentWithdrawals;
    use TournamentIronman;
    use TournamentPoints;
    use TournamentStandings;
    use TournamentFeed;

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

        return $this->tnTransaction(0, function () use ($request, $kingdom_id, $park_id, $ecd_id, $event_id, $name, $url) {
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
        return $this->tnTransaction($tournament_id, function () use ($tournament_id, $request) {
            return $this->updateTournamentLocked($tournament_id, $request);
        });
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
    private function updateTournamentLocked(int $tournament_id, array $request): array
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
        $this->tnEmitEvent($tournament_id, 0, 'tournament_updated', [
            'tournament_id' => $tournament_id,
            'changed'       => $changed,
        ], $request);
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
     * How a write to one bracket opens: may the caller do this, and is the bracket in that
     * tournament (the permission only covers the tournament)? Reads both ids from the
     * request. Returns the refusal, or null to go on. $runner: a bracket runner may too.
     */
    private function refuseBracket($request, &$tournament_id, &$bracket_id, bool $runner = false): ?array
    {
        $tournament_id = (int)($request['TournamentId'] ?? 0);
        $bracket_id    = (int)($request['BracketId'] ?? 0);
        if (!($runner ? $this->can_run_brackets($request) : $this->check_auth($request))) {
            return NoAuthorization();
        }
        if (!valid_id($bracket_id)) {
            return InvalidParameter('BracketId required');
        }
        return $this->bracketBelongsTo($bracket_id, $tournament_id) ? null
            : InvalidParameter('Bracket does not belong to this tournament.');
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
            return $this->tnTransaction((int)$request['TournamentId'], function () use ($request) {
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

    public function UpdateBracket($request)
    {
        if ($refusal = $this->refuseBracket($request, $tournament_id, $bracket_id)) {
            return $refusal;
        }
        $bad = self::invalid_bracket_enum($request, false);
        if ($bad !== null) {
            return InvalidParameter(null, "Invalid $bad.");
        }

        return $this->tnTransaction($tournament_id, function () use ($tournament_id, $bracket_id, $request) {
            return $this->updateBracketLocked($tournament_id, $bracket_id, $request);
        });
    }

    /**
     * UpdateBracket's checks and save, inside its transaction: the bracket is read under the
     * lock, so a draw, a score or a finalize that landed meanwhile is seen and never undone.
     */
    private function updateBracketLocked(int $tournament_id, int $bracket_id, array $request): array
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

        if ($this->Bracket->method === 'points' && (int)$this->Bracket->point_rounds < $old['point_rounds']) {
            // The removed rounds hold no scores (checked above): drop their empty cells.
            $this->q("DELETE FROM " . DB_PREFIX . "point_score WHERE bracket_id = $bracket_id AND round > " . (int)$this->Bracket->point_rounds . " AND points IS NULL");
        }
        // A running ironman's clock follows an edited time limit (never an old run revived).
        if ($this->Bracket->method === 'ironman' && in_array('duration_minutes', $changed, true)
            && !in_array((string)$this->Bracket->status, ['complete', 'finalized'], true)) {
            $err = $this->ironmanClockForNewLimit($tournament_id, $bracket_id, $old['duration_minutes'], (int)$this->Bracket->duration_minutes, $request);
            if ($err !== null) {
                return InvalidParameter(null, $err);
            }
        }
        $this->txSave($this->Bracket);
        $this->tnEmitEvent($tournament_id, $bracket_id, 'bracket_updated', [
            'bracket_id' => $bracket_id,
            'changed'    => $changed,
        ], $request);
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

    /** Quick Bracket starting sizes (spec 2026-10-02). */
    private const QUICK_DRAW_SIZES = [4, 8, 12, 16, 24, 32];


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
        return $this->tnTransaction($tid, function () use ($tournament_id, $tid) {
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
            return Success($tournament_id);
        });
    }

    /** Per-request memo of each bracket's losers-bracket drop mapping (1 = legacy, 2, 3 = current). */
    private array $dropMapMemo = [];

    /** Drop mapping every new double-elimination draw is made with (see elimLoserDest). */
    public const TN_DROP_MAP = 3;

    /** Why a round robin / Swiss tiebreaker result in $round cannot be reset ('' = it can). */
    public const TN_LATER_TIEBREAKER = 'A later tiebreaker round already has a result. Reset its matches first (latest first), then this one.';

    /** Result codes meaning participant 1 / participant 2 won (mirrors TournamentReport::sqlP1Wins). */
    private const P1_WIN_CODES = ['1-wins', '2-forfeits', '2-is-disqualified', '2-is-bye'];
    private const P2_WIN_CODES = ['2-wins', 'forfeit', 'disqualified', '1-forfeits', '1-is-disqualified', '1-is-bye'];

    /**
     * DeleteBracket($request)
     * Deletes a bracket in any state, with its entrants, teams, matches and every result
     * recorded in it. Tournament registrations stay.
     *
     * Request: Token, TournamentId, BracketId
     */
    public function DeleteBracket($request)
    {
        if ($refusal = $this->refuseBracket($request, $tournament_id, $bracket_id)) {
            return $refusal;
        }
        // Delete all related data in dependency order
        return $this->tnTransaction((int)$tournament_id, function () use ($tournament_id, $bracket_id, $request) {
            $this->deleteTeamRows('bracket_id', $bracket_id);
            $this->q('DELETE pm FROM ' . DB_PREFIX . 'participant_mundane pm'
                . ' INNER JOIN ' . DB_PREFIX . 'participant p ON pm.participant_id = p.participant_id'
                . ' WHERE p.bracket_id = ' . $bracket_id);
            $this->q('DELETE FROM ' . DB_PREFIX . 'match              WHERE bracket_id = ' . $bracket_id);
            $this->q('DELETE FROM ' . DB_PREFIX . 'participant        WHERE bracket_id = ' . $bracket_id);
            $this->q('DELETE FROM ' . DB_PREFIX . 'bracket_officiant  WHERE bracket_id = ' . $bracket_id);
            $this->q('DELETE FROM ' . DB_PREFIX . 'seed               WHERE bracket_id = ' . $bracket_id);
            $this->q('DELETE FROM ' . DB_PREFIX . 'bracket            WHERE bracket_id = ' . $bracket_id);
            $this->tnEmitEvent($tournament_id, $bracket_id, 'bracket_deleted', [
                'bracket_id' => $bracket_id,
            ], $request);
            return Success($bracket_id);
        });
    }


    /** Refusal for a status change that would rewrite a finished bracket's results. */
    public const TN_FINISHED_STATUS = 'This bracket is finished, so its results are locked. Reopen the bracket first (Reopen bracket in its menu), then change the status.';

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

        return $this->tnTransaction($tournament_id, function () use ($request, $tournament_id, $mundane_id, $role) {
            $this->q(
                "INSERT INTO " . DB_PREFIX . "tournament_reeve (tournament_id, mundane_id, role)
					VALUES (:tid, :mid, :role)
					ON DUPLICATE KEY UPDATE role = :role2",
                [':tid' => $tournament_id, ':mid' => $mundane_id, ':role' => $role, ':role2' => $role]
            );
            // Audit / live-collab change-log entry so peers see the reeve roster change.
            $this->tnEmitEvent($tournament_id, 0, 'reeve_added', [
                'mundane_id' => $mundane_id,
                'role'       => $role,
            ], $request);
            return Success(['MundaneId' => $mundane_id, 'Role' => $role]);
        });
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

        return $this->tnTransaction($tournament_id, function () use ($request, $tournament_id, $mundane_id) {
            $this->q(
                "DELETE FROM " . DB_PREFIX . "tournament_reeve WHERE tournament_id = :tid AND mundane_id = :mid",
                [':tid' => $tournament_id, ':mid' => $mundane_id]
            );
            // Audit / live-collab change-log entry so peers see the reeve roster change.
            $this->tnEmitEvent($tournament_id, 0, 'reeve_removed', [
                'mundane_id' => $mundane_id,
            ], $request);
            return Success(['MundaneId' => $mundane_id]);
        });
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
     * back and is returned as is. After the COMMIT the cached reports are dropped and the
     * events logged by $fn (tnEmitEvent, tnSetupEvent) are published to the other screens,
     * so callers do neither themselves. When the save cannot be committed the result is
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
                // Reports first, then the cursor that makes the other screens read again.
                $this->bustTournamentReportCache();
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

    /** Change-feed cursors logged by tnEmitEvent inside the open transaction: published after COMMIT. */
    private array $tnPendingSeq = [];

    /** Status of a bracket read inside the current transaction ('' when missing). */
    private function bracketStatusNow(int $bracket_id): string
    {
        $r = $this->q("SELECT status FROM " . DB_PREFIX . "bracket WHERE bracket_id = " . (int)$bracket_id);
        return ($r && $r->next()) ? (string)$r->status : '';
    }


    /**
     * Upsert a single grid cell for a Points bracket. $request['Points'] may be
     * null to clear. Returns Success({ Cell, Standings }) so the client can
     * update Total + standings ribbon in a single round trip.
     */
    /** A withdrawn fighter keeps the score earned, and scoring stops (as the withdraw dialog says). */
    public const WITHDRAWN_SCORES_LOCKED = 'This fighter has withdrawn, so their scores are locked (they keep the score earned). Set them back to Active to score them.';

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

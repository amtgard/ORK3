<?php

/**
 * Player queries for API v2 (orkservice/Api/src/V2/Resources/PlayersResource.php). New SQL for the Players family
 * lives here, never in the API layer: bound parameters or (int) casts only (gate 5), public methods have an
 * underscore in their name, the constructor does no I/O.
 */
class ApiDataPlayers extends Ork3
{
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * One page of a player's attendance, newest first, keyset-paginated on (date DESC, attendance_id DESC).
     *
     * A keyset (not OFFSET) page is stable when rows are inserted between two page requests: the next page starts
     * strictly after the last row the client saw, so no row is repeated or skipped. Served by the index
     * idx_sor_mundane_date (mundane_id, date), which InnoDB extends with the primary key.
     *
     * Park and kingdom fall back to the event's own park and kingdom for an event sign-in that carries none
     * (the same rule as Player::AttendanceForPlayer, which the website's attendance tab uses).
     *
     * @param array{date:string,id:int}|null $after position of the last row of the previous page (from the cursor)
     * @return array{rows: list<array<string,mixed>>, next: array{date:string,id:int}|null} at most $limit rows;
     *         `next` is the position to continue from, null on the last page
     */
    public function attendance_page(int $player_id, int $limit, ?array $after): array
    {
        $limit = max(1, min(200, $limit)); // defensive; the API validates `limit` against the shared Limit parameter (1..200)
        if ($after !== null && (!isset($after['date'], $after['id']) || preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$after['date']) !== 1)) {
            throw new \InvalidArgumentException('attendance_page: malformed position');
        }

        $this->db->Clear();
        $this->db->pid = $player_id;
        if ($after !== null) {
            $this->db->d1 = (string)$after['date'];
            $this->db->d2 = (string)$after['date'];
            $this->db->aid = (int)$after['id'];
        }
        $rs = $this->db->DataSet(
            'SELECT a.attendance_id, a.date, a.class_id, a.credits, a.flavor, a.note, a.online, a.by_whom_id, a.entry_method,'
            . ' a.event_id, a.event_calendardetail_id,'
            . ' COALESCE(NULLIF(a.park_id, 0), e.park_id, 0) AS park_id, COALESCE(p.name, ep.name) AS park_name,'
            . ' COALESCE(NULLIF(a.kingdom_id, 0), e.kingdom_id, 0) AS kingdom_id, COALESCE(k.name, ek.name) AS kingdom_name,'
            . ' e.name AS event_name, c.name AS class_name, bw.persona AS entered_by'
            . ' FROM ' . DB_PREFIX . 'attendance a'
            . ' LEFT JOIN ' . DB_PREFIX . 'park p ON p.park_id = a.park_id'
            . ' LEFT JOIN ' . DB_PREFIX . 'kingdom k ON k.kingdom_id = a.kingdom_id'
            . ' LEFT JOIN ' . DB_PREFIX . 'class c ON c.class_id = a.class_id'
            . ' LEFT JOIN ' . DB_PREFIX . 'event e ON e.event_id = a.event_id AND a.event_id > 0'
            . ' LEFT JOIN ' . DB_PREFIX . 'park ep ON ep.park_id = e.park_id'
            . ' LEFT JOIN ' . DB_PREFIX . 'kingdom ek ON ek.kingdom_id = e.kingdom_id'
            . ' LEFT JOIN ' . DB_PREFIX . 'mundane bw ON bw.mundane_id = a.by_whom_id AND a.by_whom_id > 0'
            . ' WHERE a.mundane_id = :pid'
            . ($after !== null ? ' AND (a.date < :d1 OR (a.date = :d2 AND a.attendance_id < :aid))' : '')
            . ' ORDER BY a.date DESC, a.attendance_id DESC'
            . ' LIMIT ' . (int)($limit + 1)
        );
        $err = is_object($rs) && isset($rs->__ERROR[0]) ? $rs->__ERROR[0] : null;
        if (is_array($err) && ($err[1] ?? '00000') !== '00000') {
            throw new \RuntimeException('ApiDataPlayers::attendance_page failed: SQLSTATE ' . $err[1]);
        }

        $rows = [];
        while ($rs && $rs->Next()) {
            $rows[] = $rs->CurrentFieldSet();
        }
        $next = null;
        if (count($rows) > $limit) {
            $rows = array_slice($rows, 0, $limit);
            $last = $rows[$limit - 1];
            $next = ['date' => (string)$last['date'], 'id' => (int)$last['attendance_id']];
        }
        return ['rows' => $rows, 'next' => $next];
    }

    // ---- Phase 3 writes (W-01) -------------------------------------------------------------------------------------

    /**
     * The profile keys of Player::UpdatePlayer the API may send (P3-23a, P3-12). Everything else the method reads is
     * fixed by call_update(): the login fields only through update_credentials(), the media and fetch-by-URL keys
     * empty, Restricted / DuesDate / Waivered never set.
     */
    public const PROFILE_KEYS = [
        'Persona', 'PronounId', 'PronounCustom', 'AboutPersona', 'AboutStory', 'ColorPrimary', 'ColorAccent', 'ColorSecondary',
        'HeroGradient', 'HeroOverlay', 'NamePrefix', 'NameSuffix', 'SuffixComma', 'PhotoFocusX', 'PhotoFocusY', 'PhotoFocusSize',
        'ShowBeltline', 'ShowFeastPrefs', 'BeltDisplay', 'PronunciationGuide', 'ShowMundaneFirst', 'ShowMundaneLast', 'ShowEmail',
        'MilestoneConfig', 'NameFont', 'NameShadow', 'BasicFonts', 'DyslexiaFonts',
        'GivenName', 'Surname', 'OtherName', 'Email', 'Active', 'ParkMemberSince',
        'ReeveQualified', 'ReeveQualifiedUntil', 'CorporaQualified', 'CorporaQualifiedUntil',
    ];

    /**
     * PATCH /players/{id}: Player::UpdatePlayer with only the given profile keys (P3-23a, b). Flat standard status.
     *
     *   - 5 when the target is an ORK admin and the actor is not, BEFORE the domain call: UpdatePlayer die()s in that
     *     case (class.Player.php "Only an Admin may update an Admin"). The check asks the same Authorization object the
     *     domain asks, so under the admin-write mask (U-P3-2) a masked admin counts as a non-admin exactly as there.
     *   - 4 with `Field` (the domain key) for a profanity refusal or an unknown pride flag (the domain would store '').
     *   - on success the profile and roster caches are busted, as Model_Player::update_player does.
     *
     * @param array<string,mixed> $fields domain key => value, keys from PROFILE_KEYS only (else InvalidArgumentException)
     * @return array{Status:int,Error:string,Detail:mixed,Field?:string}
     */
    public function update_profile(string $token, int $actor_id, int $player_id, array $fields): array
    {
        $unknown = array_diff(array_keys($fields), self::PROFILE_KEYS);
        if ($unknown !== []) {
            throw new \InvalidArgumentException('update_profile: not a profile key: ' . implode(', ', $unknown));
        }
        if (isset($fields['HeroGradient']) && $fields['HeroGradient'] !== '') {
            $keys = array_keys(require __DIR__ . '/pride_gradients.php');
            if (!in_array($fields['HeroGradient'], $keys, true)) {
                return InvalidParameter('Unknown pride flag.') + ['Field' => 'HeroGradient'];
            }
        }
        if (isset($fields['PronounId']) && (int)$fields['PronounId'] > 0 && !$this->pronoun_exists((int)$fields['PronounId'])) {
            return InvalidParameter('Unknown pronoun set.') + ['Field' => 'PronounId'];
        }
        return $this->call_update($token, $actor_id, $player_id, $fields);
    }

    /**
     * PUT /players/{id}/credentials: Player::UpdatePlayer with the login fields only (P3-23c). $password is always
     * sent with a username change (the hash is keyed on the upper-cased username, so a rename without a re-salt
     * locks the account out). Same admin-target guard and cache busts as update_profile(). Flat standard status;
     * a username already taken is 3 (state conflict) before the domain is called.
     */
    public function update_credentials(string $token, int $actor_id, int $player_id, ?string $username, string $password): array
    {
        if ($password === '') {
            throw new \InvalidArgumentException('update_credentials: a password is always required');
        }
        $fields = ['Password' => $password];
        if ($username !== null) {
            $taken = !(new Player())->CheckUsernameAvailable($username, $player_id);
            if ($taken) {
                return ['Status' => 3, 'Error' => 'Conflict', 'Detail' => 'That username is already in use.', 'Field' => 'UserName'];
            }
            $fields['UserName'] = $username;
        }
        return $this->call_update($token, $actor_id, $player_id, $fields);
    }

    /**
     * Ends every session of a player (an officer changed their login, P3-23c). Authorization::DestroySessionsForUser
     * works only on the caller's own token, so this is its "all sessions" branch for another player: the session rows
     * and the vestigial ork_mundane.token pointer. Returns the number of sessions ended, or null when a statement failed
     * (the caller must not report success, fix round 1 M-3).
     */
    public function end_all_sessions(int $player_id): ?int
    {
        if ($player_id <= 0) {
            return 0;
        }
        $this->db->Clear();
        $this->db->id = $player_id;
        $rs = $this->db->DataSet('SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'session WHERE mundane_id = :id');
        $this->assert_ok($rs, 'end_all_sessions');
        $n = $rs && $rs->Next() ? (int)$rs->n : 0;
        $this->db->Clear();
        $this->db->id = $player_id;
        if (!$this->db->ExecuteChecked('DELETE FROM ' . DB_PREFIX . 'session WHERE mundane_id = :id')) {
            return null;
        }
        $this->db->Clear();
        $this->db->id = $player_id;
        if (!$this->db->ExecuteChecked("UPDATE " . DB_PREFIX . "mundane SET token = '' WHERE mundane_id = :id")) {
            return null;
        }
        return $n;
    }

    /**
     * PUT /me/email: Player::SaveOwnEmail (it writes the token's own player) and, on success, the profile and roster
     * cache busts the website's profile save does (P3-24). Flat standard status.
     */
    public function save_own_email(string $token, int $actor_id, string $email): array
    {
        $player = new Player();
        $r = $player->SaveOwnEmail(['Token' => $token, 'Email' => $email]);
        if (!is_array($r) || !isset($r['Status']) || is_array($r['Status'])) {
            return ProcessingError();
        }
        if ((int)$r['Status'] === 0) {
            $player->bustPlayerProfileCaches($actor_id);
            $player->bustRosterCachesForPlayer($actor_id);
        }
        return $r;
    }

    /** The keys Player::SaveDietaryPreferences reads: 16 flags (0|1) and 17 allergen severities (0..2). */
    public const DIETARY_KEYS = [
        'IsAnonymous', 'NoRestrictions', 'DietVegetarian', 'DietVegan', 'DietHalal', 'DietKosher', 'DietKeto', 'DietPaleo',
        'RestrictDairy', 'RestrictEggs', 'RestrictFish', 'RestrictHoney', 'RestrictPoultry', 'RestrictBeef', 'RestrictPork', 'RestrictShellfish',
        'AllergenMilk', 'AllergenEggs', 'AllergenFish', 'AllergenShellfish', 'AllergenTreenuts', 'AllergenPeanuts', 'AllergenWheat', 'AllergenSoy',
        'AllergenSesame', 'AllergenGarlic', 'AllergenGluten', 'AllergenOnion', 'AllergenMushroom', 'AllergenCorn', 'AllergenCoconut', 'AllergenCocoa',
        'AllergenNightshades',
    ];

    /**
     * PUT …/dietary-preferences: Player::SaveDietaryPreferences for $player_id (the route's `self` policy is the whole
     * gate; the domain checks nothing and returns true, P3-06/P3-10). Every key is sent (int), so the set is replaced
     * whole, as the website's form does. Flat standard status; the saved row is read back to confirm the write.
     *
     * @param array<string,int> $data DIETARY_KEYS => int (unknown keys: InvalidArgumentException)
     */
    public function save_dietary(int $player_id, array $data): array
    {
        $unknown = array_diff(array_keys($data), self::DIETARY_KEYS);
        if ($unknown !== [] || $player_id <= 0) {
            throw new \InvalidArgumentException('save_dietary: bad input ' . implode(', ', $unknown));
        }
        $full = array_fill_keys(self::DIETARY_KEYS, 0);
        foreach ($data as $k => $v) {
            $full[$k] = (int)$v;
        }
        if ((new Player())->SaveDietaryPreferences($player_id, $full) !== true) {
            return ProcessingError();
        }
        $this->db->Clear();
        $this->db->id = $player_id;
        $rs = $this->db->DataSet('SELECT is_anonymous FROM ' . DB_PREFIX . 'mundane_dietary WHERE mundane_id = :id');
        $this->assert_ok($rs, 'save_dietary');
        if (!$rs || !$rs->Next() || (int)$rs->is_anonymous !== $full['IsAnonymous']) {
            return ProcessingError();
        }
        return Success();
    }

    /**
     * One custom milestone of a player (the write read-back; the policy's `milestone` fact already proved it belongs to
     * the player), or null.
     *
     * @return array{milestone_id:int,icon:string,description:string,milestone_date:string}|null
     */
    public function custom_milestone(int $player_id, int $milestone_id): ?array
    {
        $this->db->Clear();
        $this->db->mid = $milestone_id;
        $this->db->pid = $player_id;
        $rs = $this->db->DataSet('SELECT milestone_id, icon, description, milestone_date FROM ' . DB_PREFIX
            . 'player_milestones WHERE milestone_id = :mid AND mundane_id = :pid');
        $this->assert_ok($rs, 'custom_milestone');
        if (!$rs || !$rs->Next()) {
            return null;
        }
        return [
            'milestone_id' => (int)$rs->milestone_id,
            'icon' => (string)$rs->icon,
            'description' => (string)$rs->description,
            'milestone_date' => (string)$rs->milestone_date,
        ];
    }

    /**
     * Whether $actor_id holds or covers every authority $target_id holds (W-01 fix round, I-2; the same contract as
     * ApiDataPlayerModeration::authority_covered in W-02, to be consolidated in the wave cleanup). Stricter than the
     * website: used before anyone changes another player's login or email.
     *
     *   - every ork_authorization row of the target: the actor must pass HasAuthority at that row's scope (park,
     *     kingdom, event or unit) with that row's role; a global row (no scope, the ORK admin grant) is covered only by
     *     an ORK admin;
     *   - every ork_officer seat of the target (seats confer authority even where the backing grant is gone): the actor
     *     must pass HasAuthority at the seat's park (or, for a kingdom seat, its kingdom) with `create` for Monarch,
     *     Regent and Prime Minister (the seats that carry the create grant) and `edit` for Champion and GMR;
     *   - an ORK admin covers everything. HasAuthority is asked through Ork3::$Lib->authorization, which under the
     *     admin-write mask (U-P3-2) judges a masked admin by their real grants only.
     *
     * Yourself: always covered. Fails closed: a query error is "not covered".
     */
    public function authority_covered(int $actor_id, int $target_id): bool
    {
        if ($actor_id <= 0 || $target_id <= 0) {
            return false;
        }
        if ($actor_id === $target_id) {
            return true;
        }
        $auth = Ork3::$Lib->authorization;
        if ($auth->HasAuthority($actor_id, AUTH_ADMIN, 0, AUTH_EDIT)) {
            return true;
        }
        $this->db->Clear();
        $this->db->id = $target_id;
        $rs = $this->db->DataSet('SELECT park_id, kingdom_id, event_id, unit_id, role FROM ' . DB_PREFIX . 'authorization WHERE mundane_id = :id');
        if (!$this->query_ok($rs)) {
            return false;
        }
        $needs = [];
        while ($rs && $rs->Next()) {
            $role = in_array((string)$rs->role, [AUTH_EDIT, AUTH_CREATE, AUTH_ADMIN], true) ? (string)$rs->role : AUTH_ADMIN;
            if ((int)$rs->unit_id > 0) {
                $needs[] = [AUTH_UNIT, (int)$rs->unit_id, $role];
            } elseif ((int)$rs->event_id > 0) {
                $needs[] = [AUTH_EVENT, (int)$rs->event_id, $role];
            } elseif ((int)$rs->park_id > 0) {
                $needs[] = [AUTH_PARK, (int)$rs->park_id, $role];
            } elseif ((int)$rs->kingdom_id > 0) {
                $needs[] = [AUTH_KINGDOM, (int)$rs->kingdom_id, $role];
            } else {
                return false; // the global grant: only an ORK admin covers it
            }
        }
        $this->db->Clear();
        $this->db->id = $target_id;
        $rs = $this->db->DataSet('SELECT park_id, kingdom_id, role FROM ' . DB_PREFIX . 'officer WHERE mundane_id = :id');
        if (!$this->query_ok($rs)) {
            return false;
        }
        while ($rs && $rs->Next()) {
            $role = in_array((string)$rs->role, ['Monarch', 'Regent', 'Prime Minister'], true) ? AUTH_CREATE : AUTH_EDIT;
            if ((int)$rs->park_id > 0) {
                $needs[] = [AUTH_PARK, (int)$rs->park_id, $role];
            } elseif ((int)$rs->kingdom_id > 0) {
                $needs[] = [AUTH_KINGDOM, (int)$rs->kingdom_id, $role];
            }
        }
        foreach ($needs as [$type, $id, $role]) {
            if (!$auth->HasAuthority($actor_id, $type, $id, $role)) {
                return false;
            }
        }
        return true;
    }

    private function query_ok($rs): bool
    {
        $err = is_object($rs) && isset($rs->__ERROR[0]) ? $rs->__ERROR[0] : null;
        return !(is_array($err) && ($err[1] ?? '00000') !== '00000');
    }

    /** The current username of a player, or null (the credentials route keys the login throttle on it). */
    public function username_of(int $player_id): ?string
    {
        $this->db->Clear();
        $this->db->id = $player_id;
        $rs = $this->db->DataSet('SELECT username FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = :id');
        $this->assert_ok($rs, 'username_of');
        return $rs && $rs->Next() ? (string)$rs->username : null;
    }

    /** Whether a pronoun set exists. */
    public function pronoun_exists(int $pronoun_id): bool
    {
        $this->db->Clear();
        $this->db->id = $pronoun_id;
        $rs = $this->db->DataSet('SELECT pronoun_id FROM ' . DB_PREFIX . 'pronoun WHERE pronoun_id = :id');
        $this->assert_ok($rs, 'pronoun_exists');
        return (bool)($rs && $rs->Next());
    }

    /** UpdatePlayer with every key it reads present: the given ones, everything else null or empty (P3-12). */
    private function call_update(string $token, int $actor_id, int $player_id, array $fields): array
    {
        $auth = Ork3::$Lib->authorization;
        if ($actor_id !== $player_id
            && $auth->HasAuthority($player_id, AUTH_ADMIN, 0, AUTH_EDIT)
            && !$auth->HasAuthority($actor_id, AUTH_ADMIN, 0, AUTH_EDIT)) {
            return NoAuthorization('Only an ORK admin may change an ORK admin.');
        }
        $request = array_fill_keys(array_merge(self::PROFILE_KEYS, [
            'UserName', 'Password', 'Restricted', 'DuesDate', 'DuesSemesters', 'RemoveDues',
        ]), null); // no 'Waivered' key at all: UpdatePlayer runs set_waiver whenever it is present
        foreach (['Image', 'ImageMimeType', 'ImageUrl', 'Heraldry', 'HeraldryMimeType', 'HeraldryUrl', 'Waiver', 'WaiverMimeType', 'WaiverUrl'] as $media) {
            $request[$media] = ''; // never a file, never a URL to fetch (overview 6.3)
        }
        $request = array_merge($request, $fields, ['Token' => $token, 'MundaneId' => $player_id]);
        require_once __DIR__ . '/class.ProfanityFilter.php';
        $player = new Player();
        $r = $player->UpdatePlayer($request);
        if (!is_array($r) || !isset($r['Status']) || is_array($r['Status'])) {
            return ProcessingError();
        }
        if ((int)$r['Status'] === 4 && ($r['Error'] ?? '') === ProfanityFilter::ERROR_MESSAGE) {
            // The domain text trips the API's detail sanitiser ("update the text"), so it is restated here.
            return ['Status' => 4, 'Error' => 'Validation failed', 'Detail' => 'This text contains words that are not allowed; change it and try again.', 'Field' => (string)($r['Detail'] ?? '')];
        }
        if ((int)$r['Status'] === 0) {
            $player->bustPlayerProfileCaches($player_id);
            $player->bustRosterCachesForPlayer($player_id);
        }
        return $r;
    }

    private function assert_ok($rs, string $what): void
    {
        $err = is_object($rs) && isset($rs->__ERROR[0]) ? $rs->__ERROR[0] : null;
        if (is_array($err) && ($err[1] ?? '00000') !== '00000') {
            throw new \RuntimeException('ApiDataPlayers::' . $what . ' failed: SQLSTATE ' . $err[1]);
        }
    }
}

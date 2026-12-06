<?php

/**
 * Bonus-credit READ wrappers for API v2 (orkservice/Api/src/V2/Resources/BonusCreditsReadResource.php, ruling P2-07).
 *
 * The BonusCredit readers (categories, forPlayer, allowance, adoptions, granters, outsideCreditSetting) take no actor
 * and check nothing: the website enforces who may read through controller.BonusCreditAjax.php. Every method here takes
 * the ACTOR (the handler passes $ctx->actorId(), never a request value), applies the same BonusCredit can* predicates
 * the controller uses, and answers one of two FLAT shapes (DomainResult::flat):
 *   - refusal: ['Status' => 5, 'Error' => 'Not authorized.']  (maps to 403)
 *   - missing: ['Status' => -1, 'Error' => ...]               (maps to 404; only after the actor passed the gate where the
 *                                                              controller looks the row up first)
 *   - success: ['Status' => 0, 'Detail' => null, ...rows]
 * Each method quotes the controller lines (orkui/controller/controller.BonusCreditAjax.php) it mirrors. W-22 (Phase 3)
 * reuses these. No SQL here: all reads go through BonusCredit. Public methods have an underscore (gate 5).
 *
 * Phase 4 refusal table (H-02): read_categories, read_category_credits, read_allowance, read_adoptions,
 * read_outside_setting, read_granters, read_player_credits.
 *
 * WRITE wrappers (Phase 3, W-22) follow the reads below. BonusCredit's writers take the actor and check authority
 * themselves (canDefine, canAppoint, canGrantFrom, mayChange); they answer 1 = bad request and 3 = NOT AUTHORIZED. Each
 * wrapper passes `$actor` (the handler's `$ctx->actorId()`), builds the domain request key by key (never SourceType or
 * SourceId, P3-12) and returns the standard flat vocabulary (P3-06): 0; -1 -> 404; 3 -> 409; 4 -> 422 with `Field`;
 * 5 -> 403; 1 -> 500 (logged); `Busy` -> 503. The text map is WRITE_TEXTS / WRITE_PATTERNS (write_code); the drift test
 * ApiDataBonusCreditsWriteMapTest reads every BonusCredit refusal text so a new one cannot turn into a silent 500.
 */
class ApiDataBonusCredits extends Ork3
{
    /** The controller's list size (line 200). One more row is read so the handler can tell the list was cut. */
    public const CATEGORY_CREDITS_CAP = 200;

    public function __construct()
    {
        parent::__construct();
    }

    private function credits(): BonusCredit
    {
        return new BonusCredit();
    }

    private static function refuse(): array
    {
        return ['Status' => 5, 'Error' => 'Not authorized.'];
    }

    private static function missing(string $error): array
    {
        return ['Status' => -1, 'Error' => $error];
    }

    private static function ok(array $rows): array
    {
        return ['Status' => 0, 'Detail' => null] + $rows;
    }

    /**
     * The categories an org offers. Mirrors Controller_BonusCreditAjax::options() (lines 26-72, gates at 34, 44-45, 58):
     *   ork:     is_ork_admin, else 3 (lines 34-36); categories('ork', 0, archived).
     *   kingdom: can_define OR can_grant_in_kingdom, else 3 (lines 44-47); grantable_categories_in_kingdom with
     *            archived only for a definer (line 50): a granter-only user sees just the credits their rows cover.
     *   park:    can_grant, else 3 (lines 58-60); grantable_categories_for_park (line 61).
     *
     * @return array{Status:int, Items?:list<array<string,mixed>>, Definer?:bool}
     */
    public function read_categories(int $actor, string $scope_type, int $scope_id, bool $archived): array
    {
        $bc = $this->credits();
        if ($actor <= 0) {
            return self::refuse();
        }
        if ($scope_type === 'ork') {
            if (!$bc->isOrkAdmin($actor)) {
                return self::refuse();
            }
            return self::ok(['Items' => $bc->categories('ork', 0, $archived)]);
        }
        if ($scope_type === 'kingdom') {
            $definer = $bc->canDefine($actor, 'kingdom', $scope_id);
            if (!$definer && !$bc->canGrantInKingdom($actor, $scope_id)) {
                return self::refuse();
            }
            return self::ok(['Items' => $bc->grantableCategoriesInKingdom($actor, $scope_id, $definer && $archived)]);
        }
        if ($scope_type === 'park') {
            if (!$bc->canGrant($actor, $scope_id)) {
                return self::refuse();
            }
            return self::ok(['Items' => $bc->grantableCategoriesForPark($actor, $scope_id)]);
        }
        return self::refuse();
    }

    /**
     * Who holds a category's credit. Mirrors Controller_BonusCreditAjax::category_credits() (lines 170-200). The category
     * is looked up first ("Credit not found", lines 173-176), then:
     *   park host:    can_grant(park) AND the category is offered there (categories_for_park), else 3 (lines 189-190);
     *                 the list is the park's players plus what the actor gave to visitors.
     *   kingdom host: can_grant_in_kingdom AND offered (categories_for_kingdom), else 3 (lines 194-195).
     *   neither:      can_define on the category's own scope, else 3 (lines 197-198).
     * The category id is the only thing a refused caller could probe, so existence is not hidden from an actor with no
     * authority: the controller answers "Credit not found" before it checks authority; the API does the same only for
     * ids that do not exist, and 403 otherwise.
     *
     * @return array{Status:int, Category?:array<string,mixed>, Items?:list<array<string,mixed>>}
     */
    public function read_category_credits(int $actor, int $category_id, int $park_id, int $kingdom_id): array
    {
        $bc = $this->credits();
        if ($actor <= 0) {
            return self::refuse();
        }
        $category = $bc->category($category_id);
        if ($category === null) {
            return self::missing('Credit not found.');
        }
        $offered = static function (array $list) use ($category): bool {
            foreach ($list as $rs) {
                if ($rs['CategoryId'] === $category['CategoryId']) {
                    return true;
                }
            }
            return false;
        };
        if ($park_id > 0) {
            if (!$bc->canGrant($actor, $park_id) || !$offered($bc->categoriesForPark($park_id))) {
                return self::refuse();
            }
        } elseif ($kingdom_id > 0) {
            if (!$bc->canGrantInKingdom($actor, $kingdom_id) || !$offered($bc->categoriesForKingdom($kingdom_id, true))) {
                return self::refuse();
            }
        } elseif (!$bc->canDefine($actor, $category['ScopeType'], $category['ScopeId'])) {
            return self::refuse();
        }
        return self::ok(['Category' => $category, 'Items' => $bc->forCategory($category['CategoryId'], max(0, $park_id), self::CATEGORY_CREDITS_CAP + 1, max(0, $kingdom_id), $actor)]);
    }

    /**
     * How much of a category's allowance a player has left. Mirrors Controller_BonusCreditAjax::allowance() (lines 222-251):
     *   unknown category: not found (lines 230-233), checked before authority as the controller does;
     *   a host page named (host_type park|kingdom with a valid id): the category must be offered at the host's kingdom
     *     (offered_at) AND can_grant_from the host (lines 236-240);
     *   no host: the player's home park must exist AND (can_grant_for_defining_kingdom OR can_grant on that park)
     *     (lines 241-246);
     *   otherwise 3.
     * The player's home park is read through ApiFacts::player_scope (the same mundane.park_id Player::player_info reads).
     *
     * @return array{Status:int, Allowance?:array<string,mixed>}
     */
    public function read_allowance(int $actor, int $category_id, int $player_id, string $host_type, int $host_id): array
    {
        $bc = $this->credits();
        if ($actor <= 0) {
            return self::refuse();
        }
        $category = $bc->category($category_id);
        if ($category === null) {
            return self::missing('Unknown credit.');
        }
        if (in_array($host_type, ['park', 'kingdom'], true) && valid_id($host_id)) {
            $hostKingdom = $host_type === 'park' ? $bc->parkKingdom($host_id) : $host_id;
            $ok = $bc->offeredAt($hostKingdom, $category) && $bc->canGrantFrom($actor, $host_type, $host_id, $category);
        } else {
            $scope = (new ApiFacts())->player_scope($player_id);
            $parkId = $scope === null ? 0 : (int) $scope['park_id'];
            $ok = $parkId > 0 && ($bc->canGrantForDefiningKingdom($actor, $category) || $bc->canGrant($actor, $parkId));
        }
        if (!$ok) {
            return self::refuse();
        }
        return self::ok(['Allowance' => $bc->allowance($category_id, $player_id)]);
    }

    /**
     * The kingdoms that adopted an Amtgard-wide category. Mirrors Controller_BonusCreditAjax::adoptions() (lines 108-114):
     * ORK admins only (is_ork_admin, else 3). The controller does not look the category up; the API answers 404 for an
     * unknown id AFTER the admin check, so a non-admin never learns whether a category exists.
     *
     * @return array{Status:int, Items?:list<array<string,mixed>>}
     */
    public function read_adoptions(int $actor, int $category_id): array
    {
        $bc = $this->credits();
        if ($actor <= 0 || !$bc->isOrkAdmin($actor)) {
            return self::refuse();
        }
        if ($bc->category($category_id) === null) {
            return self::missing('Credit not found.');
        }
        return self::ok(['Items' => $bc->adoptions($category_id)]);
    }

    /**
     * A kingdom's outside-credit setting. Mirrors Controller_BonusCreditAjax::options() for a kingdom (lines 44-45, 53-54):
     * the setting travels with the modal, which opens only for can_define OR can_grant_in_kingdom, else 3.
     *
     * @return array{Status:int, Setting?:array<string,mixed>}
     */
    public function read_outside_setting(int $actor, int $kingdom_id): array
    {
        $bc = $this->credits();
        if ($actor <= 0 || (!$bc->canDefine($actor, 'kingdom', $kingdom_id) && !$bc->canGrantInKingdom($actor, $kingdom_id))) {
            return self::refuse();
        }
        return self::ok(['Setting' => $bc->outsideCreditSetting($kingdom_id)]);
    }

    /**
     * A kingdom's granters. Mirrors Controller_BonusCreditAjax::options() for a kingdom (line 51-52): granters are read only
     * when can_appoint (CREATE on the kingdom, ADMIN passes, EDIT does not, a granter cannot), else the website sends none.
     * The API refuses (403) where the website sends an empty list.
     *
     * @return array{Status:int, Items?:list<array<string,mixed>>}
     */
    public function read_granters(int $actor, int $kingdom_id): array
    {
        $bc = $this->credits();
        if ($actor <= 0 || !$bc->canAppoint($actor, $kingdom_id)) {
            return self::refuse();
        }
        return self::ok(['Items' => $bc->granters($kingdom_id)]);
    }

    /**
     * A player's bonus credits. Mirrors Controller_BonusCreditAjax::player() (lines 276-290): the player themself, or an actor who
     * can_grant at the player's home park (a park with EDIT, a kingdom officer above it, or a granter of the park's kingdom or one
     * above it), else 3. Revoked credits are an officer's view: the controller silently ignores the flag for the player, the API
     * refuses it (403) so the caller learns it was not honoured. The home park comes from ApiFacts::player_scope (the same
     * mundane.park_id Player::player_info reads); a player with no home park has no officer.
     *
     * @return array{Status:int, Items?:list<array<string,mixed>>}
     */
    public function read_player_credits(int $actor, int $player_id, bool $include_revoked): array
    {
        $bc = $this->credits();
        if ($actor <= 0 || $player_id <= 0) {
            return self::refuse();
        }
        $scope = (new ApiFacts())->player_scope($player_id);
        $parkId = $scope === null ? 0 : (int) $scope['park_id'];
        $officer = $parkId > 0 && $bc->canGrant($actor, $parkId);
        if ($actor !== $player_id && !$officer) {
            return self::refuse();
        }
        if ($include_revoked && !$officer) {
            return self::refuse();
        }
        return self::ok(['Items' => $bc->forPlayer($player_id, $include_revoked)]);
    }

    // -----------------------------------------------------------------------------------------------------------------
    // Writes (Phase 3, W-22)
    // -----------------------------------------------------------------------------------------------------------------

    /** Seconds a write waits for the per-player, per-category lock before answering 503. */
    public const LOCK_WAIT = 5;

    /** Retry-After (seconds) on that 503. */
    public const BUSY_RETRY_AFTER = 2;

    /**
     * BonusCredit's status-1 texts, classified: [standard status, the input it is about]. Status 3 (not authorized) is
     * always 403, and every "Could not ..." text is a server fault (500). A wrapper may override a text for its own
     * call (`That Kingdom does not exist.` is a body field on create, the path on the kingdom routes).
     */
    public const WRITE_TEXTS = [
        // shared
        'That Kingdom does not exist.' => [-1, null],
        'Credit not found.' => [-1, null],
        'Player not found.' => [-1, null],
        // createCategory
        'Credits are defined by a Kingdom or Amtgard-wide; choose which.' => [4, 'body.scope_type'],
        'Give the credit a name (up to 100 characters).' => [4, 'body.name'],
        'This Kingdom already has a credit with that name.' => [3, null],
        // unreachable: the wrapper never sends a source (P3-12), so these would be a fault
        'Bad credit source.' => [1, null],
        'Bad credit source id.' => [1, null],
        'That source already has a credit set up for this Kingdom.' => [1, null],
        // adopt / withdraw
        'That is not an Amtgard-wide credit.' => [-1, null],
        'That credit is archived and cannot be adopted.' => [3, null],
        // addGranter
        'That credit is not one of this Kingdom\'s (an Amtgard-wide credit must be adopted first).' => [4, 'body.bonus_credit_category_id'],
        // grant / update
        'Choose what the credit is for.' => [4, 'body.bonus_credit_category_id'],
        'That credit is no longer offered.' => [3, null],
        'Choose an active class for the credit.' => [4, 'body.class_id'],
        'This credit has no usable amount; ask a Kingdom officer to fix it.' => [3, null],
        'That date is not usable: use YYYY-MM-DD, not in the future.' => [4, 'body.date'],
        'That credit was removed; grant it again instead.' => [3, null],
        'This credit\'s category no longer exists; remove the credit and grant another.' => [3, null],
    ];

    /** BonusCredit's status-1 texts built at run time (they name the player, category or amount). First match wins. */
    public const WRITE_PATTERNS = [
        '/ already has the full /' => [3, null],
        '/^Default credits must be between /' => [4, 'body.default_credits'],
        '/^Credits must be between 0\.25 and /' => [4, 'body.credits'],
        '/^A single grant of /' => [4, 'body.credits'],
        '/ left to give\.$/' => [4, 'body.credits'],
        '/; this one can be at most /' => [4, 'body.credits'],
    ];

    /** The wrapper's own refusal when an automated source owns the archived category a create would bring back. */
    public const SOURCE_NAME_TAKEN = 'An archived credit with that name belongs to an automated source (a survey); choose another name.';

    /**
     * The wrapper's own refusal of a hand-made change to a category an automated source owns (W-22 fix round 1, I-1):
     * grant, archive, restore, a credit's class or amount, a granter row. The survey's ledger points at the category and
     * its credits, and the recorded giver is whoever switched the survey's credit on. Revoking stays allowed.
     */
    public const SOURCE_OWNED = 'This credit belongs to an automated source (a survey), which alone grants and changes it.';

    /**
     * The wrapper's own refusal to withdraw a kingdom's adoption of a survey's Amtgard-wide category while the survey's credit
     * is switched on in that kingdom (CL-P3D, W-22 review 2 finding 1): the survey would show credit on and grant nothing.
     */
    public const SOURCE_ADOPTION_IN_USE = 'A survey\'s credit is switched on in this kingdom; switch it off on the survey before withdrawing this credit.';

    /** The wrapper's own refusal of a raise on a credit whose category is archived (fix round 1, M-2). */
    public const ARCHIVED_RAISE = 'This credit\'s category is archived; its amount can be lowered but not raised.';

    /** The wrapper's own refusal of a self-appointment. */
    public const SELF_GRANTER = 'An officer cannot appoint themself as a bonus credit granter.';

    /**
     * The standard status for one BonusCredit result: [status, field]. 3 -> 5 (403); a status-1 text through the
     * overrides, WRITE_TEXTS, then WRITE_PATTERNS; an unknown text, a "Could not ..." text or any other status is 1 (500).
     *
     * @param array<string,array{0:int,1:?string}> $overrides
     * @return array{0:int,1:?string}
     */
    public static function write_code(int $status, string $error, array $overrides = []): array
    {
        if ($status === 0) {
            return [0, null];
        }
        if ($status === 3) {
            return [5, null];
        }
        if ($status !== 1 || str_starts_with($error, 'Could not ')) {
            return [1, null];
        }
        if (isset($overrides[$error])) {
            return $overrides[$error];
        }
        if (isset(self::WRITE_TEXTS[$error])) {
            return self::WRITE_TEXTS[$error];
        }
        foreach (self::WRITE_PATTERNS as $re => $code) {
            if (preg_match($re, $error) === 1) {
                return $code;
            }
        }
        return [1, null];
    }

    /** The named lock that serialises every grant and amount change of one category for one player (RT-22, closed for API calls). */
    public static function credit_lock_name(int $category_id, int $player_id): string
    {
        return ApiNamedLock::lock_name('bonus-credit:' . $category_id . ':' . $player_id);
    }

    /** A fresh BonusCredit for a write. A seam: tests override it to make a domain call fail. */
    protected function write_domain(): BonusCredit
    {
        return new BonusCredit();
    }

    /**
     * A BonusCredit result in the standard flat vocabulary (the success payload is kept as the domain returned it).
     *
     * @param array<string,array{0:int,1:?string}> $overrides
     * @return array<string,mixed>
     */
    private function write_std(mixed $r, array $overrides = []): array
    {
        if (!is_array($r) || !isset($r['Status']) || is_array($r['Status'])) {
            error_log('ApiDataBonusCredits: the BonusCredit domain returned no status.');
            return ['Status' => 1, 'Error' => ''];
        }
        $status = (int)$r['Status'];
        $error = (string)($r['Error'] ?? '');
        if ($status === 0) {
            unset($r['Status'], $r['Error']);
            return ['Status' => 0, 'Error' => ''] + $r;
        }
        [$code, $field] = self::write_code($status, $error, $overrides);
        if ($code === 1) {
            error_log('ApiDataBonusCredits: the BonusCredit domain failed: ' . substr($error, 0, 200));
            return ['Status' => 1, 'Error' => $error];
        }
        $out = ['Status' => $code, 'Error' => $error, 'Detail' => $error];
        if ($field !== null) {
            $out['Field'] = $field;
        }
        return $out;
    }

    /** True for a category an automated source owns (a survey's): system-only through the API (I-1). */
    private static function source_owned(?array $category): bool
    {
        return $category !== null && (string)($category['SourceType'] ?? BonusCredit::SOURCE_MANUAL) !== BonusCredit::SOURCE_MANUAL;
    }

    private static function source_conflict(): array
    {
        return ['Status' => 3, 'Error' => self::SOURCE_OWNED, 'Detail' => self::SOURCE_OWNED];
    }

    /** One category of a scope by its (whitespace-collapsed) name, live or archived, compared as the domain compares it. */
    private function category_named(string $scope_type, int $scope_id, string $name): ?array
    {
        $this->db->Clear();
        $this->db->st = $scope_type;
        $this->db->sid = $scope_id;
        $this->db->nm = $name;
        $rs = $this->db->DataSet('SELECT category_id, source_type, archived_at FROM ' . DB_PREFIX . 'bonus_credit_category WHERE scope_type = :st AND scope_id = :sid AND name = :nm LIMIT 1');
        $this->check($rs, 'category_named');
        return ($rs && $rs->Next()) ? $rs->CurrentFieldSet() : null;
    }

    private function check(mixed $rs, string $what): void
    {
        $err = is_object($rs) && isset($rs->__ERROR[0]) ? $rs->__ERROR[0] : null;
        if (is_array($err) && ($err[1] ?? '00000') !== '00000') {
            throw new \RuntimeException('ApiDataBonusCredits::' . $what . ' failed: SQLSTATE ' . $err[1]);
        }
    }

    /**
     * BonusCredit::createCategory (Controller_BonusCreditAjax::category_create). CREATE on the kingdom, or an ORK admin
     * for an Amtgard-wide category (canDefine), checked here first so a refused caller learns nothing about the names a
     * kingdom holds. The source is never sent (P3-12), so the category is always `manual`. The same name as an archived
     * category brings that one back (Restored), with the description, amount and repeatable flag given; but an archived
     * category an automated source owns (a survey's) is never brought back or changed this way (409), so a source's
     * category cannot be re-minted by hand.
     *
     * @return array<string,mixed> on success CategoryId, Category, Restored
     */
    public function create_category(int $actor, string $scope_type, int $scope_id, string $name, string $description, float $default_credits, bool $repeatable): array
    {
        $bc = $this->write_domain();
        $scope_id = $scope_type === 'ork' ? 0 : $scope_id;
        if ($actor <= 0 || !in_array($scope_type, ['ork', 'kingdom'], true) || !$bc->canDefine($actor, $scope_type, $scope_id)) {
            return self::refuse();
        }
        $same = $this->category_named($scope_type, $scope_id, trim((string)preg_replace('/\s+/', ' ', $name)));
        if ($same !== null && (string)$same['source_type'] !== BonusCredit::SOURCE_MANUAL && !empty($same['archived_at'])) {
            return ['Status' => 3, 'Error' => self::SOURCE_NAME_TAKEN, 'Detail' => self::SOURCE_NAME_TAKEN];
        }
        $r = $this->write_std($bc->createCategory($actor, [
            'ScopeType' => $scope_type,
            'ScopeId' => $scope_id,
            'Name' => $name,
            'Description' => $description,
            'DefaultCredits' => $default_credits,
            'Repeatable' => $repeatable ? 1 : 0,
        ]), ['That Kingdom does not exist.' => [4, 'body.scope_id']]);
        if ($r['Status'] === 0) {
            $r['Restored'] = !empty($r['Restored']);
        }
        return $r;
    }

    /**
     * BonusCredit::archiveCategory / restoreCategory (category_archive, category_restore): CREATE on the defining kingdom,
     * an ORK admin for an Amtgard-wide one. Idempotent. An unknown id is 404 to anyone (the domain looks it up first;
     * category ids are enumerable on the reads too, catalog section 18).
     *
     * @return array<string,mixed> on success CategoryId, Category
     */
    public function set_category_archived(int $actor, int $category_id, bool $archived): array
    {
        if ($actor <= 0) {
            return self::refuse();
        }
        $bc = $this->write_domain();
        $category = $bc->category($category_id);
        // Authority first (the domain's own canDefine), so a refused caller gets 403 for a source's category too.
        if ($category !== null && $bc->canDefine($actor, $category['ScopeType'], $category['ScopeId']) && self::source_owned($category)) {
            return self::source_conflict();
        }
        return $this->write_std($archived ? $bc->archiveCategory($actor, $category_id) : $bc->restoreCategory($actor, $category_id));
    }

    /**
     * May the actor change this kingdom's adoptions or outside-credit setting? Kingdom CREATE, or an ORK admin on its
     * behalf (BonusCredit::setAdopted and setAcceptsOutside ask the same), checked first so a refused caller learns
     * nothing about a category or kingdom.
     */
    private function may_speak_for(BonusCredit $bc, int $actor, int $kingdom_id): bool
    {
        return $actor > 0 && ($bc->canAppoint($actor, $kingdom_id) || $bc->isOrkAdmin($actor));
    }

    /**
     * BonusCredit::adopt / withdraw (Controller_BonusCreditAjax::adopt, withdraw): an Amtgard-wide category for a kingdom.
     * Idempotent both ways; credits already granted stay on withdrawal. Only an Amtgard-wide category can be adopted: a
     * kingdom's own category (this one's or another's) is 404, as is an unknown id; an archived one cannot be adopted (409).
     *
     * @return array<string,mixed> on success Adopted
     */
    public function set_adoption(int $actor, int $kingdom_id, int $category_id, bool $adopt): array
    {
        $bc = $this->write_domain();
        if (!$this->may_speak_for($bc, $actor, $kingdom_id)) {
            return self::refuse();
        }
        if (!$adopt) {
            $category = $bc->category($category_id);
            if ($category !== null && $category['ScopeType'] === 'ork' && self::source_owned($category) && $this->survey_credit_on_in($category_id, $kingdom_id)) {
                return ['Status' => 3, 'Error' => self::SOURCE_ADOPTION_IN_USE, 'Detail' => self::SOURCE_ADOPTION_IN_USE];
            }
        }
        return $this->write_std($adopt ? $bc->adopt($actor, $category_id, $kingdom_id) : $bc->withdraw($actor, $category_id, $kingdom_id));
    }

    /**
     * Is the credit of the survey that owns this category switched on in the kingdom: the kingdom's own switch, or one of its
     * parks' (whose switch needs the kingdom's adoption)? A switch is on while `disabled_at` is empty (SurveyCredit::isOn).
     */
    private function survey_credit_on_in(int $category_id, int $kingdom_id): bool
    {
        $this->db->Clear();
        $this->db->cat = $category_id;
        $this->db->k = $kingdom_id;
        $this->db->k2 = $kingdom_id;
        $rs = $this->db->DataSet(
            'SELECT c.credit_id FROM ' . DB_PREFIX . 'survey s JOIN ' . DB_PREFIX . 'survey_credit c ON c.survey_id = s.survey_id'
            . ' LEFT JOIN ' . DB_PREFIX . "park p ON c.grantor_type = 'park' AND p.park_id = c.grantor_id"
            . " WHERE s.bonus_category_id = :cat AND (c.disabled_at IS NULL OR c.disabled_at = '0000-00-00 00:00:00')"
            . " AND ((c.grantor_type = 'kingdom' AND c.grantor_id = :k) OR (c.grantor_type = 'park' AND p.kingdom_id = :k2)) LIMIT 1"
        );
        $this->check($rs, 'survey_credit_on_in');
        return (bool)($rs && $rs->Next());
    }

    /**
     * BonusCredit::setAcceptsOutside (outside_set): whether other kingdoms' credits may reach this kingdom's players. A no-op
     * when the answer already applies. Reads back what the website reads back (outsideCreditSetting).
     *
     * @return array<string,mixed> on success AcceptsOutside, Setting
     */
    public function set_outside_setting(int $actor, int $kingdom_id, bool $accept): array
    {
        $bc = $this->write_domain();
        if (!$this->may_speak_for($bc, $actor, $kingdom_id)) {
            return self::refuse();
        }
        $r = $this->write_std($bc->setAcceptsOutside($actor, $kingdom_id, $accept));
        if ($r['Status'] === 0) {
            $r['Setting'] = $bc->outsideCreditSetting($kingdom_id);
        }
        return $r;
    }

    /**
     * BonusCredit::addGranter (granter_add): name a player who may hand out the kingdom's credits (every credit, or one
     * of its own or adopted categories) without a kingdom authorization. Kingdom CREATE (canAppoint), checked first.
     * Stricter than the website: an officer may not appoint themself (5), since a granter row outlives the office and
     * gives its holder nothing they hold while in office. Idempotent: an appointment that already applies (the same row,
     * or a per-credit one under an all-credits row) returns the existing row with Created false.
     *
     * @return array<string,mixed> on success Granter (the row that covers the request), Created
     */
    public function add_granter(int $actor, int $kingdom_id, int $player_id, int $category_id): array
    {
        $bc = $this->write_domain();
        if ($actor <= 0 || !$bc->canAppoint($actor, $kingdom_id)) {
            return self::refuse();
        }
        if ($player_id === $actor) {
            return ['Status' => 5, 'Error' => self::SELF_GRANTER];
        }
        if ($category_id > 0) {
            // Only a category the domain would accept here (the kingdom's own, or an adopted Amtgard-wide one) is told
            // apart as a source's; any other keeps the domain's 422, so another kingdom's survey stays untold.
            $category = $bc->category($category_id);
            $own = $category !== null && $category['ScopeType'] === 'kingdom' && (int)$category['ScopeId'] === $kingdom_id;
            $adopted = $category !== null && $category['ScopeType'] === 'ork' && $bc->isAdoptedIn($category_id, $bc->kingdomAncestry($kingdom_id));
            if (($own || $adopted) && self::source_owned($category)) {
                return self::source_conflict();
            }
        }
        $before = array_column($bc->granters($kingdom_id), 'GranterId');
        $r = $this->write_std($bc->addGranter($actor, $kingdom_id, $player_id, $category_id), ['Player not found.' => [4, 'body.player_id']]);
        if ($r['Status'] !== 0) {
            return $r;
        }
        $exact = null;
        $all = null;
        foreach ((array)($r['Granters'] ?? []) as $g) {
            if ((int)$g['MundaneId'] !== $player_id) {
                continue;
            }
            if ((int)$g['CategoryId'] === max(0, $category_id)) {
                $exact = $g;
            } elseif (!empty($g['AllCredits'])) {
                $all = $g;
            }
        }
        $row = $exact ?? $all;
        if ($row === null) {
            error_log('ApiDataBonusCredits: addGranter succeeded but the row cannot be read back.');
            return ['Status' => 1, 'Error' => ''];
        }
        unset($r['Granters']);
        return $r + ['Granter' => $row, 'Created' => !in_array((int)$row['GranterId'], array_map('intval', $before), true)];
    }

    /**
     * BonusCredit::removeGranter (granter_remove). Kingdom CREATE (canAppoint), checked first; the route's policy has
     * already proved the row belongs to the path's kingdom (`bonus_granter` fact, P3-05). Idempotent.
     *
     * @return array<string,mixed>
     */
    public function remove_granter(int $actor, int $kingdom_id, int $granter_id): array
    {
        $bc = $this->write_domain();
        if ($actor <= 0 || !$bc->canAppoint($actor, $kingdom_id)) {
            return self::refuse();
        }
        $r = $this->write_std($bc->removeGranter($actor, $kingdom_id, $granter_id));
        unset($r['Granters']);
        return $r;
    }

    /**
     * BonusCredit::mayChangeCredit, the one rule revoke() and update() apply (the giver, an officer or covering granter
     * over the player's own park, or the defining kingdom's people for a credit that crossed kingdoms), asked before
     * the domain tells a revoked or archived state (M-1). One rule, one path: the domain's own public predicate (CL-P3D;
     * it replaced a closure bound into the private mayChange).
     *
     * @param array<string,mixed> $row BonusCredit::credit()
     */
    private function may_change(BonusCredit $bc, int $actor, array $row): bool
    {
        return $actor > 0 && $bc->mayChangeCredit($actor, $row);
    }

    /** Seconds to wait for the credit lock. A seam: tests shorten it. */
    protected function lock_wait(): int
    {
        return self::LOCK_WAIT;
    }

    /**
     * Runs $write under the per-player, per-category named lock, or answers Busy when the lock is not granted in time.
     * Every API grant and amount change of one category for one player is serialised, so the allowance check inside
     * BonusCredit (a read, then an insert or update, with no lock of its own) cannot pass twice for one remaining
     * amount (RT-22 closed for API callers; a website grant racing an API one is still the domain's race).
     *
     * @param callable(): array<string,mixed> $write
     * @return array<string,mixed>
     */
    private function under_credit_lock(int $category_id, int $player_id, callable $write): array
    {
        $name = self::credit_lock_name($category_id, $player_id);
        $lock = new ApiNamedLock();
        if (!$lock->acquire_lock($name, $this->lock_wait())) {
            return ['Status' => 1, 'Error' => 'busy', 'Busy' => true];
        }
        try {
            return $write();
        } finally {
            $lock->release_all([$name]);
        }
    }

    /**
     * BonusCredit::grant (Controller_BonusCreditAjax::grant). The domain decides who may grant (canGrantFrom on the host
     * page: the park or kingdom named by $host_type/$host_id, or the player's home park when none is named), whether the
     * credit is offered there, whether it may reach the player (the category's kingdom family, else only when the
     * player's kingdom accepts outside credits; an Amtgard-wide one only where adopted), the class, the date (not in the
     * future) and the allowance. The request is built key by key; no "by whom" key exists (the giver is $actor).
     * $credits null takes what is left of the allowance; $date null is today.
     *
     * @return array<string,mixed> on success BonusCreditId, Credit, Remaining
     */
    public function grant_credit(int $actor, int $player_id, int $category_id, int $class_id, ?float $credits, ?string $date, string $note, string $host_type, int $host_id): array
    {
        if ($actor <= 0) {
            return self::refuse();
        }
        $bc = $this->write_domain();
        $req = ['MundaneId' => $player_id, 'ClassId' => $class_id, 'CategoryId' => $category_id, 'Note' => $note];
        if ($credits !== null) {
            $req['Credits'] = $credits;
        }
        if ($date !== null) {
            $req['Date'] = $date;
        }
        if ($host_type !== '') {
            $req['HostType'] = $host_type;
            $req['HostId'] = $host_id;
        }
        if (Legend::isLegend($player_id)) {
            // The domain refuses a Legend first, for everyone (403, Legend::REFUSED; the flag is public): let it, so the
            // pre-gate below never answers a Legend with a source's 409 (CL-P3D, W-22 review 2 finding 3). Nothing is written.
            return $this->write_std($bc->grant($actor, $req));
        }
        $category = $bc->category($category_id);
        if ($category !== null) {
            // Authority first, with the domain's own predicates (offeredAt + canGrantFrom on the host page, the player's
            // home park when none is named), so a caller without it gets 403 whatever the category's state (M-1).
            // The host default repeats BonusCredit::grant's (a named park or kingdom page, else the player's home park). The two
            // agree only because the route's schema already refuses the domain's invalid-host fallback (`scope_type` is an enum
            // of park|kingdom and `scope_id` has minimum 1): change one, change both.
            $hostType = $host_type;
            $hostId = $host_id;
            if ($hostType === '') {
                $scope = (new ApiFacts())->player_scope($player_id);
                $hostType = 'park';
                $hostId = $scope === null ? 0 : (int)$scope['park_id'];
            }
            if ($hostId <= 0) {
                return self::refuse(); // no page and no home park: the domain refuses this too (403)
            }
            $hostKingdom = $hostType === 'park' ? $bc->parkKingdom($hostId) : $hostId;
            if (!$bc->offeredAt($hostKingdom, $category) || !$bc->canGrantFrom($actor, $hostType, $hostId, $category)) {
                return self::refuse();
            }
            if (self::source_owned($category)) {
                return self::source_conflict();
            }
        }
        return $this->under_credit_lock($category_id, $player_id, fn (): array => $this->write_std($bc->grant($actor, $req)));
    }

    /**
     * BonusCredit::update (Controller_BonusCreditAjax::update): a live credit's class or amount, nothing else (its date,
     * note, category and player stay; a credit for something else is a new grant). Who may: the officers over the
     * player's own park, the defining kingdom's people for a credit that crossed into another kingdom, or whoever gave it,
     * for as long as it lives (mayChange, RT-25). The amount stays within the allowance with this credit's own amount not
     * counted. An absent field is unchanged; nothing to change answers Changed false. Serialised with grants of the same
     * category for the same player (the category and player of a credit never change, so the early read only picks the
     * lock; the domain re-reads everything under it).
     *
     * @return array<string,mixed> on success BonusCreditId, Credit, Changed, Remaining
     */
    public function update_credit(int $actor, int $credit_id, ?int $class_id, ?float $credits): array
    {
        if ($actor <= 0) {
            return self::refuse();
        }
        $bc = $this->write_domain();
        $row = $bc->credit($credit_id);
        if ($row === null) {
            return self::missing('Credit not found.');
        }
        if (!$this->may_change($bc, $actor, $row)) {
            return self::refuse(); // before any revoked or archived state is told (M-1)
        }
        $req = [];
        if ($class_id !== null) {
            $req['ClassId'] = $class_id;
        }
        if ($credits !== null) {
            $req['Credits'] = $credits;
        }
        return $this->under_credit_lock((int)$row['CategoryId'], (int)$row['MundaneId'], function () use ($bc, $actor, $credit_id, $credits, $req): array {
            // Re-read under the lock: the credit and its category decide (wave 3C lesson).
            $now = $bc->credit($credit_id);
            if ($now === null) {
                return self::missing('Credit not found.');
            }
            $category = $bc->category((int)$now['CategoryId']);
            if (self::source_owned($category)) {
                return self::source_conflict();
            }
            if ($category !== null && $category['ArchivedAt'] !== null && $now['RevokedAt'] === null
                && $credits !== null && $credits > (float)$now['Credits'] + 0.0001) {
                return ['Status' => 3, 'Error' => self::ARCHIVED_RAISE, 'Detail' => self::ARCHIVED_RAISE];
            }
            return $this->write_std($bc->update($actor, $credit_id, $req));
        });
    }

    /**
     * BonusCredit::revoke (Controller_BonusCreditAjax::revoke): the same people who may change it (mayChange, RT-25), and
     * a Legend's credit only by those who may manage the Legend. Idempotent: revoking a revoked credit changes nothing.
     *
     * @return array<string,mixed> on success BonusCreditId
     */
    public function revoke_credit(int $actor, int $credit_id, string $note): array
    {
        if ($actor <= 0) {
            return self::refuse();
        }
        return $this->write_std($this->write_domain()->revoke($actor, $credit_id, $note));
    }
}

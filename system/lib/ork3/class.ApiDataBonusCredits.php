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
}

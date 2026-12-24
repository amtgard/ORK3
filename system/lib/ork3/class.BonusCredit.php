<?php

/**
 * Bonus credits: class credits that are NOT attendance.
 *
 * A credit in the ORK has always been an attendance row, and everything that
 * counts attendance (voting eligibility, park and kingdom tallies, the recap,
 * the explorers) reads that table. A bonus credit is "a credit for filling in
 * the survey" or "a credit for being purple": it counts toward the player's
 * class levels and nowhere else. So it lives in its own tables, and the ONLY
 * reader of the credits is Player::GetPlayerClasses(), which folds them in
 * next to the class-reconciliation offset. Nothing that counts attendance can
 * see them.
 *
 * A credit is granted FOR a category: the named thing an officer picks in the
 * Bonus Credits modal. Categories are defined at KINGDOM level (a principality
 * counts as a kingdom) or AMTGARD-WIDE (scope 'ork', by ORK admins); parks do
 * not create them, they hand them out. An Amtgard-wide credit reaches a
 * kingdom only once that kingdom ADOPTS it (kingdom CREATE, or an ORK admin on
 * its behalf; both audited); a parent's adoption covers its principalities.
 *
 * Authority is kingdom-gated at both ends. Creating, archiving or restoring
 * a category needs CREATE on its kingdom (admin-level). Granting one needs EDIT on the
 * player's park (the test entering attendance needs; kingdom officers hold it
 * for every park in their kingdom) AND the player's home must lie inside the
 * category's kingdom or one of its principalities. So a Kingdom A officer
 * cannot credit a Kingdom B player, a park can only credit its own, and an
 * ORK-wide survey becomes a per-kingdom decision.
 *
 * The one exception is a kingdom that ACCEPTS OUTSIDE CREDITS
 * (ork_bonus_credit_kingdom_setting, a yes/no per kingdom; a parent's yes covers
 * its principalities). Then an officer or granter of the kingdom that defined
 * a category may grant it, from that kingdom's own page, to a player whose home
 * is in the accepting kingdom. The receiving kingdom's own officers still cannot
 * hand out another kingdom's credit, a park page still credits its own members
 * only, and Amtgard-wide credits are untouched (adoption governs those). Only
 * kingdom CREATE, or an ORK admin on the kingdom's behalf, flips the setting;
 * both are audited.
 *
 * A kingdom can also name GRANTERS (ork_bonus_credit_granter, modelled on the
 * qualification tests' manager list): people who may grant and remove credits
 * anywhere in that kingdom without holding a kingdom authorization row, so the
 * person running a survey need not be given kingdom EDIT. A granter holds the
 * EDIT-level powers only: they cannot define, archive or restore a credit, and
 * cannot appoint other granters. A granter row covers either every credit of
 * the kingdom (category_id 0, the default) or one specific credit, so the person
 * running a survey can be limited to that survey's credit. Only kingdom CREATE
 * appoints or removes one.
 *
 * Every officer check here goes through AuthorizationGate::checkPermissionOrAuthority
 * with the legacy role it always had, so the authority rows above keep working and RBAC
 * roles are added beside them: global.bonus_credit.manage (Amtgard-wide credits),
 * kingdom.bonus_credit.define (kingdom CREATE: define, appoint granters, adopt, the
 * outside-credit setting), kingdom.bonus_credit.grant (kingdom EDIT) and
 * park.bonus_credit.grant (park EDIT). The granter list is not a role and stays.
 *
 * A category is granted once per player unless marked repeatable. An automated
 * source (a survey) is a category with source_type/source_id set, so "once per
 * survey" is the same rule.
 *
 * startup.php instantiates every class in this directory, so
 * Ork3::$Lib->bonuscredit exists. What keeps these methods, which take a caller
 * uid and not a token, off the JSON gateway is the explicit class list in
 * orkservice/Json/index.php, where BonusCredit must never be added. Callers reach
 * it through Model_BonusCredit.
 *
 * Envelope: ['Status' => 0, ...] ok; 1 bad request; 3 not authorized.
 */
class BonusCredit
{
    public const SOURCE_MANUAL = 'manual';

    /** The most one grant may be worth; a level is 10+ credits, so this is a hard cap on fat fingers. */
    public const MAX_CREDITS = 10.0;

    /** Nothing in the ORK predates this. */
    private const EARLIEST_DATE = '1983-01-01';

    private $db;

    public function __construct()
    {
        global $DB;
        $this->db = $DB;
    }

    // -----------------------------------------------------------------------
    // Authority and coverage
    // -----------------------------------------------------------------------

    /** May $uid run Amtgard-wide credits? An unscoped admin row, or global.bonus_credit.manage. */
    public function isOrkAdmin(int $uid): bool
    {
        return $uid > 0 && Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($uid, 'global.bonus_credit.manage', 'global', 0, AUTH_ADMIN);
    }

    /**
     * Kingdom EDIT-level grant power: kingdom EDIT, or kingdom.bonus_credit.grant on it.
     * Granter rows are a separate question (isGranter) and callers ask it themselves.
     */
    private function holdsKingdomGrant(int $uid, int $kingdomId): bool
    {
        return valid_id($kingdomId)
            && Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($uid, 'kingdom.bonus_credit.grant', 'kingdom', $kingdomId, AUTH_EDIT);
    }

    /**
     * Park EDIT-level grant power: park EDIT (which kingdom EDIT satisfies), or
     * park.bonus_credit.grant on it (a kingdom assignment cascades), or
     * kingdom.bonus_credit.grant on the park's kingdom. The last arm is RBAC only: its
     * legacy half, kingdom EDIT, already passes the park check, but a role carrying only
     * the kingdom key would otherwise give credits from the kingdom page and not from
     * the parks inside it -- a split the legacy rows never had.
     */
    private function holdsParkGrant(int $uid, int $parkId): bool
    {
        if (!valid_id($parkId)) {
            return false;
        }
        if (Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($uid, 'park.bonus_credit.grant', 'park', $parkId, AUTH_EDIT)) {
            return true;
        }
        $kingdomId = $this->parkKingdom($parkId);
        return valid_id($kingdomId)
            && Ork3::$Lib->authorizationgate->checkPermission($uid, 'kingdom.bonus_credit.grant', 'kingdom', $kingdomId);
    }

    /**
     * May $uid appoint or remove this kingdom's granters? CREATE on it (ADMIN passes,
     * EDIT does not), or kingdom.bonus_credit.define. Granters cannot. Defining credits,
     * adopting Amtgard-wide ones and the outside-credit setting all ask this too.
     */
    public function canAppoint(int $uid, int $kingdomId): bool
    {
        if ($uid <= 0 || !valid_id($kingdomId)) {
            return false;
        }
        return Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($uid, 'kingdom.bonus_credit.define', 'kingdom', $kingdomId, AUTH_CREATE);
    }

    /**
     * May $uid define credits for this kingdom? CREATE on it (which ADMIN
     * satisfies, EDIT does not): defining what a credit is worth is an
     * admin-level call, while handing one out is ordinary EDIT work. Granters
     * do not qualify.
     */
    public function canDefine(int $uid, string $scopeType, int $scopeId): bool
    {
        if ($uid <= 0) {
            return false;
        }
        if ($scopeType === 'ork') {
            return $this->isOrkAdmin($uid);
        }
        return $scopeType === 'kingdom' && valid_id($scopeId) && $this->canAppoint($uid, $scopeId);
    }

    /** May $uid hand out credits anywhere in this kingdom? EDIT on it, or a granter of it. The kingdom page's modal opens on this. */
    public function canGrantInKingdom(int $uid, int $kingdomId): bool
    {
        if ($uid <= 0 || !valid_id($kingdomId)) {
            return false;
        }
        return $this->holdsKingdomGrant($uid, $kingdomId)
            || $this->isGranter($uid, $kingdomId);
    }

    /**
     * May $uid hand out credits to this park's players? EDIT on the park, as
     * for attendance (kingdom officers inherit it), or a granter of the park's
     * kingdom or of a kingdom above it.
     */
    public function canGrant(int $uid, int $parkId): bool
    {
        if ($uid <= 0 || !valid_id($parkId)) {
            return false;
        }
        if ($this->holdsParkGrant($uid, $parkId)) {
            return true;
        }
        foreach ($this->kingdomAncestry($this->parkKingdom($parkId)) as $kid) {
            if ($this->isGranter($uid, $kid)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Is $uid a granter for this kingdom? With $categoryId, for that credit in
     * particular: an all-credits row (category_id 0) or a row naming the credit.
     * Without it, any row at all (enough to open the grant tools).
     */
    public function isGranter(int $uid, int $kingdomId, int $categoryId = 0): bool
    {
        if ($uid <= 0 || !valid_id($kingdomId)) {
            return false;
        }
        $this->db->Clear();
        $r = $this->db->DataSet(
            'SELECT 1 AS ok FROM ' . DB_PREFIX . 'bonus_credit_granter
             WHERE kingdom_id = ' . (int) $kingdomId . ' AND mundane_id = ' . (int) $uid
             . ($categoryId > 0 ? ' AND category_id IN (0, ' . (int) $categoryId . ')' : '') . '
             LIMIT 1'
        );
        return (bool) ($r && $r->Next());
    }

    /**
     * May $uid deal in THIS credit for players of THIS park? EDIT on the park,
     * EDIT on the kingdom that defined the credit, or a granter row for that
     * kingdom that covers the credit. Revoking asks this of the player's own
     * park; granting asks canGrantFrom() of the page the grant is made from.
     */
    public function canGrantCategory(int $uid, int $parkId, array $category): bool
    {
        if ($uid <= 0 || !valid_id($parkId)) {
            return false;
        }
        if ($this->holdsParkGrant($uid, $parkId)) {
            return true;
        }
        $rid = (int) ($category['CategoryId'] ?? 0);
        if (($category['ScopeType'] ?? '') === 'kingdom') {
            return $this->holdsKingdomGrant($uid, (int) $category['ScopeId'])
                || $this->isGranter($uid, (int) $category['ScopeId'], $rid);
        }
        if (($category['ScopeType'] ?? '') === 'ork') {
            // A kingdom's granters can be scoped to an adopted Amtgard-wide credit.
            foreach ($this->kingdomAncestry($this->parkKingdom($parkId)) as $kid) {
                if ($this->isGranter($uid, $kid, $rid)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Does $uid speak for the kingdom that DEFINED this kingdom-scope credit?
     * EDIT on that kingdom, EDIT on one of its parks, or a granter row of it
     * that covers the credit. This is what lets a credit cross into a kingdom
     * that accepts outside credits: only the defining kingdom's people (its
     * officers, its parks' officers, its granters) may carry it there.
     */
    public function canGrantForDefiningKingdom(int $uid, array $category): bool
    {
        if ($uid <= 0 || ($category['ScopeType'] ?? '') !== 'kingdom' || !valid_id((int) ($category['ScopeId'] ?? 0))) {
            return false;
        }
        $kingdomId = (int) $category['ScopeId'];
        return $this->holdsKingdomGrant($uid, $kingdomId)
            || $this->isGranter($uid, $kingdomId, (int) ($category['CategoryId'] ?? 0))
            || $this->holdsAParkIn($uid, $this->kingdomFamily($kingdomId));
    }

    /**
     * Does $uid hold park grant power at any park of these kingdoms? A direct park
     * authorization row (EDIT or higher), as a park officer has, or a park-scoped role
     * carrying park.bonus_credit.grant. There is no single scope to hand the gate here,
     * so the legacy arm is read directly and the RBAC arm asks the gate per assigned park.
     */
    private function holdsAParkIn(int $uid, array $kingdomIds): bool
    {
        if ($uid <= 0 || !$kingdomIds) {
            return false;
        }
        $kingdomIds = array_map('intval', $kingdomIds);
        foreach (Ork3::$Lib->rbacservice->GetUserRoles($uid) as $assignment) {
            $pid = (int) ($assignment['ParkId'] ?? 0);
            if ($pid > 0 && in_array($this->parkKingdom($pid), $kingdomIds, true)
                && Ork3::$Lib->authorizationgate->checkPermission($uid, 'park.bonus_credit.grant', 'park', $pid)) {
                return true;
            }
        }
        $this->db->Clear();
        $r = $this->db->DataSet(
            'SELECT 1 AS ok FROM ' . DB_PREFIX . 'authorization a
             JOIN ' . DB_PREFIX . 'park p ON p.park_id = a.park_id
             WHERE a.mundane_id = ' . (int) $uid . ' AND a.park_id > 0
               AND a.role IN (\'' . AUTH_EDIT . '\', \'' . AUTH_CREATE . '\', \'' . AUTH_ADMIN . '\')
               AND p.kingdom_id IN (' . implode(',', array_map('intval', $kingdomIds)) . ')
             LIMIT 1'
        );
        return (bool) ($r && $r->Next());
    }

    /**
     * May $uid hand out THIS credit from THIS page? The same question
     * attendance asks: whoever may sign players in at a park (EDIT on it, which
     * its kingdom's officers inherit) or for a kingdom (EDIT on it) may give the
     * credits that page offers, to whoever is in front of them. The credit's
     * own kingdom's EDIT officers and granters may too, as may a granter of the
     * host's kingdom (or one above it) whose row covers the credit.
     */
    public function canGrantFrom(int $uid, string $hostType, int $hostId, array $category): bool
    {
        if ($uid <= 0 || !valid_id($hostId)) {
            return false;
        }
        if ($hostType === 'park') {
            if ($this->holdsParkGrant($uid, $hostId)) {
                return true;
            }
            $kingdomId = $this->parkKingdom($hostId);
        } elseif ($hostType === 'kingdom') {
            if ($this->holdsKingdomGrant($uid, $hostId)) {
                return true;
            }
            $kingdomId = $hostId;
        } else {
            return false;
        }
        $rid = (int) ($category['CategoryId'] ?? 0);
        if (($category['ScopeType'] ?? '') === 'kingdom' && valid_id((int) ($category['ScopeId'] ?? 0))) {
            if ($this->holdsKingdomGrant($uid, (int) $category['ScopeId'])
                || $this->isGranter($uid, (int) $category['ScopeId'], $rid)) {
                return true;
            }
        }
        foreach ($this->kingdomAncestry($kingdomId) as $kid) {
            if ($this->isGranter($uid, $kid, $rid)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Is this credit on offer in a kingdom (so on its page and its parks'
     * pages)? A kingdom's own credit is offered in it and in every principality
     * under it; an Amtgard-wide one where it, or a kingdom above it, adopted it.
     * The same rule categoriesForKingdom() lists by.
     */
    public function offeredAt(int $kingdomId, array $category): bool
    {
        if (!valid_id($kingdomId)) {
            return false;
        }
        $chain = $this->kingdomAncestry($kingdomId);
        if (($category['ScopeType'] ?? '') === 'kingdom') {
            return in_array((int) ($category['ScopeId'] ?? 0), $chain, true);
        }
        if (($category['ScopeType'] ?? '') === 'ork') {
            return $this->isAdoptedIn((int) ($category['CategoryId'] ?? 0), $chain);
        }
        return false;
    }

    /** The credits $uid may actually grant at this park: all of them with park EDIT, else those their granter rows cover. */
    public function grantableCategoriesForPark(int $uid, int $parkId): array
    {
        $all = $this->categoriesForPark($parkId);
        if ($this->holdsParkGrant($uid, $parkId)) {
            return $all;
        }
        return array_values(array_filter($all, function ($rs) use ($uid, $parkId) {
            return $this->canGrantCategory($uid, $parkId, $rs);
        }));
    }

    /**
     * The credits grantable in a kingdom: its own (archived too on request) plus
     * the Amtgard-wide ones it or a kingdom above it has adopted. All of them
     * with kingdom EDIT, else those $uid's granter rows cover.
     */
    public function grantableCategoriesInKingdom(int $uid, int $kingdomId, bool $includeArchived = false): array
    {
        $all = $this->categoriesForKingdom($kingdomId, $includeArchived);
        if ($this->holdsKingdomGrant($uid, $kingdomId)) {
            return $all;
        }
        return array_values(array_filter($all, function ($rs) use ($uid, $kingdomId) {
            return $this->isGranter($uid, $kingdomId, (int) $rs['CategoryId']);
        }));
    }

    // -----------------------------------------------------------------------
    // Granters
    // -----------------------------------------------------------------------

    /** A kingdom's granters, by persona. */
    public function granters(int $kingdomId): array
    {
        if (!valid_id($kingdomId)) {
            return [];
        }
        $out = [];
        $this->db->Clear();
        $r = $this->db->DataSet(
            'SELECT bm.granter_id, bm.mundane_id, bm.category_id, bm.added_by, bm.added_at, m.persona, p.name AS park_name,
                    a.persona AS added_by_persona, rs.name AS category_name, rs.archived_at AS category_archived_at
             FROM ' . DB_PREFIX . 'bonus_credit_granter bm
             LEFT JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = bm.mundane_id
             LEFT JOIN ' . DB_PREFIX . 'park p ON p.park_id = m.park_id
             LEFT JOIN ' . DB_PREFIX . 'mundane a ON a.mundane_id = bm.added_by
             LEFT JOIN ' . DB_PREFIX . 'bonus_credit_category rs ON rs.category_id = bm.category_id
             WHERE bm.kingdom_id = ' . (int) $kingdomId . '
             ORDER BY m.persona, bm.category_id'
        );
        while ($r && $r->Next()) {
            $out[] = [
                'GranterId'      => (int) $r->granter_id,
                'MundaneId'      => (int) $r->mundane_id,
                'Persona'        => (string) ($r->persona ?? ''),
                'Park'           => (string) ($r->park_name ?? ''),
                'CategoryId'       => (int) $r->category_id,
                'CategoryName'     => (int) $r->category_id > 0 ? (string) ($r->category_name ?? '') : '',
                'AllCredits'     => (int) $r->category_id === 0,
                // A per-credit row whose credit is archived is dormant: shown so it can be removed, live again on restore.
                'CategoryArchived' => (int) $r->category_id > 0 && !empty($r->category_archived_at),
                'AddedBy'        => (int) $r->added_by,
                'AddedByPersona' => (string) ($r->added_by_persona ?? ''),
                'AddedAt'        => (string) $r->added_at,
            ];
        }
        return $out;
    }

    /**
     * Appoint a granter for every credit of the kingdom ($categoryId 0) or for
     * one credit. Kingdom CREATE only. An all-credits appointment replaces the
     * player's per-credit rows; a per-credit one under an existing all-credits
     * row is a no-op. Idempotent.
     */
    public function addGranter(int $uid, int $kingdomId, int $mundaneId, int $categoryId = 0): array
    {
        if (!valid_id($kingdomId) || !$this->orgExists('kingdom', $kingdomId)) {
            return $this->fail('That Kingdom does not exist.');
        }
        if ($uid <= 0 || !$this->canAppoint($uid, $kingdomId)) {
            return $this->denied('Only Kingdom officers with CREATE authority can appoint granters.');
        }
        $player = $this->playerRow($mundaneId);
        if ($player === null) {
            return $this->fail('Player not found.');
        }
        if (Legend::isLegend($mundaneId)) {
            return $this->denied(Legend::REFUSED);
        }
        $categoryId = max(0, $categoryId);
        $category = null;
        if ($categoryId > 0) {
            $category = $this->category($categoryId);
            $own     = $category !== null && $category['ScopeType'] === 'kingdom' && $category['ScopeId'] === $kingdomId;
            $adopted = $category !== null && $category['ScopeType'] === 'ork' && $this->isAdoptedIn($categoryId, $this->kingdomAncestry($kingdomId));
            if (!$own && !$adopted) {
                return $this->fail('That credit is not one of this Kingdom\'s (an Amtgard-wide credit must be adopted first).');
            }
        }
        if ($this->isGranter($mundaneId, $kingdomId, $categoryId > 0 ? $categoryId : 0) && ($categoryId > 0 || $this->hasAllCreditsRow($mundaneId, $kingdomId))) {
            return ['Status' => 0, 'Granters' => $this->granters($kingdomId)];
        }
        if ($categoryId === 0) {
            // All credits subsumes any per-credit rows this player had.
            $this->db->Clear();
            $this->db->ExecuteChecked('DELETE FROM ' . DB_PREFIX . 'bonus_credit_granter WHERE kingdom_id = ' . (int) $kingdomId . ' AND mundane_id = ' . (int) $mundaneId);
        }
        $this->db->Clear();
        $ok = $this->db->ExecuteChecked(
            'INSERT INTO ' . DB_PREFIX . 'bonus_credit_granter (kingdom_id, mundane_id, category_id, added_by, added_at)
             VALUES (' . (int) $kingdomId . ', ' . (int) $mundaneId . ', ' . (int) $categoryId . ', ' . $uid . ', NOW())'
        );
        if ($ok === false) {
            return $this->fail('Could not add the granter.');
        }
        $this->audit(
            'addGranter',
            ['KingdomId' => $kingdomId, 'MundaneId' => $mundaneId, 'CategoryId' => $categoryId, 'by_whom_id' => $uid],
            'Kingdom',
            $kingdomId,
            null,
            ['MundaneId' => $mundaneId, 'Persona' => $player['persona'], 'CategoryId' => $categoryId, 'CategoryName' => $category['Name'] ?? '', 'AllCredits' => $categoryId === 0]
        );
        return ['Status' => 0, 'Granters' => $this->granters($kingdomId)];
    }

    /** Remove one granter row by id. Kingdom CREATE on that row's kingdom. Idempotent. */
    public function removeGranter(int $uid, int $kingdomId, int $granterId): array
    {
        if (!valid_id($kingdomId)) {
            return $this->fail('That Kingdom does not exist.');
        }
        if ($uid <= 0 || !$this->canAppoint($uid, $kingdomId)) {
            return $this->denied('Only Kingdom officers with CREATE authority can remove granters.');
        }
        $row = null;
        foreach ($this->granters($kingdomId) as $g) {
            if ($g['GranterId'] === $granterId) {
                $row = $g;
            }
        }
        if ($row === null) {
            return ['Status' => 0, 'Granters' => $this->granters($kingdomId)];
        }
        $this->db->Clear();
        $ok = $this->db->ExecuteChecked(
            'DELETE FROM ' . DB_PREFIX . 'bonus_credit_granter WHERE granter_id = ' . (int) $granterId . ' AND kingdom_id = ' . (int) $kingdomId
        );
        if ($ok === false) {
            return $this->fail('Could not remove the granter.');
        }
        $this->audit(
            'removeGranter',
            ['KingdomId' => $kingdomId, 'GranterId' => $granterId, 'by_whom_id' => $uid],
            'Kingdom',
            $kingdomId,
            ['MundaneId' => $row['MundaneId'], 'Persona' => $row['Persona'], 'CategoryId' => $row['CategoryId'], 'CategoryName' => $row['CategoryName'], 'AllCredits' => $row['AllCredits']],
            null
        );
        return ['Status' => 0, 'Granters' => $this->granters($kingdomId)];
    }

    private function hasAllCreditsRow(int $mundaneId, int $kingdomId): bool
    {
        $this->db->Clear();
        $r = $this->db->DataSet(
            'SELECT 1 AS ok FROM ' . DB_PREFIX . 'bonus_credit_granter
             WHERE kingdom_id = ' . (int) $kingdomId . ' AND mundane_id = ' . (int) $mundaneId . ' AND category_id = 0 LIMIT 1'
        );
        return (bool) ($r && $r->Next());
    }

    /**
     * Does a category's scope contain the player's home? A kingdom covers
     * players whose home kingdom is it or one of its principalities; 'ork'
     * (reserved) covers everyone with a home. PURE given the family list.
     *
     * @param array{park_id:int, kingdom_id:int} $player
     * @param int[] $kingdomFamily  the kingdom and every principality under it
     */
    public static function covers(string $scopeType, int $scopeId, array $player, array $kingdomFamily = []): bool
    {
        $home = (int) ($player['kingdom_id'] ?? 0);
        if ($scopeType === 'ork') {
            return $home > 0;
        }
        if ($scopeType === 'kingdom') {
            return $home > 0 && $scopeId > 0 && ($home === $scopeId || in_array($home, $kingdomFamily, true));
        }
        return false;
    }

    /** A kingdom and every principality under it, to depth 5. */
    public function kingdomFamily(int $kingdomId): array
    {
        if (!valid_id($kingdomId)) {
            return [];
        }
        $ids      = [$kingdomId => true];
        $frontier = [$kingdomId];
        for ($depth = 0; $frontier && $depth < 5; $depth++) {
            $next = [];
            $this->db->Clear();
            $r = $this->db->DataSet(
                'SELECT kingdom_id FROM ' . DB_PREFIX . 'Kingdom
                 WHERE parent_kingdom_id IN (' . implode(',', array_map('intval', $frontier)) . ')'
            );
            while ($r && $r->Next()) {
                $cid = (int) $r->kingdom_id;
                if (!isset($ids[$cid])) {
                    $ids[$cid] = true;
                    $next[]    = $cid;
                }
            }
            $frontier = $next;
        }
        return array_keys($ids);
    }

    /** A kingdom and every kingdom above it (a principality's parent chain), to depth 5. Nearest first. */
    public function kingdomAncestry(int $kingdomId): array
    {
        $chain = [];
        $cur   = $kingdomId;
        for ($depth = 0; valid_id($cur) && $depth < 6 && !in_array($cur, $chain, true); $depth++) {
            $chain[] = $cur;
            $this->db->Clear();
            $r = $this->db->DataSet('SELECT parent_kingdom_id FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = ' . (int) $cur);
            $cur = ($r && $r->Next()) ? (int) $r->parent_kingdom_id : 0;
        }
        return $chain;
    }

    // -----------------------------------------------------------------------
    // Categories: the things credits are granted for
    // -----------------------------------------------------------------------

    /**
     * The categories an org offers, name order; archived ones only on request.
     *
     * @return list<array<string, mixed>>
     */
    public function categories(string $scopeType, int $scopeId, bool $includeArchived = false): array
    {
        if ($scopeType === 'ork') {
            return $this->categoryRows('r.scope_type = \'ork\'' . ($includeArchived ? '' : ' AND r.archived_at IS NULL'));
        }
        if ($scopeType !== 'kingdom' || !valid_id($scopeId)) {
            return [];
        }
        return $this->categoryRows(
            'r.scope_type = \'kingdom\' AND r.scope_id = ' . (int) $scopeId . ($includeArchived ? '' : ' AND r.archived_at IS NULL')
        );
    }

    /**
     * The credits a park may hand out: those of its kingdom and of every
     * kingdom above it (a principality's parks get the parent kingdom's too),
     * plus the Amtgard-wide ones any of those kingdoms adopted. Live only.
     */
    public function categoriesForPark(int $parkId): array
    {
        $kingdomId = $this->parkKingdom($parkId);
        return $kingdomId > 0 ? $this->categoriesForKingdom($kingdomId, false) : [];
    }

    /** A kingdom's own credits plus the Amtgard-wide ones adopted by it or a kingdom above it. */
    public function categoriesForKingdom(int $kingdomId, bool $includeArchived = false): array
    {
        if (!valid_id($kingdomId)) {
            return [];
        }
        $chain = implode(',', array_map('intval', $this->kingdomAncestry($kingdomId)));
        return $this->categoryRows(
            '((r.scope_type = \'kingdom\' AND r.scope_id IN (' . $chain . '))
              OR (r.scope_type = \'ork\' AND r.category_id IN (
                    SELECT ad.category_id FROM ' . DB_PREFIX . 'bonus_credit_adoption ad
                    WHERE ad.kingdom_id IN (' . $chain . ') AND ad.withdrawn_at IS NULL)))'
            . ($includeArchived ? '' : ' AND r.archived_at IS NULL')
        );
    }

    // -----------------------------------------------------------------------
    // Adoption: how an Amtgard-wide credit reaches a kingdom
    // -----------------------------------------------------------------------

    /** Is this Amtgard-wide credit adopted by any of these kingdoms (a player's kingdom and those above it)? */
    public function isAdoptedIn(int $categoryId, array $kingdomIds): bool
    {
        $ids = array_filter(array_map('intval', $kingdomIds));
        if (!valid_id($categoryId) || !$ids) {
            return false;
        }
        $this->db->Clear();
        $r = $this->db->DataSet(
            'SELECT 1 AS ok FROM ' . DB_PREFIX . 'bonus_credit_adoption
             WHERE category_id = ' . (int) $categoryId . ' AND kingdom_id IN (' . implode(',', $ids) . ') AND withdrawn_at IS NULL LIMIT 1'
        );
        return (bool) ($r && $r->Next());
    }

    /** Every live Amtgard-wide credit, each marked with whether this kingdom (itself, not a parent) has adopted it. */
    public function orkCreditsFor(int $kingdomId): array
    {
        $out = [];
        foreach ($this->categories('ork', 0) as $rs) {
            $ad = $this->adoptionRow($rs['CategoryId'], $kingdomId);
            $rs['Adopted']          = $ad !== null && $ad['WithdrawnAt'] === null;
            $rs['AdoptedByPersona'] = $rs['Adopted'] ? $ad['AdoptedByPersona'] : '';
            $rs['AdoptedAt']        = $rs['Adopted'] ? $ad['AdoptedAt'] : null;
            $rs['InheritedFrom']    = '';
            if (!$rs['Adopted']) {
                foreach (array_slice($this->kingdomAncestry($kingdomId), 1) as $parent) {
                    if ($this->isAdoptedIn($rs['CategoryId'], [$parent])) {
                        $rs['InheritedFrom'] = $this->kingdomName($parent);
                        break;
                    }
                }
            }
            $out[] = $rs;
        }
        return $out;
    }

    /** The kingdoms that have adopted an Amtgard-wide credit (live adoptions), by name. */
    public function adoptions(int $categoryId): array
    {
        if (!valid_id($categoryId)) {
            return [];
        }
        $out = [];
        $this->db->Clear();
        $r = $this->db->DataSet(
            'SELECT ad.adoption_id, ad.kingdom_id, ad.adopted_by, ad.adopted_at, k.name AS kingdom_name, a.persona AS adopted_by_persona
             FROM ' . DB_PREFIX . 'bonus_credit_adoption ad
             LEFT JOIN ' . DB_PREFIX . 'kingdom k ON k.kingdom_id = ad.kingdom_id
             LEFT JOIN ' . DB_PREFIX . 'mundane a ON a.mundane_id = ad.adopted_by
             WHERE ad.category_id = ' . (int) $categoryId . ' AND ad.withdrawn_at IS NULL
             ORDER BY k.name'
        );
        while ($r && $r->Next()) {
            $out[] = [
                'AdoptionId'       => (int) $r->adoption_id,
                'KingdomId'        => (int) $r->kingdom_id,
                'KingdomName'      => (string) ($r->kingdom_name ?? ''),
                'AdoptedBy'        => (int) $r->adopted_by,
                'AdoptedByPersona' => (string) ($r->adopted_by_persona ?? ''),
                'AdoptedAt'        => (string) $r->adopted_at,
            ];
        }
        return $out;
    }

    /** Adopt an Amtgard-wide credit for a kingdom. Kingdom CREATE, or an ORK admin on its behalf. Idempotent. */
    public function adopt(int $uid, int $categoryId, int $kingdomId): array
    {
        return $this->setAdopted($uid, $categoryId, $kingdomId, true);
    }

    /** Withdraw a kingdom's adoption. Same authority. Credits already granted stay. Idempotent. */
    public function withdraw(int $uid, int $categoryId, int $kingdomId): array
    {
        return $this->setAdopted($uid, $categoryId, $kingdomId, false);
    }

    private function setAdopted(int $uid, int $categoryId, int $kingdomId, bool $adopt): array
    {
        $category = $this->category($categoryId);
        if ($category === null || $category['ScopeType'] !== 'ork') {
            return $this->fail('That is not an Amtgard-wide credit.');
        }
        if (!valid_id($kingdomId) || !$this->orgExists('kingdom', $kingdomId)) {
            return $this->fail('That Kingdom does not exist.');
        }
        if ($uid <= 0 || !($this->canAppoint($uid, $kingdomId) || $this->isOrkAdmin($uid))) {
            return $this->denied('Only Kingdom officers with CREATE authority, or an ORK admin, can adopt or withdraw a credit for a Kingdom.');
        }
        if ($adopt && $category['ArchivedAt'] !== null) {
            return $this->fail('That credit is archived and cannot be adopted.');
        }
        $row  = $this->adoptionRow($categoryId, $kingdomId);
        $live = $row !== null && $row['WithdrawnAt'] === null;
        if ($adopt === $live) {
            return ['Status' => 0, 'Adopted' => $live];
        }
        $this->db->Clear();
        if ($adopt && $row === null) {
            $ok = $this->db->ExecuteChecked(
                'INSERT INTO ' . DB_PREFIX . 'bonus_credit_adoption (category_id, kingdom_id, adopted_by, adopted_at)
                 VALUES (' . (int) $categoryId . ', ' . (int) $kingdomId . ', ' . $uid . ', NOW())'
            );
        } elseif ($adopt) {
            $ok = $this->db->ExecuteChecked(
                'UPDATE ' . DB_PREFIX . 'bonus_credit_adoption
                 SET adopted_by = ' . $uid . ', adopted_at = NOW(), withdrawn_by = NULL, withdrawn_at = NULL
                 WHERE category_id = ' . (int) $categoryId . ' AND kingdom_id = ' . (int) $kingdomId
            );
        } else {
            $ok = $this->db->ExecuteChecked(
                'UPDATE ' . DB_PREFIX . 'bonus_credit_adoption
                 SET withdrawn_by = ' . $uid . ', withdrawn_at = NOW()
                 WHERE category_id = ' . (int) $categoryId . ' AND kingdom_id = ' . (int) $kingdomId
            );
        }
        if ($ok === false) {
            return $this->fail('Could not update the adoption.');
        }
        $this->audit(
            $adopt ? 'adopt' : 'withdraw',
            ['CategoryId' => $categoryId, 'KingdomId' => $kingdomId, 'by_whom_id' => $uid, 'as_ork_admin' => !$this->canAppoint($uid, $kingdomId)],
            'Kingdom',
            $kingdomId,
            ['CategoryName' => $category['Name'], 'Adopted' => $live],
            ['CategoryName' => $category['Name'], 'Adopted' => $adopt]
        );
        return ['Status' => 0, 'Adopted' => $adopt];
    }

    private function adoptionRow(int $categoryId, int $kingdomId): ?array
    {
        $this->db->Clear();
        $r = $this->db->DataSet(
            'SELECT ad.*, a.persona AS adopted_by_persona FROM ' . DB_PREFIX . 'bonus_credit_adoption ad
             LEFT JOIN ' . DB_PREFIX . 'mundane a ON a.mundane_id = ad.adopted_by
             WHERE ad.category_id = ' . (int) $categoryId . ' AND ad.kingdom_id = ' . (int) $kingdomId
        );
        if ($r && $r->Next()) {
            $f = $r->CurrentFieldSet();
            return [
                'AdoptedBy'        => (int) $f['adopted_by'],
                'AdoptedByPersona' => (string) ($f['adopted_by_persona'] ?? ''),
                'AdoptedAt'        => (string) $f['adopted_at'],
                'WithdrawnAt'      => ($f['withdrawn_at'] === null || $f['withdrawn_at'] === '') ? null : (string) $f['withdrawn_at'],
            ];
        }
        return null;
    }

    // -----------------------------------------------------------------------
    // Accepting other kingdoms' credits (ork_bonus_credit_kingdom_setting)
    // -----------------------------------------------------------------------

    /**
     * May other kingdoms' bonus credits reach this kingdom's players? ON unless
     * someone turned it off: the kingdom's own row decides; with none, the
     * nearest ancestor's row (a principality follows its parent); with none
     * at all, yes.
     */
    public function acceptsOutsideCredits(int $kingdomId): bool
    {
        return $this->outsideCreditSetting($kingdomId)['Effective'];
    }

    /**
     * The setting as the Settings tab shows it. Source says where the answer
     * came from: 'own' (this kingdom chose, AcceptsOutside is its choice),
     * 'inherited' (a parent chose; InheritedFrom names it, AcceptsOutside is
     * null) or 'default' (nobody has touched it; on). Effective is the answer
     * that applies either way.
     *
     * @return array{AcceptsOutside:?bool, Effective:bool, Source:string, InheritedFrom:string, UpdatedBy:int, UpdatedByPersona:string, UpdatedAt:string}
     */
    public function outsideCreditSetting(int $kingdomId): array
    {
        $own = $this->outsideSettingRow($kingdomId);
        if ($own !== null) {
            return $own + ['Effective' => $own['AcceptsOutside'], 'Source' => 'own', 'InheritedFrom' => ''];
        }
        foreach (array_slice($this->kingdomAncestry($kingdomId), 1) as $kid) {
            $row = $this->outsideSettingRow($kid);
            if ($row !== null) {
                return ['AcceptsOutside' => null, 'UpdatedBy' => $row['UpdatedBy'], 'UpdatedByPersona' => $row['UpdatedByPersona'], 'UpdatedAt' => $row['UpdatedAt'],
                        'Effective' => $row['AcceptsOutside'], 'Source' => 'inherited', 'InheritedFrom' => $this->kingdomName($kid)];
            }
        }
        return ['AcceptsOutside' => null, 'UpdatedBy' => 0, 'UpdatedByPersona' => '', 'UpdatedAt' => '',
                'Effective' => true, 'Source' => 'default', 'InheritedFrom' => ''];
    }

    /**
     * Say yes or no to outside credits for a kingdom. Kingdom CREATE, or an
     * ORK admin on the kingdom's behalf. A no-op when the answer already
     * applies (by default, by inheritance or by its own row); otherwise the
     * kingdom gets a row of its own, and is audited. Turning it off stops new
     * grants only: credits already given stay.
     */
    public function setAcceptsOutside(int $uid, int $kingdomId, bool $accept): array
    {
        if (!valid_id($kingdomId) || !$this->orgExists('kingdom', $kingdomId)) {
            return $this->fail('That Kingdom does not exist.');
        }
        if ($uid <= 0 || !($this->canAppoint($uid, $kingdomId) || $this->isOrkAdmin($uid))) {
            return $this->denied('Only Kingdom officers with CREATE authority, or an ORK admin, can change whether a Kingdom accepts credits from other Kingdoms.');
        }
        $row  = $this->outsideSettingRow($kingdomId);
        $live = $this->outsideCreditSetting($kingdomId)['Effective'];
        if ($accept === $live) {
            return ['Status' => 0, 'AcceptsOutside' => $live];
        }
        $this->db->Clear();
        if ($row === null) {
            $ok = $this->db->ExecuteChecked(
                'INSERT INTO ' . DB_PREFIX . 'bonus_credit_kingdom_setting (kingdom_id, accepts_outside, updated_by, updated_at)
                 VALUES (' . (int) $kingdomId . ', ' . ($accept ? 1 : 0) . ', ' . $uid . ', NOW())'
            );
        } else {
            $ok = $this->db->ExecuteChecked(
                'UPDATE ' . DB_PREFIX . 'bonus_credit_kingdom_setting
                 SET accepts_outside = ' . ($accept ? 1 : 0) . ', updated_by = ' . $uid . ', updated_at = NOW()
                 WHERE kingdom_id = ' . (int) $kingdomId
            );
        }
        if ($ok === false) {
            return $this->fail('Could not save the setting.');
        }
        $this->audit(
            'setAcceptsOutside',
            ['KingdomId' => $kingdomId, 'AcceptsOutside' => $accept, 'by_whom_id' => $uid, 'as_ork_admin' => !$this->canAppoint($uid, $kingdomId)],
            'Kingdom',
            $kingdomId,
            ['AcceptsOutside' => $live],
            ['AcceptsOutside' => $accept]
        );
        return ['Status' => 0, 'AcceptsOutside' => $accept];
    }

    /** @return ?array{AcceptsOutside:bool, UpdatedBy:int, UpdatedByPersona:string, UpdatedAt:string} */
    private function outsideSettingRow(int $kingdomId): ?array
    {
        if (!valid_id($kingdomId)) {
            return null;
        }
        $this->db->Clear();
        $r = $this->db->DataSet(
            'SELECT s.accepts_outside, s.updated_by, s.updated_at, u.persona AS updated_by_persona
             FROM ' . DB_PREFIX . 'bonus_credit_kingdom_setting s
             LEFT JOIN ' . DB_PREFIX . 'mundane u ON u.mundane_id = s.updated_by
             WHERE s.kingdom_id = ' . (int) $kingdomId
        );
        if ($r && $r->Next()) {
            return [
                'AcceptsOutside'   => (int) $r->accepts_outside === 1,
                'UpdatedBy'        => (int) $r->updated_by,
                'UpdatedByPersona' => (string) ($r->updated_by_persona ?? ''),
                'UpdatedAt'        => (string) $r->updated_at,
            ];
        }
        return null;
    }

    private function parkName(int $parkId): string
    {
        $this->db->Clear();
        $r = $this->db->DataSet('SELECT name FROM ' . DB_PREFIX . 'park WHERE park_id = ' . (int) $parkId);
        return ($r && $r->Next()) ? (string) $r->name : '';
    }

    private function kingdomName(int $kingdomId): string
    {
        $this->db->Clear();
        $r = $this->db->DataSet('SELECT name FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = ' . (int) $kingdomId);
        return ($r && $r->Next()) ? (string) $r->name : '';
    }

    private function categoryRows(string $where): array
    {
        $out = [];
        $this->db->Clear();
        $r = $this->db->DataSet(
            'SELECT r.*, k.name AS scope_name,
                    (SELECT COUNT(*) FROM ' . DB_PREFIX . 'bonus_credit b WHERE b.category_id = r.category_id AND b.revoked_at IS NULL) AS granted,
                    (SELECT COUNT(*) FROM ' . DB_PREFIX . 'bonus_credit_adoption ad WHERE ad.category_id = r.category_id AND ad.withdrawn_at IS NULL) AS adoptions
             FROM ' . DB_PREFIX . 'bonus_credit_category r
             LEFT JOIN ' . DB_PREFIX . 'kingdom k ON r.scope_type = \'kingdom\' AND k.kingdom_id = r.scope_id
             WHERE ' . $where . '
             ORDER BY r.archived_at IS NOT NULL, r.name'
        );
        while ($r && $r->Next()) {
            $out[] = $this->categoryFromRow($r->CurrentFieldSet());
        }
        return $out;
    }

    /** One category, or null. */
    public function category(int $categoryId): ?array
    {
        if (!valid_id($categoryId)) {
            return null;
        }
        $this->db->Clear();
        $rows = $this->categoryRows('r.category_id = ' . (int) $categoryId);
        return $rows[0] ?? null;
    }

    /** The category an automated source owns at this scope, or null. */
    public function categoryForSource(string $scopeType, int $scopeId, string $sourceType, int $sourceId): ?array
    {
        if (!in_array($scopeType, ['kingdom', 'ork'], true) || ($scopeType === 'kingdom' && !valid_id($scopeId)) || $sourceId <= 0) {
            return null;
        }
        $rows = $this->categoryRows(
            'r.scope_type = \'' . $scopeType . '\' AND r.scope_id = ' . ($scopeType === 'ork' ? 0 : (int) $scopeId) . '
             AND r.source_type = \'' . $this->esc($sourceType) . '\' AND r.source_id = ' . (int) $sourceId
        );
        return $rows[0] ?? null;
    }

    // -----------------------------------------------------------------------
    // Source-owned categories (a survey's credit)
    // -----------------------------------------------------------------------

    /**
     * The category an automated source owns at a scope, created if missing.
     * NO AUTHORITY CHECK: the caller has already decided the source may credit
     * (SurveyCredit checks the officer who switched the survey's credit on,
     * who arrives as $uid and is recorded as created_by). Only the SYSTEM makes
     * these: a park officer may turn a survey's credit on without holding the
     * kingdom CREATE that createCategory() demands.
     *
     * $name is the wanted name; when another category of this scope already
     * holds it (live or archived: the unique key spans both), $altName is used
     * instead, and if that is taken too the call fails. 1 credit, once per
     * player: the source's own ledger decides "once", this is the backstop.
     *
     * @return array{Status:int, Error?:string, CategoryId?:int, Created?:bool}
     */
    public function ensureSourceCategory(int $uid, string $scopeType, int $scopeId, string $sourceType, int $sourceId, string $name, string $altName, string $description = ''): array
    {
        if ($scopeType === 'ork') {
            $scopeId = 0;
        } elseif ($scopeType !== 'kingdom' || !valid_id($scopeId)) {
            return $this->fail('A source credit belongs to a Kingdom or to Amtgard.');
        }
        if ($sourceType === self::SOURCE_MANUAL || !preg_match('/^[a-z][a-z0-9_]*$/', $sourceType) || strlen($sourceType) > 20 || $sourceId <= 0) {
            return $this->fail('Bad credit source.');
        }
        if (!$this->orgExists($scopeType, $scopeId)) {
            return $this->fail('That Kingdom does not exist.');
        }
        $have = $this->categoryForSource($scopeType, $scopeId, $sourceType, $sourceId);
        if ($have !== null) {
            return ['Status' => 0, 'CategoryId' => (int) $have['CategoryId'], 'Created' => false];
        }
        $picked = null;
        foreach ([$name, $altName] as $candidate) {
            $candidate = trim(preg_replace('/\s+/', ' ', (string) $candidate));
            if ($candidate === '' || mb_strlen($candidate) > 100) {
                continue;
            }
            if (!$this->nameTaken($scopeType, $scopeId, $candidate)) {
                $picked = $candidate;
                break;
            }
        }
        if ($picked === null) {
            return $this->fail('Could not find a free name for the credit.');
        }
        $this->db->Clear();
        $ok = $this->db->ExecuteChecked(
            'INSERT INTO ' . DB_PREFIX . 'bonus_credit_category
             (scope_type, scope_id, name, description, default_credits, repeatable, source_type, source_id, created_by, created_at)
             VALUES (\'' . $scopeType . '\', ' . $scopeId . ', \'' . $this->esc($picked) . '\', \'' . $this->esc(mb_substr(trim($description), 0, 500)) . '\',
                     1.00, 0, \'' . $this->esc($sourceType) . '\', ' . $sourceId . ', ' . max(0, $uid) . ', NOW())'
        );
        $id = $ok ? $this->lastInsertId() : 0;
        if ($id <= 0) {
            // A concurrent enable may have won the unique source lookup race: use its row.
            $have = $this->categoryForSource($scopeType, $scopeId, $sourceType, $sourceId);
            if ($have !== null) {
                return ['Status' => 0, 'CategoryId' => (int) $have['CategoryId'], 'Created' => false];
            }
            return $this->fail('Could not save the credit.');
        }
        $this->audit('createSourceCategory', ['Name' => $picked, 'ScopeId' => $scopeId, 'SourceType' => $sourceType, 'SourceId' => $sourceId, 'by_whom_id' => $uid], 'Kingdom', $scopeId, null, $this->category($id));
        return ['Status' => 0, 'CategoryId' => $id, 'Created' => true];
    }

    /**
     * Rename a source's categories (every scope) after the source itself was
     * renamed. $name, then $altName on a clash, as ensureSourceCategory(). A
     * category already holding one of them is left alone. Never fails loudly:
     * a name that cannot be placed keeps the old one.
     *
     * @return int categories renamed
     */
    public function renameSourceCategories(string $sourceType, int $sourceId, string $name, string $altName): int
    {
        $n = 0;
        foreach ($this->sourceCategories($sourceType, $sourceId) as $c) {
            foreach ([$name, $altName] as $candidate) {
                $candidate = trim(preg_replace('/\s+/', ' ', (string) $candidate));
                if ($candidate === '' || mb_strlen($candidate) > 100) {
                    continue;
                }
                if ($candidate === $c['Name']) {
                    break;
                }
                if ($this->nameTaken($c['ScopeType'], $c['ScopeId'], $candidate)) {
                    continue;
                }
                $this->db->Clear();
                if ($this->db->ExecuteChecked('UPDATE ' . DB_PREFIX . 'bonus_credit_category SET name = \'' . $this->esc($candidate) . '\'
                                               WHERE category_id = ' . (int) $c['CategoryId'])) {
                    $n++;
                    $this->audit('renameSourceCategory', ['CategoryId' => $c['CategoryId'], 'Name' => $candidate], 'Kingdom', (int) $c['ScopeId'], $c, $this->category((int) $c['CategoryId']));
                }
                break;
            }
        }
        return $n;
    }

    /**
     * Archive a source's categories (the source closed for good). Credits
     * already granted stay; nothing new can be granted against them by hand.
     * Audited as the system, with the acting officer in the parameters.
     */
    public function archiveSourceCategories(int $uid, string $sourceType, int $sourceId): int
    {
        $n = 0;
        foreach ($this->sourceCategories($sourceType, $sourceId) as $c) {
            if ($c['ArchivedAt'] !== null) {
                continue;
            }
            $this->db->Clear();
            if ($this->db->ExecuteChecked('UPDATE ' . DB_PREFIX . 'bonus_credit_category SET archived_by = ' . max(0, $uid) . ', archived_at = NOW()
                                           WHERE category_id = ' . (int) $c['CategoryId'] . ' AND archived_at IS NULL')) {
                $n++;
                $this->audit('archiveSourceCategory', ['CategoryId' => $c['CategoryId'], 'by_whom_id' => $uid], 'Kingdom', (int) $c['ScopeId'], $c, $this->category((int) $c['CategoryId']));
            }
        }
        return $n;
    }

    /**
     * Delete a source's categories that were never granted (the source was
     * deleted as a draft). One that holds a credit, live or revoked, is kept
     * and archived instead: the credit's history must keep pointing somewhere.
     *
     * @return array{deleted:int, archived:int}
     */
    public function deleteSourceCategories(int $uid, string $sourceType, int $sourceId): array
    {
        $out = ['deleted' => 0, 'archived' => 0];
        foreach ($this->sourceCategories($sourceType, $sourceId) as $c) {
            $this->db->Clear();
            $rs  = $this->db->DataSet('SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'bonus_credit WHERE category_id = ' . (int) $c['CategoryId']);
            $any = $rs && $rs->Next() ? (int) $rs->n : 1;
            $this->db->Clear();
            if ($any > 0) {
                if ($c['ArchivedAt'] === null && $this->db->ExecuteChecked('UPDATE ' . DB_PREFIX . 'bonus_credit_category SET archived_by = ' . max(0, $uid) . ', archived_at = NOW()
                                                                            WHERE category_id = ' . (int) $c['CategoryId'])) {
                    $out['archived']++;
                }
                continue;
            }
            $this->db->Clear();
            $this->db->ExecuteChecked('DELETE FROM ' . DB_PREFIX . 'bonus_credit_adoption WHERE category_id = ' . (int) $c['CategoryId']);
            $this->db->Clear();
            $this->db->ExecuteChecked('DELETE FROM ' . DB_PREFIX . 'bonus_credit_granter WHERE category_id = ' . (int) $c['CategoryId']);
            $this->db->Clear();
            if ($this->db->ExecuteChecked('DELETE FROM ' . DB_PREFIX . 'bonus_credit_category WHERE category_id = ' . (int) $c['CategoryId'])) {
                $out['deleted']++;
                $this->audit('deleteSourceCategory', ['CategoryId' => $c['CategoryId'], 'by_whom_id' => $uid], 'Kingdom', (int) $c['ScopeId'], $c, null);
            }
        }
        return $out;
    }

    /** Every category (any scope, archived included) an automated source owns. */
    public function sourceCategories(string $sourceType, int $sourceId): array
    {
        if ($sourceId <= 0 || !preg_match('/^[a-z][a-z0-9_]*$/', $sourceType)) {
            return [];
        }
        return $this->categoryRows('r.source_type = \'' . $this->esc($sourceType) . '\' AND r.source_id = ' . (int) $sourceId);
    }

    /** Adopt an Amtgard-wide source category for a kingdom on the SYSTEM's behalf (no authority check; the caller made it). */
    public function adoptForSource(int $uid, int $categoryId, int $kingdomId): bool
    {
        $category = $this->category($categoryId);
        if ($category === null || $category['ScopeType'] !== 'ork' || $category['ArchivedAt'] !== null || !valid_id($kingdomId)) {
            return false;
        }
        $row = $this->adoptionRow($categoryId, $kingdomId);
        if ($row !== null && $row['WithdrawnAt'] === null) {
            return true;
        }
        $this->db->Clear();
        $ok = $row === null
            ? $this->db->ExecuteChecked('INSERT INTO ' . DB_PREFIX . 'bonus_credit_adoption (category_id, kingdom_id, adopted_by, adopted_at)
                                         VALUES (' . (int) $categoryId . ', ' . (int) $kingdomId . ', ' . max(0, $uid) . ', NOW())')
            : $this->db->ExecuteChecked('UPDATE ' . DB_PREFIX . 'bonus_credit_adoption
                                         SET adopted_by = ' . max(0, $uid) . ', adopted_at = NOW(), withdrawn_by = NULL, withdrawn_at = NULL
                                         WHERE category_id = ' . (int) $categoryId . ' AND kingdom_id = ' . (int) $kingdomId);
        if ($ok !== false) {
            $this->audit('adoptForSource', ['CategoryId' => $categoryId, 'KingdomId' => $kingdomId, 'by_whom_id' => $uid], 'Kingdom', $kingdomId, $row, $this->adoptionRow($categoryId, $kingdomId));
        }
        return $ok !== false;
    }

    /** Does a live or archived category of this scope already hold the name? */
    private function nameTaken(string $scopeType, int $scopeId, string $name): bool
    {
        $this->db->Clear();
        $rs = $this->db->DataSet('SELECT 1 AS ok FROM ' . DB_PREFIX . 'bonus_credit_category
                                  WHERE scope_type = \'' . $scopeType . '\' AND scope_id = ' . (int) $scopeId . ' AND name = \'' . $this->esc($name) . '\' LIMIT 1');
        return $rs && $rs->Next();
    }

    /**
     * Create a category. $r keys: ScopeType, ScopeId, Name, Description,
     * DefaultCredits (default 1), Repeatable (default 0), SourceType (default
     * 'manual'), SourceId (default 0). Names are unique per org; recreating an
     * archived name restores it instead.
     *
     * @return array{Status:int, Error?:string, CategoryId?:int, Category?:array}
     */
    public function createCategory(int $uid, array $r): array
    {
        $scopeType  = (string) ($r['ScopeType'] ?? '');
        $scopeId    = (int) ($r['ScopeId'] ?? 0);
        $name       = trim(preg_replace('/\s+/', ' ', (string) ($r['Name'] ?? '')));
        $desc       = trim((string) ($r['Description'] ?? ''));
        $repeatable = $this->truthy($r['Repeatable'] ?? 0) ? 1 : 0;
        $sourceType = trim((string) ($r['SourceType'] ?? self::SOURCE_MANUAL));
        $sourceId   = (int) ($r['SourceId'] ?? 0);

        if ($scopeType === 'ork') {
            $scopeId = 0;
        } elseif ($scopeType !== 'kingdom' || !valid_id($scopeId)) {
            return $this->fail('Credits are defined by a Kingdom or Amtgard-wide; choose which.');
        }
        if ($uid <= 0 || !$this->canDefine($uid, $scopeType, $scopeId)) {
            return $this->denied($scopeType === 'ork' ? 'Only ORK admins can set up Amtgard-wide credits.' : 'Only Kingdom officers with CREATE authority can set up credits.');
        }
        if (!$this->orgExists($scopeType, $scopeId)) {
            return $this->fail('That Kingdom does not exist.');
        }
        if ($name === '' || mb_strlen($name) > 100) {
            return $this->fail('Give the credit a name (up to 100 characters).');
        }
        $credits = self::normalizeCredits($r['DefaultCredits'] ?? 1);
        if ($credits === null) {
            return $this->fail('Default credits must be between 0.25 and ' . (int) self::MAX_CREDITS . ', in quarters.');
        }
        if ($sourceType === '' || strlen($sourceType) > 20 || !preg_match('/^[a-z][a-z0-9_]*$/', $sourceType)) {
            return $this->fail('Bad credit source.');
        }
        if ($sourceId < 0 || ($sourceType === self::SOURCE_MANUAL && $sourceId !== 0)) {
            return $this->fail('Bad credit source id.');
        }
        if ($sourceType !== self::SOURCE_MANUAL && $sourceId > 0 && $this->categoryForSource($scopeType, $scopeId, $sourceType, $sourceId) !== null) {
            return $this->fail('That source already has a credit set up for this Kingdom.');
        }
        $desc = mb_substr($desc, 0, 500);

        // The same name again: a live one is a duplicate, an archived one comes back.
        $this->db->Clear();
        $ex = $this->db->DataSet(
            'SELECT category_id, archived_at FROM ' . DB_PREFIX . 'bonus_credit_category
             WHERE scope_type = \'' . $scopeType . '\' AND scope_id = ' . $scopeId . ' AND name = \'' . $this->esc($name) . '\''
        );
        if ($ex && $ex->Next()) {
            $existingId = (int) $ex->category_id;
            if ($ex->archived_at === null || $ex->archived_at === '') {
                return $this->fail('This Kingdom already has a credit with that name.');
            }
            $this->db->Clear();
            $this->db->ExecuteChecked(
                'UPDATE ' . DB_PREFIX . 'bonus_credit_category
                 SET archived_by = NULL, archived_at = NULL,
                     description = \'' . $this->esc($desc) . '\', default_credits = ' . number_format($credits, 2, '.', '') . ', repeatable = ' . $repeatable . '
                 WHERE category_id = ' . $existingId
            );
            $restored = $this->category($existingId);
            $this->audit('restoreCategory', ['CategoryId' => $existingId, 'by_whom_id' => $uid], 'Kingdom', $scopeId, ['archived' => true], $restored);
            return ['Status' => 0, 'CategoryId' => $existingId, 'Category' => $restored, 'Restored' => true];
        }

        $this->db->Clear();
        $ok = $this->db->ExecuteChecked(
            'INSERT INTO ' . DB_PREFIX . 'bonus_credit_category
             (scope_type, scope_id, name, description, default_credits, repeatable, source_type, source_id, created_by, created_at)
             VALUES (\'' . $scopeType . '\', ' . $scopeId . ', \'' . $this->esc($name) . '\', \'' . $this->esc($desc) . '\',
                     ' . number_format($credits, 2, '.', '') . ', ' . $repeatable . ', \'' . $this->esc($sourceType) . '\', ' . $sourceId . ',
                     ' . $uid . ', NOW())'
        );
        $id = $ok ? $this->lastInsertId() : 0;
        if ($id <= 0) {
            return $this->fail('Could not save the credit.');
        }
        $created = $this->category($id);
        $this->audit('createCategory', ['Name' => $name, 'ScopeId' => $scopeId, 'by_whom_id' => $uid], 'Kingdom', $scopeId, null, $created);
        return ['Status' => 0, 'CategoryId' => $id, 'Category' => $created];
    }

    /** Stop offering a category. Credits already granted for it are untouched. Idempotent. */
    public function archiveCategory(int $uid, int $categoryId): array
    {
        return $this->setCategoryArchived($uid, $categoryId, true);
    }

    /** Offer an archived category again. Idempotent. */
    public function restoreCategory(int $uid, int $categoryId): array
    {
        return $this->setCategoryArchived($uid, $categoryId, false);
    }

    private function setCategoryArchived(int $uid, int $categoryId, bool $archived): array
    {
        $category = $this->category($categoryId);
        if ($category === null) {
            return $this->fail('Credit not found.');
        }
        if ($uid <= 0 || !$this->canDefine($uid, $category['ScopeType'], $category['ScopeId'])) {
            return $this->denied($category['ScopeType'] === 'ork'
                ? 'Only ORK admins can change an Amtgard-wide credit.'
                : 'Only the defining kingdom\'s officers with CREATE authority can change this credit.');
        }
        if ($archived === ($category['ArchivedAt'] !== null)) {
            return ['Status' => 0, 'CategoryId' => $categoryId, 'Category' => $category];
        }
        $this->db->Clear();
        $ok = $this->db->ExecuteChecked(
            'UPDATE ' . DB_PREFIX . 'bonus_credit_category
             SET archived_by = ' . ($archived ? $uid : 'NULL') . ', archived_at = ' . ($archived ? 'NOW()' : 'NULL') . '
             WHERE category_id = ' . (int) $categoryId
        );
        if ($ok === false) {
            return $this->fail('Could not update the credit.');
        }
        $after = $this->category($categoryId);
        $this->audit($archived ? 'archiveCategory' : 'restoreCategory', ['CategoryId' => $categoryId, 'by_whom_id' => $uid], 'Kingdom', $category['ScopeId'], $category, $after);
        return ['Status' => 0, 'CategoryId' => $categoryId, 'Category' => $after];
    }

    // -----------------------------------------------------------------------
    // Credits
    // -----------------------------------------------------------------------

    /**
     * Grant a credit for a category. $r keys: MundaneId, ClassId, CategoryId,
     * Credits (default: whatever is left of the allowance), Date (Y-m-d,
     * default today), Note, and optionally HostType/HostId: the page the
     * grant is made from ('kingdom'|'park' + id; 'ork' for the Admin panel).
     * When given, the player must belong to that host -- a kingdom's page
     * reaches its own and its principalities' players, a park's page its own
     * members -- whatever authority the actor holds elsewhere. Without it an
     * ORK admin on Goldenvale's page could grant to a Nine Blades player by
     * typing a "NB:" search (Ken, 2026-10-15).
     *
     * The category's amount is an ALLOWANCE per player, not a fixed grant
     * (Ken, 2026-10-15): "worth 2" means a player may receive up to 2 credits
     * for it, in any split across classes, over as many grants as it takes --
     * 2 Bard today, or 1 Bard now and 1 Healer later. A once-only category
     * caps the player's live total at the allowance; a repeatable one has no
     * total cap, so there the allowance is the most one grant may be. Revoked
     * credits do not count against the allowance.
     *
     * @return array{Status:int, Error?:string, BonusCreditId?:int, Credit?:array, Remaining?:float}
     */
    public function grant(int $uid, array $r): array
    {
        $mundaneId = (int) ($r['MundaneId'] ?? 0);
        $classId   = (int) ($r['ClassId'] ?? 0);
        $categoryId  = (int) ($r['CategoryId'] ?? 0);
        $note      = trim((string) ($r['Note'] ?? ''));
        $date      = trim((string) ($r['Date'] ?? date('Y-m-d')));

        if (Legend::isLegend($mundaneId)) {
            return $this->denied(Legend::REFUSED);
        }
        $category = $this->category($categoryId);
        if ($category === null) {
            return $this->fail('Choose what the credit is for.');
        }
        if ($category['ArchivedAt'] !== null) {
            return $this->fail('That credit is no longer offered.');
        }
        $player = $this->playerRow($mundaneId);
        if ($player === null) {
            return $this->fail('Player not found.');
        }
        $family  = $category['ScopeType'] === 'kingdom' ? $this->kingdomFamily($category['ScopeId']) : [];
        $covered = self::covers($category['ScopeType'], $category['ScopeId'], $player, $family);
        // Who may grant follows the page the grant is made from, as attendance
        // does: if you can sign a player in here, you can give them a bonus
        // credit here, whichever park or Kingdom they call home. The credit
        // must be one this page offers. With no page given (nothing in the UI
        // does that) the player's own park stands in.
        $hostType = (string) ($r['HostType'] ?? '');
        $hostId   = (int) ($r['HostId'] ?? 0);
        if (!in_array($hostType, ['park', 'kingdom'], true) || !valid_id($hostId)) {
            $hostType = 'park';
            $hostId   = (int) $player['park_id'];
        }
        if (!valid_id($hostId)) {
            return $this->denied('This player has no home park; give the credit from a park or Kingdom page.');
        }
        $hostKingdom = $hostType === 'park' ? $this->parkKingdom($hostId) : $hostId;
        $hostName    = $hostType === 'park' ? $this->parkName($hostId) : $this->kingdomName($hostId);
        $owner       = $category['ScopeType'] === 'kingdom'
            ? ($category['ScopeName'] !== '' ? $category['ScopeName'] : $this->kingdomName((int) $category['ScopeId']))
            : 'Amtgard';
        if (!$this->offeredAt($hostKingdom, $category)) {
            return $this->denied($category['ScopeType'] === 'ork'
                ? $this->kingdomName($hostKingdom) . ' has not adopted the Amtgard-wide credit “' . $category['Name'] . '”, so it cannot be given from ' . $hostName . '.'
                : '“' . $category['Name'] . '” is ' . $owner . '\'s credit and is not offered at ' . $hostName . '. Give it from a page inside ' . $owner . '.');
        }
        if ($uid <= 0 || !$this->canGrantFrom($uid, $hostType, $hostId, $category)) {
            return $this->denied('You do not have authority to grant credits ' . ($hostType === 'park' ? 'at ' : 'for ') . $hostName . '.');
        }
        $who   = $player['persona'] !== '' ? $player['persona'] : 'This player';
        $home  = $player['kingdom_id'] > 0 ? $this->kingdomName($player['kingdom_id']) : '';
        $whose = $home !== '' ? $who . ' belongs to ' . $home . '. ' : $who . ' has no home Kingdom. ';
        if (!$covered) {
            // The player's home is outside the credit's Kingdom: a visitor, or
            // someone looked up from another Kingdom. Their own Kingdom decides
            // whether other Kingdoms' credits may reach them.
            if ($player['kingdom_id'] <= 0) {
                return $this->denied($whose . '“' . $category['Name'] . '” can only go to a player with a home Kingdom.');
            }
            if (!$this->acceptsOutsideCredits($player['kingdom_id'])) {
                return $this->denied(
                    $whose . $home . ' does not accept bonus credits from other Kingdoms, so “' . $category['Name'] . '” (defined by ' . $owner . ') cannot go to its players. '
                    . 'Its Kingdom officers can change that under Bonus Credits → Settings.'
                );
            }
        }
        if ($category['ScopeType'] === 'ork' && !$this->isAdoptedIn($category['CategoryId'], $this->kingdomAncestry($player['kingdom_id']))) {
            return $this->denied('This player\'s Kingdom has not adopted this Amtgard-wide credit.');
        }
        if (!$this->classActive($classId)) {
            return $this->fail('Choose an active class for the credit.');
        }
        $allowance = self::normalizeCredits($category['DefaultCredits']);
        if ($allowance === null) {
            return $this->fail('This credit has no usable amount; ask a Kingdom officer to fix it.');
        }
        $who   = $player['persona'] !== '' ? $player['persona'] : 'This player';
        $held  = $this->liveForCategory($categoryId, $mundaneId);
        $limit = $category['Repeatable'] ? $allowance : round($allowance - $held, 2);
        if ($limit <= 0) {
            return $this->fail($who . ' already has the full ' . self::fmt($allowance) . ' ' . ($allowance == 1 ? 'credit' : 'credits') . ' for “' . $category['Name'] . '”.');
        }
        $raw = array_key_exists('Credits', $r) && $r['Credits'] !== '' && $r['Credits'] !== null ? $r['Credits'] : $limit;
        $credits = self::normalizeCredits($raw);
        if ($credits === null) {
            return $this->fail('Credits must be between 0.25 and ' . self::fmt($limit) . ', in quarters.');
        }
        if ($credits > $limit + 0.0001) {
            return $this->fail($category['Repeatable']
                ? 'A single grant of “' . $category['Name'] . '” can be at most ' . self::fmt($allowance) . '.'
                : $who . ' has ' . self::fmt($held) . ' of ' . self::fmt($allowance) . ' for “' . $category['Name'] . '” already; only ' . self::fmt($limit) . ' left to give.');
        }
        $date = self::normalizeDate($date);
        if ($date === null) {
            return $this->fail('That date is not usable: use YYYY-MM-DD, not in the future.');
        }
        $note = mb_substr($note, 0, 200);

        $this->db->Clear();
        $ok = $this->db->ExecuteChecked(
            'INSERT INTO ' . DB_PREFIX . 'bonus_credit
             (mundane_id, class_id, credits, credit_date, category_id, note, granted_by, granted_at)
             VALUES (' . $mundaneId . ', ' . $classId . ', ' . number_format($credits, 2, '.', '') . ', \'' . $date . '\',
                     ' . $categoryId . ', \'' . $this->esc($note) . '\', ' . $uid . ', NOW())'
        );
        $id = $ok ? $this->lastInsertId() : 0;
        if ($id <= 0) {
            return $this->fail('Could not save the credit.');
        }
        $this->bust($mundaneId);
        $credit = $this->credit($id);
        $this->audit('grant', ['MundaneId' => $mundaneId, 'CategoryId' => $categoryId, 'ClassId' => $classId, 'Credits' => $credits, 'by_whom_id' => $uid], 'Player', $mundaneId, null, $credit);
        return ['Status' => 0, 'BonusCreditId' => $id, 'Credit' => $credit,
                'Remaining' => $category['Repeatable'] ? null : round(max(0, $allowance - $held - $credits), 2)];
    }

    /**
     * Grant one credit on an automated source's behalf (a survey, through
     * SurveyCredit). NO AUTHORITY CHECK: the caller has already decided the
     * credit is owed and names the officer who switched it on as GrantedBy.
     * Only the Kingdom-level rules that an officer could not have waived are
     * applied here: the category must be live, a kingdom credit reaches a
     * player outside its kingdom family only when the player's own kingdom
     * accepts outside credits, and an Amtgard-wide credit only reaches a
     * kingdom that adopted it. Once-only categories refuse a second grant.
     *
     * $r keys: CategoryId, MundaneId, ClassId, Date (Y-m-d, the day earned;
     * today when missing), GrantedBy, Note. Opens no transaction: the caller's
     * covers it. The class-level cache is busted here, and the caller busts it
     * again after its COMMIT (a read in between could re-cache the old state).
     *
     * Reason codes let the caller tell "not owed" from "failed": outside
     * (kingdom declines outside credits), unadopted, archived, already,
     * player, class, date, db.
     *
     * @return array{Status:int, Error?:string, Reason?:string, BonusCreditId?:int}
     */
    public function grantFromSource(array $r): array
    {
        $mundaneId  = (int) ($r['MundaneId'] ?? 0);
        $classId    = (int) ($r['ClassId'] ?? 0);
        $categoryId = (int) ($r['CategoryId'] ?? 0);
        $grantedBy  = (int) ($r['GrantedBy'] ?? 0);
        $note       = mb_substr(trim((string) ($r['Note'] ?? '')), 0, 200);
        $date       = self::normalizeDate(trim((string) ($r['Date'] ?? date('Y-m-d'))));

        $category = $this->category($categoryId);
        if ($category === null) {
            return $this->fail('Credit category not found.') + ['Reason' => 'category'];
        }
        if ($category['ArchivedAt'] !== null) {
            return $this->fail('That credit is no longer offered.') + ['Reason' => 'archived'];
        }
        $player = $this->playerRow($mundaneId);
        if ($player === null || (int) $player['kingdom_id'] <= 0) {
            return $this->fail('The player has no home Kingdom.') + ['Reason' => 'player'];
        }
        if ($category['ScopeType'] === 'ork') {
            if (!$this->isAdoptedIn($categoryId, $this->kingdomAncestry((int) $player['kingdom_id']))) {
                return $this->fail('The player\'s Kingdom has not adopted this Amtgard-wide credit.') + ['Reason' => 'unadopted'];
            }
        } elseif (!self::covers('kingdom', (int) $category['ScopeId'], $player, $this->kingdomFamily((int) $category['ScopeId']))
            && !$this->acceptsOutsideCredits((int) $player['kingdom_id'])) {
            return $this->fail('The player\'s Kingdom does not accept bonus credits from other Kingdoms.') + ['Reason' => 'outside'];
        }
        if (!$this->classActive($classId)) {
            return $this->fail('Choose an active class for the credit.') + ['Reason' => 'class'];
        }
        if ($date === null) {
            return $this->fail('That date is not usable.') + ['Reason' => 'date'];
        }
        $allowance = self::normalizeCredits($category['DefaultCredits']) ?? 1.0;
        if (!$category['Repeatable'] && $this->liveForCategory($categoryId, $mundaneId) >= $allowance - 0.0001) {
            return $this->fail('The player already holds this credit.') + ['Reason' => 'already'];
        }
        $credits = min($allowance, 1.0);

        $this->db->Clear();
        $ok = $this->db->ExecuteChecked(
            'INSERT INTO ' . DB_PREFIX . 'bonus_credit
             (mundane_id, class_id, credits, credit_date, category_id, note, granted_by, granted_at)
             VALUES (' . $mundaneId . ', ' . $classId . ', ' . number_format($credits, 2, '.', '') . ', \'' . $date . '\',
                     ' . $categoryId . ', \'' . $this->esc($note) . '\', ' . max(0, $grantedBy) . ', NOW())'
        );
        $id = $ok ? $this->lastInsertId() : 0;
        if ($id <= 0) {
            return $this->fail('Could not save the credit.') + ['Reason' => 'db'];
        }
        $this->bust($mundaneId);
        $this->audit('grantFromSource', ['MundaneId' => $mundaneId, 'CategoryId' => $categoryId, 'ClassId' => $classId, 'Credits' => $credits,
                                         'SourceType' => $category['SourceType'], 'SourceId' => $category['SourceId'], 'by_whom_id' => $grantedBy], 'Player', $mundaneId, null, $this->credit($id));
        return ['Status' => 0, 'BonusCreditId' => $id];
    }

    /**
     * How much of a category's allowance a player has left: what the Grant tab
     * shows once a player is picked. Repeatable categories report no cap.
     *
     * @return array{Allowance:float, Held:float, Remaining:?float, Repeatable:bool}
     */
    public function allowance(int $categoryId, int $mundaneId): array
    {
        $category  = $this->category($categoryId);
        $allowance = $category ? (float) $category['DefaultCredits'] : 0.0;
        $held      = $this->liveForCategory($categoryId, $mundaneId);
        $repeat    = $category ? (bool) $category['Repeatable'] : false;
        return ['Allowance' => $allowance, 'Held' => $held, 'Remaining' => $repeat ? null : round(max(0, $allowance - $held), 2), 'Repeatable' => $repeat];
    }

    /**
     * Revoke a credit. The officers over the player's own park, the defining
     * kingdom's people, or whoever gave it (an undo of one's own entry, the
     * least dangerous removal there is). Idempotent.
     */
    public function revoke(int $uid, int $bonusCreditId, string $note = ''): array
    {
        $row = $this->credit($bonusCreditId);
        if ($row === null) {
            return $this->fail('Credit not found.');
        }
        $player = $this->playerRow((int) $row['MundaneId']);
        $category = $this->category((int) $row['CategoryId']) ?? ['ScopeType' => $row['ScopeType'], 'ScopeId' => $row['ScopeId'], 'CategoryId' => $row['CategoryId']];
        if ($uid <= 0 || $player === null) {
            return $this->denied('You do not have authority to remove this credit.');
        }
        $crossed = $this->crossed($player, $category);
        if (!$this->mayChange($uid, $row, $player, $category)) {
            return $this->denied($crossed
                ? 'Only ' . $this->kingdomName((int) $category['ScopeId']) . '\'s Kingdom officers, park officers or granters, or the officers of the player\'s own park or Kingdom, can remove this credit.'
                : 'You do not have authority to remove this credit.');
        }
        if (Legend::blocksEdit($uid, (int) $row['MundaneId'])) {
            return $this->denied(Legend::REFUSED);
        }
        if ($row['RevokedAt'] !== null) {
            return ['Status' => 0, 'BonusCreditId' => $bonusCreditId];
        }
        $this->db->Clear();
        $ok = $this->db->ExecuteChecked(
            'UPDATE ' . DB_PREFIX . 'bonus_credit
             SET revoked_by = ' . $uid . ', revoked_at = NOW(), revoke_note = \'' . $this->esc(mb_substr(trim($note), 0, 200)) . '\'
             WHERE bonus_credit_id = ' . (int) $bonusCreditId . ' AND revoked_at IS NULL'
        );
        if ($ok === false) {
            return $this->fail('Could not revoke the credit.');
        }
        $this->bust($row['MundaneId']);
        $this->audit('revoke', ['BonusCreditId' => $bonusCreditId, 'Note' => $note, 'by_whom_id' => $uid], 'Player', (int) $row['MundaneId'], $row, $this->credit($bonusCreditId));
        return ['Status' => 0, 'BonusCreditId' => $bonusCreditId];
    }

    /**
     * Change a live credit's amount or class. The same people who may remove
     * it, within the same limits as granting it, with this credit's own amount
     * not counted against the allowance. Date, note and category stay: a
     * credit for something else is a new grant. Audited with before and after.
     */
    public function update(int $uid, int $bonusCreditId, array $r): array
    {
        $row = $this->credit($bonusCreditId);
        if ($row === null) {
            return $this->fail('Credit not found.');
        }
        if ($row['RevokedAt'] !== null) {
            return $this->fail('That credit was removed; grant it again instead.');
        }
        $player   = $this->playerRow((int) $row['MundaneId']);
        $category = $this->category((int) $row['CategoryId']);
        if ($category === null) {
            return $this->fail('This credit\'s category no longer exists; remove the credit and grant another.');
        }
        if (Legend::isLegend((int) $row['MundaneId'])) {
            return $this->denied(Legend::REFUSED);
        }
        if ($uid <= 0 || $player === null || !$this->mayChange($uid, $row, $player, $category)) {
            return $this->denied($this->crossed($player ?? [], $category)
                ? 'Only ' . $this->kingdomName((int) $category['ScopeId']) . '\'s Kingdom officers, park officers or granters, the officers of the player\'s own park or Kingdom, or whoever gave it, can change this credit.'
                : 'You do not have authority to change this credit.');
        }
        $classId = array_key_exists('ClassId', $r) && $r['ClassId'] !== '' && $r['ClassId'] !== null ? (int) $r['ClassId'] : (int) $row['ClassId'];
        if (!$this->classActive($classId)) {
            return $this->fail('Choose an active class for the credit.');
        }
        $allowance = self::normalizeCredits($category['DefaultCredits']);
        if ($allowance === null) {
            return $this->fail('This credit has no usable amount; ask a Kingdom officer to fix it.');
        }
        $who       = $player['persona'] !== '' ? $player['persona'] : 'This player';
        $elsewhere = round(max(0, $this->liveForCategory((int) $row['CategoryId'], (int) $row['MundaneId']) - (float) $row['Credits']), 2);
        $limit     = $category['Repeatable'] ? $allowance : round($allowance - $elsewhere, 2);
        $raw       = array_key_exists('Credits', $r) && $r['Credits'] !== '' && $r['Credits'] !== null ? $r['Credits'] : $row['Credits'];
        $credits   = self::normalizeCredits($raw);
        if ($credits === null || $limit <= 0) {
            return $this->fail('Credits must be between 0.25 and ' . self::fmt(max(0.25, $limit)) . ', in quarters.');
        }
        if ($credits > $limit + 0.0001) {
            return $this->fail($category['Repeatable']
                ? 'A single grant of “' . $category['Name'] . '” can be at most ' . self::fmt($allowance) . '.'
                : $who . ' has ' . self::fmt($elsewhere) . ' of ' . self::fmt($allowance) . ' for “' . $category['Name'] . '” in other grants; this one can be at most ' . self::fmt($limit) . '.');
        }
        $remaining = $category['Repeatable'] ? null : round(max(0, $allowance - $elsewhere - $credits), 2);
        if ($classId === (int) $row['ClassId'] && abs($credits - (float) $row['Credits']) < 0.0001) {
            return ['Status' => 0, 'BonusCreditId' => $bonusCreditId, 'Credit' => $row, 'Changed' => false, 'Remaining' => $remaining];
        }
        $this->db->Clear();
        $ok = $this->db->ExecuteChecked(
            'UPDATE ' . DB_PREFIX . 'bonus_credit
             SET class_id = ' . $classId . ', credits = ' . number_format($credits, 2, '.', '') . '
             WHERE bonus_credit_id = ' . (int) $bonusCreditId . ' AND revoked_at IS NULL'
        );
        if ($ok === false) {
            return $this->fail('Could not save the change.');
        }
        $this->bust((int) $row['MundaneId']);
        $after = $this->credit($bonusCreditId);
        $this->audit('update', ['BonusCreditId' => $bonusCreditId, 'ClassId' => $classId, 'Credits' => $credits, 'by_whom_id' => $uid], 'Player', (int) $row['MundaneId'], $row, $after);
        return ['Status' => 0, 'BonusCreditId' => $bonusCreditId, 'Credit' => $after, 'Changed' => true, 'Remaining' => $remaining];
    }

    /**
     * May $uid remove or change this credit? The officers over the player's
     * own park (kingdom officers inherit that), the defining kingdom's people
     * for a credit that crossed into another kingdom (the hands that gave it),
     * or whoever gave this one (an undo of one's own entry).
     */
    private function mayChange(int $uid, array $row, array $player, array $category): bool
    {
        if ($uid <= 0) {
            return false;
        }
        return (int) ($row['GrantedBy'] ?? 0) === $uid
            || $this->canGrantCategory($uid, (int) ($player['park_id'] ?? 0), $category)
            || ($this->crossed($player, $category) && $this->canGrantForDefiningKingdom($uid, $category));
    }

    /** Did this kingdom-scope credit cross into another kingdom: is the player's home outside the defining family? */
    private function crossed(array $player, array $category): bool
    {
        if (($category['ScopeType'] ?? '') !== 'kingdom' || !$player) {
            return false;
        }
        return !self::covers('kingdom', (int) $category['ScopeId'], $player, $this->kingdomFamily((int) $category['ScopeId']));
    }

    // -----------------------------------------------------------------------
    // Reads
    // -----------------------------------------------------------------------

    /** Live credits per class: [class_id => credits]. The figure GetPlayerClasses folds in. */
    public function totalsByClass(int $mundaneId): array
    {
        if (!valid_id($mundaneId)) {
            return [];
        }
        $out = [];
        $this->db->Clear();
        $r = $this->db->DataSet(
            'SELECT class_id, SUM(credits) AS credits FROM ' . DB_PREFIX . 'bonus_credit
             WHERE mundane_id = ' . (int) $mundaneId . ' AND revoked_at IS NULL
             GROUP BY class_id'
        );
        while ($r && $r->Next()) {
            $out[(int) $r->class_id] = (float) $r->credits;
        }
        return $out;
    }

    /** A player's credits, newest first. Revoked ones only on request. */
    public function forPlayer(int $mundaneId, bool $includeRevoked = false): array
    {
        if (!valid_id($mundaneId)) {
            return [];
        }
        return $this->credits('b.mundane_id = ' . (int) $mundaneId . ($includeRevoked ? '' : ' AND b.revoked_at IS NULL'), 500);
    }

    /**
     * Who has a category's credit, newest first: the modal's "already granted"
     * list. A park host sees its own players, plus (with $viewerId) whatever
     * the viewer gave to visitors and sibling-park players, so they can take
     * one of those back.
     */
    public function forCategory(int $categoryId, int $parkId = 0, int $limit = 200, int $kingdomId = 0, int $viewerId = 0): array
    {
        if (!valid_id($categoryId)) {
            return [];
        }
        $where = 'b.category_id = ' . (int) $categoryId . ' AND b.revoked_at IS NULL';
        if ($parkId > 0) {
            $where .= $viewerId > 0
                ? ' AND (m.park_id = ' . (int) $parkId . ' OR b.granted_by = ' . (int) $viewerId . ')'
                : ' AND m.park_id = ' . (int) $parkId;
        } elseif ($kingdomId > 0) {
            // A kingdom sees every holder of a credit it (or a principality of
            // it) defined, outside players included: it gave them. For an
            // adopted Amtgard-wide credit it sees only its own family.
            $family   = $this->kingdomFamily($kingdomId);
            $category = $this->category($categoryId);
            $ownsIt   = $category !== null && $category['ScopeType'] === 'kingdom' && in_array((int) $category['ScopeId'], $family, true);
            if (!$ownsIt) {
                $where .= ' AND m.kingdom_id IN (' . implode(',', array_map('intval', $family)) . ')';
            }
        }
        return $this->credits($where, $limit);
    }

    /** One credit with its names, or null. */
    public function credit(int $bonusCreditId): ?array
    {
        if (!valid_id($bonusCreditId)) {
            return null;
        }
        $rows = $this->credits('b.bonus_credit_id = ' . (int) $bonusCreditId, 1);
        return $rows[0] ?? null;
    }

    private function credits(string $where, int $limit): array
    {
        $out = [];
        $this->db->Clear();
        $r = $this->db->DataSet(
            'SELECT b.*, c.name AS class_name, m.persona,
                    m.kingdom_id AS player_kingdom_id, pk.abbreviation AS player_kingdom_abbr, pk.name AS player_kingdom_name,
                    r.name AS category_name, r.scope_type, r.scope_id, r.source_type, r.source_id,
                    CASE r.scope_type WHEN \'kingdom\' THEN k.name ELSE \'Amtgard\' END AS scope_name,
                    g.persona AS granted_by_persona, rv.persona AS revoked_by_persona
             FROM ' . DB_PREFIX . 'bonus_credit b
             JOIN ' . DB_PREFIX . 'bonus_credit_category r ON r.category_id = b.category_id
             LEFT JOIN ' . DB_PREFIX . 'class c ON c.class_id = b.class_id
             LEFT JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = b.mundane_id
             LEFT JOIN ' . DB_PREFIX . 'kingdom pk ON pk.kingdom_id = m.kingdom_id
             LEFT JOIN ' . DB_PREFIX . 'kingdom k ON r.scope_type = \'kingdom\' AND k.kingdom_id = r.scope_id
             LEFT JOIN ' . DB_PREFIX . 'mundane g ON g.mundane_id = b.granted_by
             LEFT JOIN ' . DB_PREFIX . 'mundane rv ON rv.mundane_id = b.revoked_by
             WHERE ' . $where . '
             ORDER BY b.credit_date DESC, b.bonus_credit_id DESC
             LIMIT ' . max(1, (int) $limit)
        );
        while ($r && $r->Next()) {
            $f = $r->CurrentFieldSet();
            $out[] = [
                'BonusCreditId'    => (int) $f['bonus_credit_id'],
                'MundaneId'        => (int) $f['mundane_id'],
                'Persona'          => (string) ($f['persona'] ?? ''),
                'PlayerKingdomId'   => (int) ($f['player_kingdom_id'] ?? 0),
                'PlayerKingdomAbbr' => (string) ($f['player_kingdom_abbr'] ?? ''),
                'PlayerKingdomName' => (string) ($f['player_kingdom_name'] ?? ''),
                'ClassId'          => (int) $f['class_id'],
                'ClassName'        => (string) ($f['class_name'] ?? ''),
                'Credits'          => (float) $f['credits'],
                'Date'             => (string) $f['credit_date'],
                'CategoryId'         => (int) $f['category_id'],
                'CategoryName'       => (string) $f['category_name'],
                'ScopeType'        => (string) $f['scope_type'],
                'ScopeId'          => (int) $f['scope_id'],
                'ScopeName'        => (string) ($f['scope_name'] ?? ''),
                'SourceType'       => (string) $f['source_type'],
                'SourceId'         => (int) $f['source_id'],
                'Note'             => (string) $f['note'],
                'GrantedBy'        => (int) $f['granted_by'],
                'GrantedByPersona' => (string) ($f['granted_by_persona'] ?? ''),
                'GrantedAt'        => (string) $f['granted_at'],
                'RevokedBy'        => $f['revoked_by'] === null ? null : (int) $f['revoked_by'],
                'RevokedByPersona' => (string) ($f['revoked_by_persona'] ?? ''),
                'RevokedAt'        => $f['revoked_at'] === null ? null : (string) $f['revoked_at'],
                'RevokeNote'       => (string) $f['revoke_note'],
            ];
        }
        return $out;
    }

    private function categoryFromRow(array $f): array
    {
        return [
            'CategoryId'       => (int) $f['category_id'],
            'ScopeType'      => (string) $f['scope_type'],
            'ScopeId'        => (int) $f['scope_id'],
            'Name'           => (string) $f['name'],
            'Description'    => (string) $f['description'],
            'DefaultCredits' => (float) $f['default_credits'],
            'Repeatable'     => (int) $f['repeatable'] === 1,
            'SourceType'     => (string) $f['source_type'],
            'SourceId'       => (int) $f['source_id'],
            'ScopeName'      => (string) ($f['scope_name'] ?? ($f['scope_type'] === 'ork' ? 'Amtgard' : '')),
            'Granted'        => (int) ($f['granted'] ?? 0),
            'Adoptions'      => (int) ($f['adoptions'] ?? 0),
            'CreatedBy'      => (int) $f['created_by'],
            'CreatedAt'      => (string) $f['created_at'],
            'ArchivedAt'     => ($f['archived_at'] === null || $f['archived_at'] === '') ? null : (string) $f['archived_at'],
        ];
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    /** Quarter-credit steps between 0.25 and MAX_CREDITS, or null. */
    public static function normalizeCredits($raw): ?float
    {
        if (!is_numeric($raw)) {
            return null;
        }
        $v = round((float) $raw, 2);
        if ($v < 0.25 || $v > self::MAX_CREDITS || abs($v * 4 - round($v * 4)) > 0.0001) {
            return null;
        }
        return $v;
    }

    /** Y-m-d, a real calendar date, not in the future (ORK wall clock), or null. */
    public static function normalizeDate(string $raw): ?string
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $raw, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }
        if ($raw > date('Y-m-d') || $raw < self::EARLIEST_DATE) {
            return null;
        }
        return $raw;
    }

    private function playerRow(int $mundaneId): ?array
    {
        if (!valid_id($mundaneId)) {
            return null;
        }
        $this->db->Clear();
        $r = $this->db->DataSet('SELECT mundane_id, park_id, kingdom_id, persona FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ' . (int) $mundaneId);
        if ($r && $r->Next()) {
            return ['mundane_id' => (int) $r->mundane_id, 'park_id' => (int) $r->park_id, 'kingdom_id' => (int) $r->kingdom_id, 'persona' => trim((string) $r->persona)];
        }
        return null;
    }

    private function orgExists(string $scopeType, int $scopeId): bool
    {
        if ($scopeType === 'ork') {
            return true;
        }
        if ($scopeType !== 'kingdom') {
            return false;
        }
        $this->db->Clear();
        $r = $this->db->DataSet('SELECT kingdom_id AS id FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = ' . (int) $scopeId);
        return (bool) ($r && $r->Next());
    }

    /** The kingdom a park belongs to, or 0. */
    public function parkKingdom(int $parkId): int
    {
        if (!valid_id($parkId)) {
            return 0;
        }
        $this->db->Clear();
        $r = $this->db->DataSet('SELECT kingdom_id FROM ' . DB_PREFIX . 'park WHERE park_id = ' . (int) $parkId);
        return ($r && $r->Next()) ? (int) $r->kingdom_id : 0;
    }

    private function classActive(int $classId): bool
    {
        if (!valid_id($classId)) {
            return false;
        }
        $this->db->Clear();
        $r = $this->db->DataSet('SELECT 1 AS ok FROM ' . DB_PREFIX . 'class WHERE class_id = ' . (int) $classId . ' AND active = 1');
        return (bool) ($r && $r->Next());
    }

    /** The player's live credits for a category, summed: what counts against the allowance. */
    private function liveForCategory(int $categoryId, int $mundaneId): float
    {
        $this->db->Clear();
        $r = $this->db->DataSet(
            'SELECT COALESCE(SUM(credits), 0) AS n FROM ' . DB_PREFIX . 'bonus_credit
             WHERE category_id = ' . (int) $categoryId . ' AND mundane_id = ' . (int) $mundaneId . ' AND revoked_at IS NULL'
        );
        return ($r && $r->Next()) ? (float) $r->n : 0.0;
    }

    /** 1, 1.5, 0.25: no trailing zeros. */
    private static function fmt(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
    }

    private function lastInsertId(): int
    {
        $this->db->Clear();
        $ir = $this->db->DataSet('SELECT LAST_INSERT_ID() AS new_id');
        return ($ir && $ir->Next()) ? (int) $ir->new_id : 0;
    }

    /**
     * The danger audit, as attendance writes it: a credit is a change to a
     * player's record, a category a change to a kingdom's. by_whom_id on the
     * row comes from the session; the acting uid rides in the parameters as
     * well, as Attendance::ReactivateInactiveMundane does.
     */
    private function audit(string $action, array $params, string $entity, int $entityId, $prior, $post): void
    {
        if (!isset(Ork3::$Lib->dangeraudit)) {
            return;
        }
        try {
            Ork3::$Lib->dangeraudit->audit(__CLASS__ . '::' . $action, $params, $entity, $entityId, $prior, $post);
        } catch (Throwable $e) {
            // The write already happened; a failed audit must not undo it or break the caller.
        }
    }

    /**
     * A grant or revoke must show on the next page load. Two caches hold the
     * class figures: Player.GetPlayerClasses (300s, the per-class totals) and
     * Player.GetPlayerProfileDetails (60s, the profile page's own copy of
     * them, which is what the Class Levels tab renders).
     */
    private function bust(int $mundaneId): void
    {
        $ck = Ork3::$Lib->ghettocache->key(['MundaneId' => $mundaneId]);
        Ork3::$Lib->ghettocache->bust('Player.GetPlayerClasses', $ck);
        Ork3::$Lib->ghettocache->bust('Player.GetPlayerProfileDetails', $ck);
    }

    private function truthy($v): bool
    {
        return in_array(strtolower(trim((string) $v)), ['1', 'true', 'yes', 'on'], true);
    }

    private function esc($v)
    {
        return str_replace(["'", '\\'], ["''", '\\\\'], (string) $v);
    }

    private function fail(string $error): array
    {
        return ['Status' => 1, 'Error' => $error];
    }

    private function denied(string $error): array
    {
        return ['Status' => 3, 'Error' => $error];
    }
}
